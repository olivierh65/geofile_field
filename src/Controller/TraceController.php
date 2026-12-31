<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileRepositoryInterface;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofield\GeoPHP\GeoPHPInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves Geofile traces as GeoJSON (bbox + pagination) and source files.
 *
 * Nodes reference traces by ID only; endpoints always resolve the latest
 * revision by default. Geometry is served exact (no server-side
 * simplification in phase 1).
 */
class TraceController extends ControllerBase {

  /**
   * Default page size for editable traces.
   */
  public const PAGE_SIZE_TRACES = 200;

  /**
   * Default page size for background layers.
   */
  public const PAGE_SIZE_BACKGROUND = 1000;

  /**
   * Maximum page size accepted on any endpoint.
   */
  public const PAGE_SIZE_MAX = 2000;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManagerService,
    protected GeoPHPInterface $geoPhp,
    protected AccountProxyInterface $currentUserService,
    protected FileRepositoryInterface $fileRepository,
    protected FileSystemInterface $fileSystem,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('geofield.geophp'),
      $container->get('current_user'),
      $container->get('file.repository'),
      $container->get('file_system'),
    );
  }

  /**
   * Returns editable traces of a map node as GeoJSON FeatureCollection.
   */
  public function traces(Request $request, NodeInterface $node): JsonResponse {
    return $this->bboxCollection($request, $node, GeofileTrace::KIND_TRACE, self::PAGE_SIZE_TRACES);
  }

  /**
   * Returns background entities of a map node as GeoJSON (readonly).
   */
  public function background(Request $request, NodeInterface $node): JsonResponse {
    return $this->bboxCollection($request, $node, GeofileTrace::KIND_BACKGROUND, self::PAGE_SIZE_BACKGROUND);
  }

  /**
   * Saves an edited trace geometry (single trace, small payload).
   *
   * Creates a new trace revision; the referencing nodes are untouched
   * (they resolve the latest revision by default). Invalidates the
   * geofile_trace:{id} cache tag so all attached maps refresh.
   */
  public function saveTrace(Request $request, int $trace): JsonResponse {
    if (!$this->currentUserService->hasPermission('save geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $entity = $this->entityTypeManagerService->getStorage('geofile_trace')->load($trace);
    if (!$entity instanceof GeofileTrace) {
      throw new NotFoundHttpException('Trace not found.');
    }
    if (!$entity->access('update', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    $geojson = $request->request->get('geojson') ?? $request->query->get('geojson');
    if (!is_string($geojson) || $geojson === '') {
      return new JsonResponse(['success' => FALSE, 'message' => 'Missing GeoJSON payload.'], Response::HTTP_BAD_REQUEST);
    }
    if (strlen($geojson) > 2097152) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Trace payload too large (max 2 MB).'], Response::HTTP_BAD_REQUEST);
    }
    try {
      $decoded = json_decode($geojson, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Invalid GeoJSON payload.'], Response::HTTP_BAD_REQUEST);
    }
    // Accept Feature or bare geometry.
    $geometry = $decoded['geometry'] ?? $decoded;
    if (!is_array($geometry) || empty($geometry['type']) || empty($geometry['coordinates'])) {
      return new JsonResponse(['success' => FALSE, 'message' => 'No usable geometry.'], Response::HTTP_BAD_REQUEST);
    }
    try {
      $geom = $this->geoPhp->load(json_encode($geometry), 'json');
    }
    catch (\Exception) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Unparseable geometry.'], Response::HTTP_BAD_REQUEST);
    }
    if ($geom === NULL) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Unparseable geometry.'], Response::HTTP_BAD_REQUEST);
    }
    $bbox = $this->normalizeBbox($geom->getBBox());
    if ($bbox === NULL) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Cannot compute bounding box.'], Response::HTTP_BAD_REQUEST);
    }

    $entity->set('geom_wkt', $geom->out('wkt'));
    $entity->set('geom_type', $geom->getGeomType());
    $entity->set('bbox_minx', $bbox[0]);
    $entity->set('bbox_miny', $bbox[1]);
    $entity->set('bbox_maxx', $bbox[2]);
    $entity->set('bbox_maxy', $bbox[3]);
    // Optional style update (Infos / Style UI sends it along).
    $style = $request->request->get('style') ?? $request->query->get('style');
    if (is_string($style) && $style !== '') {
      $decodedStyle = json_decode($style, TRUE);
      if (is_array($decodedStyle)) {
        $entity->set('style', json_encode($decodedStyle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
      }
    }
    $entity->setNewRevision(TRUE);
    $entity->setRevisionLogMessage($this->t('Edited from map.'));
    $entity->setRevisionUserId($this->currentUserService->id());
    $entity->setRevisionCreationTime(\Drupal::time()->getRequestTime());
    $entity->save();

    \Drupal::service('cache_tags.invalidator')->invalidateTags(['geofile_trace:' . $entity->id()]);

    return new JsonResponse([
      'success' => TRUE,
      'trace_id' => (int) $entity->id(),
      'revision_id' => (int) $entity->getRevisionId(),
    ]);
  }

  /**
   * Creates a new trace attached to a map node (drawn on the map).
   *
   * Optional params:
   * - fid: attach to an existing source file (must exist).
   * - filename: create a new source file (FeatureCollection with this
   *   trace) in public://geofile/. Ignored when fid is given.
   * - style: JSON style object (same validation as saveTrace()).
   */
  public function createTrace(Request $request): JsonResponse {
    if (!$this->currentUserService->hasPermission('save geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $nid = $request->request->get('nid') ?? $request->query->get('nid');
    if (!is_scalar($nid) || !ctype_digit((string) $nid) || (int) $nid <= 0) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Bad NID format.'], Response::HTTP_BAD_REQUEST);
    }
    $node = $this->entityTypeManagerService->getStorage('node')->load((int) $nid);
    if (!$node instanceof NodeInterface || !$node->access('update', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    if (!$node->hasField('field_geofile_traces')) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Map has no trace reference field.'], Response::HTTP_BAD_REQUEST);
    }
    // Reuse save logic on a fresh entity, then attach.
    $geojson = $request->request->get('geojson') ?? $request->query->get('geojson');
    $label = (string) ($request->request->get('label') ?? $request->query->get('label') ?? 'Trace');
    $description = $request->request->get('description') ?? $request->query->get('description') ?? '';
    $trace_date = $request->request->get('trace_date') ?? $request->query->get('trace_date') ?? '';
    $status = $request->request->get('status') ?? $request->query->get('status') ?? '';
    // Validate status against allowed values.
    $allowedStatus = ['gps', 'map', 'other'];
    if ($status !== '' && !in_array($status, $allowedStatus, TRUE)) {
      $status = '';
    }
    if (!is_string($geojson) || $geojson === '') {
      return new JsonResponse(['success' => FALSE, 'message' => 'Missing GeoJSON payload.'], Response::HTTP_BAD_REQUEST);
    }
    try {
      $decoded = json_decode($geojson, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Invalid GeoJSON payload.'], Response::HTTP_BAD_REQUEST);
    }
    $geometry = $decoded['geometry'] ?? $decoded;
    if (!is_array($geometry) || empty($geometry['type']) || empty($geometry['coordinates'])) {
      return new JsonResponse(['success' => FALSE, 'message' => 'No usable geometry.'], Response::HTTP_BAD_REQUEST);
    }
    try {
      $geom = $this->geoPhp->load(json_encode($geometry), 'json');
    }
    catch (\Exception) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Unparseable geometry.'], Response::HTTP_BAD_REQUEST);
    }
    if ($geom === NULL) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Unparseable geometry.'], Response::HTTP_BAD_REQUEST);
    }
    $bbox = $this->normalizeBbox($geom->getBBox());
    if ($bbox === NULL) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Cannot compute bounding box.'], Response::HTTP_BAD_REQUEST);
    }
    // Build attrs from GeoJSON properties (top-level or first feature).
    $attrs = $decoded['properties'] ?? (($decoded['features'] ?? [])[0]['properties'] ?? []);
    if (!is_array($attrs)) {
      $attrs = [];
    }
    // Optional: keep existing properties from an already-created trace if re-saving.
    // (For new traces, attrs start from the incoming GeoJSON properties.)

    // Optional: attach to an existing source file.
    $sourceFile = NULL;
    $fid = $request->request->get('fid') ?? $request->query->get('fid');
    if ($fid !== NULL && $fid !== '') {
      if (!is_scalar($fid) || !ctype_digit((string) $fid) || (int) $fid <= 0) {
        return new JsonResponse(['success' => FALSE, 'message' => 'Bad file id format.'], Response::HTTP_BAD_REQUEST);
      }
      $sourceFile = $this->entityTypeManagerService->getStorage('file')->load((int) $fid);
      if (!$sourceFile instanceof File) {
        return new JsonResponse(['success' => FALSE, 'message' => 'Source file not found.'], Response::HTTP_BAD_REQUEST);
      }
    }

    // Optional style override (same validation as saveTrace()).
    $style = ['color' => '#3388ff', 'weight' => 3];
    $rawStyle = $request->request->get('style') ?? $request->query->get('style');
    if (is_string($rawStyle) && $rawStyle !== '') {
      $decodedStyle = json_decode($rawStyle, TRUE);
      if (!is_array($decodedStyle)) {
        return new JsonResponse(['success' => FALSE, 'message' => 'Invalid style JSON.'], Response::HTTP_BAD_REQUEST);
      }
      $style = $decodedStyle;
    }

    $cleanLabel = mb_substr($label !== '' ? $label : 'Trace', 0, 255);

    // Optional: create a new source file holding this first trace.
    // Ignored when an existing file was given above.
    if ($sourceFile === NULL) {
      $filename = trim((string) ($request->request->get('filename') ?? $request->query->get('filename') ?? ''));
      if ($filename !== '') {
        $filename = $this->sanitizeGeojsonFilename($filename);
        $content = json_encode([
          'type' => 'FeatureCollection',
          'features' => [[
            'type' => 'Feature',
            'geometry' => $geometry,
            'properties' => ['name' => $cleanLabel],
          ]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
          // The archive directory may not exist (yet) on this site.
          // NOTE: passed by variable (not literal): some stream wrapper
          // overrides (e.g. s3fs) require the argument by reference.
          $directory = 'public://geofile/';
          $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
          $sourceFile = $this->fileRepository->writeData($content, 'public://geofile/' . $filename, \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.3.0', fn() => \Drupal\Core\File\FileExists::Rename, fn() => FileSystemInterface::EXISTS_RENAME));
          $sourceFile->setPermanent();
          $sourceFile->save();
        }
        catch (\Exception) {
          return new JsonResponse(['success' => FALSE, 'message' => 'Cannot create source file.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
      }
    }

    // Parse survey date: NULL when absent or unparseable (never 1970-01-01).
    $traceDateValue = NULL;
    if (is_string($trace_date) && $trace_date !== '') {
      $parsed = strtotime($trace_date);
      if ($parsed !== FALSE) {
        $traceDateValue = (int) $parsed;
      }
    }

    $storage = $this->entityTypeManagerService->getStorage('geofile_trace');
    $trace = $storage->create([
      'label' => $cleanLabel,
      'kind' => GeofileTrace::KIND_TRACE,
      // Géométrie dessinée sur la carte (déjà lon/lat WGS84).
      'crs' => 'EPSG:4326',
      'geom_wkt' => $geom->out('wkt'),
      'geom_type' => $geom->getGeomType(),
      'bbox_minx' => $bbox[0],
      'bbox_miny' => $bbox[1],
      'bbox_maxx' => $bbox[2],
      'bbox_maxy' => $bbox[3],
      'description' => $description,
      'trace_date' => $traceDateValue,
      'status' => $status,
      'attrs' => json_encode($attrs, JSON_UNESCAPED_UNICODE),
      'style' => json_encode($style, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'source_file' => $sourceFile ? $sourceFile->id() : NULL,
      'source_format' => 'geojson',
    ]);
    $trace->setRevisionLogMessage($this->t('Drawn on map @nid.', ['@nid' => $node->id()]));
    $trace->save();

    $node->get('field_geofile_traces')->appendItem(['target_id' => $trace->id()]);
    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage($this->t('Attached trace @tid.', ['@tid' => $trace->id()]));
    $node->save();

    return new JsonResponse([
      'success' => TRUE,
      'trace_id' => (int) $trace->id(),
      'revision_id' => (int) $trace->getRevisionId(),
      'source_fid' => $sourceFile ? (int) $sourceFile->id() : 0,
      'filename' => $sourceFile ? $sourceFile->getFilename() : '',
      'style' => $style,
    ]);
  }

  /**
   * Sanitizes a user-provided GeoJSON file name.
   *
   * @return string
   *   Safe base name always ending with .geojson (max ~100 chars).
   */
  protected function sanitizeGeojsonFilename(string $filename): string {
    $filename = trim(basename(str_replace('\\', '/', $filename)));
    $filename = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $filename) ?? 'trace';
    $filename = trim($filename, '-.');
    $hasExt = (bool) preg_match('/\.geojson$/i', $filename);
    $stem = $hasExt ? mb_substr($filename, 0, -8) : $filename;
    $stem = trim($stem, '-.');
    if ($stem === '') {
      $stem = 'trace';
    }
    return mb_substr($stem, 0, 90) . '.geojson';
  }

  /**
   * Normalizes a geoPHP bbox to [minx, miny, maxx, maxy].
   *
   * geoPHP getBBox() returns an object (stdClass) or an array depending
   * on version/adapter — both shapes are accepted here.
   */
  protected function normalizeBbox(mixed $bbox): ?array {
    if (is_object($bbox)) {
      $bbox = (array) $bbox;
    }
    if (!is_array($bbox)) {
      return NULL;
    }
    $map = [
      ['minx', 'xmin', 'left', 0],
      ['miny', 'ymin', 'bottom', 1],
      ['maxx', 'xmax', 'right', 2],
      ['maxy', 'ymax', 'top', 3],
    ];
    $out = [];
    foreach ($map as $entry) {
      // $entry[0] is the canonical name; candidates start at index 1.
      // NOTE: array_slice($entry, 1) SKIPS the canonical name itself, so
      // 'minx' would never match. Candidates must include $entry[0].
      $candidates = $entry;
      $found = NULL;
      foreach ($candidates as $candidate) {
        if (isset($bbox[$candidate]) && is_numeric($bbox[$candidate])) {
          $found = (float) $bbox[$candidate];
          break;
        }
      }
      if ($found === NULL) {
        return NULL;
      }
      $out[] = $found;
    }
    return $out;
  }

  /**
   * Returns a CSRF token for an arbitrary leaflet-edit path.
   *
   * The CSRF check validates against the exact route path
   * (e.g. 'leaflet-edit/trace/848'), so the JS fetches a token per URL:
   * GET /leaflet-edit/csrf-token?path=leaflet-edit/trace/848
   * Access: any authenticated user with trace view rights.
   */
  public function csrfToken(Request $request): JsonResponse {
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $path = ltrim((string) $request->query->get('path', ''), '/');
    if ($path === '' || !preg_match('#^leaflet-edit/(trace|traces|background|source|files)(/|$)#', $path)) {
      throw new NotFoundHttpException('Invalid path.');
    }
    return new JsonResponse([
      'token' => \Drupal::csrfToken()->get($path),
    ]);
  }

  /**
   * Downloads the archived source file of a trace.
   *
   * Access: user must view at least one attached map node (or hold the
   * global view permission) AND hold 'download geofile source'.
   * Returns 404 (not 403) when unauthorized to avoid existence oracle.
   */
  public function source(int $trace): Response {
    $entity = $this->entityTypeManagerService->getStorage('geofile_trace')->load($trace);
    if (!$entity instanceof GeofileTrace) {
      throw new NotFoundHttpException();
    }
    if (!$this->currentUserService->hasPermission('download geofile source')) {
      throw new NotFoundHttpException();
    }
    if (!$this->canViewTrace($entity)) {
      throw new NotFoundHttpException();
    }
    $file = $entity->get('source_file')->entity;
    if (!$file) {
      throw new NotFoundHttpException('No source file archived for this trace.');
    }
    $uri = $file->getFileUri();
    $path = \Drupal::service('file_system')->realpath($uri);
    if (!$path || !is_readable($path)) {
      throw new NotFoundHttpException('Source file unreadable.');
    }
    $response = new BinaryFileResponse($path);
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->getFilename());
    $response->headers->set('Cache-Control', 'private, max-age=3600');
    return $response;
  }

  /**
   * Lists the source files attached to a map node with trace counts.
   *
   * One entry per file (fid + filename + counts), so the map panel can
   * show a "detail per file" view instead of a flat trace list. Traces
   * without a source file are grouped under fid 0 ("Sans fichier").
   */
  public function files(Request $request, NodeInterface $node): JsonResponse {
    if (!$node->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    if (!$node->hasField('field_geofile_traces')) {
      throw new NotFoundHttpException('Map has no trace reference field.');
    }

    $targetIds = [];
    foreach ($node->get('field_geofile_traces') as $item) {
      $tid = (int) ($item->target_id ?? 0);
      if ($tid > 0) {
        $targetIds[] = $tid;
      }
    }
    $override = $this->requestedTargetIds($request);
    if ($override !== NULL) {
      $targetIds = $override;
    }
    if ($targetIds === []) {
      return new JsonResponse([
        'nid' => (int) $node->id(),
        'files' => [],
      ]);
    }

    $storage = $this->entityTypeManagerService->getStorage('geofile_trace');
    $byFile = [];
    foreach (array_chunk(array_values(array_unique($targetIds)), 200) as $chunk) {
      $traces = $storage->loadMultiple($chunk);
      foreach ($traces as $trace) {
        if (!$trace instanceof GeofileTrace) {
          continue;
        }
        $fid = (int) ($trace->get('source_file')->target_id ?? 0);
        if (!isset($byFile[$fid])) {
          $byFile[$fid] = ['fid' => $fid, 'traces' => 0, 'trace_ids' => []];
        }
        $byFile[$fid]['traces']++;
        $byFile[$fid]['trace_ids'][] = (int) $trace->id();
      }
    }

    $files = [];
    $fileStorage = $this->entityTypeManagerService->getStorage('file');
    foreach ($byFile as $fid => $info) {
      $filename = $fid ? '' : $this->t('Sans fichier')->render();
      $uri = '';
      if ($fid) {
        $file = $fileStorage->load($fid);
        if ($file) {
          $filename = $file->getFilename();
          $uri = $file->getFileUri();
        }
        else {
          $filename = $this->t('Fichier @fid (supprimé)', ['@fid' => $fid])->render();
        }
      }
      $files[] = [
        'fid' => $fid,
        'filename' => $filename,
        'uri' => $uri,
        'traces' => $info['traces'],
        'trace_ids' => $info['trace_ids'],
      ];
    }
    usort($files, fn($a, $b) => strcasecmp((string) $a['filename'], (string) $b['filename']));

    $response = new JsonResponse([
      'nid' => (int) $node->id(),
      'files' => $files,
    ]);
    $response->headers->set('Cache-Control', 'private, max-age=60');
    return $response;
  }

  /**
   * Lists the traces of one source file attached to a map node.
   *
   * Returns id + label + style + geometry type per trace so the map
   * panel can show a per-file detail with rename/style editing.
   */
  public function fileTraces(Request $request, NodeInterface $node, int $file): JsonResponse {
    if (!$node->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    if (!$node->hasField('field_geofile_traces')) {
      throw new NotFoundHttpException('Map has no trace reference field.');
    }

    $targetIds = [];
    foreach ($node->get('field_geofile_traces') as $item) {
      $tid = (int) ($item->target_id ?? 0);
      if ($tid > 0) {
        $targetIds[] = $tid;
      }
    }
    $override = $this->requestedTargetIds($request);
    if ($override !== NULL) {
      $targetIds = $override;
    }
    if ($targetIds === []) {
      return new JsonResponse(['nid' => (int) $node->id(), 'fid' => $file, 'traces' => []]);
    }

    $query = $this->entityTypeManagerService->getStorage('geofile_trace')->getQuery()
      ->accessCheck(TRUE)
      ->condition('id', $targetIds, 'IN')
      ->condition('source_file', $file)
      ->sort('weight')
      ->sort('id');
    // fid 0 ("Sans fichier") : les traces sans source ont source_file NULL.
    if ($file === 0) {
      $query = $this->entityTypeManagerService->getStorage('geofile_trace')->getQuery()
        ->accessCheck(TRUE)
        ->condition('id', $targetIds, 'IN')
        ->notExists('source_file')
        ->sort('weight')
        ->sort('id');
    }
    $ids = array_values($query->execute());

    $storage = $this->entityTypeManagerService->getStorage('geofile_trace');
    $traces = [];
    foreach ($ids as $tid) {
      $trace = $storage->load($tid);
      if (!$trace instanceof GeofileTrace) {
        continue;
      }
      $style = [];
      $rawStyle = $trace->get('style')->value;
      if (is_string($rawStyle) && $rawStyle !== '') {
        $decoded = json_decode($rawStyle, TRUE);
        if (is_array($decoded)) {
          $style = $decoded;
        }
      }
      $attrs = [];
      $rawAttrs = $trace->get('attrs')->value;
      if (is_string($rawAttrs) && $rawAttrs !== '') {
        $decoded = json_decode($rawAttrs, TRUE);
        if (is_array($decoded)) {
          $attrs = $decoded;
        }
      }
      $traces[] = [
        'id' => (int) $trace->id(),
        'label' => $trace->label(),
        'geom_type' => $trace->get('geom_type')->value,
        'style' => $style,
        'attrs' => $attrs,
        'revision_id' => (int) $trace->getRevisionId(),
      ];
    }

    $response = new JsonResponse([
      'nid' => (int) $node->id(),
      'fid' => $file,
      'traces' => $traces,
    ]);
    $response->headers->set('Cache-Control', 'private, max-age=60');
    return $response;
  }

  /**
   * Renames a trace and/or updates its style (name + style editing).
   *
   * POST params: label (string, optional), style (JSON string, optional).
   * Creates a new revision like saveTrace().
   */
  public function updateTrace(Request $request, int $trace): JsonResponse {
    if (!$this->currentUserService->hasPermission('save geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $entity = $this->entityTypeManagerService->getStorage('geofile_trace')->load($trace);
    if (!$entity instanceof GeofileTrace) {
      throw new NotFoundHttpException('Trace not found.');
    }
    if (!$entity->access('update', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    $label = $request->request->get('label') ?? $request->query->get('label');
    $style = $request->request->get('style') ?? $request->query->get('style');
    if (($label === NULL || $label === '') && ($style === NULL || $style === '')) {
      return new JsonResponse(['success' => FALSE, 'message' => 'Nothing to update (label or style required).'], Response::HTTP_BAD_REQUEST);
    }
    $log = [];
    if (is_string($label) && trim($label) !== '') {
      $entity->set('label', mb_substr(trim($label), 0, 255));
      $log[] = 'renamed';
    }
    if (is_string($style) && $style !== '') {
      $decodedStyle = json_decode($style, TRUE);
      if (!is_array($decodedStyle)) {
        return new JsonResponse(['success' => FALSE, 'message' => 'Invalid style JSON.'], Response::HTTP_BAD_REQUEST);
      }
      $entity->set('style', json_encode($decodedStyle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
      $log[] = 'restyled';
    }
    $entity->setNewRevision(TRUE);
    $entity->setRevisionLogMessage($this->t('Updated from map (@what).', ['@what' => implode(' + ', $log)]));
    $entity->setRevisionUserId($this->currentUserService->id());
    $entity->setRevisionCreationTime(\Drupal::time()->getRequestTime());
    $entity->save();

    \Drupal::service('cache_tags.invalidator')->invalidateTags(['geofile_trace:' . $entity->id()]);

    return new JsonResponse([
      'success' => TRUE,
      'trace_id' => (int) $entity->id(),
      'revision_id' => (int) $entity->getRevisionId(),
      'label' => $entity->label(),
    ]);
  }

  /**
   * Builds a paginated GeoJSON collection for one kind + bbox.
   *
   * Preview support: when the "tids" query parameter is present (node
   * edit preview, unsaved selection), its IDs replace the node's saved
   * references — the map shows exactly the in-memory selection without
   * saving the node. An explicitly empty list shows nothing. Absent
   * parameter = historic behavior (saved references).
   */
  protected function bboxCollection(Request $request, NodeInterface $node, string $kind, int $defaultPageSize): JsonResponse {
    if (!$node->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    if (!$node->hasField('field_geofile_traces')) {
      throw new NotFoundHttpException('Map has no trace reference field.');
    }

    $targetIds = [];
    foreach ($node->get('field_geofile_traces') as $item) {
      $tid = (int) ($item->target_id ?? 0);
      if ($tid > 0) {
        $targetIds[] = $tid;
      }
    }
    $override = $this->requestedTargetIds($request);
    if ($override !== NULL) {
      $targetIds = $override;
    }
    if ($targetIds === []) {
      return $this->emptyCollection($node, $kind, 0, 0, $defaultPageSize, NULL);
    }

    $bbox = $this->parseBbox($request->query->get('bbox'));
    $page = max(0, (int) $request->query->get('page', 0));
    $pageSize = (int) $request->query->get('page_size', $defaultPageSize);
    $pageSize = max(1, min(self::PAGE_SIZE_MAX, $pageSize));

    $query = $this->entityTypeManagerService->getStorage('geofile_trace')->getQuery()
      ->accessCheck(TRUE)
      ->condition('id', $targetIds, 'IN')
      ->condition('kind', $kind)
      ->sort('weight')
      ->sort('id')
      ->range($page * $pageSize, $pageSize + 1);
    if ($bbox !== NULL) {
      // Materialized bbox intersection (no SPATIAL index).
      $query->condition('bbox_maxx', $bbox[0], '>=')
        ->condition('bbox_minx', $bbox[2], '<=')
        ->condition('bbox_maxy', $bbox[1], '>=')
        ->condition('bbox_miny', $bbox[3], '<=');
    }
    $ids = array_values($query->execute());
    $hasMore = count($ids) > $pageSize;
    $ids = array_slice($ids, 0, $pageSize);

    $storage = $this->entityTypeManagerService->getStorage('geofile_trace');
    $features = [];
    $cacheTags = $node->getCacheTags();
    foreach ($ids as $tid) {
      // Latest revision by default: load() returns the default (= newest).
      $trace = $storage->load($tid);
      if (!$trace instanceof GeofileTrace) {
        continue;
      }
      $feature = $this->traceToFeature($trace);
      if ($feature !== NULL) {
        $features[] = $feature;
        $cacheTags[] = 'geofile_trace:' . $tid;
      }
    }

    $payload = [
      'type' => 'FeatureCollection',
      'features' => $features,
      'meta' => [
        'nid' => (int) $node->id(),
        'kind' => $kind,
        'page' => $page,
        'page_size' => $pageSize,
        'has_more' => $hasMore,
        'bbox' => $bbox,
        // Rendu dual conseillé : éditable => SVG, fond => Canvas.
        'renderers' => [
          'trace' => 'svg',
          'background' => 'canvas',
        ],
      ],
    ];
    $response = new JsonResponse($payload);
    $response->headers->set('Cache-Control', 'private, max-age=60');
    return $response;
  }

  /**
   * Explicit trace ID pool from the "tids" query parameter.
   *
   * @return int[]|null
   *   NULL when the parameter is absent (use the node's saved references),
   *   otherwise the sanitized ID list (possibly empty = empty selection).
   */
  protected function requestedTargetIds(Request $request): ?array {
    if (!$request->query->has('tids')) {
      return NULL;
    }
    $tids = [];
    foreach (explode(',', (string) $request->query->get('tids', '')) as $raw) {
      $raw = trim($raw);
      if ($raw !== '' && ctype_digit($raw) && (int) $raw > 0) {
        $tids[] = (int) $raw;
        if (count($tids) >= 5000) {
          break;
        }
      }
    }
    return array_values(array_unique($tids));
  }

  /**
   * Serializes one trace (latest revision) to a GeoJSON feature.
   */
  protected function traceToFeature(GeofileTrace $trace): ?array {
    try {
      $geom = $this->geoPhp->load($trace->get('geom_wkt')->value, 'wkt');
    }
    catch (\Exception) {
      return NULL;
    }
    if ($geom === NULL) {
      return NULL;
    }
    $geojson = json_decode($geom->out('json'), TRUE);
    if (!is_array($geojson) || empty($geojson['type'])) {
      return NULL;
    }
    $attrs = [];
    $rawAttrs = $trace->get('attrs')->value;
    if (is_string($rawAttrs) && $rawAttrs !== '') {
      $decoded = json_decode($rawAttrs, TRUE);
      if (is_array($decoded)) {
        $attrs = $decoded;
      }
    }
    $style = [];
    $rawStyle = $trace->get('style')->value;
    if (is_string($rawStyle) && $rawStyle !== '') {
      $decoded = json_decode($rawStyle, TRUE);
      if (is_array($decoded)) {
        $style = $decoded;
      }
    }
    // Shared style group takes precedence when set (points grouping).
    $styleGroupId = $trace->get('style_group')->target_id;
    // Source file id + name for client-side grouping ("regrouper par
    // fichier") and per-file detail panel.
    $sourceFid = (int) ($trace->get('source_file')->target_id ?? 0);
    $sourceName = '';
    try {
      $sourceFile = $trace->get('source_file')->entity;
      if ($sourceFile) {
        $sourceName = (string) $sourceFile->getFilename();
      }
    }
    catch (\Exception) {
      $sourceName = '';
    }
    // New fields: description, trace_date (UNIX timestamp int or null), status.
    $description = (string) ($trace->get('description')->value ?? '');
    $traceDate = $trace->get('trace_date')->value;
    $status = (string) ($trace->get('status')->value ?? '');
    return [
      'type' => 'Feature',
      'id' => (int) $trace->id(),
      'geometry' => $geojson,
      'properties' => $attrs + [
        '_trace_id' => (int) $trace->id(),
        '_revision_id' => (int) $trace->getRevisionId(),
        '_label' => $trace->label(),
        '_kind' => $trace->get('kind')->value,
        '_crs' => $trace->get('crs')->value ?? 'EPSG:4326',
        '_geom_type' => $trace->get('geom_type')->value,
        '_style_group' => $styleGroupId ? (int) $styleGroupId : NULL,
        '_source' => $sourceName,
        '_source_fid' => $sourceFid,
        '_description' => $description,
        '_trace_date' => $traceDate !== NULL && $traceDate !== '' ? (int) $traceDate : NULL,
        '_status' => $status,
        // Rendu dual : trace éditable => SVG, fond non éditable => Canvas.
        '_editable' => $trace->get('kind')->value !== GeofileTrace::KIND_BACKGROUND,
        '_renderer' => $trace->get('kind')->value !== GeofileTrace::KIND_BACKGROUND ? 'svg' : 'canvas',
      ],
      'style' => $style,
    ];
  }

  /**
   * Checks whether the user may view a trace via attached nodes.
   */
  protected function canViewTrace(GeofileTrace $trace): bool {
    if ($this->currentUserService->hasPermission('view geofile traces')) {
      return TRUE;
    }
    // Fallback: view access on at least one attached map node.
    $nids = $this->entityTypeManagerService->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'leaflet_map_editor')
      ->condition('field_geofile_traces', $trace->id())
      ->range(0, 1)
      ->execute();
    if (empty($nids)) {
      return FALSE;
    }
    $node = $this->entityTypeManagerService->getStorage('node')->load(reset($nids));
    return $node instanceof NodeInterface && $node->access('view', $this->currentUserService);
  }

  /**
   * Parses a bbox query parameter (minx,miny,maxx,maxy).
   *
   * @return array{minx,miny,maxx,maxy}|null
   *   Normalized floats, or NULL when absent (no spatial filter).
   */
  protected function parseBbox(?string $raw): ?array {
    if ($raw === NULL || trim($raw) === '') {
      return NULL;
    }
    $parts = array_map('trim', explode(',', $raw));
    if (count($parts) !== 4) {
      throw new NotFoundHttpException('Invalid bbox parameter (expected minx,miny,maxx,maxy).');
    }
    $coords = array_map('floatval', $parts);
    if ($coords[2] < $coords[0] || $coords[3] < $coords[1]) {
      throw new NotFoundHttpException('Invalid bbox parameter (min must be <= max).');
    }
    return $coords;
  }

  /**
   * Returns an empty collection payload (no attached traces).
   */
  protected function emptyCollection(NodeInterface $node, string $kind, int $page, int $pageSize, int $defaultPageSize, ?array $bbox): JsonResponse {
    return new JsonResponse([
      'type' => 'FeatureCollection',
      'features' => [],
      'meta' => [
        'nid' => (int) $node->id(),
        'kind' => $kind,
        'page' => $page,
        'page_size' => $pageSize ?: $defaultPageSize,
        'has_more' => FALSE,
        'bbox' => $bbox,
      ],
    ]);
  }

}

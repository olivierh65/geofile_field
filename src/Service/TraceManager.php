<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\DeprecationHelper;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\Entity\File;
use Drupal\file\FileRepositoryInterface;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofield\GeoPHP\GeoPHPInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Business logic for geofile traces: create, update, query, serialize.
 *
 * This service is the data-layer API of geofile_field. HTTP controllers
 * (in geofile_field for admin, in map editor modules such as leaflet_edit
 * or maplibre_geofile) stay thin: they read the Request, call this manager
 * and build the response.
 *
 * Error contract:
 * - \InvalidArgumentException: invalid user input -> HTTP 400. The message
 *   is safe to expose in the JSON response.
 * - \RuntimeException: server-side failure -> HTTP 500.
 * - AccessDeniedHttpException: permission / entity access failure -> 403.
 * - NotFoundHttpException: missing entity or invalid path -> 404.
 */
class TraceManager {

  use StringTranslationTrait;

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
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected TimeInterface $time,
    protected CsrfTokenGenerator $csrfTokenGenerator,
    protected EntityFieldManagerInterface $entityFieldManager,
  ) {}

  /**
   * Node bundles carrying the shared field_geofile_traces field.
   *
   * Detected from the field map instead of hardcoding a content type, so
   * any map bundle (leaflet_map_editor, maplibre_map, future ones) is
   * supported without touching geofile_field.
   *
   * @return string[]
   *   Node bundle machine names. Empty when no bundle carries the field.
   */
  public function nodeBundlesWithTraces(): array {
    $map = $this->entityFieldManager->getFieldMap();
    $bundles = $map['node']['field_geofile_traces']['bundles'] ?? [];
    return array_values(array_map('strval', array_keys($bundles)));
  }

  /**
   * Loads a trace by id or throws a 404.
   */
  public function loadTrace(int $traceId): GeofileTrace {
    $entity = $this->entityTypeManagerService->getStorage('geofile_trace')->load($traceId);
    if (!$entity instanceof GeofileTrace) {
      throw new NotFoundHttpException('Trace not found.');
    }
    return $entity;
  }

  /**
   * Creates a new trace attached to a map node (drawn on the map).
   *
   * @param mixed $nid
   *   Map node id (raw request value).
   * @param array $params
   *   Raw request params: label, geojson, description, trace_date, status,
   *   fid, filename, style.
   *
   * @return array
   *   ['trace' => GeofileTrace, 'source_file' => File|null, 'style' => array].
   */
  public function createTrace(mixed $nid, array $params): array {
    if (!$this->currentUserService->hasPermission('save geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    if (!is_scalar($nid) || !ctype_digit((string) $nid) || (int) $nid <= 0) {
      throw new \InvalidArgumentException('Bad NID format.');
    }
    $node = $this->entityTypeManagerService->getStorage('node')->load((int) $nid);
    if (!$node instanceof NodeInterface || !$node->access('update', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    if (!$node->hasField('field_geofile_traces')) {
      throw new \InvalidArgumentException('Map has no trace reference field.');
    }
    $geojson = $params['geojson'] ?? NULL;
    $label = (string) ($params['label'] ?? 'Trace');
    $description = $params['description'] ?? '';
    $trace_date = $params['trace_date'] ?? '';
    $status = $params['status'] ?? '';
    // Validate status against allowed values.
    $allowedStatus = ['gps', 'map', 'other'];
    if ($status !== '' && !in_array($status, $allowedStatus, TRUE)) {
      $status = '';
    }
    if (!is_string($geojson) || $geojson === '') {
      throw new \InvalidArgumentException('Missing GeoJSON payload.');
    }
    if (strlen($geojson) > 2097152) {
      throw new \InvalidArgumentException('Trace payload too large (max 2 MB).');
    }
    try {
      $decoded = json_decode($geojson, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      throw new \InvalidArgumentException('Invalid GeoJSON payload.');
    }
    $geometry = $decoded['geometry'] ?? $decoded;
    if (!is_array($geometry) || empty($geometry['type']) || empty($geometry['coordinates'])) {
      throw new \InvalidArgumentException('No usable geometry.');
    }
    try {
      $geom = $this->geoPhp->load(json_encode($geometry), 'json');
    }
    catch (\Exception) {
      throw new \InvalidArgumentException('Unparseable geometry.');
    }
    if ($geom === NULL) {
      throw new \InvalidArgumentException('Unparseable geometry.');
    }
    $bbox = $this->normalizeBbox($geom->getBBox());
    if ($bbox === NULL) {
      throw new \InvalidArgumentException('Cannot compute bounding box.');
    }
    // Build attrs from GeoJSON properties (top-level or first feature).
    $attrs = $decoded['properties'] ?? (($decoded['features'] ?? [])[0]['properties'] ?? []);
    if (!is_array($attrs)) {
      $attrs = [];
    }

    // Optional: attach to an existing source file.
    $sourceFile = NULL;
    $fid = $params['fid'] ?? NULL;
    if ($fid !== NULL && $fid !== '') {
      if (!is_scalar($fid) || !ctype_digit((string) $fid) || (int) $fid <= 0) {
        throw new \InvalidArgumentException('Bad file id format.');
      }
      $sourceFile = $this->entityTypeManagerService->getStorage('file')->load((int) $fid);
      if (!$sourceFile instanceof File || !GeofileImporter::isAllowedSourceFile($sourceFile)) {
        throw new \InvalidArgumentException('Source file not found.');
      }
    }

    // Optional style override (same validation as saveTrace()).
    $style = ['color' => '#3388ff', 'weight' => 3];
    $rawStyle = $params['style'] ?? NULL;
    if (is_string($rawStyle) && $rawStyle !== '') {
      $decodedStyle = json_decode($rawStyle, TRUE);
      if (!is_array($decodedStyle)) {
        throw new \InvalidArgumentException('Invalid style JSON.');
      }
      $style = $decodedStyle;
    }

    $cleanLabel = mb_substr($label !== '' ? $label : 'Trace', 0, 255);

    // Optional: create a new source file holding this first trace.
    // Ignored when an existing file was given above.
    if ($sourceFile === NULL) {
      $filename = trim((string) ($params['filename'] ?? ''));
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
          $sourceFile = $this->fileRepository->writeData(
            $content,
            'public://geofile/' . $filename,
            DeprecationHelper::backwardsCompatibleCall(
              \Drupal::VERSION,
              '10.3.0',
              fn() => FileExists::Rename,
              fn() => FileSystemInterface::EXISTS_RENAME
            )
          );
          $sourceFile->setPermanent();
          $sourceFile->save();
        }
        catch (\Exception) {
          throw new \RuntimeException('Cannot create source file.');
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

    return [
      'trace' => $trace,
      'source_file' => $sourceFile,
      'style' => $style,
    ];
  }

  /**
   * Saves an edited trace geometry (single trace, small payload).
   *
   * Creates a new trace revision; the referencing nodes are untouched
   * (they resolve the latest revision by default). Invalidates the
   * geofile_trace:{id} cache tag so all attached maps refresh.
   *
   * @param int $traceId
   *   Trace id.
   * @param array $params
   *   Raw request params: geojson, style (optional).
   */
  public function saveTrace(int $traceId, array $params): GeofileTrace {
    if (!$this->currentUserService->hasPermission('save geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $entity = $this->loadTrace($traceId);
    if (!$entity->access('update', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    $geojson = $params['geojson'] ?? NULL;
    if (!is_string($geojson) || $geojson === '') {
      throw new \InvalidArgumentException('Missing GeoJSON payload.');
    }
    if (strlen($geojson) > 2097152) {
      throw new \InvalidArgumentException('Trace payload too large (max 2 MB).');
    }
    try {
      $decoded = json_decode($geojson, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      throw new \InvalidArgumentException('Invalid GeoJSON payload.');
    }
    // Accept Feature or bare geometry.
    $geometry = $decoded['geometry'] ?? $decoded;
    if (!is_array($geometry) || empty($geometry['type']) || empty($geometry['coordinates'])) {
      throw new \InvalidArgumentException('No usable geometry.');
    }
    try {
      $geom = $this->geoPhp->load(json_encode($geometry), 'json');
    }
    catch (\Exception) {
      throw new \InvalidArgumentException('Unparseable geometry.');
    }
    if ($geom === NULL) {
      throw new \InvalidArgumentException('Unparseable geometry.');
    }
    $bbox = $this->normalizeBbox($geom->getBBox());
    if ($bbox === NULL) {
      throw new \InvalidArgumentException('Cannot compute bounding box.');
    }

    $entity->set('geom_wkt', $geom->out('wkt'));
    $entity->set('geom_type', $geom->getGeomType());
    $entity->set('bbox_minx', $bbox[0]);
    $entity->set('bbox_miny', $bbox[1]);
    $entity->set('bbox_maxx', $bbox[2]);
    $entity->set('bbox_maxy', $bbox[3]);
    // Optional style update (Infos / Style UI sends it along).
    $style = $params['style'] ?? NULL;
    if (is_string($style) && $style !== '') {
      $decodedStyle = json_decode($style, TRUE);
      if (is_array($decodedStyle)) {
        $entity->set('style', json_encode($decodedStyle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
      }
    }
    $entity->setNewRevision(TRUE);
    $entity->setRevisionLogMessage($this->t('Edited from map.'));
    $entity->setRevisionUserId($this->currentUserService->id());
    $entity->setRevisionCreationTime($this->time->getRequestTime());
    $entity->save();

    $this->cacheTagsInvalidator->invalidateTags(['geofile_trace:' . $entity->id()]);
    return $entity;
  }

  /**
   * Renames a trace and/or updates its style (name + style editing).
   *
   * @param int $traceId
   *   Trace id.
   * @param array $params
   *   Raw request params: label (string, optional), style (JSON string, optional).
   */
  public function updateTrace(int $traceId, array $params): GeofileTrace {
    if (!$this->currentUserService->hasPermission('save geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $entity = $this->loadTrace($traceId);
    if (!$entity->access('update', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    $label = $params['label'] ?? NULL;
    $style = $params['style'] ?? NULL;
    if (($label === NULL || $label === '') && ($style === NULL || $style === '')) {
      throw new \InvalidArgumentException('Nothing to update (label or style required).');
    }
    $log = [];
    if (is_string($label) && trim($label) !== '') {
      $entity->set('label', mb_substr(trim($label), 0, 255));
      $log[] = 'renamed';
    }
    if (is_string($style) && $style !== '') {
      $decodedStyle = json_decode($style, TRUE);
      if (!is_array($decodedStyle)) {
        throw new \InvalidArgumentException('Invalid style JSON.');
      }
      $entity->set('style', json_encode($decodedStyle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
      $log[] = 'restyled';
    }
    $entity->setNewRevision(TRUE);
    $entity->setRevisionLogMessage($this->t('Updated from map (@what).', ['@what' => implode(' + ', $log)]));
    $entity->setRevisionUserId($this->currentUserService->id());
    $entity->setRevisionCreationTime($this->time->getRequestTime());
    $entity->save();

    $this->cacheTagsInvalidator->invalidateTags(['geofile_trace:' . $entity->id()]);
    return $entity;
  }

  /**
   * Builds a paginated GeoJSON collection for one kind + bbox.
   *
   * Preview support: when the "tids" query parameter is present (node
   * edit preview, unsaved selection), its IDs replace the node's saved
   * references — the map shows exactly the in-memory selection without
   * saving the node. An explicitly empty list shows nothing. Absent
   * parameter = historic behavior (saved references).
   *
   * @param \Drupal\node\NodeInterface $node
   *   Map node.
   * @param string $kind
   *   Trace kind (GeofileTrace::KIND_TRACE or KIND_BACKGROUND).
   * @param string|null $bboxRaw
   *   Raw "minx,miny,maxx,maxy" query value or NULL.
   * @param mixed $page
   *   Raw page query value.
   * @param mixed $pageSize
   *   Raw page_size query value.
   * @param int $defaultPageSize
   *   Default page size for this kind.
   * @param int[]|null $overrideTargetIds
   *   Explicit trace id pool (tids param) or NULL.
   *
   * @return array
   *   ['payload' => array, 'cache_control' => string|null].
   */
  public function getTraceCollection(
    NodeInterface $node,
    string $kind,
    ?string $bboxRaw,
    mixed $page,
    mixed $pageSize,
    int $defaultPageSize,
    ?array $overrideTargetIds,
  ): array {
    if (!$node->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    if (!$node->hasField('field_geofile_traces')) {
      throw new NotFoundHttpException('Map has no trace reference field.');
    }

    $targetIds = $this->nodeTargetIds($node);
    if ($overrideTargetIds !== NULL) {
      $targetIds = $overrideTargetIds;
    }
    if ($targetIds === []) {
      return [
        'payload' => $this->emptyCollectionPayload($node, $kind, 0, 0, $defaultPageSize, NULL),
        'cache_control' => NULL,
      ];
    }

    $bbox = $this->parseBbox($bboxRaw);
    $page = max(0, (int) $page);
    $pageSize = max(1, min(self::PAGE_SIZE_MAX, (int) $pageSize));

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
    return [
      'payload' => $payload,
      'cache_control' => 'private, max-age=60',
    ];
  }

  /**
   * Lists the source files attached to a map node with trace counts.
   *
   * One entry per file (fid + filename + counts), so the map panel can
   * show a "detail per file" view instead of a flat trace list. Traces
   * without a source file are grouped under fid 0 ("Sans fichier").
   *
   * @return array
   *   ['payload' => array, 'cache_control' => string|null].
   */
  public function getFilesOverview(NodeInterface $node, ?array $overrideTargetIds): array {
    if (!$node->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    if (!$node->hasField('field_geofile_traces')) {
      throw new NotFoundHttpException('Map has no trace reference field.');
    }

    $targetIds = $this->nodeTargetIds($node);
    if ($overrideTargetIds !== NULL) {
      $targetIds = $overrideTargetIds;
    }
    if ($targetIds === []) {
      return [
        'payload' => [
          'nid' => (int) $node->id(),
          'files' => [],
        ],
        'cache_control' => NULL,
      ];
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

    return [
      'payload' => [
        'nid' => (int) $node->id(),
        'files' => $files,
      ],
      'cache_control' => 'private, max-age=60',
    ];
  }

  /**
   * Lists the traces of one source file attached to a map node.
   *
   * Returns id + label + style + geometry type per trace so the map
   * panel can show a per-file detail with rename/style editing.
   *
   * @return array
   *   ['payload' => array, 'cache_control' => string|null].
   */
  public function getFileTracesOverview(NodeInterface $node, int $fileId, ?array $overrideTargetIds): array {
    if (!$node->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    if (!$node->hasField('field_geofile_traces')) {
      throw new NotFoundHttpException('Map has no trace reference field.');
    }

    $targetIds = $this->nodeTargetIds($node);
    if ($overrideTargetIds !== NULL) {
      $targetIds = $overrideTargetIds;
    }
    if ($targetIds === []) {
      return [
        'payload' => ['nid' => (int) $node->id(), 'fid' => $fileId, 'traces' => []],
        'cache_control' => NULL,
      ];
    }

    $storage = $this->entityTypeManagerService->getStorage('geofile_trace');
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('id', $targetIds, 'IN')
      ->condition('source_file', $fileId)
      ->sort('weight')
      ->sort('id');
    // fid 0 ("Sans fichier") : les traces sans source ont source_file NULL.
    if ($fileId === 0) {
      $query = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('id', $targetIds, 'IN')
        ->notExists('source_file')
        ->sort('weight')
        ->sort('id');
    }
    $ids = array_values($query->execute());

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

    return [
      'payload' => [
        'nid' => (int) $node->id(),
        'fid' => $fileId,
        'traces' => $traces,
      ],
      'cache_control' => 'private, max-age=60',
    ];
  }

  /**
   * Returns the download data for the archived source file of a trace.
   *
   * @return array
   *   ['path' => string, 'filename' => string].
   */
  public function getSourceDownloadData(int $traceId): array {
    $entity = $this->entityTypeManagerService->getStorage('geofile_trace')->load($traceId);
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
    if (!$file || !GeofileImporter::isAllowedSourceFile($file)) {
      throw new NotFoundHttpException('No source file archived for this trace.');
    }
    $uri = $file->getFileUri();
    $path = $this->fileSystem->realpath($uri);
    if (!$path || !is_readable($path)) {
      throw new NotFoundHttpException('Source file unreadable.');
    }
    return [
      'path' => $path,
      'filename' => $file->getFilename(),
    ];
  }

  /**
   * Returns a CSRF token for an internal route path.
   *
   * The CSRF check validates against the exact route path (e.g.
   * 'leaflet-edit/trace/848' or 'maplibre-geofile/trace/848'), so the map
   * editor JS fetches a token per URL via the companion module's
   * csrf-token endpoint. Any safe internal path is accepted, regardless
   * of the map editor implementing it.
   */
  public function getCsrfToken(string $path): string {
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $path = ltrim(trim($path), '/');
    if ($path === ''
      || str_contains($path, '..')
      || str_contains($path, '//')
      || !preg_match('#^[A-Za-z0-9._~/-]+$#', $path)) {
      throw new NotFoundHttpException('Invalid path.');
    }
    return $this->csrfTokenGenerator->get($path);
  }

  /**
   * Explicit trace ID pool from the "tids" query parameter.
   *
   * @return int[]|null
   *   NULL when the parameter is absent (use the node's saved references),
   *   otherwise the sanitized ID list (possibly empty = empty selection).
   */
  public function parseTargetIds(?string $raw): ?array {
    if ($raw === NULL) {
      return NULL;
    }
    $tids = [];
    foreach (explode(',', $raw) as $value) {
      $value = trim($value);
      if ($value !== '' && ctype_digit($value) && (int) $value > 0) {
        $tids[] = (int) $value;
        if (count($tids) >= 5000) {
          break;
        }
      }
    }
    return array_values(array_unique($tids));
  }

  /**
   * Parses a bbox query parameter (minx,miny,maxx,maxy).
   *
   * @return array{minx,miny,maxx,maxy}|null
   *   Normalized floats, or NULL when absent (no spatial filter).
   */
  public function parseBbox(?string $raw): ?array {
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
   * Serializes one trace (latest revision) to a GeoJSON feature.
   */
  public function traceToFeature(GeofileTrace $trace): ?array {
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
    // Internal metadata always wins over imported properties so a crafted
    // GeoJSON cannot spoof _trace_id, _editable, _source_fid, etc.
    $internal = [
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
    ];
    return [
      'type' => 'Feature',
      'id' => (int) $trace->id(),
      'geometry' => $geojson,
      'properties' => $internal + $attrs,
      'style' => $style,
    ];
  }

  /**
   * Checks whether the user may view a trace via attached nodes.
   *
   * @param \Drupal\geofile_field\Entity\GeofileTrace $trace
   *   Trace entity.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Account to check (defaults to the current user).
   */
  public function canViewTrace(GeofileTrace $trace, ?AccountInterface $account = NULL): bool {
    $viewer = $account ?? $this->currentUserService;
    if ($viewer->hasPermission('view geofile traces')) {
      return TRUE;
    }
    // Fallback: view access on at least one attached map node.
    $bundles = $this->nodeBundlesWithTraces();
    if ($bundles === []) {
      return FALSE;
    }
    $nids = $this->entityTypeManagerService->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundles, 'IN')
      ->condition('field_geofile_traces', $trace->id())
      ->execute();
    if (empty($nids)) {
      return FALSE;
    }
    $storage = $this->entityTypeManagerService->getStorage('node');
    foreach ($nids as $nid) {
      $node = $storage->load($nid);
      if ($node instanceof NodeInterface && $node->access('view', $viewer)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Sanitizes a user-provided GeoJSON file name.
   *
   * @return string
   *   Safe base name always ending with .geojson (max ~100 chars).
   */
  public function sanitizeGeojsonFilename(string $filename): string {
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
   * Returns the trace ids referenced by a map node.
   *
   * @return int[]
   *   Positive trace ids.
   */
  protected function nodeTargetIds(NodeInterface $node): array {
    $targetIds = [];
    foreach ($node->get('field_geofile_traces') as $item) {
      $tid = (int) ($item->target_id ?? 0);
      if ($tid > 0) {
        $targetIds[] = $tid;
      }
    }
    return $targetIds;
  }

  /**
   * Returns an empty collection payload (no attached traces).
   */
  protected function emptyCollectionPayload(NodeInterface $node, string $kind, int $page, int $pageSize, int $defaultPageSize, ?array $bbox): array {
    return [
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
    ];
  }

}

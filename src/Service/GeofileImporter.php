<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\Entity\File;
use Drupal\file\FileRepositoryInterface;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofile_field\GeoJsonStreamReader;
use Drupal\geofield\GeoPHP\GeoPHPInterface;
use Drupal\node\NodeInterface;

/**
 * Imports GeoJSON files into Geofile trace entities.
 *
 * One feature = one revisionable trace entity. Files are parsed in
 * streaming mode (no full json_decode of the blob) so 20-50 MB files
 * stay within a bounded memory peak. The source file is kept as a
 * permanent archive and referenced from each trace.
 */
class GeofileImporter {

  use StringTranslationTrait;

  /**
   * Maximum features created per batch operation.
   */
  public const BATCH_CHUNK = 50;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileRepositoryInterface $fileRepository,
    protected FileSystemInterface $fileSystem,
    protected GeoPHPInterface $geoPhp,
  ) {}

  /**
   * Validates an uploaded file without loading it fully in memory.
   *
   * @param \Drupal\file\Entity\File $file
   *   The uploaded file entity.
   *
   * @return array{count: int, types: array<string, int>}
   *   Feature count and geometry type histogram.
   *
   * @throws \RuntimeException
   *   If the file is not a readable FeatureCollection.
   */
  public function inspect(File $file): array {
    $uri = $file->getFileUri();
    $handle = GeoJsonStreamReader::open($uri);
    try {
      $count = 0;
      $types = [];
      foreach (GeoJsonStreamReader::readFeatures($handle) as $feature) {
        $count++;
        $geomType = $feature['geometry']['type'] ?? '?';
        $types[$geomType] = ($types[$geomType] ?? 0) + 1;
        unset($feature);
      }
    }
    finally {
      fclose($handle);
    }
    if ($count === 0) {
      throw new \RuntimeException('No features found in this GeoJSON file.');
    }
    return ['count' => $count, 'types' => $types];
  }

  /**
   * Maximum features imported synchronously (inline node-form import).
   *
   * Larger files must go through the dedicated Batch import form
   * (GeoJsonImportForm), which chunks the work across requests. Point
   * layers easily reach four digits, hence this (memory-safe, streaming)
   * budget; importAll() additionally lifts the PHP time limit on a best
   * effort basis.
   */
  public const SYNC_IMPORT_MAX = 2000;

  /**
   * Imports every feature of a file synchronously, without touching a node.
   *
   * Used by the inline node-form import: traces are created immediately
   * (they join the shared trace library) and the caller attaches the
   * returned IDs to its own entity. Files exceeding SYNC_IMPORT_MAX
   * features are refused (use the Batch import form instead).
   *
   * @param \Drupal\file\Entity\File $file
   *   Source GeoJSON file (FeatureCollection).
   * @param string $kind
   *   GeofileTrace::KIND_TRACE or KIND_BACKGROUND.
   * @param array $styleDefaults
   *   Default Leaflet style applied when a feature has none.
   *
   * @return array{imported: int, skipped: int, trace_ids: int[]}
   *   Import outcome.
   *
   * @throws \RuntimeException
   *   If the file holds no feature or exceeds SYNC_IMPORT_MAX features.
   */
  public function importAll(File $file, string $kind, array $styleDefaults = []): array {
    $info = $this->inspect($file);
    $total = (int) ($info['count'] ?? 0);
    if ($total > self::SYNC_IMPORT_MAX) {
      throw new \RuntimeException(sprintf('File holds %d features (inline limit: %d). Use the dedicated import form.', $total, self::SYNC_IMPORT_MAX));
    }
    // Best effort: thousands of revisioned saves need room. Silenced for
    // hosts forbidding it (the Batch form remains the fallback).
    if (function_exists('set_time_limit')) {
      @set_time_limit(300);
    }
    $handle = GeoJsonStreamReader::open($file->getFileUri());
    $imported = 0;
    $skipped = 0;
    $traceIds = [];
    try {
      foreach (GeoJsonStreamReader::readFeatures($handle) as $feature) {
        $trace = $this->createTrace($feature, $file, $kind, $styleDefaults);
        if ($trace !== NULL) {
          $traceIds[] = (int) $trace->id();
          $imported++;
        }
        else {
          $skipped++;
        }
        unset($feature, $trace);
      }
    }
    finally {
      fclose($handle);
    }
    return [
      'imported' => $imported,
      'skipped' => $skipped,
      'trace_ids' => $traceIds,
    ];
  }

  /**
   * Imports a range of features from a file.
   *
   * Designed for Batch API: each call processes $limit features starting
   * at $offset, then releases memory. Offsets are feature ordinals
   * (streaming has no byte index).
   *
   * @param int $fid
   *   Source file entity ID (archive, kept permanent).
   * @param int $nid
   *   Map node ID the created traces are attached to.
   * @param string $kind
   *   GeofileTrace::KIND_TRACE or KIND_BACKGROUND.
   * @param int $offset
   *   Zero-based feature ordinal to start from.
   * @param int $limit
   *   Max features to import in this call.
   * @param array $styleDefaults
   *   Default Leaflet style applied when a feature has none.
   *
   * @return array{imported: int, skipped: int, trace_ids: int[], done: bool}
   *   Import outcome; done=TRUE when the stream is exhausted.
   */
  public function importChunk(int $fid, int $nid, string $kind, int $offset, int $limit, array $styleDefaults = []): array {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof File) {
      throw new \RuntimeException(sprintf('Source file %d not found.', $fid));
    }
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface) {
      throw new \RuntimeException(sprintf('Map node %d not found.', $nid));
    }

    $handle = GeoJsonStreamReader::open($file->getFileUri());
    $imported = 0;
    $skipped = 0;
    $traceIds = [];
    $index = -1;
    try {
      foreach (GeoJsonStreamReader::readFeatures($handle) as $feature) {
        $index++;
        if ($index < $offset) {
          unset($feature);
          continue;
        }
        if ($imported + $skipped >= $limit) {
          unset($feature);
          break;
        }
        $trace = $this->createTrace($feature, $file, $kind, $styleDefaults);
        if ($trace !== NULL) {
          $traceIds[] = (int) $trace->id();
          $imported++;
        }
        else {
          $skipped++;
        }
        unset($feature, $trace);
      }
      $done = feof($handle) || ($imported + $skipped < $limit && $this->streamExhausted($handle, $index, $offset, $limit));
    }
    finally {
      fclose($handle);
    }

    if ($traceIds !== []) {
      $this->attachTraces($node, $traceIds);
    }

    return [
      'imported' => $imported,
      'skipped' => $skipped,
      'trace_ids' => $traceIds,
      'done' => $done ?? TRUE,
    ];
  }

  /**
   * Creates one trace entity from a decoded feature.
   *
   * @param array $feature
   *   Decoded GeoJSON feature.
   * @param \Drupal\file\Entity\File $file
   *   Source archive file.
   * @param string $kind
   *   Trace kind.
   * @param array $styleDefaults
   *   Default style.
   *
   * @return \Drupal\geofile_field\Entity\GeofileTrace|null
   *   The saved trace, or NULL if the feature has no usable geometry.
   */
  protected function createTrace(array $feature, File $file, string $kind, array $styleDefaults): ?GeofileTrace {
    $geometry = $feature['geometry'] ?? NULL;
    if (!is_array($geometry) || empty($geometry['type']) || empty($geometry['coordinates'])) {
      return NULL;
    }
    try {
      $geom = $this->geoPhp->load(json_encode($geometry), 'json');
    }
    catch (\Exception) {
      return NULL;
    }
    if ($geom === NULL) {
      return NULL;
    }
    $wkt = $geom->out('wkt');
    $bbox = $geom->getBBox();
    // getBBox returns ['minx'=>..,'miny'=>..,'maxx'=>..,'maxy'=>..]
    // or ['xmin'=>..] variants depending on adapter; normalize.
    $bbox = $this->normalizeBbox($bbox);
    if ($bbox === NULL) {
      return NULL;
    }

    $props = is_array($feature['properties'] ?? NULL) ? $feature['properties'] : [];
    $label = $this->extractLabel($props);

    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    /** @var \Drupal\geofile_field\Entity\GeofileTrace $trace */
    $trace = $storage->create([
      'label' => mb_substr($label, 0, 255),
      'kind' => $kind,
      'geom_wkt' => $wkt,
      'geom_type' => $geom->getGeomType(),
      'bbox_minx' => $bbox['minx'],
      'bbox_miny' => $bbox['miny'],
      'bbox_maxx' => $bbox['maxx'],
      'bbox_maxy' => $bbox['maxy'],
      'attrs' => json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'style' => json_encode($styleDefaults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'source_file' => $file->id(),
      'source_format' => 'geojson',
    ]);
    $trace->setRevisionLogMessage($this->t('Imported from @file.', ['@file' => $file->getFilename()]));
    $trace->save();
    return $trace;
  }

  /**
   * Attaches created traces to the map node reference field.
   *
   * Appends target IDs without touching existing deltas (the field is
   * never rewritten wholesale, preserving stable references).
   */
  protected function attachTraces(NodeInterface $node, array $traceIds): void {
    if (!$node->hasField('field_geofile_traces')) {
      return;
    }
    foreach ($traceIds as $tid) {
      $node->get('field_geofile_traces')->appendItem(['target_id' => $tid]);
    }
    $node->setNewRevision(TRUE);
    $node->setRevisionLogMessage($this->t('Attached @n imported trace(s).', ['@n' => count($traceIds)]));
    $node->save();
  }

  /**
   * Extracts a human label from feature properties.
   */
  protected function extractLabel(array $props): string {
    foreach (['name', 'nom', 'nom_manif', 'title', 'TEX', 'trackname'] as $key) {
      if (!empty($props[$key]) && is_scalar($props[$key])) {
        return (string) $props[$key];
      }
    }
    if (isset($props['fid']) && is_scalar($props['fid'])) {
      return 'Trace ' . $props['fid'];
    }
    return 'Trace';
  }

  /**
   * Normalizes a geoPHP bbox to minx/miny/maxx/maxy keys.
   *
   * @param mixed $bbox
   *   Raw bbox from the geometry adapter.
   *
   * @return array|null
   *   Normalized bbox or NULL if unusable.
   */
  protected function normalizeBbox(mixed $bbox): ?array {
    // geoPHP getBBox() returns an object (stdClass) or an array
    // depending on version/adapter — both shapes are accepted here.
    if (is_object($bbox)) {
      $bbox = (array) $bbox;
    }
    if (!is_array($bbox)) {
      return NULL;
    }
    $map = [
      'minx' => ['minx', 'xmin', 'left', 0],
      'miny' => ['miny', 'ymin', 'bottom', 1],
      'maxx' => ['maxx', 'xmax', 'right', 2],
      'maxy' => ['maxy', 'ymax', 'top', 3],
    ];
    $out = [];
    foreach ($map as $target => $candidates) {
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
      $out[$target] = $found;
    }
    return $out;
  }

  /**
   * Determines whether the stream is exhausted after a partial chunk.
   *
   * When fewer than $limit features were read, the generator ended, which
   * means the stream is exhausted (readArrayObjects returns on ']' or EOF).
   */
  protected function streamExhausted($handle, int $lastIndex, int $offset, int $limit): bool {
    // Check if we've reached the end of file.
    return feof($handle);
  }

}

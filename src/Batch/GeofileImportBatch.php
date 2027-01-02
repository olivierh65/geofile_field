<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Batch;

/**
 * Batch callbacks for GeoJSON streaming import.
 *
 * Each operation imports a chunk of features; the file is reopened per
 * chunk so memory stays bounded. Methods must be static for Batch API.
 */
class GeofileImportBatch {

  /**
   * Imports one chunk of features.
   *
   * @param int $fid
   *   Source archive file ID.
   * @param string $kind
   *   Trace kind.
   * @param int $offset
   *   Feature ordinal to start from.
   * @param int $limit
   *   Max features in this chunk.
   * @param array $context
   *   Batch context (sandbox + results).
   */
  public static function process(int $fid, string $kind, int $offset, int $limit, ?string $crs, array $options, array &$context): void {
    if (!isset($context['results']['imported'])) {
      $context['results']['imported'] = 0;
      $context['results']['skipped'] = 0;
      $context['results']['trace_ids'] = [];
    }
    /** @var \Drupal\geofile_field\Service\GeofileImporter $importer */
    $importer = \Drupal::service('geofile_field.importer');
    $outcome = $importer->importChunk($fid, $kind, $offset, $limit, [], $crs, $options);
    $context['results']['imported'] += $outcome['imported'];
    $context['results']['skipped'] += $outcome['skipped'];
    $context['results']['trace_ids'] = array_merge($context['results']['trace_ids'], $outcome['trace_ids']);
    $context['message'] = t('Imported @n features (offset @o).', [
      '@n' => $context['results']['imported'],
      '@o' => $offset,
    ]);
  }

  /**
   * Imports a whole file mixing grouped points and single traces.
   *
   * Single operation (no chunking): one GPKG table (or the whole file for
   * GeoJSON) becomes one MultiPoint trace for its points, while lines and
   * polygons become one trace per feature (grouping them only yields
   * stacked, indistinguishable entities). Used for the "layered" import
   * mode: point clouds stay grouped instead of exploding into one trace
   * per feature.
   *
   * @param int $fid
   *   Source archive file ID.
   * @param string $kind
   *   Trace kind (typically editable trace).
   * @param array $context
   *   Batch context.
   */
  public static function processLayered(int $fid, string $kind, ?string $crs, array $options, array &$context): void {
    if (!isset($context['results']['imported'])) {
      $context['results']['imported'] = 0;
      $context['results']['skipped'] = 0;
      $context['results']['trace_ids'] = [];
    }
    /** @var \Drupal\geofile_field\Service\GeofileImporter $importer */
    $importer = \Drupal::service('geofile_field.importer');
    $file = \Drupal::entityTypeManager()->getStorage('file')->load($fid);
    if (!$file instanceof \Drupal\file\Entity\File || !$importer::isAllowedSourceFile($file)) {
      throw new \RuntimeException(sprintf('Source file %d not found.', $fid));
    }
    $outcome = $importer->importLayered($file, $kind, [], $crs, $options);
    $context['results']['imported'] = count($outcome['trace_ids']);
    $context['results']['skipped'] = $outcome['skipped'];
    $context['results']['trace_ids'] = $outcome['trace_ids'];
    $context['results']['merged'] = $outcome['merged'];
    $context['results']['layers'] = $outcome['layers'];
    $context['results']['single'] = $outcome['single'] ?? 0;
    $context['message'] = t('Grouped @n points into @l layer trace(s), @s single line/polygon trace(s).', ['@n' => $outcome['merged'], '@l' => $outcome['layers'], '@s' => $outcome['single'] ?? 0]);
  }

  /**
   * Final operation: attaches traces once and reports the import outcome.
   *
   * Attachment happens here (not per chunk) so the target node gets a
   * single new revision, with traces deduplicated and node update access
   * re-checked before writing.
   */
  public static function finish(int $fid, ?int $nid, array &$context): void {
    $imported = $context['results']['imported'] ?? 0;
    $skipped = $context['results']['skipped'] ?? 0;
    $attached = 0;
    if ($nid !== NULL) {
      $traceIds = array_values(array_unique(array_map('intval', (array) ($context['results']['trace_ids'] ?? []))));
      if ($traceIds !== []) {
        try {
          /** @var \Drupal\geofile_field\Service\GeofileImporter $importer */
          $importer = \Drupal::service('geofile_field.importer');
          $attached = $importer->attachTracesToNode($nid, $traceIds);
        }
        catch (\Exception $e) {
          \Drupal::messenger()->addError(t('Traces were imported but could not be attached to the map: @msg', ['@msg' => $e->getMessage()]));
          \Drupal::logger('geofile_field')->error('Attachment to nid=@nid failed: @msg', [
            '@nid' => $nid,
            '@msg' => $e->getMessage(),
          ]);
        }
      }
    }
    \Drupal::messenger()->addStatus(t('Import complete: @i traces created, @s skipped (no usable geometry).', [
      '@i' => $imported,
      '@s' => $skipped,
    ]));
    \Drupal::logger('geofile_field')->notice('GeoJSON import fid=@fid nid=@nid: @i imported, @s skipped, @a attached.', [
      '@fid' => $fid,
      '@nid' => $nid ?? 'none',
      '@i' => $imported,
      '@s' => $skipped,
      '@a' => $attached,
    ]);
  }

  /**
   * Imports a whole file as ONE merged MultiLineString trace.
   *
   * Single operation (no chunking): one entity = one polyline on the map.
   * Used for background layers with thousands of features.
   *
   * @param int $fid
   *   Source archive file ID.
   * @param string $kind
   *   Trace kind (typically background).
   * @param array $context
   *   Batch context.
   */
  public static function processMerged(int $fid, string $kind, ?string $crs, array $options, array &$context): void {
    if (!isset($context['results']['imported'])) {
      $context['results']['imported'] = 0;
      $context['results']['skipped'] = 0;
      $context['results']['trace_ids'] = [];
    }
    /** @var \Drupal\geofile_field\Service\GeofileImporter $importer */
    $importer = \Drupal::service('geofile_field.importer');
    $file = \Drupal::entityTypeManager()->getStorage('file')->load($fid);
    if (!$file instanceof \Drupal\file\Entity\File || !$importer::isAllowedSourceFile($file)) {
      throw new \RuntimeException(sprintf('Source file %d not found.', $fid));
    }
    $outcome = $importer->importMerged($file, $kind, ['color' => 'red', 'weight' => 5], NULL, $crs, $options);
    $context['results']['imported'] = 1;
    $context['results']['skipped'] = $outcome['skipped'];
    $context['results']['trace_ids'] = [$outcome['trace_id']];
    $context['results']['merged'] = $outcome['merged'];
    $context['message'] = t('Merged @n lines into 1 trace.', ['@n' => $outcome['merged']]);
  }

  /**
   * Reprojects the stored traces of a file to EPSG:4326 (repair path).
   *
   * For files imported before CRS support with native coordinates
   * (e.g. Lambert-93): rewrites WKT + bbox in lon/lat, one new revision
   * per reprojected trace. Idempotent (lon/lat traces are skipped).
   *
   * @param int $fid
   *   Source file entity ID.
   * @param array $context
   *   Batch context.
   */
  public static function reprojectFileContent(int $fid, array &$context): void {
    /** @var \Drupal\geofile_field\Service\GeofileImporter $importer */
    $importer = \Drupal::service('geofile_field.importer');
    $sandbox = &$context['sandbox'];
    if (!isset($sandbox['offset'])) {
      $sandbox['offset'] = 0;
      $sandbox['reprojected'] = 0;
      $sandbox['skipped'] = 0;
      $sandbox['total'] = 0;
      $sandbox['from'] = '';
    }
    // Bounded work per pass (~25 traces, geometry parsing dominated).
    $deadline = microtime(TRUE) + 20;
    do {
      $outcome = $importer->reprojectFileTraces($fid, $sandbox['offset'], 25);
      $sandbox['offset'] += 25;
      $sandbox['reprojected'] += $outcome['reprojected'];
      $sandbox['skipped'] += $outcome['skipped'];
      $sandbox['total'] = $outcome['total'];
      $sandbox['from'] = $outcome['from'];
      if ($outcome['done']) {
        break;
      }
    } while (microtime(TRUE) < $deadline);
    if ($sandbox['total'] > 0) {
      $context['finished'] = min(0.99, $sandbox['offset'] / $sandbox['total']);
    }
    else {
      $context['finished'] = 1;
    }
    $context['message'] = t('Reprojected @r of @t traces (@from → EPSG:4326).', [
      '@r' => $sandbox['reprojected'],
      '@t' => $sandbox['total'],
      '@from' => $sandbox['from'],
    ]);
    if ($outcome['done']) {
      $context['results']['reprojected'] = $sandbox['reprojected'];
      $context['results']['skipped'] = $sandbox['skipped'];
      $context['results']['from'] = $sandbox['from'];
      $context['finished'] = 1;
      \Drupal::messenger()->addStatus(t('Reprojection complete: @r traces reprojected (@from → EPSG:4326), @s already in lon/lat.', [
        '@r' => $sandbox['reprojected'],
        '@from' => $sandbox['from'],
        '@s' => $sandbox['skipped'],
      ]));
    }
  }

  /**
   * Deletes the traces of a source file, chunk by chunk (sandbox progress).
   *
   * @param int $fid
   *   Source file entity ID.
   * @param bool $deleteFile
   *   TRUE to also delete the file entity (and its physical file when
   *   unused) once no trace references it.
   * @param array $context
   *   Batch context.
   */
  public static function deleteFileContent(int $fid, bool $deleteFile, array &$context): void {
    /** @var \Drupal\geofile_field\Service\GeofileImporter $importer */
    $importer = \Drupal::service('geofile_field.importer');
    $sandbox = &$context['sandbox'];
    if (!isset($sandbox['total'])) {
      $sandbox['total'] = $importer->countTracesOfFile($fid);
      $sandbox['deleted'] = 0;
    }
    // Several chunks per pass, bounded by time (~20 s) to stay within one
    // HTTP request even for tens of thousands of traces.
    $deadline = microtime(TRUE) + 20;
    do {
      $outcome = $importer->deleteTracesChunk($fid, 200);
      $sandbox['deleted'] += $outcome['deleted'];
      if ($outcome['done']) {
        break;
      }
    } while (microtime(TRUE) < $deadline);
    if ($sandbox['total'] > 0) {
      $context['finished'] = min(0.99, $sandbox['deleted'] / $sandbox['total']);
    }
    else {
      $context['finished'] = 0.99;
    }
    $context['message'] = t('Deleted @d of @t traces.', [
      '@d' => $sandbox['deleted'],
      '@t' => $sandbox['total'],
    ]);
    if ($outcome['done']) {
      if ($deleteFile) {
        try {
          $importer->deleteFileAndTraces($fid);
          $context['results']['file_deleted'] = TRUE;
        }
        catch (\Exception $e) {
          $context['results']['file_deleted'] = FALSE;
          $context['results']['file_error'] = $e->getMessage();
        }
      }
      $context['results']['traces_deleted'] = $sandbox['deleted'];
      $context['finished'] = 1;
    }
  }

}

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
   * @param int $nid
   *   Map node ID.
   * @param string $kind
   *   Trace kind.
   * @param int $offset
   *   Feature ordinal to start from.
   * @param int $limit
   *   Max features in this chunk.
   * @param array $context
   *   Batch context (sandbox + results).
   */
  public static function process(int $fid, int $nid, string $kind, int $offset, int $limit, array &$context): void {
    if (!isset($context['results']['imported'])) {
      $context['results']['imported'] = 0;
      $context['results']['skipped'] = 0;
      $context['results']['trace_ids'] = [];
    }
    /** @var \Drupal\geofile_field\Service\GeofileImporter $importer */
    $importer = \Drupal::service('geofile_field.importer');
    $outcome = $importer->importChunk($fid, $nid, $kind, $offset, $limit);
    $context['results']['imported'] += $outcome['imported'];
    $context['results']['skipped'] += $outcome['skipped'];
    $context['results']['trace_ids'] = array_merge($context['results']['trace_ids'], $outcome['trace_ids']);
    $context['message'] = t('Imported @n features (offset @o).', [
      '@n' => $context['results']['imported'],
      '@o' => $offset,
    ]);
  }

  /**
   * Final operation: reports the import outcome.
   */
  public static function finish(int $fid, int $nid, array &$context): void {
    $imported = $context['results']['imported'] ?? 0;
    $skipped = $context['results']['skipped'] ?? 0;
    \Drupal::messenger()->addStatus(t('Import complete: @i traces created, @s skipped (no usable geometry).', [
      '@i' => $imported,
      '@s' => $skipped,
    ]));
    \Drupal::logger('geofile_field')->notice('GeoJSON import fid=@fid nid=@nid: @i imported, @s skipped.', [
      '@fid' => $fid,
      '@nid' => $nid,
      '@i' => $imported,
      '@s' => $skipped,
    ]);
  }

}

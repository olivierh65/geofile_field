<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Gpkg;

use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Crs\GeofileProjection;
use Drupal\geofield\GeoPHP\GeoPHPInterface;

/**
 * Converts a GeoPackage (.gpkg) vector file to GeoJSON.
 *
 * Strategy: a GPKG is a SQLite container (OGC standard). Feature tables
 * are listed via gpkg_contents + gpkg_geometry_columns, geometries are
 * stored as GeoPackageBinary (header + WKB) and decoded through the
 * already-required geoPHP stack. The result is a cached FeatureCollection
 * (.geojson) so the whole existing import pipeline (inspect, Batch
 * chunks, merged background, styles/labels/filters, CRS reprojection)
 * is reused unchanged.
 *
 * Multi-CRS files are accepted: each layer keeps its own EPSG, written
 * as a legacy per-feature "crs" member (honored by the GeoJSON flow),
 * while the file-level header carries the dominant layer CRS.
 *
 * Scope: vector features only. Raster/tile/pyramid content (data_type
 * 'tiles', '2d-gridded-coverage') is refused with an explicit message.
 */
class GpkgToGeoJson {

  /**
   * Rows fetched per SQLite cursor round-trip (bounded memory).
   */
  public const SELECT_CHUNK = 500;

  public function __construct(
    protected FileSystemInterface $fileSystem,
    protected GeoPHPInterface $geoPhp,
  ) {}

  /**
   * Whether the file is a GeoPackage (by extension).
   */
  public static function isGpkg(File $file): bool {
    return strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION)) === 'gpkg';
  }

  /**
   * Returns the cached GeoJSON URI for a file.
   *
   * GeoJSON files pass through; .gpkg files are converted once (cache
   * invalidated when the source is newer than the cache).
   *
   * @param \Drupal\file\Entity\File $file
   *   Source file entity.
   *
   * @return string
   *   Drupal stream URI readable by GeoJsonStreamReader.
   *
   * @throws \RuntimeException
   *   If the file is not a readable vector GeoPackage.
   */
  public function readableUri(File $file): string {
    if (!static::isGpkg($file)) {
      return $file->getFileUri();
    }
    return $this->convert($file);
  }

  /**
   * Source format stored on traces ('gpkg' vs 'geojson').
   */
  public static function sourceFormat(File $file): string {
    return static::isGpkg($file) ? 'gpkg' : 'geojson';
  }

  /**
   * Converts a .gpkg file to a cached .geojson file.
   *
   * @param \Drupal\file\Entity\File $file
   *   Source GeoPackage file entity.
   *
   * @return string
   *   Cached GeoJSON stream URI.
   *
   * @throws \RuntimeException
   *   If no vector layer is found, SRS are mixed/unsupported, or the
   *   container cannot be read.
   */
  public function convert(File $file): string {
    $sourceUri = $file->getFileUri();
    $cacheDir = 'public://geofile/.cache';
    $this->fileSystem->prepareDirectory($cacheDir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $cacheKey = $file->id() !== NULL ? 'gpkg-' . (int) $file->id() : 'gpkg-tmp-' . md5($file->getFileUri());
    $cacheUri = $cacheDir . '/' . $cacheKey . '.geojson';

    $sourceReal = $this->realPath($sourceUri);
    $cacheReal = $this->fileSystem->realpath($cacheUri);
    if ($cacheReal !== FALSE && file_exists($cacheReal) && filemtime($cacheReal) >= filemtime($sourceReal)) {
      return $cacheUri;
    }

    // Work on a temp copy: even a read-only open of a WAL-mode container
    // creates -shm sidecars next to the file, which would pollute the
    // user's archive directory (and outlive file deletions).
    $workCopy = $this->materializeTempCopy($sourceReal);
    $db = $this->openReadOnly($workCopy);
    try {
      $layers = $this->listFeatureLayers($db);
      if ($layers === []) {
        throw new \RuntimeException('No vector layer (data_type "features") found in this GeoPackage. Raster/tile content is not supported.');
      }
      // One EPSG per layer (fail fast on unsupported CRS, naming the
      // layer). The file header carries the biggest layer's CRS; layers
      // differing from it get a per-feature "crs" member instead.
      foreach ($layers as $i => $layer) {
        $epsg = $this->resolveLayerEpsg($db, $layer);
        try {
          GeofileProjection::normalize('EPSG:' . $epsg);
        }
        catch (\RuntimeException $e) {
          throw new \RuntimeException(sprintf('Layer "%s": %s', $layer['table'], $e->getMessage()));
        }
        $layers[$i]['epsg'] = $epsg;
        $layers[$i]['count'] = $this->countLayerRows($db, $layer['table']);
      }
      usort($layers, fn(array $a, array $b) => $b['count'] <=> $a['count']);
      $headerEpsg = $layers[0]['epsg'];
      $this->writeFeatureCollection($db, $layers, $cacheUri, $headerEpsg);
    }
    finally {
      $db->close();
      $this->cleanupTempCopy($workCopy);
    }
    return $cacheUri;
  }

  /**
   * Counts rows of a feature table (header CRS election).
   */
  protected function countLayerRows(\SQLite3 $db, string $table): int {
    try {
      $count = $db->querySingle(sprintf('SELECT COUNT(*) FROM %s', $this->quoteIdentifier($table)));
    }
    catch (\Exception) {
      $count = FALSE;
    }
    return is_numeric($count) ? (int) $count : 0;
  }

  /**
   * Copies a local file to temp for side-effect-free reading.
   *
   * @throws \RuntimeException
   *   If the copy cannot be created.
   */
  protected function materializeTempCopy(string $path): string {
    $tmpUri = $this->fileSystem->tempnam('temporary://', 'gpkg_');
    $tmpReal = $this->fileSystem->realpath($tmpUri);
    if ($tmpReal === FALSE) {
      throw new \RuntimeException('Cannot create GeoPackage working copy.');
    }
    // Plain PHP copy (streaming, constant memory): the Drupal file API
    // would route through wrapper permission checks that do not apply
    // here (throwaway file owned by the current process).
    if (!@copy($path, $tmpReal)) {
      throw new \RuntimeException('Cannot copy GeoPackage for reading.');
    }
    return $tmpReal;
  }

  /**
   * Removes a temp working copy and its SQLite sidecars, if any.
   */
  protected function cleanupTempCopy(string $path): void {
    foreach ([$path, $path . '-shm', $path . '-wal', $path . '-journal'] as $candidate) {
      if (is_file($candidate)) {
        @unlink($candidate);
      }
    }
  }

  /**
   * Resolves a stream URI to a local path (copies to temp if needed).
   *
   * @throws \RuntimeException
   *   If the file cannot be materialized locally.
   */
  protected function realPath(string $uri): string {
    $real = $this->fileSystem->realpath($uri);
    if ($real !== FALSE && is_file($real)) {
      return $real;
    }
    $data = @file_get_contents($uri);
    if ($data === FALSE) {
      throw new \RuntimeException(sprintf('Cannot read source file: %s', $uri));
    }
    $tmp = $this->fileSystem->tempnam('temporary://', 'gpkg_');
    file_put_contents($tmp, $data);
    unset($data);
    $real = $this->fileSystem->realpath($tmp);
    if ($real === FALSE || !is_file($real)) {
      throw new \RuntimeException('Cannot materialize GeoPackage locally.');
    }
    return $real;
  }

  /**
   * Opens the SQLite container strictly read-only.
   *
   * @throws \RuntimeException
   *   If the file is not a SQLite/GeoPackage container.
   */
  protected function openReadOnly(string $path): \SQLite3 {
    if (!is_file($path) || !is_readable($path)) {
      throw new \RuntimeException('GeoPackage file not readable.');
    }
    $head = @file_get_contents($path, FALSE, NULL, 0, 100);
    if ($head === FALSE || substr($head, 0, 16) !== "SQLite format 3\0") {
      throw new \RuntimeException('Not a GeoPackage file (not a SQLite container).');
    }
    try {
      $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
    }
    catch (\Exception $e) {
      throw new \RuntimeException('Cannot open GeoPackage (SQLite): ' . $e->getMessage());
    }
    $db->exec('PRAGMA query_only = ON');
    // GPKG application_id = 0x47504B47 ("GPKG"). Warn-only: some writers
    // omit it while staying perfectly readable.
    return $db;
  }

  /**
   * Lists vector feature layers of the container.
   *
   * @return array<int, array{table: string, geom_column: string, srs_id: int}>
   *
   * @throws \RuntimeException
   *   If metadata tables are missing/unreadable.
   */
  protected function listFeatureLayers(\SQLite3 $db): array {
    try {
      $tables = [];
      $res = $db->query("SELECT name FROM sqlite_master WHERE type = 'table'");
      while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $tables[$row['name']] = TRUE;
      }
      $res->finalize();
    }
    catch (\Exception $e) {
      throw new \RuntimeException('Cannot read GeoPackage tables: ' . $e->getMessage());
    }
    foreach (['gpkg_contents', 'gpkg_geometry_columns'] as $required) {
      if (!isset($tables[$required])) {
        throw new \RuntimeException(sprintf('Not a vector GeoPackage (missing %s table).', $required));
      }
    }
    $layers = [];
    $stmt = $db->prepare("SELECT c.table_name, g.column_name, g.srs_id FROM gpkg_contents c JOIN gpkg_geometry_columns g ON g.table_name = c.table_name WHERE c.data_type = 'features'");
    $res = $stmt->execute();
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
      $table = (string) ($row['table_name'] ?? '');
      $column = (string) ($row['column_name'] ?? '');
      // QGIS layer names often contain spaces/accents ("Matin 2026"):
      // valid SQLite identifiers once double-quoted, so validate + quote
      // instead of rejecting.
      $this->quoteIdentifier($table);
      $this->quoteIdentifier($column);
      if (!isset($tables[$table])) {
        continue;
      }
      $layers[] = [
        'table' => $table,
        'geom_column' => $column,
        'srs_id' => (int) ($row['srs_id'] ?? 4326),
      ];
    }
    $res->finalize();
    return $layers;
  }

  /**
   * Resolves the EPSG code of one layer's SRS.
   *
   * @param array{table: string, geom_column: string, srs_id: int} $layer
   *
   * @throws \RuntimeException
   *   If the SRS maps to no EPSG code.
   */
  protected function resolveLayerEpsg(\SQLite3 $db, array $layer): int {
    $srsId = $layer['srs_id'];
    // -1/0 = undefined cartesian/geographic: coordinates are used as-is
    // (lon/lat), like a GeoJSON without CRS member.
    if ($srsId === -1 || $srsId === 0) {
      return 4326;
    }
    $stmt = $db->prepare('SELECT organization, organization_coordsys_id, definition FROM gpkg_spatial_ref_sys WHERE srs_id = :srs');
    $stmt->bindValue(':srs', $srsId, SQLITE3_INTEGER);
    $res = $stmt->execute();
    $row = $res->fetchArray(SQLITE3_ASSOC);
    $res->finalize();
    if (is_array($row)) {
      if (strcasecmp((string) ($row['organization'] ?? ''), 'EPSG') === 0 && (int) ($row['organization_coordsys_id'] ?? 0) > 0) {
        return (int) $row['organization_coordsys_id'];
      }
      foreach (['definition', 'description'] as $key) {
        if (!empty($row[$key]) && preg_match('/EPSG["\':\s,]+(\d{4,6})/i', (string) $row[$key], $m)) {
          return (int) $m[1];
        }
      }
    }
    // srs_id itself is very often the EPSG code (QGIS/GDAL behavior).
    if ($srsId > 0) {
      return $srsId;
    }
    throw new \RuntimeException(sprintf('Unsupported SRS %d in this GeoPackage (no EPSG mapping).', $srsId));
  }

  /**
   * Streams all layers to a cached GeoJSON FeatureCollection.
   *
   * @param array $layers
   *   Feature layers with their EPSG (see listFeatureLayers()).
   * @param int $epsg
   *   File-level EPSG (biggest layer), written as legacy "crs" member
   *   when != 4326. Layers with another EPSG get a per-feature member.
   *
   * @throws \RuntimeException
   *   If the output cannot be written or holds no usable geometry.
   */
  protected function writeFeatureCollection(\SQLite3 $db, array $layers, string $cacheUri, int $epsg): void {
    $tmpUri = $cacheUri . '.tmp';
    $handle = @fopen($tmpUri, 'wb');
    if ($handle === FALSE) {
      throw new \RuntimeException('Cannot write GeoPackage conversion cache.');
    }
    try {
      fwrite($handle, '{"type":"FeatureCollection"');
      if ($epsg !== 4326) {
        fwrite($handle, ',"crs":{"type":"name","properties":{"name":"EPSG:' . $epsg . '"}}');
      }
      fwrite($handle, ',"features":[');
      $first = TRUE;
      $count = 0;
      foreach ($layers as $layer) {
        foreach ($this->readLayerFeatures($db, $layer, $epsg) as $feature) {
          if (!$first) {
            fwrite($handle, ',');
          }
          $first = FALSE;
          fwrite($handle, json_encode($feature, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
          $count++;
          unset($feature);
        }
      }
      fwrite($handle, ']}');
    }
    finally {
      fclose($handle);
    }
    if ($count === 0) {
      @$this->fileSystem->delete($tmpUri);
      throw new \RuntimeException('No usable geometry found in this GeoPackage (empty or NULL geometries only).');
    }
    $this->fileSystem->move($tmpUri, $cacheUri, \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.3.0', fn() => \Drupal\Core\File\FileExists::Replace, fn() => FileSystemInterface::EXISTS_REPLACE));
  }

  /**
   * Streams decoded GeoJSON features of one layer (cursor pagination).
   *
   * @param array{table: string, geom_column: string, srs_id: int, epsg: int} $layer
   * @param int $headerEpsg
   *   File-level EPSG: layers differing from it get a per-feature "crs".
   *
   * @return \Generator<int, array>
   *   GeoJSON feature arrays with _gpkg_layer property.
   */
  protected function readLayerFeatures(\SQLite3 $db, array $layer, int $headerEpsg): \Generator {
    $columns = $this->layerColumns($db, $layer['table'], $layer['geom_column']);
    $select = implode(',', array_map(fn(string $c) => $this->quoteIdentifier($c), $columns));
    $offset = 0;
    while (TRUE) {
      $stmt = $db->prepare(sprintf('SELECT %s FROM %s LIMIT %d OFFSET %d', $select, $this->quoteIdentifier($layer['table']), static::SELECT_CHUNK, $offset));
      $res = $stmt->execute();
      $rows = 0;
      while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== FALSE) {
        $rows++;
        $feature = $this->decodeRow($row, $layer, $headerEpsg);
        if ($feature !== NULL) {
          yield $feature;
        }
        unset($row, $feature);
      }
      $res->finalize();
      $offset += static::SELECT_CHUNK;
      if ($rows < static::SELECT_CHUNK) {
        break;
      }
    }
  }

  /**
   * Lists readable columns of a feature table (geometry excluded last).
   *
   * @return string[]
   *   Column names, geometry column included (needed for decoding).
   *
   * @throws \RuntimeException
   *   If the table cannot be inspected.
   */
  protected function layerColumns(\SQLite3 $db, string $table, string $geomColumn): array {
    $columns = [];
    $res = $db->query(sprintf('PRAGMA table_info(%s)', $this->quoteIdentifier($table)));
    while (($row = $res->fetchArray(SQLITE3_ASSOC)) !== FALSE) {
      $name = (string) ($row['name'] ?? '');
      if ($name === '' || str_contains($name, "\0") || strlen($name) > 128) {
        continue;
      }
      $columns[] = $name;
    }
    $res->finalize();
    if (!in_array($geomColumn, $columns, TRUE)) {
      throw new \RuntimeException(sprintf('Geometry column %s not found in layer %s.', $geomColumn, $table));
    }
    // Cap wide tables: properties stay usable in the attribute synthesis.
    return array_slice($columns, 0, 100);
  }

  /**
   * Decodes one SQLite row to a GeoJSON feature.
   *
   * @param array{table: string, geom_column: string, srs_id: int, epsg: int} $layer
   * @param int $headerEpsg
   *   File-level EPSG: a per-feature legacy "crs" member is added when
   *   the layer CRS differs (honored by the GeoJSON import flow).
   *
   * @return array|null
   *   GeoJSON feature, or NULL when the geometry is missing/unusable.
   */
  protected function decodeRow(array $row, array $layer, int $headerEpsg): ?array {
    $raw = $row[$layer['geom_column']] ?? NULL;
    unset($row[$layer['geom_column']]);
    if (!is_string($raw) || $raw === '') {
      return NULL;
    }
    $wkb = $this->extractWkb($raw);
    if ($wkb === NULL) {
      return NULL;
    }
    try {
      $geom = $this->geoPhp->load($wkb, 'wkb');
    }
    catch (\Exception) {
      $geom = NULL;
    }
    if ($geom === NULL) {
      return NULL;
    }
    $geometry = json_decode($geom->out('json'), TRUE);
    unset($geom);
    if (!is_array($geometry) || empty($geometry['type']) || empty($geometry['coordinates'])) {
      return NULL;
    }
    $props = [];
    foreach ($row as $key => $value) {
      if ($value === NULL) {
        $props[$key] = NULL;
      }
      elseif (is_scalar($value)) {
        $props[$key] = $value;
      }
      else {
        $props[$key] = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      }
    }
    $props['_gpkg_layer'] = $layer['table'];
    $feature = [
      'type' => 'Feature',
      'geometry' => $geometry,
      'properties' => $props,
    ];
    if ($layer['epsg'] !== $headerEpsg) {
      $feature['crs'] = ['type' => 'name', 'properties' => ['name' => 'EPSG:' . $layer['epsg']]];
    }
    return $feature;
  }

  /**
   * Extracts the WKB payload from a GeoPackageBinary blob.
   *
   * Format: magic 'GP' (2) + version (1) + flags (1) + srs_id (4,
   * endianness per flags bit 0) + envelope (0/32/48/64 bytes per flags
   * bits 1-3) + WKB. Returns NULL for empty/extended/unknown blobs.
   */
  protected function extractWkb(string $blob): ?string {
    if (strlen($blob) < 8 || $blob[0] !== 'G' || $blob[1] !== 'P') {
      return NULL;
    }
    $flags = ord($blob[3]);
    $littleEndian = ($flags & 0x01) === 1;
    // Bit 4 (0x10): extended type. Bit 5 (0x20): empty geometry.
    if (($flags & 0x10) !== 0 || ($flags & 0x20) !== 0) {
      return NULL;
    }
    $envelope = ($flags >> 1) & 0x07;
    $envelopeBytes = match ($envelope) {
      0 => 0,
      1 => 32,
      2, 3 => 48,
      4 => 64,
      default => -1,
    };
    if ($envelopeBytes < 0) {
      return NULL;
    }
    $offset = 8 + $envelopeBytes;
    if (strlen($blob) <= $offset) {
      return NULL;
    }
    return substr($blob, $offset);
  }

  /**
   * Quotes a SQLite identifier (table/column names come from the file).
   *
   * Double-quote escaping ("" → ") is the SQLite-safe way: spaces,
   * accents, dashes and keywords (QGIS names like "Matin 2026") stay
   * usable without any injection risk.
   *
   * @throws \RuntimeException
   *   If the name is empty, absurdly long or contains a NUL byte.
   */
  protected function quoteIdentifier(string $name): string {
    if ($name === '' || strlen($name) > 128 || str_contains($name, "\0")) {
      throw new \RuntimeException(sprintf('Unsupported identifier in GeoPackage: %s', substr($name, 0, 64)));
    }
    return '"' . str_replace('"', '""', $name) . '"';
  }

}

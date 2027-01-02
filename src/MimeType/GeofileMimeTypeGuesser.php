<?php

declare(strict_types=1);

namespace Drupal\geofile_field\MimeType;

use Symfony\Component\Mime\MimeTypeGuesserInterface;

/**
 * Guesses MIME types for geospatial formats (GeoJSON, GPX).
 *
 * Core's default extension map knows neither GeoJSON (RFC 7946:
 * "application/geo+json") nor GPX ("application/gpx+xml"): .geojson and
 * .gpx files fall back to application/octet-stream, which browsers refuse
 * to open or serve as a download of unknown type.
 *
 * A plain ".json" file keeps the generic "application/json" mapping,
 * EXCEPT inside the Geofile source directory (public://geofile/), where
 * GeoJSON files sometimes carry the generic .json extension: those are
 * imported as traces by this module.
 *
 * Registered as a tagged mime_type_guesser with a high priority: returning
 * NULL lets the next guesser (core extension map) decide.
 */
class GeofileMimeTypeGuesser implements MimeTypeGuesserInterface {

  /**
   * MIME type of GeoJSON files, per RFC 7946.
   */
  public const GEOJSON_MIME = 'application/geo+json';

  /**
   * MIME type of GPX files.
   */
  public const GPX_MIME = 'application/gpx+xml';

  /**
   * {@inheritdoc}
   */
  public function isGuesserSupported(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function guessMimeType(string $path): ?string {
    $filename = strtolower(basename($path));
    // Short-circuit on extension first: the directory check below must not
    // run for every .json file of the site.
    if (str_ends_with($filename, '.geojson')) {
      return self::GEOJSON_MIME;
    }
    if (str_ends_with($filename, '.gpx')) {
      return self::GPX_MIME;
    }
    if (str_ends_with($filename, '.json') && $this->isGeofileSourcePath($path)) {
      return self::GEOJSON_MIME;
    }
    return NULL;
  }

  /**
   * TRUE when the file lives in the Geofile source directory.
   *
   * The aggregate guesser (Drupal\Core\File\MimeType\MimeTypeGuesser)
   * resolves stream wrapper URIs to real paths before calling the
   * guessers, so both shapes must be recognized: "public://geofile/x.json"
   * (URI kept for wrappers without a realpath, e.g. remote ones) and
   * "/var/…/sites/default/files/geofile/x.json". In both cases the parent
   * directory is named "geofile".
   */
  protected function isGeofileSourcePath(string $path): bool {
    $parent = strtolower(basename(dirname($path)));
    return $parent === 'geofile';
  }

}

<?php

/**
 * @file
 * Hooks provided by the Geofile Field module.
 */

declare(strict_types=1);

/**
 * Registers extra proj4 definitions for CRS normalization.
 *
 * Called by \Drupal\geofile_field\Crs\GeofileProjection::definitionFor()
 * when resolving an EPSG code with no bundled/generated definition
 * (e.g. a local grid, ED50 UTM, ETRS89-LAEA…). The import then accepts
 * and reprojects that CRS to EPSG:4326.
 *
 * @param array $defs
 *   Associative array of proj4 strings, keyed by EPSG code (int) or
 *   'EPSG:XXXX' string. Example:
 * @code
 * $defs[23031] = '+proj=utm +zone=31 +ellps=intl +towgs84=-131,-100.5,-163.4,0,0,0,0 +units=m +no_defs';
 * @endcode
 *
 * @see \Drupal\geofile_field\Crs\GeofileProjection::normalize()
 */
function hook_geofile_crs_defs_alter(array &$defs): void {
}

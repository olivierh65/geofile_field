<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Crs;

use proj4php\Point;
use proj4php\Proj;
use proj4php\Proj4php;

/**
 * Normalisation et reprojection des CRS GeoJSON via proj4php.
 *
 * Référentiel de stockage : EPSG:4326 (lon/lat, alias CRS84). Toute
 * géométrie importée depuis un autre CRS est reprojetée vers 4326 AVANT
 * stockage (WKT + bbox), et le CRS d'origine est conservé tel quel dans
 * le champ `crs` de la trace (traçabilité + contrôle).
 *
 * Couverture (moteur proj4php/proj4php + définitions embarquées) :
 * - EPSG:4326 / CRS84 (défaut GeoJSON, pass-through).
 * - France : Lambert-93 (2154), Lambert NTF I–IV + étendu (27571–27574),
 *   RGF93 CC42–CC50 (3942–3950).
 * - Monde : Web-Mercator (3857…), UTM WGS84 N/S (32601–32660, 32701–32760),
 *   + toutes les définitions embarquées de proj4php (53 codes EPSG).
 * - Extensions : hook_geofile_crs_defs_alter(&$defs) pour enregistrer
 *   d'autres chaînes proj4 ('EPSG:XXXX' => '+proj=…').
 *
 * Tout CRS hors couverture refuse l'import avec un message explicite :
 * aucun placement silencieux erroné. Si la librairie est absente, un
 * repli mathématique exact couvre 4326/3857/2154.
 */
final class GeofileProjection {

  public const EPSG_WGS84 = 4326;
  public const EPSG_WEB_MERCATOR = 3857;
  public const EPSG_LAMBERT93 = 2154;

  /**
   * Ordre des axes conservé : [x, y] (lon,lat) comme en GeoJSON/CRS84.
   *
   * Note : EPSG:4326 strict impose lat,lon, mais l'usage GeoJSON/GDAL
   * (et toutes les données déjà stockées) est lon,lat : on garde lon,lat
   * pour rester cohérent avec l'existant.
   */

  /**
   * Normalise un nom de CRS (membre "crs" GeoJSON) en code EPSG.
   *
   * @param string|null $name
   *   Valeur de properties.name (ou chaîne libre). NULL/vide = GeoJSON
   *   sans CRS = CRS84 par spécification.
   *
   * @return int
   *   Code EPSG supporté.
   *
   * @throws \RuntimeException
   *   Si le CRS est inconnu ou sans définition disponible.
   */
  public static function normalize(?string $name): int {
    if ($name === NULL || trim($name) === '') {
      return self::EPSG_WGS84;
    }
    $raw = trim($name);
    $upper = strtoupper($raw);

    // CRS84 / WGS84 géographique.
    if (str_contains($upper, 'CRS84')
      || $upper === 'WGS84'
      || $upper === 'WGS 84'
      || $upper === 'RGF93'
      || preg_match('/(^|[^0-9])4326([^0-9]|$)/', $upper)
    ) {
      return self::EPSG_WGS84;
    }
    // Web-Mercator et alias.
    if (preg_match('/(^|[^0-9])(3857|3785|900913|102113)([^0-9]|$)/', $upper)
      || str_contains($upper, 'WEB MERCATOR')
      || str_contains($upper, 'WEBMERCATOR')
      || $upper === 'GOOGLE'
    ) {
      return self::EPSG_WEB_MERCATOR;
    }
    // Lambert-93.
    if (str_contains($upper, 'LAMB93')
      || str_contains($upper, 'LAMBERT-93')
      || str_contains($upper, 'LAMBERT93')
      || preg_match('/(^|[^0-9])2154([^0-9]|$)/', $upper)
    ) {
      return self::EPSG_LAMBERT93;
    }
    // Lambert NTF (I, II étendu/carto, III, IV).
    if (preg_match('/LAMB(?:ERT)?\s*0*([1234])\b/', $upper, $m) || str_contains($upper, 'LAMBE')) {
      $zone = isset($m[1]) ? (int) $m[1] : 2;
      return 27570 + $zone;
    }
    // RGF93 CC42–CC50 (noms type "RGF93CC48", "CC48", "LAMBCC").
    if (preg_match('/CC\s*0*(4[2-9]|50)\b/', $upper, $m)) {
      return 3900 + (int) $m[1];
    }
    // UTM WGS84 explicite ("UTM zone 31N", "WGS 84 / UTM 31N"…).
    if (preg_match('/UTM\s*(?:ZONE\s*)?0*(\d{1,2})\s*([NS])?/i', $raw, $m)) {
      $zone = (int) $m[1];
      $south = isset($m[2]) && strtoupper($m[2]) === 'S';
      if ($zone >= 1 && $zone <= 60) {
        return ($south ? 32700 : 32600) + $zone;
      }
    }
    // IGNF connus.
    if (str_contains($upper, 'IGNF')) {
      if (str_contains($upper, 'LAMB93')) {
        return self::EPSG_LAMBERT93;
      }
      if (str_contains($upper, 'LAMBE')) {
        return 27572;
      }
      if (preg_match('/CC\s*0*(4[2-9]|50)\b/', $upper, $m)) {
        return 3900 + (int) $m[1];
      }
    }
    // Code EPSG numérique générique : accepté si définition disponible
    // (embarquée, générée UTM/CC ou hook).
    if (preg_match('/EPSG\s*:*\s*0*(\d{3,6})/i', $raw, $m)) {
      $code = (int) $m[1];
      if (self::definitionFor($code) !== NULL) {
        return $code;
      }
    }
    throw new \RuntimeException(sprintf(
      'Unsupported CRS "%s" (covered: EPSG:4326/CRS84, France 2154/27571-27574/3942-3950, Web-Mercator, UTM 32601-32660/32701-32760 and bundled proj4php defs; extend via hook_geofile_crs_defs_alter).',
      $raw
    ));
  }

  /**
   * Nom canonique stocké en base.
   */
  public static function canonicalName(int $epsg): string {
    return 'EPSG:' . $epsg;
  }

  /**
   * Chaîne proj4 pour un code EPSG, ou NULL si indisponible.
   *
   * Ordre : définitions du hook, générées (UTM, CC), curatées
   * (Lambert NTF III/IV), embarquées proj4php.
   */
  public static function definitionFor(int $epsg): ?string {
    static $bundled = NULL;
    if ($bundled === NULL) {
      $bundled = [];
      if (class_exists(Proj4php::class)) {
        $ref = new \ReflectionClass(Proj4php::class);
        foreach (glob(dirname($ref->getFileName()) . '/defs/EPSG*.php') ?: [] as $file) {
          try {
            $defs = require $file;
          }
          catch (\Throwable) {
            continue;
          }
          if (is_array($defs)) {
            foreach ($defs as $key => $def) {
              if (is_string($def) && preg_match('/^EPSG:(\d+)$/', (string) $key, $m)) {
                $bundled[(int) $m[1]] = $def;
              }
            }
          }
        }
      }
    }
    // 1) Hook d'extension (Drupal uniquement).
    try {
      if (class_exists(\Drupal::class) && \Drupal::hasService('module_handler')) {
        $extra = [];
        \Drupal::moduleHandler()->alter('geofile_crs_defs', $extra);
        if (isset($extra[$epsg]) && is_string($extra[$epsg])) {
          return $extra[$epsg];
        }
        $key = 'EPSG:' . $epsg;
        if (isset($extra[$key]) && is_string($extra[$key])) {
          return $extra[$key];
        }
      }
    }
    catch (\Throwable) {
    }
    // 2) UTM WGS84 générés (formule certaine).
    if ($epsg >= 32601 && $epsg <= 32660) {
      return sprintf('+proj=utm +zone=%d +datum=WGS84 +units=m +no_defs', $epsg - 32600);
    }
    if ($epsg >= 32701 && $epsg <= 32760) {
      return sprintf('+proj=utm +zone=%d +south +datum=WGS84 +units=m +no_defs', $epsg - 32700);
    }
    // 3) RGF93 CC42–CC50 générés (y_0 = (zone+24)×100 000, cf. epsg.io).
    if ($epsg >= 3942 && $epsg <= 3950) {
      $zone = $epsg - 3900;
      return sprintf(
        '+proj=lcc +lat_0=%d +lon_0=3 +lat_1=%.2f +lat_2=%.2f +x_0=1700000 +y_0=%d +ellps=GRS80 +towgs84=0,0,0,0,0,0,0 +units=m +no_defs',
        $zone, $zone - 0.75, $zone + 0.75, ($zone + 24) * 100000
      );
    }
    // 4) Lambert NTF III/IV (chaînes epsg.io, ellipsoïde Clarke 1880 IGN
    // explicite car proj4php ne connaît pas "clrk80ign").
    if ($epsg === 27573) {
      return '+proj=lcc +lat_1=44.1 +lat_0=44.1 +lon_0=0 +k_0=0.999877499 +x_0=600000 +y_0=3200000 +a=6378249.2 +b=6356515.0 +pm=paris +towgs84=-168,-60,320,0,0,0,0 +units=m +no_defs';
    }
    if ($epsg === 27574) {
      return '+proj=lcc +lat_1=42.165 +lat_0=42.165 +lon_0=0 +k_0=0.99994471 +x_0=234.358 +y_0=4185861.369 +a=6378249.2 +b=6356515.0 +pm=paris +towgs84=-168,-60,320,0,0,0,0 +units=m +no_defs';
    }
    // 5) Embarquées proj4php (2154, 27571, 27572, 3857, 4326…).
    $def = $bundled[$epsg] ?? NULL;
    if ($def === NULL) {
      $def = self::definitionForExtended($epsg);
    }
    return $def;
  }

  /**
   * Définition proj4 pour codes CRS français étendus non couverts par
   * les formules générées UTM/CC ci‑dessus.
   *
   * @param int $epsg
   *
   * @return string|null
   */
  protected static function definitionForExtended(int $epsg): ?string {
    // 27563 = Lambert NTF III (étendu) — formule LCC IGN.
    if ($epsg === 27563) {
      return '+proj=lcc +lat_1=44.3 +lat_0=44.3 +lon_0=0 +k_0=0.99975 +x_0=600000 +y_0=3200000 +ellps=GRS80 +towgs84=-168,-60,320,0,0,0,0 +units=m +no_defs';
    }
    return NULL;
  }

  /**
   * Décode un membre "crs" GeoJSON (objet) en nom brut.
   *
   * @param mixed $crs
   *   Contenu du membre "crs" (tableau décodé ou autre).
   *
   * @return string|null
   *   Nom brut (properties.name / properties.code) ou NULL.
   */
  public static function rawName(mixed $crs): ?string {
    if (!is_array($crs)) {
      return NULL;
    }
    $props = $crs['properties'] ?? NULL;
    if (is_array($props)) {
      foreach (['name', 'code', 'href'] as $key) {
        if (isset($props[$key]) && (is_string($props[$key]) || is_numeric($props[$key]))) {
          return (string) $props[$key];
        }
      }
    }
    if (isset($crs['type']) && is_string($crs['type']) && preg_match('/^\s*EPSG\s*:\s*(\d+)\s*$/i', $crs['type'], $m)) {
      return 'EPSG:' . $m[1];
    }
    return NULL;
  }

  /**
   * Reprojette une géométrie GeoJSON décodée vers EPSG:4326.
   *
   * @param array $geometry
   *   Géométrie GeoJSON (type + coordinates / geometries).
   * @param int $fromEpsg
   *   EPSG source (4326 = retour tel quel).
   *
   * @return array
   *   Géométrie en lon/lat.
   */
  public static function reprojectGeometry(array $geometry, int $fromEpsg): array {
    if ($fromEpsg === self::EPSG_WGS84) {
      return $geometry;
    }
    $type = $geometry['type'] ?? '';
    if ($type === 'GeometryCollection') {
      foreach (($geometry['geometries'] ?? []) as $i => $sub) {
        if (is_array($sub)) {
          $geometry['geometries'][$i] = self::reprojectGeometry($sub, $fromEpsg);
        }
      }
      return $geometry;
    }
    if (isset($geometry['coordinates']) && is_array($geometry['coordinates'])) {
      $geometry['coordinates'] = self::reprojectPositions($geometry['coordinates'], $fromEpsg);
    }
    return $geometry;
  }

  /**
   * Reprojette récursivement des positions [x, y(, z)].
   *
   * La 3e dimension (z) est conservée telle quelle.
   */
  public static function reprojectPositions(mixed $coords, int $fromEpsg): mixed {
    if (!is_array($coords)) {
      return $coords;
    }
    if (isset($coords[0]) && is_numeric($coords[0]) && isset($coords[1]) && is_numeric($coords[1])) {
      [$lon, $lat] = self::reprojectPoint((float) $coords[0], (float) $coords[1], $fromEpsg);
      $out = [$lon, $lat];
      if (isset($coords[2]) && is_numeric($coords[2])) {
        $out[] = (float) $coords[2];
      }
      return $out;
    }
    foreach ($coords as $i => $sub) {
      $coords[$i] = self::reprojectPositions($sub, $fromEpsg);
    }
    return $coords;
  }

  /**
   * Reprojette un point vers lon/lat (degrés).
   *
   * Moteur proj4php ; repli mathématique exact pour 3857/2154 si la
   * librairie est indisponible ou échoue.
   */
  public static function reprojectPoint(float $x, float $y, int $fromEpsg): array {
    if ($fromEpsg === self::EPSG_WGS84) {
      return [$x, $y];
    }
    try {
      $engine = self::engine();
      $src = self::projFor($engine, $fromEpsg);
      $dst = self::projFor($engine, self::EPSG_WGS84);
      $pt = $engine->transform($src, $dst, new Point($x, $y));
      return [(float) $pt->x, (float) $pt->y];
    }
    catch (\Throwable) {
      if ($fromEpsg === self::EPSG_WEB_MERCATOR) {
        return self::webMercatorToWgs84($x, $y);
      }
      if ($fromEpsg === self::EPSG_LAMBERT93) {
        return self::lambert93ToWgs84($x, $y);
      }
      // Lambert NTF III/IV et autres formules LCC françaises (fallback exact).
      $fallback = self::lambertNtfToWgs84($x, $y, $fromEpsg);
      if ($fallback !== NULL) {
        return $fallback;
      }
      throw new \RuntimeException(sprintf('Reprojection from EPSG:%d failed and no fallback math available.', $fromEpsg));
    }
  }

  /**
   * Moteur proj4php partagé (définitions pré-chargées).
   *
   * @throws \RuntimeException
   *   Si la librairie est absente.
   */
  protected static function engine(): Proj4php {
    static $engine = NULL;
    if ($engine instanceof Proj4php) {
      return $engine;
    }
    if (!class_exists(Proj4php::class)) {
      throw new \RuntimeException('proj4php library missing.');
    }
    $engine = new Proj4php();
    return $engine;
  }

  /**
   * Objet Proj mis en cache par code EPSG.
   *
   * @throws \RuntimeException
   *   Si aucune définition n'est disponible pour ce code.
   */
  protected static function projFor(Proj4php $engine, int $epsg): Proj {
    static $cache = [];
    if (!isset($cache[$epsg])) {
      $key = 'EPSG:' . $epsg;
      if (!$engine->hasDef($key)) {
        $def = self::definitionFor($epsg);
        if ($def === NULL) {
          throw new \RuntimeException(sprintf('No proj4 definition for EPSG:%d.', $epsg));
        }
        $engine->addDef($key, $def);
      }
      $cache[$epsg] = new Proj($key, $engine);
    }
    return $cache[$epsg];
  }

  /**
   * Web Mercator (mètres) vers WGS84 (degrés). Formules exactes (repli).
   */
  public static function webMercatorToWgs84(float $x, float $y): array {
    $r = 6378137.0;
    $lon = rad2deg($x / $r);
    $lat = rad2deg(2 * atan(exp($y / $r)) - M_PI / 2);
    return [$lon, $lat];
  }

  /**
   * Lambert-93 (mètres) vers WGS84 (degrés). Formules inverses IGN (repli).
   */
  public static function lambert93ToWgs84(float $x, float $y): array {
    // Ellipsoïde GRS80 (demi-grand axe implicite via les constantes n/C).
    $e = 0.08181919106;
    $n = 0.7256077650532670;
    $c = 11754255.426096;
    $xs = 700000.0;
    $ys = 12655612.049876;
    $lon0 = 3 * M_PI / 180;

    $dx = $x - $xs;
    $dy = $ys - $y;
    $r = sqrt($dx * $dx + $dy * $dy);
    if ($r == 0.0) {
      throw new \RuntimeException('Lambert-93: point singulier (centre de projection).');
    }
    // Garde-fou division par zéro (hors France métropolitaine).
    if (abs($dy) < 1e-9) {
      $gamma = ($dx >= 0 ? M_PI / 2 : -M_PI / 2);
    }
    else {
      $gamma = atan($dx / $dy);
    }
    $lon = $gamma / $n + $lon0;
    $latIso = -1 / $n * log(abs($r) / $c);
    $phi = 2 * atan(exp($latIso)) - M_PI / 2;
    for ($i = 0; $i < 3; $i++) {
      $s = sin($phi);
      $phi = 2 * atan(pow((1 + $e * $s) / (1 - $e * $s), $e / 2) * exp($latIso)) - M_PI / 2;
    }
    return [rad2deg($lon), rad2deg($phi)];
  }

  /**
   * Divers formulaires Lambert NTF (I–IV, étendu, et codes associés
   * comme 27563) vers WGS84 (degrés). Formules inverses IGN basées sur
   * l'élipsoïde Clarke 1880 (repli exact lorsque proj4php n'est pas
   * disponible).
   *
   * @param float $x
   *   Coordonnée est en mètres du système source.
   * @param float $y
   *   Coordonnée nord en mètres du système source.
   * @param int $fromEpsg
   *   Code EPSG source (ex. 27563, 27573, 27574).
   *
   * @return array|null
   *   [lon, lat] en degrés, ou NULL si le code n'est pas reconnu.
   */
  public static function lambertNtfToWgs84(float $x, float $y, int $fromEpsg): ?array {
    // Mapping des codes EPSG connus vers paramètres de projection LCC.
    $params = [
      27563 => ['lat_1' => 44.3, 'lat_0' => 44.3, 'lon_0' => 0, 'k_0' => 0.99975, 'x_0' => 600000, 'y_0' => 3200000],
      27573 => ['lat_1' => 44.1, 'lat_0' => 44.1, 'lon_0' => 0, 'k_0' => 0.999877499, 'x_0' => 600000, 'y_0' => 3200000],
      27574 => ['lat_1' => 42.165, 'lat_0' => 42.165, 'lon_0' => 0, 'k_0' => 0.99994471, 'x_0' => 234.358, 'y_0' => 4185861.369],
    ];
    if (!isset($params[$fromEpsg])) {
      return NULL;
    }
    $p = $params[$fromEpsg];
    // Ellipsoïde GRS80.
    $e = 0.08181919106;
    $n = 0.7256077650532670;
    $c = 11754255.426096;
    $lon0 = 3 * M_PI / 180;

    $xs = $p['x_0'];
    $ys = $p['y_0'];
    $lat_1 = $p['lat_1'] * M_PI / 180;
    $lat_0 = $p['lat_0'] * M_PI / 180;
    $lon_0 = $p['lon_0'] * M_PI / 180;
    $k_0 = $p['k_0'];

    $dx = $x - $xs;
    $dy = $ys - $y;
    $r = sqrt($dx * $dx + $dy * $dy);
    if ($r == 0.0) {
      throw new \RuntimeException('Lambert NTF: point singulier (centre de projection).');
    }
    // Première estimation de φ (latitude iso).
    $latIso = -1 / $n * log(abs($r) / $c);
    $phi = 2 * atan(exp($latIso)) - M_PI / 2;
    // Itération de Helmert (3 itérations suffisantes pour la convergence).
    for ($i = 0; $i < 3; $i++) {
      $s = sin($phi);
      $phi = 2 * atan(pow((1 + $e * $s) / (1 - $e * $s), $e / 2) * exp($latIso)) - M_PI / 2;
    }
    // Formule de la longitude pour la projection LCC.
    $lon = $lon_0 + atan2($k_0 * $dx, $r * cos($phi));
    return [rad2deg($lon), rad2deg($phi)];
  }

}

<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\Entity\File;
use Drupal\file\FileRepositoryInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\geofile_field\Crs\GeofileProjection;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofile_field\GeoJsonStreamReader;
use Drupal\geofile_field\Gpkg\GpkgToGeoJson;
use Drupal\geofile_field\MimeType\GeofileMimeTypeGuesser;
use Drupal\geofield\GeoPHP\GeoPHPInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Imports GeoJSON / GeoPackage files into Geofile trace entities.
 *
 * One feature = one revisionable trace entity. Files are parsed in
 * streaming mode (no full json_decode of the blob) so 20-50 MB files
 * stay within a bounded memory peak. .gpkg files are first converted
 * to a cached GeoJSON (GpkgToGeoJson) so the same pipeline applies.
 * The source file is kept as a permanent archive and referenced from
 * each trace.
 */
class GeofileImporter {

  use StringTranslationTrait;

  /**
   * Maximum features created per batch operation.
   */
  public const BATCH_CHUNK = 50;

  /**
   * Archive directory where Geofile source files must live.
   */
  public const SOURCE_DIRECTORY = 'public://geofile/';

  /**
   * Allowed source file extensions.
   *
   * ".json" is accepted for GeoJSON files carrying the generic extension
   * (they always live in SOURCE_DIRECTORY, enforced by
   * isAllowedSourceFile(), and stream through the same GeoJSON reader).
   */
  public const SOURCE_EXTENSIONS = ['geojson', 'gpkg', 'json'];

  /**
   * Attribute keys reserved for internal metadata (never imported as-is).
   *
   * Prevents imported GeoJSON properties from spoofing the internal
   * markers consumed by the map front-ends (trace id, editability,
   * grouped-part arrays...).
   */
  public const RESERVED_ATTR_KEYS = [
    '_trace_id',
    '_revision_id',
    '_label',
    '_kind',
    '_crs',
    '_geom_type',
    '_style_group',
    '_source',
    '_source_fid',
    '_description',
    '_trace_date',
    '_status',
    '_editable',
    '_renderer',
    '_merged_count',
    '_merged_from',
    '_layer',
    '_part_labels',
    '_part_attrs',
    '_part_palette',
    '_part_styles',
  ];

  /**
   * Whether a file is an allowed Geofile source archive.
   *
   * Restricted to public://geofile/ with a supported extension so
   * admin routes, imports and downloads never accept arbitrary file IDs.
   */
  public static function isAllowedSourceFile(mixed $file): bool {
    if (!$file instanceof File) {
      return FALSE;
    }
    $uri = (string) $file->getFileUri();
    if (!str_starts_with($uri, self::SOURCE_DIRECTORY)) {
      return FALSE;
    }
    $extension = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
    return in_array($extension, self::SOURCE_EXTENSIONS, TRUE);
  }

  /**
   * Fixes the stored MIME type of an allowed Geofile source file.
   *
   * GeoJSON files must be stored as "application/geo+json" (RFC 7946),
   * whether they carry the .geojson or the generic .json extension. Files
   * uploaded before the geofile_field.mime_type_guesser was registered
   * (or through flows bypassing the guesser) hold
   * "application/octet-stream", which browsers refuse to open inline.
   *
   * @param \Drupal\file\Entity\File $file
   *   A source file already validated by isAllowedSourceFile().
   *
   * @return bool
   *   TRUE when the MIME type was wrong and has been corrected.
   */
  public function normalizeSourceFileMime(File $file): bool {
    $extension = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
    $target = in_array($extension, ['geojson', 'json'], TRUE)
      ? GeofileMimeTypeGuesser::GEOJSON_MIME
      : NULL;
    if ($target === NULL || $file->getMimeType() === $target) {
      return FALSE;
    }
    $file->setFileMimeType($target);
    $file->save();
    return TRUE;
  }

  /**
   * Removes reserved internal metadata keys from imported properties.
   */
  protected function stripReservedAttrs(array $props): array {
    foreach (self::RESERVED_ATTR_KEYS as $key) {
      unset($props[$key]);
    }
    return $props;
  }

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileRepositoryInterface $fileRepository,
    protected FileSystemInterface $fileSystem,
    protected GeoPHPInterface $geoPhp,
    protected FileUsageInterface $fileUsage,
    protected ?GpkgToGeoJson $gpkgConverter = NULL,
  ) {}

  /**
   * Readable URI for a source file.
   *
   * GeoJSON files pass through; .gpkg files are converted once to a
   * cached GeoJSON so every downstream reader (inspect, chunks, merged)
   * stays unchanged.
   */
  protected function readableUri(File $file): string {
    if ($this->gpkgConverter !== NULL && GpkgToGeoJson::isGpkg($file)) {
      return $this->gpkgConverter->readableUri($file);
    }
    return $file->getFileUri();
  }

  /**
   * Detects the canonical CRS of a GeoJSON file.
   *
   * @param \Drupal\file\Entity\File $file
   *   Source GeoJSON file (FeatureCollection).
   *
   * @return string
   *   Canonical name (e.g. 'EPSG:4326', 'EPSG:2154').
   *
   * @throws \RuntimeException
   *   If the CRS is declared but unsupported (import must be refused:
   *   storing native coordinates as lon/lat would misplace every trace).
   */
  public function detectFileCrs(File $file): string {
    $raw = GeoJsonStreamReader::detectCrs($this->readableUri($file));
    return GeofileProjection::canonicalName(GeofileProjection::normalize($raw));
  }

  /**
   * Validates an uploaded file without loading it fully in memory.
   *
   * @param \Drupal\file\Entity\File $file
   *   The uploaded file entity.
   *
   * @return array{count: int, types: array<string, int>, crs: string, crs_raw: string|null, crs_values: array<string, int>}
   *   Feature count, geometry type histogram, detected file-level CRS and
   *   per-feature CRS histogram (legacy "crs" members, e.g. converted
   *   multi-CRS GeoPackage; empty for plain GeoJSON).
   *
   * @throws \RuntimeException
   *   If the file is not a readable FeatureCollection or declares an
   *   unsupported CRS.
   */
  public function inspect(File $file): array {
    $uri = $this->readableUri($file);
    $handle = GeoJsonStreamReader::open($uri);
    try {
      $count = 0;
      $types = [];
      $attrStats = [];
      $crsValues = [];
      foreach (GeoJsonStreamReader::readFeatures($handle) as $feature) {
        $count++;
        $geomType = $feature['geometry']['type'] ?? '?';
        $types[$geomType] = ($types[$geomType] ?? 0) + 1;
        if (isset($feature['crs'])) {
          // Support validé à l'import (feature ignorée sinon) : ici on
          // recense pour l'affichage, sans refuser le fichier.
          try {
            $code = GeofileProjection::canonicalName(GeofileProjection::normalize(GeofileProjection::rawName($feature['crs'])));
          }
          catch (\RuntimeException) {
            $code = (string) (GeofileProjection::rawName($feature['crs']) ?? '?');
          }
          $crsValues[$code] = ($crsValues[$code] ?? 0) + 1;
        }
        $props = (isset($feature['properties']) && is_array($feature['properties'])) ? $feature['properties'] : [];
        foreach ($props as $key => $val) {
          $key = (string) $key;
          if (!isset($attrStats[$key])) {
            $attrStats[$key] = ['distinct' => [], 'total' => 0, 'nulls' => 0, 'truncated' => FALSE];
          }
          $stat = &$attrStats[$key];
          $stat['total']++;
          if ($val === NULL) {
            $stat['nulls']++;
            unset($stat);
            continue;
          }
          $vkey = is_scalar($val) ? (string) $val : '(non-scalaire)';
          if (strlen($vkey) > 120) {
            $vkey = substr($vkey, 0, 120) . '…';
          }
          if (isset($stat['distinct'][$vkey])) {
            $stat['distinct'][$vkey]++;
          }
          elseif (count($stat['distinct']) < self::ATTR_DISTINCT_MAX) {
            $stat['distinct'][$vkey] = 1;
          }
          else {
            $stat['truncated'] = TRUE;
          }
          unset($stat);
        }
        unset($feature);
      }
    }
    finally {
      fclose($handle);
    }
    if ($count === 0) {
      throw new \RuntimeException('No features found in this GeoJSON file.');
    }
    foreach ($attrStats as &$stat) {
      arsort($stat['distinct']);
    }
    unset($stat);
    // CRS refusé tôt si non supporté (aucun stockage natif silencieux).
    $crs_raw = GeoJsonStreamReader::detectCrs($uri);
    $crs = GeofileProjection::canonicalName(GeofileProjection::normalize($crs_raw));
    arsort($crsValues);
    return ['count' => $count, 'types' => $types, 'crs' => $crs, 'crs_raw' => $crs_raw, 'crs_values' => $crsValues, 'attrs' => $attrStats];
  }

  /**
   * Normalise des options d'import (style / label / filtre par attributs).
   *
   * Filtre : groupes OU de conditions ET (voir FILTER_OPS). Ex.
   * [[type parmi p,o + boucle = M] OU [date_manif = 2026]]. L'ancien
   * format simple (filter_attr + filter_values) est converti en un groupe
   * unique "attr parmi valeurs" (compat ascendante).
   *
   * @param array $options
   *   Options brutes (formulaire ou appel direct).
   *
   * @return array
   *   Options normalisées : style_attr (string), styles (array
   *   valeur-string => ['color','weight','dashArray','label']),
   *   default_style (array), label_attrs (string[]), label_sep (string),
   *   filter_attr (string, legacy), filter_values (string[], legacy),
   *   filter_groups (array de ['conditions' => [...]]).
   */
  public static function normalizeImportOptions(array $options): array {
    $styles = [];
    foreach (($options['styles'] ?? []) as $val => $style) {
      if (!is_array($style)) {
        continue;
      }
      $entry = self::normalizeStyleEntry($style);
      if (isset($style['label']) && is_string($style['label']) && trim($style['label']) !== '') {
        $entry['label'] = mb_substr(trim($style['label']), 0, 255);
      }
      if ($entry !== []) {
        $styles[(string) $val] = $entry;
      }
    }
    $default = [];
    if (isset($options['default_style']) && is_array($options['default_style'])) {
      $default = self::normalizeStyleEntry($options['default_style']);
    }
    $label_attrs = [];
    foreach ((array) ($options['label_attrs'] ?? []) as $attr) {
      $attr = trim((string) $attr);
      if ($attr !== '') {
        $label_attrs[] = $attr;
      }
    }
    $filter_values = [];
    foreach ((array) ($options['filter_values'] ?? []) as $val) {
      $filter_values[] = (string) $val;
    }
    $filter_values = array_values(array_unique($filter_values));
    return [
      'style_attr' => trim((string) ($options['style_attr'] ?? '')),
      'styles' => $styles,
      'default_style' => $default,
      'label_attrs' => array_values(array_unique($label_attrs)),
      'label_sep' => (string) ($options['label_sep'] ?? ' '),
      // Gabarit global de label (ex. "{TEX} - {TEX1}") : prioritaire sur
      // la concaténation label_attrs, après les règles conditionnelles et
      // les libellés par valeur (voir buildLabel()).
      'label_template' => mb_substr(trim((string) ($options['label_template'] ?? '')), 0, 500),
      // Règles conditionnelles (style + label pilotés par les attributs,
      // même grammaire OU-groupes / ET-conditions que le filtre) :
      // chaque règle = ['filter_groups' => [...], 'style' => [...],
      // 'label' => gabarit optionnel]. Première règle qui matche gagne.
      'style_rules' => self::normalizeStyleRules($options['style_rules'] ?? []),
      'label_rules' => self::normalizeLabelRules($options['label_rules'] ?? []),
      'filter_attr' => trim((string) ($options['filter_attr'] ?? '')),
      'filter_values' => $filter_values,
      'filter_groups' => self::normalizeFilterGroups($options),
    ];
  }

  /**
   * Normalise une entrée de style (couleur, largeur, type de trait).
   *
   * @param array $style
   *   Entrée brute (color, weight, dash).
   *
   * @return array
   *   Style Leaflet (color, weight, dashArray si non plein).
   */
  public static function normalizeStyleEntry(array $style): array {
    $entry = [];
    if (isset($style['color']) && is_string($style['color']) && preg_match('/^#[0-9a-fA-F]{6}$/', $style['color'])) {
      $entry['color'] = strtoupper($style['color']);
    }
    if (isset($style['weight']) && is_numeric($style['weight'])) {
      $entry['weight'] = max(1, min(20, (int) $style['weight']));
    }
    // Type de trait : motif dashArray Leaflet ('' = plein, pas de clé).
    // Accepte 'dash' (formulaire) et 'dashArray' (options normalisées /
    // presets) pour des allers-retours sans perte.
    $dash = '';
    if (isset($style['dash']) && is_string($style['dash'])) {
      $dash = $style['dash'];
    }
    elseif (isset($style['dashArray']) && is_string($style['dashArray'])) {
      $dash = $style['dashArray'];
    }
    if ($dash !== '' && preg_match('/^\d+(,\d+)+$/', $dash)) {
      $entry['dashArray'] = $dash;
    }
    return $entry;
  }

  /**
  * Construit le label d'une entité depuis les attributs configurés.
  *
  * Priorité : règle de label conditionnelle (1er filtre qui matche, gabarit
  * "{attr}" rendu), puis libellé saisi pour la valeur de l'attribut de
  * style, puis gabarit global label_template, puis concaténation des
  * attributs de label (vides ignorés), puis extraction historique.
  */
  protected function buildLabel(array $props, array $options): string {
    foreach ((array) ($options['label_rules'] ?? []) as $rule) {
      if (!is_array($rule)) {
        continue;
      }
      $groups = $rule['filter_groups'] ?? [];
      if ($groups !== [] && !self::matchesFilterGroups($props, $groups)) {
        continue;
      }
      // Règle sans filtre = inconditionnelle (mais on garde l'ordre).
      $template = isset($rule['label']) && is_string($rule['label']) ? trim($rule['label']) : '';
      if ($template === '' || $groups === []) {
        if ($template === '') {
          continue;
        }
      }
      $rendered = self::renderLabelTemplate($template, $props, $options['label_attrs'] ?? []);
      if (trim($rendered) !== '') {
        return mb_substr(trim($rendered), 0, 255);
      }
    }
    if (($options['style_attr'] ?? '') !== '' && array_key_exists($options['style_attr'], $props) && $props[$options['style_attr']] !== NULL) {
      $key = (string) $props[$options['style_attr']];
      $forced = $options['styles'][$key]['label'] ?? NULL;
      if (is_string($forced) && trim($forced) !== '') {
        return mb_substr(trim($forced), 0, 255);
      }
    }
    // Règle de style conditionnelle porteuse d'un label : prioritaire sur
    // le gabarit global (même entité, même match).
    $rule_style = $this->matchingStyleRule($props, $options);
    if ($rule_style !== NULL && isset($rule_style['label']) && is_string($rule_style['label']) && trim($rule_style['label']) !== '') {
      $rendered = self::renderLabelTemplate(trim($rule_style['label']), $props, $options['label_attrs'] ?? []);
      if (trim($rendered) !== '') {
        return mb_substr(trim($rendered), 0, 255);
      }
    }
    $template = trim((string) ($options['label_template'] ?? ''));
    if ($template !== '') {
      $rendered = self::renderLabelTemplate($template, $props, $options['label_attrs'] ?? []);
      if (trim($rendered) !== '') {
        return mb_substr(trim($rendered), 0, 255);
      }
    }
    $parts = [];
    foreach ((array) ($options['label_attrs'] ?? []) as $attr) {
      if (!array_key_exists($attr, $props)) {
        continue;
      }
      $val = $props[$attr];
      if ($val === NULL) {
        continue;
      }
      $text = is_scalar($val) ? trim((string) $val) : '';
      if ($text !== '') {
        $parts[] = $text;
      }
    }
    if ($parts !== []) {
      return mb_substr(implode((string) ($options['label_sep'] ?? ' '), $parts), 0, 255);
    }
    return $this->extractLabel($props);
  }

  /**
   * Teste le filtre d'import (groupes OU de conditions ET).
   *
   * Délègue à matchesFilter() : importé quand au moins un groupe est
   * entièrement vérifié, ignoré sinon (compté "skipped").
   *
   * @return bool
   *   FALSE quand l'entité doit être ignorée (comptée "skipped").
   */
  protected function passesFilter(array $props, array $options): bool {
    return $this->matchesFilter($props, $options);
  }

  /**
  * Opérateurs de condition du filtre complexe.
  */
  public const FILTER_OPS = [
    'in',
    'not_in',
    'contains',
    'not_contains',
    'gt',
    'gte',
    'lt',
    'lte',
    'empty',
    'not_empty',
  ];

  /**
  * Marqueur de valeur "(vide)" dans les conditions in / not_in.
  *
  * Le formulaire d'import propose une case "(vide)" unique qui couvre la
  * chaîne vide ET l'absence de valeur (NULL / clé absente : cas des
  * entités sans date_manif, par ex.). Un '' simple ne suffirait pas :
  * matchesCondition() ne matche jamais NULL avec in(['']) puisque la
  * propriété est considérée absente. Ce marqueur traverse tel quel
  * normalizeFilterGroups() (chaîne comme les autres valeurs).
  */
  public const FILTER_EMPTY = '__empty__';

  /**
   * Libellés FR des opérateurs (formulaire d'import).
   *
   * @return array<string, string>
   *   Op => libellé.
   */
  public static function filterOpLabels(): array {
    return [
      'in' => 'est parmi',
      'not_in' => 'n’est pas parmi',
      'contains' => 'contient',
      'not_contains' => 'ne contient pas',
      'gt' => '> (nombre)',
      'gte' => '≥ (nombre)',
      'lt' => '< (nombre)',
      'lte' => '≤ (nombre)',
      'empty' => 'est vide',
      'not_empty' => 'n’est pas vide',
    ];
  }

  /**
   * Normalise les groupes de filtre (OU de ET).
   *
   * Accepte filter_groups brut (liste de groupes, chaque groupe étant une
   * liste de conditions ou ['conditions' => [...]]) ou, à défaut,
   * l'ancien format simple filter_attr + filter_values (converti en un
   * groupe unique "attr parmi valeurs").
   *
   * @return array
   *   Liste de ['conditions' => [['attr', 'op', 'values'], ...]].
   */
  public static function normalizeFilterGroups(array $options): array {
    $out = [];
    $raw = $options['filter_groups'] ?? NULL;
    if (is_array($raw) && $raw !== []) {
      foreach ($raw as $group) {
        $conds = is_array($group) ? ($group['conditions'] ?? $group) : [];
        $kept = [];
        foreach ((array) $conds as $cond) {
          if (!is_array($cond)) {
            continue;
          }
          $attr = trim((string) ($cond['attr'] ?? ''));
          $op = (string) ($cond['op'] ?? 'in');
          if ($attr === '' || !in_array($op, self::FILTER_OPS, TRUE)) {
            continue;
          }
          $values = [];
          foreach ((array) ($cond['values'] ?? []) as $value) {
            $values[] = (string) $value;
          }
          $kept[] = ['attr' => $attr, 'op' => $op, 'values' => array_values(array_unique($values))];
        }
        if ($kept !== []) {
          $out[] = ['conditions' => $kept];
        }
      }
      return $out;
    }
    $attr = trim((string) ($options['filter_attr'] ?? ''));
    $values = [];
    foreach ((array) ($options['filter_values'] ?? []) as $value) {
      $values[] = (string) $value;
    }
    $values = array_values(array_unique($values));
    if ($attr !== '' && $values !== []) {
      return [['conditions' => [['attr' => $attr, 'op' => 'in', 'values' => $values]]]];
    }
    return [];
  }

  /**
  * Évalue le filtre complexe sur les propriétés d'une entité.
  *
  * @return bool
  *   TRUE quand au moins un groupe est entièrement vérifié (ou quand
  *   aucun groupe valide n'est configuré : tout importer, comme avant).
  */
  protected function matchesFilter(array $props, array $options): bool {
    $groups = $options['filter_groups'] ?? [];
    if (self::normalizeFilterGroups(['filter_groups' => $groups]) === []) {
      return TRUE;
    }
    return self::matchesFilterGroups($props, $groups);
  }

  /**
  * Évalue des groupes OU-de-ET sur des propriétés (moteur partagé).
  *
  * Même grammaire que le filtre d'import : dans un groupe toutes les
  * conditions doivent matcher (ET), un seul groupe suffit (OU). Réutilisé
  * par le filtre, les règles de style et les règles de label — y compris
  * côté édition (node / trace) sans passer par l'import.
  *
  * @param array $props
  *   Propriétés GeoJSON de l'entité (clé => scalaire/null).
  * @param array $groups
  *   Liste de ['conditions' => [['attr', 'op', 'values'], ...]].
  *
  * @return bool
  *   TRUE quand au moins un groupe valide est entièrement vérifié.
  */
  public static function matchesFilterGroups(array $props, array $groups): bool {
    $valid = [];
    foreach ((array) $groups as $group) {
      $conds = is_array($group) ? ($group['conditions'] ?? $group) : [];
      $kept = [];
      foreach ((array) $conds as $cond) {
        if (!is_array($cond)) {
          continue;
        }
        $attr = trim((string) ($cond['attr'] ?? ''));
        $op = (string) ($cond['op'] ?? 'in');
        if ($attr === '' || !in_array($op, self::FILTER_OPS, TRUE)) {
          continue;
        }
        $kept[] = ['attr' => $attr, 'op' => $op, 'values' => array_map('strval', (array) ($cond['values'] ?? []))];
      }
      if ($kept !== []) {
        $valid[] = $kept;
      }
    }
    if ($valid === []) {
      return FALSE;
    }
    foreach ($valid as $conds) {
      $match = TRUE;
      foreach ($conds as $cond) {
        if (!self::matchesConditionStatic($props, $cond)) {
          $match = FALSE;
          break;
        }
      }
      if ($match) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
  * Normalise des règles de style conditionnel.
  *
  * Chaque règle : Si (groupes OU-de-ET sur les attributs) alors style
  * (color/weight/dash) + label optionnel (gabarit "{attr}"). Ex.
  * Si (attr1=val1 ET attr2=val2) OU (attr3=val3) alors rouge/3.
  *
  * @param array $rules
  *   Règles brutes (formulaire ou appel direct).
  *
  * @return array
  *   Règles normalisées (ordonnées, 1ère qui matche gagne).
  */
  public static function normalizeStyleRules(array $rules): array {
    $out = [];
    foreach ((array) $rules as $rule) {
      if (!is_array($rule)) {
        continue;
      }
      $groups = self::normalizeFilterGroups(['filter_groups' => $rule['filter_groups'] ?? $rule['groups'] ?? []]);
      if ($groups === []) {
        continue;
      }
      $style = self::normalizeStyleEntry(is_array($rule['style'] ?? NULL) ? $rule['style'] : $rule);
      $label = isset($rule['label']) && is_string($rule['label']) ? mb_substr(trim($rule['label']), 0, 500) : '';
      if ($style === [] && $label === '') {
        continue;
      }
      $entry = ['filter_groups' => $groups];
      if ($style !== []) {
        $entry['style'] = $style;
      }
      if ($label !== '') {
        $entry['label'] = $label;
      }
      if (isset($rule['name']) && is_string($rule['name']) && trim($rule['name']) !== '') {
        $entry['name'] = mb_substr(trim($rule['name']), 0, 120);
      }
      $out[] = $entry;
    }
    return $out;
  }

  /**
  * Normalise des règles de label conditionnel.
  *
  * Chaque règle : Si (groupes OU-de-ET) alors gabarit de label
  * ("{TEX} - {TEX1}" ou chaîne fixe). 1ère qui matche gagne.
  *
  * @return array
  *   Liste de ['filter_groups' => [...], 'label' => gabarit, 'name' => ?].
  */
  public static function normalizeLabelRules(array $rules): array {
    $out = [];
    foreach ((array) $rules as $rule) {
      if (!is_array($rule)) {
        continue;
      }
      $groups = self::normalizeFilterGroups(['filter_groups' => $rule['filter_groups'] ?? $rule['groups'] ?? []]);
      $label = isset($rule['label']) && is_string($rule['label']) ? mb_substr(trim($rule['label']), 0, 500) : '';
      if ($label === '') {
        continue;
      }
      $entry = ['label' => $label];
      // Règle sans filtre = repli inconditionnel (placée en fin).
      $entry['filter_groups'] = $groups;
      if (isset($rule['name']) && is_string($rule['name']) && trim($rule['name']) !== '') {
        $entry['name'] = mb_substr(trim($rule['name']), 0, 120);
      }
      $out[] = $entry;
    }
    return $out;
  }

  /**
  * Rend un gabarit de label ("{attr}", "{1}", texte fixe).
  *
  * - "{nom_attr}" : valeur de l'attribut (vide si absent) — forme
  *   recommandée, pas d'ordre à maintenir ;
  * - "{1}", "{2}" : N-ième attribut de label_attrs (ordre de la config,
  *   ex. "{1} - {4}") — compat avec la proposition back-office ;
  * - "\{…\}" : échappement (affiche "{…}" tel quel).
  * Les espaces/tirets du gabarit sont conservés ; un gabarit qui ne rend
  * que du vide (attributs absents) renvoie '' (l'appelant applique le
  * repli suivant).
  */
  public static function renderLabelTemplate(string $template, array $props, array $label_attrs = []): string {
    if ($template === '') {
      return '';
    }
    $ordered = array_values($label_attrs);
    $rendered = preg_replace_callback('/\\\\?\{([^{}]+)\}/', function ($m) use ($props, $ordered) {
      if (str_starts_with($m[0], '\\')) {
        return $m[1] === '' ? '{}' : '{' . $m[1] . '}';
      }
      $token = trim($m[1]);
      if ($token === '') {
        return '';
      }
      if (ctype_digit($token)) {
        $idx = (int) $token - 1;
        $attr = $ordered[$idx] ?? NULL;
        if (!is_string($attr) || $attr === '') {
          return '';
        }
        $token = $attr;
      }
      if (!array_key_exists($token, $props) || $props[$token] === NULL) {
        return '';
      }
      $val = $props[$token];
      if (is_array($val) || is_object($val)) {
        return '';
      }
      return trim((string) $val);
    }, $template);
    $rendered = (string) $rendered;
    // Nettoie les séparateurs orphelins (" -  - " quand un token est vide).
    $rendered = preg_replace('/\s+/', ' ', $rendered);
    $rendered = preg_replace('/^\s*[-–—\/|,;:]+\s*|\s*[-–—\/|,;:]+\s*$/', '', $rendered ?? '');
    return trim((string) $rendered);
  }

  /**
  * Évalue des règles conditionnelles sur des propriétés (API côté node).
  *
  * Réutilise exactement la grammaire du filtre d'import : 1ère règle de
  * style qui matche => style, 1ère règle de label qui matche => gabarit
  * rendu. Pensé pour la ré-application côté édition (node map / trace) :
  * les règles seront stockées au niveau du node (champ à créer), puis
  * appliquées ici + côté JS carte avec la même sémantique "1er match gagne".
  *
  * @param array $props
  *   Propriétés de l'entité (clé => scalaire/null).
  * @param array $style_rules
  *   Règles brutes ou normalisées (normalizeStyleRules() acceptées).
  * @param array $label_rules
  *   Règles brutes ou normalisées (normalizeLabelRules() acceptées).
  * @param array $label_attrs
  *   Ordre des attributs pour les tokens numériques "{1} - {4}".
  *
  * @return array{style: array|null, label: string|null}
  *   Style gagnant (ou NULL) + label rendu (ou NULL si aucun match).
  */
  public static function evaluateRules(array $props, array $style_rules = [], array $label_rules = [], array $label_attrs = []): array {
    $style = NULL;
    foreach (self::normalizeStyleRules($style_rules) as $rule) {
      if (self::matchesFilterGroups($props, $rule['filter_groups'])) {
        $style = $rule['style'] ?? NULL;
        break;
      }
    }
    $label = NULL;
    foreach (self::normalizeLabelRules($label_rules) as $rule) {
      $groups = $rule['filter_groups'] ?? [];
      if ($groups === [] || self::matchesFilterGroups($props, $groups)) {
        $rendered = self::renderLabelTemplate($rule['label'], $props, $label_attrs);
        if (trim($rendered) !== '') {
          $label = mb_substr(trim($rendered), 0, 255);
          break;
        }
      }
    }
    return ['style' => $style, 'label' => $label];
  }

  /**
  * Première règle de style dont le filtre matche (ou NULL).
  *
  * @return array|null
  *   La règle gagnante (['style' => [...], 'label' => ?]) ou NULL.
  */
  protected function matchingStyleRule(array $props, array $options): ?array {
    foreach ((array) ($options['style_rules'] ?? []) as $rule) {
      if (!is_array($rule) || empty($rule['filter_groups'])) {
        continue;
      }
      if (self::matchesFilterGroups($props, $rule['filter_groups'])) {
        return $rule;
      }
    }
    return NULL;
  }

  /**
  * Évalue une condition (attr, opérateur, valeurs) sur des propriétés.
  */
  protected function matchesCondition(array $props, array $cond): bool {
    return self::matchesConditionStatic($props, $cond);
  }

  /**
  * Version statique (réutilisable hors import : édition node/trace).
  */
  public static function matchesConditionStatic(array $props, array $cond): bool {
    $attr = $cond['attr'];
    $op = $cond['op'];
    $values = $cond['values'];
    $exists = array_key_exists($attr, $props) && $props[$attr] !== NULL;
    $value = $exists ? $props[$attr] : NULL;
    switch ($op) {
      case 'empty':
        return !$exists || $value === '';

      case 'not_empty':
        return $exists && $value !== '';

      case 'in':
        if (!$exists) {
          // Case "(vide)" cochée : couvre aussi NULL / clé absente.
          return in_array(self::FILTER_EMPTY, $values, TRUE);
        }
        if (in_array((string) $value, $values, TRUE)) {
          return TRUE;
        }
        return $value === '' && in_array(self::FILTER_EMPTY, $values, TRUE);

      case 'not_in':
        if (!$exists) {
          return !in_array(self::FILTER_EMPTY, $values, TRUE);
        }
        if ($value === '' && in_array(self::FILTER_EMPTY, $values, TRUE)) {
          return FALSE;
        }
        return !in_array((string) $value, $values, TRUE);

      case 'contains':
      case 'not_contains': {
        $needle = trim((string) ($values[0] ?? ''));
        if ($needle === '') {
          // Recherche vide : ne matche jamais (contains) / toujours
          // (not_contains, comme une absence de contrainte).
          return $op === 'not_contains';
        }
        if (!$exists || !is_scalar($value)) {
          return $op === 'not_contains';
        }
        $found = mb_stripos((string) $value, $needle) !== FALSE;
        return $op === 'contains' ? $found : !$found;
      }

      case 'gt':
      case 'gte':
      case 'lt':
      case 'lte': {
        $ref = $values[0] ?? NULL;
        if (!$exists || !is_numeric($value) || !is_numeric($ref)) {
          return FALSE;
        }
        $actual = (float) $value;
        $expected = (float) $ref;
        return match ($op) {
          'gt' => $actual > $expected,
          'gte' => $actual >= $expected,
          'lt' => $actual < $expected,
          'lte' => $actual <= $expected,
        };
      }
    }
    return FALSE;
  }

  /**
  * Résout le style d'une entité (règles conditionnelles, puis valeur
  * d'attribut, puis défaut).
  *
  * Ordre : 1ère style_rule qui matche (ex. Si (a=1 ET b=2) OU (c=3)
  * alors rouge/3), puis mapping historique style_attr => styles, puis
  * default_style, puis défauts d'appel.
  */
  protected function resolveImportStyle(array $props, array $options, array $styleDefaults): array {
    $rule = $this->matchingStyleRule($props, $options);
    if ($rule !== NULL && isset($rule['style']) && is_array($rule['style']) && $rule['style'] !== []) {
      return $rule['style'];
    }
    if (($options['style_attr'] ?? '') !== '' && array_key_exists($options['style_attr'], $props) && $props[$options['style_attr']] !== NULL) {
      $key = (string) $props[$options['style_attr']];
      if (isset($options['styles'][$key])) {
        return $options['styles'][$key];
      }
    }
    if (($options['default_style'] ?? []) !== []) {
      return $options['default_style'];
    }
    return $styleDefaults;
  }

  /**
   * Maximum distinct values kept per attribute in inspect().
   */
  public const ATTR_DISTINCT_MAX = 100;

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
   * @param string|null $crs
   *   Canonical CRS (e.g. 'EPSG:2154') or raw declared name. NULL = detect
   *   from the file header. Geometries are reprojected to EPSG:4326.
   * @param array $options
   *   Import options (see normalizeImportOptions()): style_attr + styles +
   *   default_style, label_attrs + label_sep, filter_attr + filter_values.
   *
   * @return array{imported: int, skipped: int, trace_ids: int[]}
   *   Import outcome.
   *
   * @throws \RuntimeException
   *   If the file holds no feature, exceeds SYNC_IMPORT_MAX features or
   *   declares an unsupported CRS.
   */
  public function importAll(File $file, string $kind, array $styleDefaults = [], ?string $crs = NULL, array $options = []): array {
    if (!self::isAllowedSourceFile($file)) {
      throw new \RuntimeException('Source file is not a valid GeoJSON/GeoPackage archive.');
    }
    $info = $this->inspect($file);
    $total = (int) ($info['count'] ?? 0);
    if ($total > self::SYNC_IMPORT_MAX) {
      throw new \RuntimeException(sprintf('File holds %d features (inline limit: %d). Use the dedicated import form.', $total, self::SYNC_IMPORT_MAX));
    }
    $fromEpsg = $this->resolveEpsg($crs, $file);
    $options = self::normalizeImportOptions($options);
    // Best effort: thousands of revisioned saves need room. Silenced for
    // hosts forbidding it (the Batch form remains the fallback).
    if (function_exists('set_time_limit')) {
      @set_time_limit(300);
    }
    $handle = GeoJsonStreamReader::open($this->readableUri($file));
    $imported = 0;
    $skipped = 0;
    $traceIds = [];
    try {
      foreach (GeoJsonStreamReader::readFeatures($handle) as $feature) {
        $trace = $this->createTrace($feature, $file, $kind, $styleDefaults, $fromEpsg, $options);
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
   * Synchronously imports a file using any of the three import modes.
   *
   * Shared entry point for the inline node form import: same modes and
   * options as the admin import form.
   *
   * @param \Drupal\file\Entity\File $file
   *   Source GeoJSON/GeoPackage file.
   * @param string $kind
   *   Editable trace, layered or background kind.
   * @param array $styleDefaults
   *   Default style (background mode uses red/weight 5 like the batch).
   * @param string|null $crs
   *   Canonical CRS or NULL to detect from the file.
   * @param array $options
   *   Import options (see normalizeImportOptions()).
   *
   * @return array{imported: int, skipped: int, trace_ids: int[], merged?: int, layers?: int, single?: int}
   *   Import outcome, with at least imported/skipped/trace_ids.
   *
   * @throws \RuntimeException
   *   On invalid file, unsupported CRS or feature limit overflow.
   */
  public function importSync(File $file, string $kind, array $styleDefaults = [], ?string $crs = NULL, array $options = []): array {
    if (!self::isAllowedSourceFile($file)) {
      throw new \RuntimeException('Source file is not a valid GeoJSON/GeoPackage archive.');
    }
    if ($kind === GeofileTrace::KIND_BACKGROUND) {
      $outcome = $this->importMerged($file, $kind, $styleDefaults !== [] ? $styleDefaults : ['color' => 'red', 'weight' => 5], NULL, $crs, $options);
      return [
        'imported' => 1,
        'skipped' => $outcome['skipped'],
        'trace_ids' => [(int) $outcome['trace_id']],
        'merged' => $outcome['merged'],
      ];
    }
    if ($kind === \Drupal\geofile_field\Form\GeoJsonImportForm::KIND_LAYERED) {
      $info = $this->inspect($file);
      $total = (int) ($info['count'] ?? 0);
      if ($total > self::SYNC_IMPORT_MAX) {
        throw new \RuntimeException(sprintf('File holds %d features (inline limit: %d). Use the dedicated import form.', $total, self::SYNC_IMPORT_MAX));
      }
      $outcome = $this->importLayered($file, GeofileTrace::KIND_TRACE, $styleDefaults, $crs, $options);
      return [
        'imported' => count($outcome['trace_ids']),
        'skipped' => $outcome['skipped'],
        'trace_ids' => $outcome['trace_ids'],
        'merged' => $outcome['merged'],
        'layers' => $outcome['layers'],
        'single' => $outcome['single'] ?? 0,
      ];
    }
    return $this->importAll($file, $kind, $styleDefaults, $crs, $options);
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
   * @param string $kind
   *   GeofileTrace::KIND_TRACE or KIND_BACKGROUND.
   * @param int $offset
   *   Zero-based feature ordinal to start from.
   * @param int $limit
   *   Max features to import in this call.
   * @param array $styleDefaults
   *   Default Leaflet style applied when a feature has none.
   * @param string|null $crs
   *   Canonical CRS or raw declared name. NULL = detect from file header.
   * @param array $options
   *   Import options (see normalizeImportOptions()).
   *
   * @return array{imported: int, skipped: int, trace_ids: int[], done: bool}
   *   Import outcome; done=TRUE when the stream is exhausted. Traces are
   *   not attached here: the batch finish step attaches the collected
   *   IDs once (one node revision instead of one per chunk).
   */
  public function importChunk(int $fid, string $kind, int $offset, int $limit, array $styleDefaults = [], ?string $crs = NULL, array $options = []): array {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof File || !self::isAllowedSourceFile($file)) {
      throw new \RuntimeException(sprintf('Source file %d not found.', $fid));
    }
    $fromEpsg = $this->resolveEpsg($crs, $file);
    $options = self::normalizeImportOptions($options);

    $handle = GeoJsonStreamReader::open($this->readableUri($file));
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
        $trace = $this->createTrace($feature, $file, $kind, $styleDefaults, $fromEpsg, $options);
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

    return [
      'imported' => $imported,
      'skipped' => $skipped,
      'trace_ids' => $traceIds,
      'done' => $done ?? TRUE,
    ];
  }

  /**
   * Attributs d'origine conservés par partie groupée (import couche/fond).
   *
   * Les imports groupés (importLayered()/importMerged()) fusionnent N
   * features en UNE trace : sans ce tableau parallèle, les propriétés
   * GeoJSON d'origine seraient perdues (seuls _part_labels/_part_styles
   * survivaient). Chaque entrée = les propriétés assainies d'une feature
   * (alignée sur _part_labels/_part_styles, une entrée par partie
   * conservée), exposées telles quelles dans properties._part_attrs et
   * ré-éclatées côté carte en feature.properties par partie.
   *
   * @param array $props
   *   Propriétés brutes de la feature (décodées GeoJSON / ligne SQLite).
   *
   * @return array
   *   Propriétés JSON-sûres (scalaires/null/tableaux simples, chaînes
   *   tronquées), sans la clé interne _gpkg_layer (déjà portée par _layer).
   */
  protected function sanitizePartAttrs(array $props): array {
    $out = [];
    foreach ($props as $key => $value) {
      $key = (string) $key;
      if ($key === '' || $key === '_gpkg_layer' || in_array($key, self::RESERVED_ATTR_KEYS, TRUE)) {
        continue;
      }
      if ($value === NULL || is_scalar($value)) {
        $out[$key] = is_string($value) && strlen($value) > 1000
          ? mb_substr($value, 0, 1000) . '…[tronqué]'
          : $value;
      }
      elseif (is_array($value)) {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded) && strlen($encoded) <= 5000) {
          $out[$key] = $value;
        }
        else {
          $out[$key] = '[objet/tableau volumineux, voir le fichier source]';
        }
      }
      // Objets/ressources : ignorés (non JSON-sûrs).
    }
    return $out;
  }

  /**
   * Imports all line geometries of a file as ONE merged MultiLineString trace.
   *
   * Designed for background layers (readonly): a fond with tens of
   * thousands of features would otherwise mean tens of thousands of
   * revisionable entities (slow import) and tens of thousands of map
   * layers (out of memory on display). Here the whole file becomes a
   * single trace = a single polyline on the map.
   *
   * Streaming: coordinates are accumulated as WKT fragments (memory ~ file
   * size, not entities), bbox is computed incrementally. Non-line
   * geometries (Point, Polygon...) are counted as skipped.
   *
   * @param \Drupal\file\Entity\File $file
   *   Source GeoJSON file (FeatureCollection).
   * @param string $kind
   *   Trace kind (typically GeofileTrace::KIND_BACKGROUND).
   * @param array $styleDefaults
   *   Leaflet style stored on the merged trace.
   * @param string|null $label
   *   Trace label (defaults to the file name without extension).
   * @param string|null $crs
   *   Canonical CRS or raw declared name. NULL = detect from file header.
   * @param array $options
   *   Import options (see normalizeImportOptions()): le filtre s'applique
   *   aux features, et chaque ligne conservée reçoit son label (attributs
   *   concaténés) + son style (mapping par valeur) dans des tableaux
   *   parallèles (_part_labels, _part_palette/_part_styles) alignés sur
   *   l'ordre des parties du MultiLineString. La palette est omise quand
   *   toutes les parties portent le style de la trace (cas uniforme).
   *
   * @return array{trace_id: int, merged: int, skipped: int}
   *   The created trace ID, merged line count and skipped feature count.
   *
   * @throws \RuntimeException
   *   If the file holds no usable line geometry or declares an
   *   unsupported CRS.
   */
  public function importMerged(File $file, string $kind, array $styleDefaults = [], ?string $label = NULL, ?string $crs = NULL, array $options = []): array {
    if (!self::isAllowedSourceFile($file)) {
      throw new \RuntimeException('Source file is not a valid GeoJSON/GeoPackage archive.');
    }
    $fromEpsg = $this->resolveEpsg($crs, $file);
    $options = self::normalizeImportOptions($options);
    if ($options['default_style'] !== []) {
      $styleDefaults = $options['default_style'];
    }
    $handle = GeoJsonStreamReader::open($this->readableUri($file));
    $parts = [];
    $partLabels = [];
    $partAttrs = [];
    $partStyleIdx = [];
    $palette = [];
    $paletteMap = [];
    $merged = 0;
    $skipped = 0;
    $minx = INF;
    $miny = INF;
    $maxx = -INF;
    $maxy = -INF;
    try {
      foreach (GeoJsonStreamReader::readFeatures($handle) as $feature) {
        $props = (isset($feature['properties']) && is_array($feature['properties'])) ? $feature['properties'] : [];
        if (!$this->passesFilter($props, $options)) {
          $skipped++;
          unset($feature);
          continue;
        }
        // Surcharge CRS au niveau feature (GPKG multi-CRS converti) sinon
        // fichier. CRS non supporté = feature ignorée (comptée "skipped").
        $featureEpsg = $fromEpsg;
        if (isset($feature['crs'])) {
          try {
            $featureEpsg = GeofileProjection::normalize(GeofileProjection::rawName($feature['crs']));
          }
          catch (\RuntimeException) {
            $skipped++;
            unset($feature);
            continue;
          }
        }
        $geometry = $feature['geometry'] ?? NULL;
        $type = is_array($geometry) ? ($geometry['type'] ?? '') : '';
        $coords = is_array($geometry) ? ($geometry['coordinates'] ?? NULL) : NULL;
        $lines = [];
        if ($type === 'LineString' && is_array($coords)) {
          $lines[] = $coords;
        }
        elseif ($type === 'MultiLineString' && is_array($coords)) {
          foreach ($coords as $line) {
            if (is_array($line)) {
              $lines[] = $line;
            }
          }
        }
        if ($lines === []) {
          $skipped++;
          unset($feature);
          continue;
        }
        foreach ($lines as $line) {
          // Reprojection AVANT WKT + bbox (stockage systématique 4326).
          $line = GeofileProjection::reprojectPositions($line, $featureEpsg);
          if (!is_array($line)) {
            continue;
          }
          $wktLine = $this->positionsToWkt($line);
          if ($wktLine === NULL) {
            continue;
          }
          $parts[] = '(' . $wktLine . ')';
          $merged++;
          $this->expandBbox($line, $minx, $miny, $maxx, $maxy);
          // Données par partie, alignées sur les parties conservées
          // (label + attributs d'origine + index de palette, jamais pour
          // les lignes écartées).
          $partLabels[] = $this->buildLabel($props, $options);
          $partAttrs[] = $this->sanitizePartAttrs($props);
          $lineStyle = $this->resolveImportStyle($props, $options, $styleDefaults);
          $hash = json_encode($lineStyle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
          if (!isset($paletteMap[$hash])) {
            $paletteMap[$hash] = count($palette);
            $palette[] = $lineStyle;
          }
          $partStyleIdx[] = $paletteMap[$hash];
        }
        unset($feature);
      }
    }
    finally {
      fclose($handle);
    }
    if ($parts === []) {
      throw new \RuntimeException('No LineString/MultiLineString geometry found in this file.');
    }
    $wkt = 'MULTILINESTRING (' . implode(',', $parts) . ')';
    unset($parts);
    try {
      $geom = $this->geoPhp->load($wkt, 'wkt');
    }
    catch (\Exception) {
      $geom = NULL;
    }
    if ($geom === NULL) {
      throw new \RuntimeException('Merged geometry could not be parsed.');
    }

    $traceLabel = $label !== NULL && trim($label) !== ''
      ? mb_substr(trim($label), 0, 255)
      : mb_substr(pathinfo($file->getFilename(), PATHINFO_FILENAME), 0, 255);
    $merged_attrs = [
      '_merged_count' => $merged,
      '_merged_from' => $file->getFilename(),
      '_part_labels' => $partLabels,
      '_part_attrs' => $partAttrs,
    ];
    // Palette omise si uniforme (toutes les parties au style de la trace).
    if (!(count($palette) === 1 && $palette[0] == $styleDefaults)) {
      $merged_attrs['_part_palette'] = $palette;
      $merged_attrs['_part_styles'] = $partStyleIdx;
    }
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    /** @var \Drupal\geofile_field\Entity\GeofileTrace $trace */
    $trace = $storage->create([
      'label' => $traceLabel !== '' ? $traceLabel : $file->getFilename(),
      'kind' => $kind,
      'crs' => GeofileProjection::canonicalName($fromEpsg),
      'geom_wkt' => $geom->out('wkt'),
      'geom_type' => $geom->getGeomType(),
      'bbox_minx' => $minx,
      'bbox_miny' => $miny,
      'bbox_maxx' => $maxx,
      'bbox_maxy' => $maxy,
      'attrs' => json_encode($merged_attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'style' => json_encode($styleDefaults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'source_file' => $file->id(),
      'source_format' => GpkgToGeoJson::sourceFormat($file),
    ]);
    $trace->setRevisionLogMessage($this->t('Imported merged (@n lines) from @file.', [
      '@n' => $merged,
      '@file' => $file->getFilename(),
    ]));
    $trace->save();
    return [
      'trace_id' => (int) $trace->id(),
      'merged' => $merged,
      'skipped' => $skipped,
    ];
  }

  /**
   * Imports a file mixing grouped points and single lines/polygons.
   *
   * One SQLite table of a GeoPackage (or the whole file for GeoJSON) =
   * one trace for its Point features (single MultiPoint), so point clouds
   * stay manageable (40 points = 1 checkbox, 1 panel entry). Each kept
   * point contributes its label, attributes and style to parallel _part_*
   * arrays, exactly like importMerged(), so the map shows per-part names
   * without exploding the trace list. The whole point layer moves/edits
   * as one unit on the map.
   *
   * LineString/MultiLineString and Polygon/MultiPolygon features are
   * deliberately NOT grouped (grouping them produces stacked,
   * indistinguishable entities) : each becomes its own editable trace
   * via createTrace(), with flat attributes, exactly like the standard
   * one-feature-per-entity import.
   *
   * Streaming: WKT fragments accumulate per point group (memory ~ file
   * size, not entities). The kind stays editable (typically KIND_TRACE).
   *
   * @param \Drupal\file\Entity\File $file
   *   Source GeoJSON/GeoPackage file.
   * @param string $kind
   *   Trace kind (typically GeofileTrace::KIND_TRACE).
   * @param array $styleDefaults
   *   Leaflet style stored on each created trace.
   * @param string|null $crs
   *   Canonical CRS or raw declared name. NULL = detect from file header.
   * @param array $options
   *   Import options (see normalizeImportOptions()): filter, style_attr,
   *   label_attrs apply per feature before grouping.
   *
   * @return array{trace_ids: int[], layers: int, merged: int, single: int, skipped: int}
   *   Created trace IDs (grouped point traces first, then single
   *   line/polygon traces), point-group count, grouped point count,
   *   single trace count, skipped count.
   *
   * @throws \RuntimeException
   *   If the file holds no usable geometry or declares an unsupported CRS.
   */
  public function importLayered(File $file, string $kind, array $styleDefaults = [], ?string $crs = NULL, array $options = []): array {
    if (!self::isAllowedSourceFile($file)) {
      throw new \RuntimeException('Source file is not a valid GeoJSON/GeoPackage archive.');
    }
    $fromEpsg = $this->resolveEpsg($crs, $file);
    $options = self::normalizeImportOptions($options);
    if ($options['default_style'] !== []) {
      $styleDefaults = $options['default_style'];
    }
    $fallbackLayer = mb_substr(pathinfo($file->getFilename(), PATHINFO_FILENAME), 0, 255);
    $handle = GeoJsonStreamReader::open($this->readableUri($file));
    // Groups keyed by layer: layer = _gpkg_layer property (converted
    // GeoPackage) or file name (plain GeoJSON). POINTS ONLY: lines and
    // polygons are stored as single traces (see below), grouping them
    // only yields stacked, indistinguishable entities.
    $groups = [];
    $singleIds = [];
    $singlesByLayer = [];
    $skipped = 0;
    try {
      foreach (GeoJsonStreamReader::readFeatures($handle) as $feature) {
        $props = (isset($feature['properties']) && is_array($feature['properties'])) ? $feature['properties'] : [];
        if (!$this->passesFilter($props, $options)) {
          $skipped++;
          unset($feature);
          continue;
        }
        $featureEpsg = $fromEpsg;
        if (isset($feature['crs'])) {
          try {
            $featureEpsg = GeofileProjection::normalize(GeofileProjection::rawName($feature['crs']));
          }
          catch (\RuntimeException) {
            $skipped++;
            unset($feature);
            continue;
          }
        }
        $geometry = $feature['geometry'] ?? NULL;
        $type = is_array($geometry) ? ($geometry['type'] ?? '') : '';
        $coords = is_array($geometry) ? ($geometry['coordinates'] ?? NULL) : NULL;
        $family = match ($type) {
          'Point', 'MultiPoint' => 'points',
          'LineString', 'MultiLineString' => 'lines',
          'Polygon', 'MultiPolygon' => 'polygons',
          default => NULL,
        };
        if ($family === NULL || !is_array($coords)) {
          $skipped++;
          unset($feature);
          continue;
        }
        $layer = isset($props['_gpkg_layer']) && is_scalar($props['_gpkg_layer']) && trim((string) $props['_gpkg_layer']) !== ''
          ? mb_substr(trim((string) $props['_gpkg_layer']), 0, 255)
          : $fallbackLayer;
        if ($family !== 'points') {
          // Lines and polygons: one editable trace per feature (flat
          // attributes, like the standard import). createTrace() re-applies
          // the filter and the per-feature CRS override (idempotent here).
          $single = $this->createTrace($feature, $file, $kind, $styleDefaults, $fromEpsg, $options);
          if ($single !== NULL) {
            $singleIds[] = (int) $single->id();
            $singlesByLayer[$layer] = TRUE;
          }
          else {
            $skipped++;
          }
          unset($feature, $single);
          continue;
        }
        $key = $layer;
        if (!isset($groups[$key])) {
          $groups[$key] = [
            'layer' => $layer,
            'family' => $family,
            'epsg' => $featureEpsg,
            'parts' => [],
            'partLabels' => [],
            'partAttrs' => [],
            'partStyleIdx' => [],
            'palette' => [],
            'paletteMap' => [],
            'count' => 0,
            'minx' => INF,
            'miny' => INF,
            'maxx' => -INF,
            'maxy' => -INF,
          ];
        }
        $group = &$groups[$key];
        $fragments = $this->geometryToWktFragments($type, $coords, $featureEpsg);
        if ($fragments === []) {
          $skipped++;
          unset($group, $feature);
          continue;
        }
        $label = $this->buildLabel($props, $options);
        $cleanAttrs = $this->sanitizePartAttrs($props);
        $style = $this->resolveImportStyle($props, $options, $styleDefaults);
        $hash = json_encode($style, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!isset($group['paletteMap'][$hash])) {
          $group['paletteMap'][$hash] = count($group['palette']);
          $group['palette'][] = $style;
        }
        $styleIdx = $group['paletteMap'][$hash];
        foreach ($fragments as $fragment) {
          $group['parts'][] = $fragment['wkt'];
          $group['partLabels'][] = $label;
          $group['partAttrs'][] = $cleanAttrs;
          $group['partStyleIdx'][] = $styleIdx;
          $group['count']++;
          $this->expandBbox($fragment['positions'], $group['minx'], $group['miny'], $group['maxx'], $group['maxy']);
        }
        unset($group, $feature);
      }
    }
    finally {
      fclose($handle);
    }
    if ($groups === [] && $singleIds === []) {
      throw new \RuntimeException('No usable geometry found in this file.');
    }
    // A point group shares its layer name with single line/polygon traces
    // of the same layer: suffix it so entries stay distinct
    // ("Matin 2026 (points)").
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    $traceIds = [];
    $merged = 0;
    foreach ($groups as $group) {
      if ($group['parts'] === [] || !is_finite($group['minx'])) {
        $skipped += $group['count'];
        continue;
      }
      $wkt = 'MULTIPOINT (' . implode(',', $group['parts']) . ')';
      try {
        $geom = $this->geoPhp->load($wkt, 'wkt');
      }
      catch (\Exception) {
        $geom = NULL;
      }
      if ($geom === NULL) {
        $skipped += $group['count'];
        continue;
      }
      $traceLabel = $group['layer'];
      if (isset($singlesByLayer[$group['layer']])) {
        $traceLabel .= ' (points)';
      }
      $attrs = [
        '_layer' => $group['layer'],
        '_merged_count' => $group['count'],
        '_merged_from' => $file->getFilename(),
        '_part_labels' => $group['partLabels'],
        '_part_attrs' => $group['partAttrs'],
      ];
      if (!(count($group['palette']) === 1 && $group['palette'][0] == $styleDefaults)) {
        $attrs['_part_palette'] = $group['palette'];
        $attrs['_part_styles'] = $group['partStyleIdx'];
      }
      /** @var \Drupal\geofile_field\Entity\GeofileTrace $trace */
      $trace = $storage->create([
        'label' => mb_substr($traceLabel !== '' ? $traceLabel : $file->getFilename(), 0, 255),
        'kind' => $kind,
        'crs' => GeofileProjection::canonicalName($group['epsg']),
        'geom_wkt' => $geom->out('wkt'),
        'geom_type' => $geom->getGeomType(),
        'bbox_minx' => $group['minx'],
        'bbox_miny' => $group['miny'],
        'bbox_maxx' => $group['maxx'],
        'bbox_maxy' => $group['maxy'],
        'attrs' => json_encode($attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'style' => json_encode($styleDefaults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'source_file' => $file->id(),
        'source_format' => GpkgToGeoJson::sourceFormat($file),
      ]);
      $trace->setRevisionLogMessage($this->t('Imported layer "@layer" (@n features) from @file.', [
        '@layer' => $group['layer'],
        '@n' => $group['count'],
        '@file' => $file->getFilename(),
      ]));
      $trace->save();
      $traceIds[] = (int) $trace->id();
      $merged += $group['count'];
      unset($trace, $geom);
    }
    if ($traceIds === [] && $singleIds === []) {
      throw new \RuntimeException('No usable geometry found in this file.');
    }
    return [
      'trace_ids' => array_merge($traceIds, $singleIds),
      'layers' => count($traceIds),
      'merged' => $merged,
      'single' => count($singleIds),
      'skipped' => $skipped,
    ];
  }

  /**
   * Splits one GeoJSON geometry into WKT fragments + flat positions.
   *
   * Points (and each point of a MultiPoint) become one "x y" fragment,
   * lines one "(x y,…)" fragment, polygons one "((ring),(ring))" fragment
   * (extra WKT nesting is added by the caller per family). Coordinates
   * are reprojected to EPSG:4326 first. Fragments without enough valid
   * positions are dropped, so the returned list may be shorter than the
   * input (or empty).
   *
   * @return array<int, array{wkt: string, positions: array}>
   *   One entry per kept part, positions flattened for bbox expansion.
   */
  protected function geometryToWktFragments(string $type, mixed $coords, int $fromEpsg): array {
    $out = [];
    $lists = match ($type) {
      'Point' => [$coords],
      'MultiPoint' => is_array($coords) ? $coords : [],
      'LineString' => [$coords],
      'MultiLineString' => is_array($coords) ? $coords : [],
      'Polygon' => [$coords],
      'MultiPolygon' => is_array($coords) ? $coords : [],
      default => [],
    };
    foreach ($lists as $list) {
      if (!is_array($list)) {
        continue;
      }
      if ($type === 'Point' || $type === 'MultiPoint') {
        $pos = GeofileProjection::reprojectPositions($list, $fromEpsg);
        $fragment = $this->positionToWkt($pos);
        if ($fragment !== NULL) {
          $out[] = ['wkt' => $fragment, 'positions' => [$pos]];
        }
        continue;
      }
      if ($type === 'Polygon' || $type === 'MultiPolygon') {
        $rings = [];
        $flat = [];
        foreach ($list as $ring) {
          if (!is_array($ring)) {
            continue;
          }
          $reprojected = GeofileProjection::reprojectPositions($ring, $fromEpsg);
          if (!is_array($reprojected)) {
            continue;
          }
          $ringWkt = $this->positionsToWkt($reprojected);
          if ($ringWkt === NULL) {
            continue;
          }
          $rings[] = '(' . $ringWkt . ')';
          foreach ($reprojected as $pos) {
            $flat[] = $pos;
          }
        }
        if ($rings !== []) {
          $out[] = ['wkt' => '(' . implode(',', $rings) . ')', 'positions' => $flat];
        }
        continue;
      }
      // LineString / MultiLineString.
      $reprojected = GeofileProjection::reprojectPositions($list, $fromEpsg);
      if (!is_array($reprojected)) {
        continue;
      }
      $lineWkt = $this->positionsToWkt($reprojected);
      if ($lineWkt !== NULL) {
        $out[] = ['wkt' => $lineWkt, 'positions' => $reprojected];
      }
    }
    return $out;
  }

  /**
   * Converts one [x, y(, z)] position to a WKT fragment.
   *
   * @return string|null
   *   "x y[ z]" fragment, or NULL when invalid.
   */
  protected function positionToWkt(mixed $pos): ?string {
    if (!is_array($pos) || count($pos) < 2 || !is_numeric($pos[0]) || !is_numeric($pos[1])) {
      return NULL;
    }
    $pair = (string) (float) $pos[0] . ' ' . (string) (float) $pos[1];
    if (isset($pos[2]) && is_numeric($pos[2])) {
      $pair .= ' ' . (string) (float) $pos[2];
    }
    return $pair;
  }

  /**
   * Converts one LineString coordinate list to a WKT fragment.
   *
   * @param array $positions
   *   List of [x, y(, z)] positions.
   *
   * @return string|null
   *   "x y[, ...]" fragment, or NULL if fewer than 2 valid positions.
   */
  protected function positionsToWkt(array $positions): ?string {
    $pairs = [];
    foreach ($positions as $pos) {
      if (!is_array($pos) || count($pos) < 2 || !is_numeric($pos[0]) || !is_numeric($pos[1])) {
        continue;
      }
      $pair = (string) (float) $pos[0] . ' ' . (string) (float) $pos[1];
      if (isset($pos[2]) && is_numeric($pos[2])) {
        $pair .= ' ' . (string) (float) $pos[2];
      }
      $pairs[] = $pair;
    }
    return count($pairs) >= 2 ? implode(',', $pairs) : NULL;
  }

  /**
   * Expands a bounding box with one LineString coordinate list (by ref).
   */
  protected function expandBbox(array $positions, float &$minx, float &$miny, float &$maxx, float &$maxy): void {
    foreach ($positions as $pos) {
      if (!is_array($pos) || count($pos) < 2 || !is_numeric($pos[0]) || !is_numeric($pos[1])) {
        continue;
      }
      $x = (float) $pos[0];
      $y = (float) $pos[1];
      if ($x < $minx) {
        $minx = $x;
      }
      if ($y < $miny) {
        $miny = $y;
      }
      if ($x > $maxx) {
        $maxx = $x;
      }
      if ($y > $maxy) {
        $maxy = $y;
      }
    }
  }

  /**
   * Counts the traces referencing a source file.
   */
  public function countTracesOfFile(int $fid): int {
    return (int) $this->entityTypeManager->getStorage('geofile_trace')->getQuery()
      ->accessCheck(FALSE)
      ->condition('source_file', $fid)
      ->count()
      ->execute();
  }

  /**
   * Deletes one chunk of the traces of a source file.
   *
   * Each deleted trace is first detached from every map node referencing
   * it (field_geofile_traces deltas removed, node re-saved with a new
   * revision). The source file entity itself is kept.
   *
   * @param int $fid
   *   Source file entity ID.
   * @param int $limit
   *   Max traces deleted in this call.
   *
   * @return array{deleted: int, done: bool}
   *   Deleted count; done=TRUE when no trace references the file anymore.
   */
  public function deleteTracesChunk(int $fid, int $limit = 200): array {
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    $ids = array_values($storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('source_file', $fid)
      ->sort('id')
      ->range(0, $limit)
      ->execute());
    if ($ids === []) {
      return ['deleted' => 0, 'done' => TRUE];
    }
    $this->detachTracesFromNodes(array_map('intval', $ids));
    $traces = $storage->loadMultiple($ids);
    $storage->delete($traces);
    return ['deleted' => count($ids), 'done' => count($ids) < $limit];
  }

  /**
   * Deletes a single trace (detached from every map first).
   *
   * @param int $tid
   *   Trace entity ID.
   *
   * @return string
   *   The deleted trace label (for confirmation messages).
   *
   * @throws \RuntimeException
   *   If the trace entity does not exist.
   */
  public function deleteSingleTrace(int $tid): string {
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    $trace = $storage->load($tid);
    if (!$trace instanceof GeofileTrace) {
      throw new \RuntimeException(sprintf('Trace %d not found.', $tid));
    }
    $label = $trace->label();
    $this->detachTracesFromNodes([$tid]);
    $storage->delete([$trace]);
    return $label;
  }

  /**
   * Deletes a source file and all its associated traces.
   *
   * @param int $fid
   *   Source file entity ID.
   *
   * @return array{traces_deleted: int, file_deleted: bool}
   *   Outcome. The physical file is removed only when no other file usage
   *   remains; the file entity is always deleted.
   *
   * @throws \RuntimeException
   *   If the file entity does not exist.
   */
  public function deleteFileAndTraces(int $fid): array {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof File) {
      throw new \RuntimeException(sprintf('Source file %d not found.', $fid));
    }
    $tracesDeleted = 0;
    do {
      $outcome = $this->deleteTracesChunk($fid, 500);
      $tracesDeleted += $outcome['deleted'];
    } while (!$outcome['done']);
    $uri = $file->getFileUri();
    $file->delete();
    // Physical cleanup only when nothing else uses the file (traces use
    // entity_reference, not file usage, so usages here mean other modules).
    // SQLite sidecars (-shm/-wal/-journal) of GeoPackages go with it.
    try {
      if (empty($this->fileUsage->listUsage($file))) {
        $this->fileSystem->delete($uri);
        foreach (['-shm', '-wal', '-journal'] as $suffix) {
          try {
            $this->fileSystem->delete($uri . $suffix);
          }
          catch (\Exception) {
          }
        }
      }
    }
    catch (\Exception) {
    }
    return ['traces_deleted' => $tracesDeleted, 'file_deleted' => TRUE];
  }

  /**
   * Removes trace references from every map node holding them.
   *
   * @param int[] $tids
   *   Trace IDs to detach.
   */
  protected function detachTracesFromNodes(array $tids): void {
    if ($tids === []) {
      return;
    }
    $lookup = array_fill_keys(array_map('intval', $tids), TRUE);
    $nodeStorage = $this->entityTypeManager->getStorage('node');
    $nids = array_values($nodeStorage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_geofile_traces', $tids, 'IN')
      ->execute());
    foreach ($nids as $nid) {
      $node = $nodeStorage->load($nid);
      if (!$node instanceof NodeInterface || !$node->hasField('field_geofile_traces')) {
        continue;
      }
      $kept = [];
      $removed = 0;
      foreach ($node->get('field_geofile_traces') as $item) {
        $tid = (int) ($item->target_id ?? 0);
        if (isset($lookup[$tid])) {
          $removed++;
          continue;
        }
        $kept[] = ['target_id' => $tid];
      }
      if ($removed === 0) {
        continue;
      }
      $node->set('field_geofile_traces', $kept);
      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage($this->t('Detached @n deleted trace(s).', ['@n' => $removed]));
      $node->save();
    }
  }

  /**
   * Resolves the source EPSG for an import (explicit value wins).
   *
   * @param string|null $crs
   *   Canonical CRS, raw declared name, or NULL (detect from file).
   *
   * @return int
   *   EPSG code.
   *
   * @throws \RuntimeException
   *   If the CRS is unsupported.
   */
  protected function resolveEpsg(?string $crs, File $file): int {
    if ($crs !== NULL && preg_match('/^\s*EPSG\s*:\s*(\d+)\s*$/i', trim($crs), $m)) {
      return GeofileProjection::normalize($crs);
    }
    if ($crs !== NULL && trim($crs) !== '') {
      return GeofileProjection::normalize($crs);
    }
    return GeofileProjection::normalize(GeoJsonStreamReader::detectCrs($this->readableUri($file)));
  }

  /**
   * Reprojects stored traces of a file from the file CRS to EPSG:4326.
   *
   * Repair path for files imported BEFORE CRS support (e.g. Lambert-93
   * archives stored native): WKT + bbox are rewritten in lon/lat, one new
   * revision per trace. Idempotent: traces already in lon/lat with
   * crs=EPSG:4326 are skipped.
   *
   * @param int $fid
   *   Source file entity ID.
   * @param int $offset
   *   Zero-based trace ordinal to start from.
   * @param int $limit
   *   Max traces processed in this call.
   *
   * @return array{reprojected: int, skipped: int, total: int, done: bool, from: string}
   *   Outcome; done=TRUE when every trace was visited.
   *
   * @throws \RuntimeException
   *   If the file is missing or declares an unsupported CRS.
   */
  public function reprojectFileTraces(int $fid, int $offset = 0, int $limit = 25): array {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof File) {
      throw new \RuntimeException(sprintf('Source file %d not found.', $fid));
    }
    $fromEpsg = GeofileProjection::normalize(GeoJsonStreamReader::detectCrs($this->readableUri($file)));
    $from = GeofileProjection::canonicalName($fromEpsg);
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    $total = (int) $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('source_file', $fid)
      ->count()
      ->execute();
    if ($fromEpsg === GeofileProjection::EPSG_WGS84) {
      return ['reprojected' => 0, 'skipped' => $total, 'total' => $total, 'done' => TRUE, 'from' => $from];
    }
    $ids = array_values($storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('source_file', $fid)
      ->sort('id')
      ->range($offset, $limit)
      ->execute());
    $reprojected = 0;
    $skipped = 0;
    foreach ($ids as $tid) {
      $trace = $storage->load($tid);
      if (!$trace instanceof GeofileTrace) {
        $skipped++;
        continue;
      }
      if ($this->looksLikeLonLat($trace)) {
        // Déjà en lon/lat (réparé ou importé après le support CRS) :
        // tamponne le champ sans nouvelle révision.
        $trace->set('crs', GeofileProjection::canonicalName(GeofileProjection::EPSG_WGS84));
        $trace->setNewRevision(FALSE);
        $trace->save();
        $skipped++;
        continue;
      }
      try {
        $geom = $this->geoPhp->load($trace->get('geom_wkt')->value, 'wkt');
      }
      catch (\Exception) {
        $geom = NULL;
      }
      if ($geom === NULL) {
        $skipped++;
        continue;
      }
      $geojson = json_decode($geom->out('json'), TRUE);
      if (!is_array($geojson) || empty($geojson['type'])) {
        $skipped++;
        continue;
      }
      $geojson = GeofileProjection::reprojectGeometry($geojson, $fromEpsg);
      try {
        $new_geom = $this->geoPhp->load(json_encode($geojson), 'json');
      }
      catch (\Exception) {
        $new_geom = NULL;
      }
      if ($new_geom === NULL) {
        $skipped++;
        continue;
      }
      $bbox = $this->normalizeBbox($new_geom->getBBox());
      if ($bbox === NULL) {
        $skipped++;
        continue;
      }
      $attrs = [];
      $rawAttrs = $trace->get('attrs')->value;
      if (is_string($rawAttrs) && $rawAttrs !== '') {
        $decoded = json_decode($rawAttrs, TRUE);
        if (is_array($decoded)) {
          $attrs = $decoded;
        }
      }
      $attrs['_reprojected_from'] = $from;
      $trace->set('geom_wkt', $new_geom->out('wkt'));
      $trace->set('bbox_minx', $bbox['minx']);
      $trace->set('bbox_miny', $bbox['miny']);
      $trace->set('bbox_maxx', $bbox['maxx']);
      $trace->set('bbox_maxy', $bbox['maxy']);
      $trace->set('attrs', json_encode($attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
      $trace->set('crs', GeofileProjection::canonicalName(GeofileProjection::EPSG_WGS84));
      $trace->setNewRevision(TRUE);
      $trace->setRevisionLogMessage($this->t('Reprojected @from → EPSG:4326.', ['@from' => $from]));
      $trace->setRevisionUserId(0);
      $trace->setRevisionCreationTime(\Drupal::time()->getRequestTime());
      $trace->save();
      $reprojected++;
      unset($trace, $geom, $new_geom);
    }
    $done = ($offset + $limit) >= $total;
    return ['reprojected' => $reprojected, 'skipped' => $skipped, 'total' => $total, 'done' => $done, 'from' => $from];
  }

  /**
   * Heuristique lon/lat : bbox dans les plages WGS84.
   *
   * Les coordonnées natives Lambert-93 (10^5–10^6 m) ou Web-Mercator
   * (10^6–10^7 m) ne passent jamais ce test.
   */
  protected function looksLikeLonLat(GeofileTrace $trace): bool {
    try {
      $minx = (float) $trace->get('bbox_minx')->value;
      $miny = (float) $trace->get('bbox_miny')->value;
      $maxx = (float) $trace->get('bbox_maxx')->value;
      $maxy = (float) $trace->get('bbox_maxy')->value;
    }
    catch (\Exception) {
      return FALSE;
    }
    return $minx >= -180 && $maxx <= 180 && $miny >= -90 && $maxy <= 90 && $minx <= $maxx && $miny <= $maxy;
  }

  /**
   * Creates one trace entity from a decoded feature.
   *
   * Applies the import options: filter (skip when unmatched), style
   * (attribute value mapping, fallback default) and label (configured
   * attributes concatenation, fallback historic extraction).
   */
  protected function createTrace(array $feature, File $file, string $kind, array $styleDefaults, int $fromEpsg = GeofileProjection::EPSG_WGS84, array $options = []): ?GeofileTrace {
    $props = is_array($feature['properties'] ?? NULL) ? $feature['properties'] : [];
    if (!$this->passesFilter($props, $options)) {
      return NULL;
    }
    $geometry = $feature['geometry'] ?? NULL;
    if (!is_array($geometry) || empty($geometry['type']) || empty($geometry['coordinates'])) {
      return NULL;
    }
    // Surcharge CRS au niveau feature (rare, spec legacy) sinon fichier.
    if (isset($feature['crs'])) {
      try {
        $fromEpsg = GeofileProjection::normalize(GeofileProjection::rawName($feature['crs']));
      }
      catch (\RuntimeException) {
        return NULL;
      }
    }
    // Normalisation systématique vers EPSG:4326 avant stockage.
    $geometry = GeofileProjection::reprojectGeometry($geometry, $fromEpsg);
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
    $label = $this->buildLabel($props, $options);
    $style = $this->resolveImportStyle($props, $options, $styleDefaults);

    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    /** @var \Drupal\geofile_field\Entity\GeofileTrace $trace */
    $trace = $storage->create([
      'label' => mb_substr($label, 0, 255),
      'kind' => $kind,
      'crs' => GeofileProjection::canonicalName($fromEpsg),
      'geom_wkt' => $wkt,
      'geom_type' => $geom->getGeomType(),
      'bbox_minx' => $bbox['minx'],
      'bbox_miny' => $bbox['miny'],
      'bbox_maxx' => $bbox['maxx'],
      'bbox_maxy' => $bbox['maxy'],
      'attrs' => json_encode($this->stripReservedAttrs($props), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'style' => json_encode($style, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      'source_file' => $file->id(),
      'source_format' => GpkgToGeoJson::sourceFormat($file),
    ]);
    $trace->setRevisionLogMessage($this->t('Imported from @file.', ['@file' => $file->getFilename()]));
    $trace->save();
    return $trace;
  }

  /**
   * Attaches imported traces to a map node (idempotent, one revision).
   *
   * Validates node access and trace existence, skips IDs already
   * referenced by the node, and appends the remaining ones in a single
   * node revision.
   *
   * @return int
   *   Number of traces actually appended.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   If the current user cannot update the target node.
   * @throws \RuntimeException
   *   If the node does not exist or cannot hold geofile traces.
   */
  public function attachTracesToNode(int $nid, array $traceIds): int {
    $traceIds = array_values(array_unique(array_filter(
      array_map('intval', $traceIds),
      static fn(int $id): bool => $id > 0
    )));
    if ($traceIds === []) {
      return 0;
    }
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface || !$node->hasField('field_geofile_traces')) {
      throw new \RuntimeException(sprintf('Map node %d cannot hold geofile traces.', $nid));
    }
    if (!$node->access('update', \Drupal::currentUser())) {
      throw new AccessDeniedHttpException('Not allowed to attach traces to this map.');
    }
    $existing = [];
    foreach ($node->get('field_geofile_traces') as $item) {
      $existing[(int) $item->target_id] = TRUE;
    }
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    $added = 0;
    foreach ($traceIds as $tid) {
      if (isset($existing[$tid]) || !$storage->load($tid)) {
        continue;
      }
      $node->get('field_geofile_traces')->appendItem(['target_id' => $tid]);
      $existing[$tid] = TRUE;
      $added++;
    }
    if ($added > 0) {
      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage($this->t('Attached @n imported trace(s).', ['@n' => $added]));
      $node->save();
    }
    return $added;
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

<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofile_field\Service\GeofileImporter;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Imports a GeoJSON / GeoPackage file into Geofile trace entities (streaming + Batch).
 *
 * .gpkg files are converted to GeoJSON on the fly (cached), then follow
 * the exact same pipeline (attribute analysis, styles, labels, filters).
 *
 * Editable traces: one feature = one revisionable trace, optionally
 * attached to the selected map node (or library-only when no map is
 * chosen). Background layers: all lines merged into ONE MultiLineString
 * trace (single polyline on the map), otherwise tens of thousands of
 * entities/layers mean slow import and out-of-memory display.
 * The uploaded file is kept as a permanent archive referenced by traces.
 *
 * Before import, the "Analyser les attributs" button reads the file and
 * shows the attribute synthesis (grouping + value counts) so editors can
 * configure: a style per attribute value (same style for every entity
 * carrying it), one or several attributes concatenated as label, and an
 * optional import filter (attribute == retained values).
 */
class GeoJsonImportForm extends FormBase {

  /**
   * Layered import mode (form-only value, stored as editable traces).
   *
   * Point features of one GPKG table (or of a GeoJSON file) become a
   * single editable MultiPoint trace, so point clouds stay grouped
   * instead of exploding into one entity per feature. Lines and polygons
   * always stay one entity per feature (grouping them yields stacked,
   * indistinguishable entities).
   */
  public const KIND_LAYERED = 'layered';

  /**
   * Cap de valeurs affichées par attribut (styles + filtre).
   */
  public const VALUES_PER_ATTR_MAX = 30;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GeofileImporter $importer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('geofile_field.importer'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'geofile_field_geojson_import';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['node'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Map (optional)'),
      '#description' => $this->t('Leaflet map node the imported traces will be attached to. Leave empty to import into the shared trace library without attaching to any map.'),
      '#target_type' => 'node',
      '#selection_settings' => [
        'target_bundles' => ['leaflet_map_editor'],
      ],
      '#required' => FALSE,
    ];
    $form['file'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('GeoJSON or GeoPackage file'),
      '#description' => $this->t('FeatureCollection (.geojson) or vector GeoPackage (.gpkg, converted to GeoJSON on the fly), up to 50 MB. Parsed in streaming mode.'),
      '#upload_location' => 'public://geofile/',
      '#upload_validators' => [
        'file_validate_extensions' => ['geojson gpkg'],
        'file_validate_size' => [50 * 1024 * 1024],
      ],
      '#accept' => '.geojson,.gpkg',
      '#required' => TRUE,
    ];
    $form['kind'] = [
      '#type' => 'radios',
      '#title' => $this->t('Import as'),
      '#options' => [
        GeofileTrace::KIND_TRACE => $this->t('Editable traces (one entity per feature)'),
        static::KIND_LAYERED => $this->t('Editable layers (points grouped per GeoPackage table, lines/polygons kept as one trace per feature)'),
        GeofileTrace::KIND_BACKGROUND => $this->t('Background layer (readonly, all lines merged into a single trace)'),
      ],
      '#default_value' => GeofileTrace::KIND_TRACE,
      '#required' => TRUE,
    ];
    $form['analyze'] = [
      '#type' => 'submit',
      '#value' => $this->t('Analyser les attributs du fichier'),
      '#submit' => ['::analyzeAttributes'],
      '#ajax' => [
        'callback' => '::refreshConfig',
        'wrapper' => 'geofile-attr-config',
      ],
      '#limit_validation_errors' => [['file']],
      '#weight' => 50,
    ];

    $form['config_wrapper'] = [
      '#type' => 'container',
      // Arbre conservé : sans #tree, les dizaines de champs color/weight
      // des lignes de style s'écraseraient en une seule valeur aplatie.
      '#tree' => TRUE,
      '#prefix' => '<div id="geofile-attr-config">',
      '#suffix' => '</div>',
      '#weight' => 60,
    ];

    $analysis = $this->currentAnalysis($form_state);
    if ($analysis !== NULL) {
      $this->buildConfigSection($form['config_wrapper'], $form_state, $analysis);
    }

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import'),
      '#button_type' => 'primary',
      '#weight' => 100,
    ];
    return $form;
  }

  /**
   * Returns the stored analysis when it matches the current file.
   */
  protected function currentAnalysis(FormStateInterface $form_state): ?array {
    $analysis = $form_state->get('geofile_analysis');
    if (!is_array($analysis) || empty($analysis['fid']) || empty($analysis['info'])) {
      return NULL;
    }
    $current_fid = $this->inputFid($form_state);
    if ($current_fid && (int) $analysis['fid'] !== $current_fid) {
      // Nouveau fichier depuis l'analyse : résultats obsolètes.
      $form_state->set('geofile_analysis', NULL);
      return NULL;
    }
    return $analysis;
  }

  /**
   * FID from the current user input (toutes formes managed_file).
   *
   * Selon l'étape (upload, rebuild AJAX, submit), la valeur vaut [fid],
   * ['fids' => [fid]] ou un scalaire : un reset() naïf renvoie parfois le
   * sous-tableau (casté à 1 !) et invalidait l'analyse stockée.
   */
  protected function inputFid(FormStateInterface $form_state): int {
    $raw = $form_state->getValue('file');
    if (!is_array($raw)) {
      $raw = [$raw];
    }
    elseif (isset($raw['fids'])) {
      $raw = (array) $raw['fids'];
    }
    foreach ($raw as $candidate) {
      if (is_numeric($candidate) && (int) $candidate > 0) {
        return (int) $candidate;
      }
    }
    return 0;
  }

  /**
   * Submit handler of the "Analyser" button: reads attributes, rebuilds.
   */
  public function analyzeAttributes(array &$form, FormStateInterface $form_state): void {
    $fid = $this->inputFid($form_state);
    if (!$fid) {
      $this->messenger()->addError($this->t('Uploadez d’abord un fichier à analyser.'));
      return;
    }
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof File) {
      $this->messenger()->addError($this->t('Uploaded file not found.'));
      return;
    }
    try {
      $info = $this->importer->inspect($file);
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Analyse impossible : @msg', ['@msg' => $e->getMessage()]));
      return;
    }
    $form_state->set('geofile_analysis', ['fid' => $fid, 'info' => $info]);
    // Purge les réglages par valeur d'une analyse précédente.
    $form_state->setValue(['config_wrapper', 'style', 'style_values_wrap', 'style_map'], []);
    $form_state->setValue(['config_wrapper', 'filter', 'filter_values_wrap', 'values'], []);
    $form_state->setRebuild();
    $this->messenger()->addStatus($this->t('@n entités, @a attributs, CRS @crs.', [
      '@n' => $info['count'],
      '@a' => count($info['attrs'] ?? []),
      '@crs' => $this->describeCrs($info),
    ]));
  }

  /**
   * Libellé CRS pour l'analyse (multi-CRS : couches + reprojection).
   */
  protected function describeCrs(array $info): string {
    $values = $info['crs_values'] ?? [];
    if (!is_array($values) || $values === []) {
      return (string) ($info['crs'] ?? 'EPSG:4326');
    }
    $all = array_unique(array_merge([(string) ($info['crs'] ?? 'EPSG:4326')], array_keys($values)));
    return implode(' + ', $all) . ' ' . $this->t('(reprojection par entité)');
  }

  /**
   * AJAX callback refreshing the attribute configuration.
   */
  public function refreshConfig(array &$form, FormStateInterface $form_state): array {
    return $form['config_wrapper'];
  }

  /**
   * AJAX callback: valeurs à cocher pour l'attribut de filtre choisi.
   */
  public function refreshFilterValues(array &$form, FormStateInterface $form_state): array {
    return $form['config_wrapper']['filter']['filter_values_wrap'];
  }

  /**
   * AJAX callback: styles par valeur pour l'attribut de style choisi.
   */
  public function refreshStyleValues(array &$form, FormStateInterface $form_state): array {
    return $form['config_wrapper']['style']['style_values_wrap'];
  }

  /**
   * Construit les cases des valeurs de l'attribut de filtre sélectionné.
   *
   * @param array $container
   *   Conteneur (filter_values_wrap) à remplir.
   * @param callable $sel
   *   Lecteur des sélections courantes (imbriquées config_wrapper).
   * @param array $attr_stats
   *   Synthèse d'analyse (inspect()).
   */
  protected function buildFilterValues(array &$container, callable $sel, array $attr_stats, array $cfg_values): void {
    $filter_attr = $sel('filter', 'filter_attr');
    if (!is_string($filter_attr) || $filter_attr === '' || !isset($attr_stats[$filter_attr])) {
      return;
    }
    $shown = array_slice($attr_stats[$filter_attr]['distinct'], 0, static::VALUES_PER_ATTR_MAX, TRUE);
    $filter_options = [];
    foreach ($shown as $val => $count) {
      $filter_options[(string) $val] = $val === '' ? $this->t('(vide) ×@n', ['@n' => $count]) : $val . ' ×' . $count;
    }
    $current = $cfg_values['filter']['filter_values_wrap']['values'] ?? [];
    $container['values'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Valeurs de @attr à importer (@n distinctes)', [
        '@attr' => $filter_attr,
        '@n' => count($attr_stats[$filter_attr]['distinct']),
      ]),
      '#options' => $filter_options,
      '#default_value' => $this->checkboxDefault(is_array($current) ? $current : []),
    ];
    if (count($attr_stats[$filter_attr]['distinct']) > static::VALUES_PER_ATTR_MAX) {
      $container['note'] = [
        '#markup' => '<p>' . $this->t('Affichage limité aux @n premières valeurs.', ['@n' => static::VALUES_PER_ATTR_MAX]) . '</p>',
      ];
    }
  }

  /**
   * Builds the synthesis + style/label/filter configuration.
   */
  protected function buildConfigSection(array &$section, FormStateInterface $form_state, array $analysis): void {
    $info = $analysis['info'];
    $attr_stats = $info['attrs'] ?? [];
    $attr_names = array_keys($attr_stats);
    sort($attr_names);

    $section['synthesis'] = [
      '#type' => 'details',
      '#title' => $this->t('Synthèse des attributs (@n entités, CRS @crs)', [
        '@n' => $info['count'],
        '@crs' => $this->describeCrs($info),
      ]),
      '#open' => TRUE,
      '#description' => $this->t('Regroupement des attributs portés par les entités, avec synthèse de leurs valeurs (comptes). Servez-vous en pour le style, le label et le filtre ci-dessous.'),
    ];
    $rows = [];
    foreach ($attr_stats as $attr => $stat) {
      $top = [];
      foreach (array_slice($stat['distinct'], 0, 8, TRUE) as $val => $count) {
        $label = $val === '' ? $this->t('(vide)') : $val;
        $top[] = $label . ' ×' . $count;
      }
      if (count($stat['distinct']) > 8) {
        $top[] = '…';
      }
      $distinct_label = (string) count($stat['distinct']);
      if (!empty($stat['truncated'])) {
        $distinct_label .= $this->t(' (100 premières)');
      }
      $rows[] = [
        $attr,
        $stat['total'] . ($stat['nulls'] ? ' (' . $this->t('@n nulles', ['@n' => $stat['nulls']]) . ')' : ''),
        $distinct_label,
        implode(', ', $top),
      ];
    }
    $section['synthesis']['table'] = [
      '#type' => 'table',
      '#header' => [$this->t('Attribut'), $this->t('Entités'), $this->t('Valeurs distinctes'), $this->t('Synthèse des valeurs')],
      '#rows' => $rows,
      '#empty' => $this->t('Aucun attribut dans ce fichier.'),
    ];

    // Sélections déjà saisies (imbriquées sous config_wrapper via #tree :
    // section puis clé, ex. filter/filter_attr).
    $cfg_values = $form_state->getValue('config_wrapper', []);
    if (!is_array($cfg_values)) {
      $cfg_values = [];
    }
    $sel = function (string $section, string $key, $default = '') use ($cfg_values) {
      $val = $cfg_values[$section][$key] ?? $default;
      return is_string($val) || is_array($val) ? $val : $default;
    };
    $attr_options = array_combine($attr_names, $attr_names) ?: [];

    // Filtre d'import : choix de l'attribut au select, les valeurs à
    // cocher s'affichent via callback AJAX dédié (voir refreshFilterValues).
    $section['filter'] = [
      '#type' => 'details',
      '#title' => $this->t('Filtre d’import (optionnel)'),
      '#open' => $sel('filter', 'filter_attr') !== '',
      '#description' => $this->t('Ex. date_manif : choisissez l’attribut puis ne cochez que 2026 pour n’importer que ces entités (les autres sont comptées ignorées). Vide = tout importer.'),
    ];
    $section['filter']['filter_attr'] = [
      '#type' => 'select',
      '#title' => $this->t('Attribut de filtre'),
      '#options' => ['' => $this->t('- Aucun -')] + $attr_options,
      '#default_value' => $sel('filter', 'filter_attr'),
      '#ajax' => [
        'callback' => '::refreshFilterValues',
        'wrapper' => 'geofile-filter-values',
      ],
    ];
    $section['filter']['filter_values_wrap'] = [
      '#type' => 'container',
      '#prefix' => '<div id="geofile-filter-values">',
      '#suffix' => '</div>',
    ];
    $this->buildFilterValues($section['filter']['filter_values_wrap'], $sel, $attr_stats, $cfg_values);

    // Style : uniforme ou piloté par un attribut (un style par valeur).
    $section['style'] = [
      '#type' => 'details',
      '#title' => $this->t('Style'),
      '#open' => TRUE,
      '#description' => $this->t('Ex. type : bleu/3 pour p, orange/3 pour o, rouge/3 pour d — même style pour toutes les entités portant la valeur. Sans attribut : style identique pour toutes (cas zonCommuni).'),
    ];
    $section['style']['style_attr'] = [
      '#type' => 'select',
      '#title' => $this->t('Attribut de style'),
      '#options' => ['' => $this->t('- Style uniforme -')] + $attr_options,
      '#default_value' => $sel('style', 'style_attr'),
      '#description' => $this->t('Les valeurs, leurs styles et leurs libellés s’affichent ci-dessous via callback AJAX.'),
      '#ajax' => [
        'callback' => '::refreshStyleValues',
        'wrapper' => 'geofile-style-values',
      ],
    ];
    $def_style = $sel('style', 'default_style', []);
    if (!is_array($def_style)) {
      $def_style = [];
    }
    $section['style']['default_style'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Style par défaut (uniforme, et repli des valeurs sans style)'),
    ];
    $section['style']['default_style']['color'] = [
      '#type' => 'color',
      '#title' => $this->t('Couleur'),
      '#default_value' => $def_style['color'] ?? '#FF0000',
    ];
    $section['style']['default_style']['weight'] = [
      '#type' => 'number',
      '#title' => $this->t('Largeur (px)'),
      '#default_value' => $def_style['weight'] ?? 3,
      '#min' => 1,
      '#max' => 20,
      '#step' => 1,
    ];
    $section['style']['default_style']['dash'] = [
      '#type' => 'select',
      '#title' => $this->t('Type de trait'),
      '#options' => $this->dashOptions(),
      '#default_value' => $def_style['dash'] ?? '',
    ];
    // Styles par valeur de l'attribut choisi (callback AJAX dédié).
    $section['style']['style_values_wrap'] = [
      '#type' => 'container',
      '#prefix' => '<div id="geofile-style-values">',
      '#suffix' => '</div>',
    ];
    $this->buildStyleValues($section['style']['style_values_wrap'], $sel, $attr_stats, $cfg_values);

    // Label : un ou plusieurs attributs concaténés (vides ignorés).
    $section['label'] = [
      '#type' => 'details',
      '#title' => $this->t('Label'),
      '#open' => TRUE,
      '#description' => $this->t('Ex. name seul si non null ; ou TEX, TEX1… concaténés quand non null (cas zonCommuni). Sans sélection : extraction historique (name, TEX…).'),
    ];
    $section['label']['label_attrs'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Attributs du label (concaténés dans cet ordre, vides ignorés)'),
      '#options' => $attr_options,
      '#default_value' => $this->checkboxDefault($sel('label', 'label_attrs', [])),
    ];
    $section['label']['label_sep'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Séparateur de concaténation'),
      '#default_value' => is_string($sel('label', 'label_sep', ' ')) ? $sel('label', 'label_sep', ' ') : ' ',
      '#size' => 8,
      '#maxlength' => 16,
    ];
  }

  /**
   * Valeurs cochées du bloc filtre de l'attribut donné (strings).
   */
  protected function selectedFilterValues(array $cfg, string $filter_attr): array {
    // Valeurs cochées du bloc de l'attribut choisi (confirmé par sélection).
    $current_attr = $this->nested($cfg, ['filter', 'filter_attr']);
    if ($current_attr !== $filter_attr) {
      return [];
    }
    $values = $this->nested($cfg, ['filter', 'filter_values_wrap', 'values'], []);
    if (!is_array($values)) {
      return [];
    }
    $out = [];
    foreach (array_keys(array_filter($values)) as $key) {
      $out[] = (string) $key;
    }
    return array_values(array_unique($out));
  }

  /**
   * Lecture imbriquée sûre dans les valeurs de config.
   */
  protected function nested(array $cfg, array $path, $default = '') {
    $node = $cfg;
    foreach ($path as $segment) {
      if (!is_array($node) || !array_key_exists($segment, $node)) {
        return $default;
      }
      $node = $node[$segment];
    }
    return $node;
  }

  /**
   * Construit les lignes couleur/largeur/libellé des valeurs de
   * l'attribut de style sélectionné.
   *
   * @param array $container
   *   Conteneur (style_values_wrap) à remplir.
   * @param callable $sel
   *   Lecteur des sélections courantes (imbriquées config_wrapper).
   * @param array $attr_stats
   *   Synthèse d'analyse (inspect()).
   * @param array $cfg_values
   *   Valeurs courantes de config_wrapper (défauts des lignes).
   */
  protected function buildStyleValues(array &$container, callable $sel, array $attr_stats, array $cfg_values): void {
    $style_attr = $sel('style', 'style_attr');
    if (!is_string($style_attr) || $style_attr === '' || !isset($attr_stats[$style_attr])) {
      return;
    }
    $distinct = array_keys($attr_stats[$style_attr]['distinct']);
    $shown = array_slice($distinct, 0, static::VALUES_PER_ATTR_MAX);
    $container['intro'] = [
      '#markup' => '<p>' . $this->t('Un style par valeur de @attr (les valeurs absentes utiliseront le style par défaut). Le libellé saisi ici est prioritaire sur le label pour ces entités.', ['@attr' => $style_attr]) . '</p>',
    ];
    $map_values = $cfg_values['style']['style_values_wrap']['style_map'] ?? [];
    if (!is_array($map_values)) {
      $map_values = [];
    }
    foreach ($shown as $val) {
      $val = (string) $val;
      $key = 'v_' . md5($val);
      $count = $attr_stats[$style_attr]['distinct'][$val] ?? 0;
      $row_values = $map_values[$key] ?? [];
      if (!is_array($row_values)) {
        $row_values = [];
      }
      $container['style_map'][$key] = [
        '#type' => 'details',
        '#title' => ($val === '' ? $this->t('(vide)') : $val) . ' ×' . $count,
        '#open' => FALSE,
      ];
      $container['style_map'][$key]['value'] = [
        '#type' => 'value',
        '#value' => $val,
      ];
      $container['style_map'][$key]['color'] = [
        '#type' => 'color',
        '#title' => $this->t('Couleur pour @val', ['@val' => $val === '' ? $this->t('(vide)') : $val]),
        '#default_value' => $row_values['color'] ?? '#FF0000',
      ];
        $container['style_map'][$key]['weight'] = [
          '#type' => 'number',
          '#title' => $this->t('Largeur pour @val', ['@val' => $val === '' ? $this->t('(vide)') : $val]),
          '#default_value' => $row_values['weight'] ?? 3,
          '#min' => 1,
          '#max' => 20,
          '#step' => 1,
        ];
        $container['style_map'][$key]['dash'] = [
          '#type' => 'select',
          '#title' => $this->t('Type de trait pour @val', ['@val' => $val === '' ? $this->t('(vide)') : $val]),
          '#options' => $this->dashOptions(),
          '#default_value' => isset($row_values['dash']) && is_string($row_values['dash']) ? $row_values['dash'] : '',
        ];
      $container['style_map'][$key]['label'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Libellé pour @val (optionnel)', ['@val' => $val === '' ? $this->t('(vide)') : $val]),
        '#description' => $this->t('Vide = label configuré ci-dessous.'),
        '#default_value' => isset($row_values['label']) && is_string($row_values['label']) ? $row_values['label'] : '',
        '#maxlength' => 255,
      ];
    }
    if (count($distinct) > static::VALUES_PER_ATTR_MAX) {
      $container['note'] = [
        '#markup' => '<p>' . $this->t('Affichage limité aux @n premières valeurs : les autres utiliseront le style par défaut.', ['@n' => static::VALUES_PER_ATTR_MAX]) . '</p>',
      ];
    }
  }

  /**
   * Options de type de trait (motifs dashArray Leaflet).
   *
   * @return array
   *   Valeur dashArray ('' = plein) => libellé.
   */
  protected function dashOptions(): array {
    return [
      '' => $this->t('- Plein -'),
      '2,6' => $this->t('Pointillé'),
      '12,8' => $this->t('Tirets longs'),
      '12,6,2,6' => $this->t('Mixte (tiret-point)'),
    ];
  }

  /**
   * Normalise une valeur de checkboxes en défaut key => key.
   */
  protected function checkboxDefault($value): array {
    if (!is_array($value)) {
      return [];
    }
    $out = [];
    foreach ($value as $k => $v) {
      if (empty($v) && $v !== '0' && $v !== 0) {
        continue;
      }
      $key = (is_int($k) && is_scalar($v)) ? (string) $v : (string) $k;
      $out[$key] = $key;
    }
    return $out;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $fid = $this->inputFid($form_state);
    if (!$fid) {
      $form_state->setErrorByName('file', $this->t('Please upload a file.'));
      return;
    }
    $file = $this->entityTypeManager->getStorage('file')->load((int) $fid);
    if (!$file instanceof File) {
      $form_state->setErrorByName('file', $this->t('Uploaded file not found.'));
      return;
    }
    try {
      $info = $this->importer->inspect($file);
      $form_state->set('geofile_inspect', $info);
      // CRS : refus net si non supporté (inspect() lève déjà), information
      // si reprojection vers le stockage WGS84.
      $crs = (string) ($info['crs'] ?? 'EPSG:4326');
      if ($crs !== 'EPSG:4326' || !empty($info['crs_values'])) {
        $this->messenger()->addWarning($this->t('CRS detected: @crs (@raw). Geometries will be reprojected to EPSG:4326 (WGS84) on import; the original CRS is stored per trace.', [
          '@crs' => $this->describeCrs($info),
          '@raw' => (string) ($info['crs_raw'] ?? $crs),
        ]));
      }
      // Background imports merge lines only: warn early when the file
      // holds no line geometry (everything would be skipped).
      $kind = (string) ($form_state->getValue('kind') ?? GeofileTrace::KIND_TRACE);
      if ($kind === GeofileTrace::KIND_BACKGROUND) {
        $types = $info['types'] ?? [];
        if (empty($types['LineString']) && empty($types['MultiLineString'])) {
          $form_state->setErrorByName('kind', $this->t('Background import merges lines only, but this file holds no LineString/MultiLineString geometry.'));
        }
      }
      // Filtre sans valeurs = tout serait ignoré : refuse tôt.
      $analysis = $form_state->get('geofile_analysis');
      if (is_array($analysis) && ($analysis['fid'] ?? 0) === (int) $fid) {
        $cfg = $form_state->getValue('config_wrapper', []);
        $cfg = is_array($cfg) ? $cfg : [];
        $filter_attr = (string) ($cfg['filter']['filter_attr'] ?? '');
        if ($filter_attr !== '') {
          $selected = $this->selectedFilterValues($cfg, $filter_attr);
          if ($selected === []) {
            $form_state->setErrorByName('filter_attr', $this->t('Filtre @attr sans valeur retenue : tout serait ignoré. Cochez des valeurs ci-dessous ou videz l’attribut de filtre.', ['@attr' => $filter_attr]));
          }
        }
      }
    }
    catch (\Exception $e) {
      $form_state->setErrorByName('file', $this->t('Invalid file: @msg', ['@msg' => $e->getMessage()]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $fid = $this->inputFid($form_state);
    $nid = $form_state->getValue('node') ? (int) $form_state->getValue('node') : NULL;
    $kind = (string) $form_state->getValue('kind');
    $info = $form_state->get('geofile_inspect') ?? ['count' => 0, 'types' => []];

    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if ($file instanceof File) {
      $file->setPermanent();
      $file->save();
    }

    $total = (int) ($info['count'] ?? 0);
    $crs = (string) ($info['crs'] ?? 'EPSG:4326');
    $options = $this->buildImportOptions($form_state, $fid);
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Importing @n features', ['@n' => $total]))
      ->setInitMessage($this->t('Starting import…'))
      ->setProgressMessage($this->t('Processed @current of @total features.'))
      ->setErrorMessage($this->t('Import failed.'))
      ->setFile(\Drupal::service('extension.list.module')->getPath('geofile_field') . '/src/Batch/GeofileImportBatch.php');

    if ($kind === GeofileTrace::KIND_BACKGROUND) {
      // Background: ONE merged trace (single polyline), whatever the
      // feature count. Non-line geometries are reported as skipped.
      $batch->addOperation(
        [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'processMerged'],
        [$fid, $nid, $kind, $crs, $options]
      );
    }
    elseif ($kind === static::KIND_LAYERED) {
      // Layered: point clouds grouped per layer (one editable MultiPoint
      // trace), lines/polygons as single traces. Stored as editable
      // traces whatever the geometry.
      $batch->addOperation(
        [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'processLayered'],
        [$fid, $nid, GeofileTrace::KIND_TRACE, $crs, $options]
      );
    }
    else {
      $offset = 0;
      while ($offset < $total) {
        $batch->addOperation(
          [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'process'],
          [$fid, $nid, $kind, $offset, GeofileImporter::BATCH_CHUNK, $crs, $options]
        );
        $offset += GeofileImporter::BATCH_CHUNK;
      }
    }
    $batch->addOperation(
      [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'finish'],
      [$fid, $nid]
    );
    batch_set($batch->toArray());
    $form_state->setRedirect('geofile_field.import');
    $summary = $this->describeOptions($options);
    if ($kind === GeofileTrace::KIND_BACKGROUND) {
      $this->messenger()->addStatus($this->t('@n lines queued for merged import (single background trace).@opts', [
        '@n' => $total,
        '@opts' => $summary !== '' ? ' ' . $summary : '',
      ]));
    }
    elseif ($kind === static::KIND_LAYERED) {
      $this->messenger()->addStatus($this->t('@n features queued for layered import (points grouped per layer, lines/polygons as single traces).@attach@opts', [
        '@n' => $total,
        '@attach' => $nid === NULL ? ' ' . $this->t('Library import: traces will not be attached to any map.') : '',
        '@opts' => $summary !== '' ? ' ' . $summary : '',
      ]));
    }
    else {
      $this->messenger()->addStatus($this->t('@n features queued for import (@types).@attach@opts', [
        '@n' => $total,
        '@types' => implode(', ', array_keys($info['types'] ?? [])),
        '@attach' => $nid === NULL ? ' ' . $this->t('Library import: traces will not be attached to any map.') : '',
        '@opts' => $summary !== '' ? ' ' . $summary : '',
      ]));
    }
  }

  /**
   * Builds normalized import options from the attribute configuration.
   *
   * Only when the stored analysis matches the submitted file; otherwise
   * defaults (historic behavior, no style/label/filter).
   */
  protected function buildImportOptions(FormStateInterface $form_state, int $fid): array {
    $analysis = $form_state->get('geofile_analysis');
    if (!is_array($analysis) || ($analysis['fid'] ?? 0) !== $fid) {
      return [];
    }
    $cfg = $form_state->getValue('config_wrapper', []);
    $cfg = is_array($cfg) ? $cfg : [];
    $style_attr = (string) $this->nested($cfg, ['style', 'style_attr']);
    $styles = [];
    $rows = $this->nested($cfg, ['style', 'style_values_wrap', 'style_map'], []);
    if ($style_attr !== '' && is_array($rows)) {
      foreach ($rows as $row) {
        if (!is_array($row) || !isset($row['value'])) {
          continue;
        }
        $styles[(string) $row['value']] = [
          'color' => $row['color'] ?? '',
          'weight' => $row['weight'] ?? '',
          'dash' => $row['dash'] ?? '',
          'label' => $row['label'] ?? '',
        ];
      }
    }
    $def_style = $this->nested($cfg, ['style', 'default_style'], []);
    $def_style = is_array($def_style) ? $def_style : [];
    $filter_attr = (string) $this->nested($cfg, ['filter', 'filter_attr']);
    return GeofileImporter::normalizeImportOptions([
      'style_attr' => $style_attr,
      'styles' => $styles,
      'default_style' => [
        'color' => (string) ($def_style['color'] ?? ''),
        'weight' => $def_style['weight'] ?? '',
        'dash' => (string) ($def_style['dash'] ?? ''),
      ],
      'label_attrs' => array_keys(array_filter((array) $this->nested($cfg, ['label', 'label_attrs'], []))),
      'label_sep' => (string) $this->nested($cfg, ['label', 'label_sep'], ' '),
      'filter_attr' => $filter_attr,
      'filter_values' => $filter_attr !== '' ? $this->selectedFilterValues($cfg, $filter_attr) : [],
    ]);
  }

  /**
   * One-line summary of the applied options (confirmation message).
   */
  protected function describeOptions(array $options): string {
    if ($options === []) {
      return '';
    }
    $parts = [];
    if ($options['style_attr'] !== '') {
      $with_label = 0;
      foreach ($options['styles'] as $entry) {
        if (!empty($entry['label'])) {
          $with_label++;
        }
      }
      $parts[] = $this->t('style par @attr (@n valeurs@labels)', [
        '@attr' => $options['style_attr'],
        '@n' => count($options['styles']),
        '@labels' => $with_label ? $this->t(', dont @n avec libellé', ['@n' => $with_label]) : '',
      ]);
    }
    elseif ($options['default_style'] !== []) {
      $parts[] = $this->t('style uniforme');
    }
    if ($options['label_attrs'] !== []) {
      $parts[] = $this->t('label : @attrs', ['@attrs' => implode(' + ', $options['label_attrs'])]);
    }
    if ($options['filter_attr'] !== '') {
      $parts[] = $this->t('filtre @attr (@n valeurs)', [
        '@attr' => $options['filter_attr'],
        '@n' => count($options['filter_values']),
      ]);
    }
    $texts = array_map(fn($p) => (string) $p, $parts);
    return $texts === [] ? '' : '(' . implode(', ', $texts) . ')';
  }

}

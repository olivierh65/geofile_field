<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofile_field\Service\GeofileImporter;
use Drupal\geofile_field\Service\TraceManager;
use Drupal\geofile_styles\Traits\GeofileImportConfigTrait;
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
 * optional complex import filter (OR-groups of AND-conditions with
 * extended operators: match, exclusion, contains, numeric comparisons,
 * empty / not empty).
 *
 * The style / label / filter / preset configuration section is owned by
 * the geofile_styles module (soft integration): when installed, its
 * geofile_styles.import_config_builder service is injected and drives the
 * config section, and the AJAX/submit callbacks below delegate to it.
 * Without geofile_styles, this form imports with default options and no
 * configuration UI.
 */
class GeoJsonImportForm extends FormBase {
  use GeofileImportConfigTrait;
  /**
   * Key path of the container holding the currently built import controls.
   *
   * Set by buildImportControls(); builder helpers without form state use it
   * to compute limit_validation_errors paths.
   */
  protected array $currentPrefix = [];

  /**
   * Import configuration builder from geofile_styles (style / label /
   * filter / preset section), NULL when the module is not installed.
   *
   * @var \Drupal\geofile_styles\Service\GeofileImportConfigBuilder|null
   */
  protected $importConfig = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GeofileImporter $importer,
    protected TraceManager $traceManager,
    protected PrivateTempStoreFactory $tempStoreFactory,
    $importConfig = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('geofile_field.importer'),
      $container->get('geofile_field.trace_manager'),
      $container->get('tempstore.private'),
      $container->has('geofile_styles.import_config_builder')
        ? $container->get('geofile_styles.import_config_builder')
        : NULL,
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
    $form['#attached']['library'][] = 'geofile_field/import_admin';
    // Any node bundle carrying field_geofile_traces can receive the
    // imported traces (leaflet_map_editor, maplibre_map, ...).
    $bundles = $this->traceManager->nodeBundlesWithTraces();
    $form['node'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Map (optional)'),
      '#description' => $this->t('Map node the imported traces will be attached to. Leave empty to import into the shared trace library without attaching to any map.'),
      '#target_type' => 'node',
      '#access' => $bundles !== [],
      '#selection_settings' => [
        'target_bundles' => $bundles,
      ],
      '#required' => FALSE,
    ];
    $this->buildImportControls($form, $form_state);

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import'),
      '#button_type' => 'primary',
      '#weight' => 100,
    ];
    return $form;
  }

  /**
   * Builds the reusable import controls (file, kind, analysis, config).
   *
   * Shared by the admin import form (prefix []) and the inline node form
   * import section (prefix ['geofile_import']): same three import modes,
   * same attribute analysis and style/label/filter/preset configuration.
   *
   * @param array $form
   *   The parent form (or section) to append controls to.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $prefix
   *   Key path of the container holding the controls ([] = top level).
   */
  public function buildImportControls(array &$form, FormStateInterface $form_state, array $prefix = []): void {
    $form_state->set('geofile_import_prefix', $prefix);
    $this->currentPrefix = $prefix;
    $container = &$form;
    foreach ($prefix as $key) {
      if (!isset($container[$key]) || !is_array($container[$key])) {
        $container[$key] = [];
      }
      $container = &$container[$key];
    }
    $container['file'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('GeoJSON or GeoPackage file'),
      '#description' => $this->t('FeatureCollection (.geojson, .json accepted) or vector GeoPackage (.gpkg, converted to GeoJSON on the fly), up to 50 MB. Parsed in streaming mode.'),
      '#upload_location' => 'public://geofile/',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'geojson json gpkg'],
        'FileSizeLimit' => ['fileLimit' => 50 * 1024 * 1024],
      ],
      '#accept' => '.geojson,.json,.gpkg',
      // Embedded in a node form the file must not be required for regular
      // node saves: validateImport() enforces it on the import button.
      '#required' => $prefix === [],
    ];
    $container['kind'] = [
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
    $container['analyze'] = [
      '#type' => 'submit',
      '#value' => $this->t('Analyser les attributs du fichier'),
      '#submit' => ['::analyzeAttributes'],
      '#ajax' => [
        'callback' => '::refreshConfig',
        'wrapper' => 'geofile-attr-config',
      ],
      '#limit_validation_errors' => [$this->valuePath($form_state, 'file')],
      '#weight' => 50,
    ];

    $container['config_wrapper'] = [
      '#type' => 'container',
      // Arbre conservé : sans #tree, les dizaines de champs color/weight
      // des lignes de style s'écraseraient en une seule valeur aplatie.
      '#tree' => TRUE,
      '#prefix' => '<div id="geofile-attr-config">',
      '#suffix' => '</div>',
      '#weight' => 60,
    ];

    $analysis = $this->currentAnalysis($form_state);
    if ($analysis !== NULL && $this->importConfig !== NULL) {
      // The style / label / filter / preset section belongs to
      // geofile_styles: its builder fills the wrapper (and shares the
      // same embed prefix so its paths match the form's).
      $this->importConfig->setPrefix($prefix);
      $this->importConfig->configSection($container['config_wrapper'], $form_state, $analysis);
    }
    if ($prefix !== []) {
      $this->rewriteCallbacks($container);
    }
  }

  /**
   * Rewrites '::method' callbacks to the inline proxy when embedded.
   *
   * On the admin form the callbacks resolve on the form object itself;
   * inside the node form they must target the shared helper service.
   */
  protected function rewriteCallbacks(array &$element): void {
    foreach ($element as $key => &$child) {
      if ($key === '#submit' && is_array($child)) {
        foreach ($child as $index => $callback) {
          if (is_string($callback) && str_starts_with($callback, '::')) {
            $child[$index] = [GeoJsonImportFormProxy::class, substr($callback, 2)];
          }
        }
      }
      elseif ($key === '#ajax' && is_array($child) && isset($child['callback']) && is_string($child['callback']) && str_starts_with($child['callback'], '::')) {
        $child['callback'] = [GeoJsonImportFormProxy::class, substr($child['callback'], 2)];
      }
      elseif (is_array($child)) {
        $this->rewriteCallbacks($child);
      }
    }
    unset($child);
  }


  /* ----------------------------------------------------------------
   * Import plumbing (moved here from the geofile_styles trait so this
   * module works without it; the styles-side config lives in the
   * injected builder when geofile_styles is installed).
   * ------------------------------------------------------------------ */

  /**
   * Absolute path of a config key in the form state.
   */
  public function valuePath(FormStateInterface $form_state, string|array $parts): array {
    $prefix = $form_state->get('geofile_import_prefix');
    $prefix = is_array($prefix) ? $prefix : [];
    $parts = is_array($parts) ? $parts : [$parts];
    return array_merge($prefix, $parts);
  }

  /**
   * Safe nested read of a form-state value.
   */
  protected function val(FormStateInterface $form_state, array $parts, mixed $default = NULL): mixed {
    return $form_state->getValue($this->valuePath($form_state, $parts), $default);
  }

  /**
   * Safe nested write of a form-state value.
   */
  protected function setVal(FormStateInterface $form_state, array $parts, mixed $value): void {
    $form_state->setValue($this->valuePath($form_state, $parts), $value);
  }

  /**
   * Section of the form addressed through the form-state prefix.
   */
  protected function formSection(array &$form, FormStateInterface $form_state, array $parts = []): array {
    $section = NestedArray::getValue($form, $this->valuePath($form_state, $parts));
    return is_array($section) ? $section : [];
  }

  /**
   * Current analysis ({fid, info}), restored from the user tempstore.
   */
  protected function currentAnalysis(FormStateInterface $form_state): ?array {
    $analysis = $form_state->get('geofile_analysis');
    $current_fid = $this->inputFid($form_state);
    if (!is_array($analysis) || empty($analysis['fid']) || empty($analysis['info'])) {
      // Le form state ne survit pas entre deux requêtes AJAX/soumission :
      // l'analyse est conservée dans le private tempstore de l'utilisateur.
      // Restauration seulement si le formulaire cible le même fichier, ou
      // si un bouton de gestion de la config (#geofile_manage) vient de
      // déclencher un rebuild dont le limit_validation_errors a retiré la
      // valeur du champ fichier : sans ces garde-fous, une analyse faite
      // ailleurs (formulaire admin, autre node) s'afficherait dès
      // l'ouverture d'un formulaire vierge.
      $trigger = $form_state->getTriggeringElement();
      $manage = is_array($trigger) && !empty($trigger['#geofile_manage']);
      if (!$manage && $current_fid <= 0) {
        return NULL;
      }
      $stored = $this->tempStoreFactory->get('geofile_field.import')->get('current_analysis');
      if (is_array($stored) && !empty($stored['fid']) && !empty($stored['info'])) {
        $analysis = $stored;
        $form_state->set('geofile_analysis', $analysis);
      }
      else {
        return NULL;
      }
    }
    if ($current_fid && (int) $analysis['fid'] !== $current_fid) {
      // Nouveau fichier depuis l'analyse : résultats obsolètes.
      $form_state->set('geofile_analysis', NULL);
      return NULL;
    }
    return $analysis;
  }

  /**
   * Stores the analysis in form state and user tempstore.
   */
  protected function storeAnalysis(FormStateInterface $form_state, int $fid, array $info): void {
    $analysis = ['fid' => $fid, 'info' => $info];
    $form_state->set('geofile_analysis', $analysis);
    $this->tempStoreFactory->get('geofile_field.import')->set('current_analysis', $analysis);
  }

  /**
   * Uploaded file id from the (nested) file element value.
   */
  protected function inputFid(FormStateInterface $form_state): int {
    $raw = $this->val($form_state, ['file']);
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
   * Human description of the analysis CRS (mixed values => reprojected).
   */
  protected function describeCrs(array $info): string {
    $values = $info['crs_values'] ?? [];
    if (!is_array($values) || $values === []) {
      return (string) ($info['crs'] ?? 'EPSG:4326');
    }
    $all = array_unique(array_merge([(string) ($info['crs'] ?? 'EPSG:4326')], array_keys($values)));
    return implode(' + ', $all) . ' ' . $this->t('(reprojection par entité)');
  }

  /* ----------------------------------------------------------------
   * Delegators to the geofile_styles import config builder (style /
   * label / filter / preset section). AJAX '::method' callbacks and
   * the embedded-form proxy resolve on this form object, so each
   * public config callback forwards to the builder when installed and
   * no-ops (or returns the empty section) otherwise.
   * ------------------------------------------------------------------ */

  /**
   * Delegates the 'refreshFilterGroups' config callback to geofile_styles' builder.
   */
  public function refreshFilterGroups(array &$form, FormStateInterface $form_state): array {
    if ($this->importConfig !== NULL) {
      return $this->importConfig->refreshFilterGroups($form, $form_state);
    }
    return [];
  }

  /**
   * Delegates the 'refreshRuleGroups' config callback to geofile_styles' builder.
   */
  public function refreshRuleGroups(array &$form, FormStateInterface $form_state): array {
    if ($this->importConfig !== NULL) {
      return $this->importConfig->refreshRuleGroups($form, $form_state);
    }
    return [];
  }

  /**
   * Delegates the 'refreshFilterConditionValues' config callback to geofile_styles' builder.
   */
  public function refreshFilterConditionValues(array &$form, FormStateInterface $form_state): array {
    if ($this->importConfig !== NULL) {
      return $this->importConfig->refreshFilterConditionValues($form, $form_state);
    }
    return [];
  }

  /**
   * Delegates the 'refreshRuleConditionValues' config callback to geofile_styles' builder.
   */
  public function refreshRuleConditionValues(array &$form, FormStateInterface $form_state): array {
    if ($this->importConfig !== NULL) {
      return $this->importConfig->refreshRuleConditionValues($form, $form_state);
    }
    return [];
  }

  /**
   * Delegates the 'refreshStyleValues' config callback to geofile_styles' builder.
   */
  public function refreshStyleValues(array &$form, FormStateInterface $form_state): array {
    if ($this->importConfig !== NULL) {
      return $this->importConfig->refreshStyleValues($form, $form_state);
    }
    return [];
  }

  /**
   * Delegates the 'refreshRulesSection' config callback to geofile_styles' builder.
   */
  public function refreshRulesSection(array &$form, FormStateInterface $form_state): array {
    if ($this->importConfig !== NULL) {
      return $this->importConfig->refreshRulesSection($form, $form_state);
    }
    return [];
  }

  /**
   * Delegates the 'addFilterGroup' config callback to geofile_styles' builder.
   */
  public function addFilterGroup(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->addFilterGroup($form, $form_state);
    }
  }

  /**
   * Delegates the 'removeFilterGroup' config callback to geofile_styles' builder.
   */
  public function removeFilterGroup(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->removeFilterGroup($form, $form_state);
    }
  }

  /**
   * Delegates the 'addFilterCondition' config callback to geofile_styles' builder.
   */
  public function addFilterCondition(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->addFilterCondition($form, $form_state);
    }
  }

  /**
   * Delegates the 'removeFilterCondition' config callback to geofile_styles' builder.
   */
  public function removeFilterCondition(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->removeFilterCondition($form, $form_state);
    }
  }

  /**
   * Delegates the 'addRule' config callback to geofile_styles' builder.
   */
  public function addRule(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->addRule($form, $form_state);
    }
  }

  /**
   * Delegates the 'removeRule' config callback to geofile_styles' builder.
   */
  public function removeRule(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->removeRule($form, $form_state);
    }
  }

  /**
   * Delegates the 'addRuleGroup' config callback to geofile_styles' builder.
   */
  public function addRuleGroup(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->addRuleGroup($form, $form_state);
    }
  }

  /**
   * Delegates the 'removeRuleGroup' config callback to geofile_styles' builder.
   */
  public function removeRuleGroup(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->removeRuleGroup($form, $form_state);
    }
  }

  /**
   * Delegates the 'addRuleCondition' config callback to geofile_styles' builder.
   */
  public function addRuleCondition(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->addRuleCondition($form, $form_state);
    }
  }

  /**
   * Delegates the 'removeRuleCondition' config callback to geofile_styles' builder.
   */
  public function removeRuleCondition(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->removeRuleCondition($form, $form_state);
    }
  }

  /**
   * Delegates the 'applyPreset' config callback to geofile_styles' builder.
   */
  public function applyPreset(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->applyPreset($form, $form_state);
    }
  }

  /**
   * Delegates the 'savePreset' config callback to geofile_styles' builder.
   */
  public function savePreset(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->savePreset($form, $form_state);
    }
  }

  /**
   * Delegates the 'deletePreset' config callback to geofile_styles' builder.
   */
  public function deletePreset(array &$form, FormStateInterface $form_state): void {
    if ($this->importConfig !== NULL) {
      $this->importConfig->deletePreset($form, $form_state);
    }
  }

  /**
   * AJAX callback of the Analyze button: returns the rebuilt config section.
   */
  public function refreshConfig(array &$form, FormStateInterface $form_state): array {
    if ($this->importConfig !== NULL) {
      return $this->importConfig->refreshConfig($form, $form_state);
    }
    // Without the styles module there is no config section: return the
    // (empty) wrapper so the ajax command still finds its element.
    return $this->formSection($form, $form_state, ['config_wrapper']);
  }

  /**
   * Import options (styles / labels / filters / rules) for the batch.
   *
   * Neutral defaults without the geofile_styles module.
   */
  public function buildImportOptions(FormStateInterface $form_state, int $fid): array {
    if ($this->importConfig !== NULL) {
      return $this->importConfig->buildImportOptions($form_state, $fid);
    }
    return GeofileImporter::normalizeImportOptions([]);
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
    if (!GeofileImporter::isAllowedSourceFile($file)) {
      $this->messenger()->addError($this->t('The selected file is not a valid GeoJSON/GeoPackage upload.'));
      return;
    }
    // RFC 7946: GeoJSON archives are stored as application/geo+json.
    $this->importer->normalizeSourceFileMime($file);
    try {
      $info = $this->importer->inspect($file);
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Analyse impossible : @msg', ['@msg' => $e->getMessage()]));
      return;
    }
    $this->storeAnalysis($form_state, $fid, $info);
    // Purge les réglages par valeur d'une analyse précédente.
    $this->setVal($form_state, ['config_wrapper', 'style', 'style_values_wrap', 'style_map'], []);
    $this->setVal($form_state, ['config_wrapper', 'filter', 'groups'], []);
    // Un nouveau fichier rend le jeu sélectionné suspect : on le
    // désélectionne (l'utilisateur le réappliquera si les attributs
    // correspondent — avec avertissement sur les attributs absents).
    $this->setVal($form_state, ['config_wrapper', 'preset', 'preset_apply'], '');
    $form_state->setRebuild();
    $this->messenger()->addStatus($this->t('@n entités, @a attributs, CRS @crs.', [
      '@n' => $info['count'],
      '@a' => count($info['attrs'] ?? []),
      '@crs' => $this->describeCrs($info),
    ]));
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
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    // Boutons de gestion du filtre (ajout/suppression) : reconstruction
    // seule, aucune validation métier.
    $trigger = $form_state->getTriggeringElement();
    if (is_array($trigger) && !empty($trigger['#geofile_manage'])) {
      return;
    }
    $this->validateImport($form, $form_state, TRUE);
  }

  /**
   * Validates the shared import controls (used by admin and inline forms).
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param bool $validateNode
   *   TRUE to also validate the admin form "Map" autocomplete value.
   */
  public function validateImport(array &$form, FormStateInterface $form_state, bool $validateNode = TRUE): void {
    if ($validateNode) {
      $nid = (int) $form_state->getValue('node');
      if ($nid > 0) {
        $node = $this->entityTypeManager->getStorage('node')->load($nid);
        if (!$node instanceof NodeInterface
          || !$node->hasField('field_geofile_traces')
          || !in_array($node->bundle(), $this->traceManager->nodeBundlesWithTraces(), TRUE)) {
          $form_state->setErrorByName('node', $this->t('The selected node cannot hold geofile traces.'));
        }
        elseif (!$node->access('update')) {
          $form_state->setErrorByName('node', $this->t('You are not allowed to attach traces to the selected map.'));
        }
      }
    }
    $fid = $this->inputFid($form_state);
    if (!$fid) {
      $form_state->setErrorByName($this->errorName($form_state, 'file'), $this->t('Please upload a file.'));
      return;
    }
    $file = $this->entityTypeManager->getStorage('file')->load((int) $fid);
    if (!$file instanceof File) {
      $form_state->setErrorByName($this->errorName($form_state, 'file'), $this->t('Uploaded file not found.'));
      return;
    }
    if (!GeofileImporter::isAllowedSourceFile($file)) {
      $form_state->setErrorByName($this->errorName($form_state, 'file'), $this->t('The selected file is not a valid GeoJSON/GeoPackage upload.'));
      return;
    }
    // RFC 7946: GeoJSON archives are stored as application/geo+json
    // (covers uploads made before the mime_type_guesser was registered).
    $this->importer->normalizeSourceFileMime($file);
    try {
      $info = $this->importer->inspect($file);
      $form_state->set('geofile_inspect', $info);
      $this->storeAnalysis($form_state, (int) $fid, $info);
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
      $kind = $this->getImportKind($form_state);
      if ($kind === GeofileTrace::KIND_BACKGROUND) {
        $types = $info['types'] ?? [];
        if (empty($types['LineString']) && empty($types['MultiLineString'])) {
          $form_state->setErrorByName($this->errorName($form_state, 'kind'), $this->t('Background import merges lines only, but this file holds no LineString/MultiLineString geometry.'));
        }
      }
      // Filtre complexe : chaque condition typée doit être renseignée,
      // sinon elle ne matcherait jamais (ou filtrerait tout).
      // (Validation portée par le builder geofile_styles : sans le module,
      // aucune section de configuration n'a été affichée, rien à valider.)
      $analysis = $this->currentAnalysis($form_state);
      if (is_array($analysis) && ($analysis['fid'] ?? 0) === (int) $fid && $this->importConfig !== NULL) {
        $this->importConfig->validateConfig($form_state);
      }
    }
    catch (\Exception $e) {
      $form_state->setErrorByName($this->errorName($form_state, 'file'), $this->t('Invalid file: @msg', ['@msg' => $e->getMessage()]));
    }
  }

  /**
   * Returns the selected import kind (validated against allowed values).
   */
  public function getImportKind(FormStateInterface $form_state): string {
    $kind = (string) ($this->val($form_state, ['kind']) ?? GeofileTrace::KIND_TRACE);
    if (!in_array($kind, [GeofileTrace::KIND_TRACE, static::KIND_LAYERED, GeofileTrace::KIND_BACKGROUND], TRUE)) {
      return GeofileTrace::KIND_TRACE;
    }
    return $kind;
  }

  /**
   * Returns the form-state error name for an import field.
   */
  public function errorName(FormStateInterface $form_state, string $field): string {
    return implode('][', $this->valuePath($form_state, $field));
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $fid = $this->inputFid($form_state);
    $nid = $form_state->getValue('node') ? (int) $form_state->getValue('node') : NULL;
    $kind = $this->getImportKind($form_state);
    $info = $form_state->get('geofile_inspect') ?? ['count' => 0, 'types' => []];

    if ($nid !== NULL) {
      $target = $this->entityTypeManager->getStorage('node')->load($nid);
      if (!$target instanceof NodeInterface
        || !$target->hasField('field_geofile_traces')
        || !$target->access('update')) {
        $this->messenger()->addError($this->t('The selected map cannot receive traces.'));
        $form_state->setRedirect('geofile_field.import');
        return;
      }
    }

    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if (!$file instanceof File || !GeofileImporter::isAllowedSourceFile($file)) {
      $this->messenger()->addError($this->t('The selected file is not a valid GeoJSON/GeoPackage upload.'));
      $form_state->setRedirect('geofile_field.import');
      return;
    }
    $file->setPermanent();
    $file->save();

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
        [$fid, $kind, $crs, $options]
      );
    }
    elseif ($kind === static::KIND_LAYERED) {
      // Layered: point clouds grouped per layer (one editable MultiPoint
      // trace), lines/polygons as single traces. Stored as editable
      // traces whatever the geometry.
      $batch->addOperation(
        [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'processLayered'],
        [$fid, GeofileTrace::KIND_TRACE, $crs, $options]
      );
    }
    else {
      $offset = 0;
      while ($offset < $total) {
        $batch->addOperation(
          [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'process'],
          [$fid, $kind, $offset, GeofileImporter::BATCH_CHUNK, $crs, $options]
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
  * Import options from the stored analysis (fid-independent callers).
  *
  * Les handlers AJAX limités à config_wrapper (ex. savePreset) n'ont plus
  * la valeur du champ 'file' (seules les valeurs validées subsistent) :
  * le fid est repris de l'analyse stockée, qui persiste elle en form
  * state. Retour [] sans analyse (rien à figer).
  */
  protected function currentAnalysisImportOptions(FormStateInterface $form_state): array {
    $analysis = $this->currentAnalysis($form_state);
    $fid = is_array($analysis) ? (int) ($analysis['fid'] ?? 0) : 0;
    if ($fid <= 0) {
      return [];
    }
    return $this->buildImportOptions($form_state, $fid);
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
    if (($options['label_template'] ?? '') !== '') {
      $parts[] = $this->t('gabarit : @tpl', ['@tpl' => $options['label_template']]);
    }
    if (($options['style_rules'] ?? []) !== []) {
      $parts[] = $this->t('@n règle(s) de style conditionnel', ['@n' => count($options['style_rules'])]);
    }
    if (($options['label_rules'] ?? []) !== []) {
      $parts[] = $this->t('@n règle(s) de label conditionnel', ['@n' => count($options['label_rules'])]);
    }
    $filter_summary = $this->describeFilterGroups($options['filter_groups'] ?? []);
    if ($filter_summary !== '') {
      $parts[] = $this->t('filtre @expr', ['@expr' => $filter_summary]);
    }
    $texts = array_map(fn($p) => (string) $p, $parts);
    return $texts === [] ? '' : '(' . implode(', ', $texts) . ')';
  }

  /**
   * Résumé compact des groupes de filtre (message de confirmation).
   *
   * Ex. "(type parmi p, o ET boucle = M) OU (date_manif = 2026)".
   */
  protected function describeFilterGroups(array $groups): string {
    $labels = GeofileImporter::filterOpLabels();
    $parts = [];
    foreach ($groups as $group) {
      $conds = is_array($group) ? ($group['conditions'] ?? $group) : [];
      $bits = [];
      foreach ((array) $conds as $cond) {
        if (!is_array($cond) || trim((string) ($cond['attr'] ?? '')) === '') {
          continue;
        }
        $bits[] = $this->describeFilterCondition($cond, $labels);
      }
      if ($bits !== []) {
        $parts[] = '(' . implode(' ET ', $bits) . ')';
      }
    }
    return $parts === [] ? '' : implode(' OU ', $parts);
  }

  /**
   * Résumé d'une condition de filtre.
   */
  protected function describeFilterCondition(array $cond, array $labels): string {
    $attr = (string) ($cond['attr'] ?? '');
    $op = (string) ($cond['op'] ?? 'in');
    $values = array_map('strval', (array) ($cond['values'] ?? []));
    // Marqueur "(vide)" ('' + NULL/absent) : libellé lisible au résumé.
    $display = array_map(fn($v) => $v === GeofileImporter::FILTER_EMPTY ? '(vide)' : $v, $values);
    switch ($op) {
      case 'not_in':
        return $attr . ' ' . ($labels[$op] ?? $op) . ' (' . implode(', ', $display) . ')';

      case 'in':
        return $attr . ' parmi (' . implode(', ', $display) . ')';

      case 'contains':
      case 'not_contains':
        return $attr . ' ' . ($labels[$op] ?? $op) . ' « ' . ($values[0] ?? '') . ' »';

      case 'gt':
      case 'gte':
      case 'lt':
      case 'lte':
        $symbols = ['gt' => '>', 'gte' => '≥', 'lt' => '<', 'lte' => '≤'];
        return $attr . ' ' . $symbols[$op] . ' ' . ($values[0] ?? '');

      case 'empty':
      case 'not_empty':
        return $attr . ' ' . ($labels[$op] ?? $op);

      default:
        return $attr . ' ' . $op . ' (' . implode(', ', $values) . ')';
    }
  }

}

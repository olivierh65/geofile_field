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
use Drupal\geofile_field\Entity\GeofileRulesPreset;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofile_field\Service\GeofileImporter;
use Drupal\geofile_field\Service\TraceManager;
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

  /**
  * Clé d'option de repli pour la valeur vide ('') dans les checkboxes.
  *
  * Une clé '' donnerait des noms `...[values][]` que PHP réindexe en
  * numérique au POST (sélection perdue / convertie en "0"). Le marqueur
  * est reconverti en '' à l'extraction (checkedOptionKeys()).
  */
  protected const EMPTY_OPTION_KEY = '__geofile_empty__';

  /**
   * Key path of the container holding the currently built import controls.
   *
   * Set by buildImportControls(); builder helpers without form state use it
   * to compute limit_validation_errors paths.
   */
  protected array $currentPrefix = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GeofileImporter $importer,
    protected TraceManager $traceManager,
    protected PrivateTempStoreFactory $tempStoreFactory,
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
    if ($analysis !== NULL) {
      $this->buildConfigSection($container['config_wrapper'], $form_state, $analysis);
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

  /**
   * Returns the value path of an import field, prefix included.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state (carries geofile_import_prefix).
   * @param string|array $parts
   *   Field key or path relative to the import section.
   *
   * @return array
   *   Absolute form-state path.
   */
  public function valuePath(FormStateInterface $form_state, string|array $parts): array {
    $prefix = $form_state->get('geofile_import_prefix');
    $prefix = is_array($prefix) ? $prefix : [];
    $parts = is_array($parts) ? $parts : [$parts];
    return array_merge($prefix, $parts);
  }

  /**
   * Reads a value relative to the import section.
   */
  protected function val(FormStateInterface $form_state, array $parts, mixed $default = NULL): mixed {
    return $form_state->getValue($this->valuePath($form_state, $parts), $default);
  }

  /**
   * Writes a value relative to the import section.
   */
  protected function setVal(FormStateInterface $form_state, array $parts, mixed $value): void {
    $form_state->setValue($this->valuePath($form_state, $parts), $value);
  }

  /**
   * Builds a limit_validation_errors section for the import field.
   */
  protected function validationSection(FormStateInterface $form_state, string $field): array {
    return $this->valuePath($form_state, $field);
  }

  /**
   * Validation section path of the config_wrapper in the current prefix.
   */
  protected function configValidationPath(): array {
    return array_merge($this->currentPrefix, ['config_wrapper']);
  }

  /**
   * Returns an element of the import section from a (re)built form.
   */
  protected function formSection(array &$form, FormStateInterface $form_state, array $parts = []): array {
    $section = NestedArray::getValue($form, $this->valuePath($form_state, $parts));
    return is_array($section) ? $section : [];
  }

  /**
   * Returns the stored analysis when it matches the current file.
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
   * Stores the attribute analysis in form state and private tempstore.
   */
  protected function storeAnalysis(FormStateInterface $form_state, int $fid, array $info): void {
    $analysis = ['fid' => $fid, 'info' => $info];
    $form_state->set('geofile_analysis', $analysis);
    $this->tempStoreFactory->get('geofile_field.import')->set('current_analysis', $analysis);
  }

  /**
   * FID from the current user input (toutes formes managed_file).
   *
   * Selon l'étape (upload, rebuild AJAX, submit), la valeur vaut [fid],
   * ['fids' => [fid]] ou un scalaire : un reset() naïf renvoie parfois le
   * sous-tableau (casté à 1 !) et invalidait l'analyse stockée.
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
    return $this->formSection($form, $form_state, ['config_wrapper']);
  }

  /**
  * AJAX callback: tout le bloc des groupes de filtre (ajout/suppression
  * de groupe ou condition, sans rechargement de page).
  */
  public function refreshFilterGroups(array &$form, FormStateInterface $form_state): array {
    return $this->formSection($form, $form_state, ['config_wrapper', 'filter', 'groups']);
  }

  /**
  * AJAX callback: groupes de filtre d'une règle de style/label.
  *
  * La règle est repérée via les #parents de l'élément déclencheur
  * (section style_rules|label_rules + index de règle).
  */
  public function refreshRuleGroups(array &$form, FormStateInterface $form_state): array {
    [$section, $k] = $this->triggerRuleScope($form_state);
    return $this->formSection($form, $form_state, ['config_wrapper', $section, 'rules', $k, 'filter', 'groups']);
  }

  /**
   * AJAX callback: zone de valeur d'une condition de filtre (groupe i,
   * condition j, repérés via les #parents de l'élément déclencheur).
   */
  public function refreshFilterConditionValues(array &$form, FormStateInterface $form_state): array {
    [$i, $j] = $this->triggerFilterIndexes($form_state);
    return $this->formSection($form, $form_state, ['config_wrapper', 'filter', 'groups', $i, 'conditions', $j, 'row', 'values_wrap']);
  }

  /**
  * AJAX callback: zone de valeur d'une condition de règle (repérée via
  * les #parents : section + règle + groupe + condition).
  */
  public function refreshRuleConditionValues(array &$form, FormStateInterface $form_state): array {
    [$section, $k, $i, $j] = $this->triggerRuleScope($form_state);
    return $this->formSection($form, $form_state, ['config_wrapper', $section, 'rules', $k, 'filter', 'groups', $i, 'conditions', $j, 'row', 'values_wrap']);
  }

  /**
   * Localise le groupe / la condition d'un bouton ou select de filtre.
   *
   * @return array{0: int, 1: int}
   *   [index de groupe, index de condition (-1 pour les boutons de groupe)].
   */
  protected function triggerFilterIndexes(FormStateInterface $form_state): array {
    $trigger = $form_state->getTriggeringElement();
    $parents = is_array($trigger) ? ($trigger['#parents'] ?? []) : [];
    // Formes : [..., 'groups', i, 'add_condition' | 'remove_group'] et
    // [..., 'groups', i, 'conditions', j, 'row', attr|op|values_wrap...|remove].
    $k = array_search('groups', $parents, TRUE);
    $i = ($k !== FALSE && isset($parents[$k + 1]) && is_numeric($parents[$k + 1])) ? (int) $parents[$k + 1] : 0;
    $j = ($k !== FALSE && ($parents[$k + 2] ?? '') === 'conditions' && isset($parents[$k + 3]) && is_numeric($parents[$k + 3]))
      ? (int) $parents[$k + 3]
      : -1;
    return [$i, $j];
  }

  /**
   * Valeurs courantes de config_wrapper (tableau garanti).
   */
  protected function cfgValues(FormStateInterface $form_state): array {
    $values = $this->val($form_state, ['config_wrapper'], []);
    return is_array($values) ? $values : [];
  }

  /**
   * Groupes de filtre de la saisie courante (forme brute du formulaire).
   *
   * @return array
   *   Liste de ['conditions' => [['attr', 'op', 'values_wrap'], ...]].
   *   Jamais vide : un groupe + une condition vides par défaut (= tout
   *   importer).
   */
  protected function inputFilterGroups(array $cfg_values): array {
    $raw = $cfg_values['filter']['groups'] ?? NULL;
    $out = [];
    if (is_array($raw)) {
      foreach (array_values($raw) as $group) {
        if (!is_array($group)) {
          continue;
        }
        $conds = [];
        foreach (array_values((array) ($group['conditions'] ?? [])) as $cond) {
          if (!is_array($cond)) {
            continue;
          }
          // Ligne compacte : attr/op/values sous 'row', avec repli sur
          // l'ancienne forme à plat (compat des rebuilds en cours).
          $row = (isset($cond['row']) && is_array($cond['row'])) ? $cond['row'] : $cond;
          $conds[] = [
            'attr' => (string) ($row['attr'] ?? ''),
            'op' => (string) ($row['op'] ?? 'in'),
            'values_wrap' => (isset($row['values_wrap']) && is_array($row['values_wrap'])) ? $row['values_wrap'] : [],
          ];
        }
        $out[] = ['conditions' => $conds];
      }
    }
    return $out === [] ? [['conditions' => [['attr' => '', 'op' => 'in', 'values_wrap' => []]]]] : $out;
  }

  /**
   * Mémorise les groupes puis reconstruit (boutons de gestion du filtre).
   */
  protected function storeFilterGroups(FormStateInterface $form_state, array $groups): void {
    $this->setVal($form_state, ['config_wrapper', 'filter', 'groups'], $groups);
    $form_state->setRebuild();
  }

  /**
   * Submit: ajoute un groupe OU vide.
   */
  public function addFilterGroup(array &$form, FormStateInterface $form_state): void {
    $groups = $this->inputFilterGroups($this->cfgValues($form_state));
    $groups[] = ['conditions' => [['attr' => '', 'op' => 'in', 'values_wrap' => []]]];
    $this->storeFilterGroups($form_state, $groups);
  }

  /**
   * Submit: supprime un groupe OU.
   */
  public function removeFilterGroup(array &$form, FormStateInterface $form_state): void {
    [$i] = $this->triggerFilterIndexes($form_state);
    $groups = $this->inputFilterGroups($this->cfgValues($form_state));
    unset($groups[$i]);
    $this->storeFilterGroups($form_state, array_values($groups));
  }

  /**
   * Submit: ajoute une condition ET au groupe.
   */
  public function addFilterCondition(array &$form, FormStateInterface $form_state): void {
    [$i] = $this->triggerFilterIndexes($form_state);
    $groups = $this->inputFilterGroups($this->cfgValues($form_state));
    if (!isset($groups[$i])) {
      return;
    }
    $groups[$i]['conditions'][] = ['attr' => '', 'op' => 'in', 'values_wrap' => []];
    $this->storeFilterGroups($form_state, $groups);
  }

  /**
   * Submit: supprime une condition ET du groupe.
   */
  public function removeFilterCondition(array &$form, FormStateInterface $form_state): void {
    [$i, $j] = $this->triggerFilterIndexes($form_state);
    $groups = $this->inputFilterGroups($this->cfgValues($form_state));
    if (!isset($groups[$i]['conditions'][$j])) {
      return;
    }
    unset($groups[$i]['conditions'][$j]);
    $groups[$i]['conditions'] = array_values($groups[$i]['conditions']);
    $this->storeFilterGroups($form_state, $groups);
  }

  /**
  * Sections porteuses de règles conditionnelles (style + label).
  */
  protected const RULE_SECTIONS = ['style_rules', 'label_rules'];

  /**
  * Localise section / règle / groupe / condition d'un élément de règle.
  *
  * Formes : [..., section, 'rules', k, 'add_rule'] (k = -1),
  * [..., section, 'rules', k, 'remove_rule' | 'filter', ...],
  * [..., section, 'rules', k, 'filter', 'groups', i, ...'conditions', j, ...].
  *
  * @return array{0: string, 1: int, 2: int, 3: int}
  *   [section, index de règle (-1 si bouton d'ajout), groupe, condition].
  */
  protected function triggerRuleScope(FormStateInterface $form_state): array {
    $trigger = $form_state->getTriggeringElement();
    $parents = is_array($trigger) ? ($trigger['#parents'] ?? []) : [];
    $section = 'style_rules';
    $k = $i = 0;
    $j = -1;
    foreach (self::RULE_SECTIONS as $candidate) {
      $p = array_search($candidate, $parents, TRUE);
      if ($p !== FALSE) {
        $section = $candidate;
        $k = (isset($parents[$p + 2]) && is_numeric($parents[$p + 2])) ? (int) $parents[$p + 2] : 0;
        $g = array_search('groups', array_slice($parents, $p), TRUE);
        if ($g !== FALSE) {
          $gp = $p + $g;
          $i = (isset($parents[$gp + 1]) && is_numeric($parents[$gp + 1])) ? (int) $parents[$gp + 1] : 0;
          $j = (($parents[$gp + 2] ?? '') === 'conditions' && isset($parents[$gp + 3]) && is_numeric($parents[$gp + 3]))
            ? (int) $parents[$gp + 3]
            : -1;
        }
        break;
      }
    }
    // Bouton "Ajouter une règle" : pas d'index de règle dans les parents.
    $last = end($parents);
    if ($last === 'add_rule') {
      $k = -1;
    }
    return [$section, $k, $i, $j];
  }

  /**
  * Règles brutes d'une section (forme saisie du formulaire).
  *
  * @return array
  *   Liste de ['name', 'color', 'weight', 'dash', 'label', 'groups'].
  *   Jamais vide côté lecture UI : une règle vide par défaut.
  */
  protected function inputRules(array $cfg_values, string $section): array {
    $raw = $cfg_values[$section]['rules'] ?? NULL;
    $out = [];
    if (is_array($raw)) {
      foreach (array_values($raw) as $rule) {
        if (!is_array($rule)) {
          continue;
        }
        // Double forme : saisie du formulaire (filter/groups + then/...) et
        // forme normalisée réécrite par storeRules() (groups + champs à
        // plat). Les deux doivent survivre aux rebuilds AJAX, sinon chaque
        // bouton de gestion (ajout de condition, etc.) vide les conditions
        // déjà saisies.
        $then = (isset($rule['then']) && is_array($rule['then'])) ? $rule['then'] : [];
        $groups_raw = $rule['filter']['groups'] ?? $rule['groups'] ?? NULL;
        $out[] = [
          'name' => (string) ($rule['name'] ?? ''),
          'color' => (string) ($then['color'] ?? $rule['color'] ?? ''),
          'weight' => $then['weight'] ?? $rule['weight'] ?? '',
          'dash' => (string) ($then['dash'] ?? $rule['dash'] ?? ''),
          'label' => (string) ($then['label'] ?? $rule['label'] ?? ''),
          'groups' => $this->inputGroupsShape(is_array($groups_raw) ? $groups_raw : NULL),
        ];
      }
    }
    return $out;
  }

  /**
  * Normalise une forme brute de groupes (filtre ou règle) en saisie.
  */
  protected function inputGroupsShape($raw): array {
    $out = [];
    if (is_array($raw)) {
      foreach (array_values($raw) as $group) {
        if (!is_array($group)) {
          continue;
        }
        $conds = [];
        foreach (array_values((array) ($group['conditions'] ?? [])) as $cond) {
          if (!is_array($cond)) {
            continue;
          }
          $row = (isset($cond['row']) && is_array($cond['row'])) ? $cond['row'] : $cond;
          $conds[] = [
            'attr' => (string) ($row['attr'] ?? ''),
            'op' => (string) ($row['op'] ?? 'in'),
            'values_wrap' => (isset($row['values_wrap']) && is_array($row['values_wrap'])) ? $row['values_wrap'] : [],
          ];
        }
        $out[] = ['conditions' => $conds];
      }
    }
    return $out === [] ? [['conditions' => [['attr' => '', 'op' => 'in', 'values_wrap' => []]]]] : $out;
  }

  /**
  * Mémorise les règles d'une section puis reconstruit.
  */
  protected function storeRules(FormStateInterface $form_state, string $section, array $rules): void {
    $cfg = $this->cfgValues($form_state);
    $cfg[$section]['rules'] = $rules;
    $this->setVal($form_state, ['config_wrapper'], $cfg);
    $form_state->setRebuild();
  }

  /**
  * Règle vide (saisie).
  */
  protected function emptyRule(): array {
    return [
      'name' => '',
      'color' => '#FF0000',
      'weight' => 3,
      'dash' => '',
      'label' => '',
      'groups' => [['conditions' => [['attr' => '', 'op' => 'in', 'values_wrap' => []]]]],
    ];
  }

  /**
  * Submit: ajoute une règle conditionnelle à la section.
  */
  public function addRule(array &$form, FormStateInterface $form_state): void {
    [$section] = $this->triggerRuleScope($form_state);
    $rules = $this->inputRules($this->cfgValues($form_state), $section);
    // inputRules() ne retourne jamais [] ; une règle "vide par défaut"
    // non renseignée ne doit pas dupliquer le bouton d'ajout en règle
    // fantôme : on la réutilise si elle est encore vierge.
    if (count($rules) === 1 && trim($rules[0]['name'] ?? '') === '' && trim($rules[0]['label'] ?? '') === '' && !$this->hasFilterInput($rules[0]['groups'] ?? [])) {
      $this->storeRules($form_state, $section, $rules);
      return;
    }
    $rules[] = $this->emptyRule();
    $this->storeRules($form_state, $section, $rules);
  }

  /**
  * Submit: supprime une règle conditionnelle.
  */
  public function removeRule(array &$form, FormStateInterface $form_state): void {
    [$section, $k] = $this->triggerRuleScope($form_state);
    $rules = $this->inputRules($this->cfgValues($form_state), $section);
    unset($rules[$k]);
    $this->storeRules($form_state, $section, array_values($rules));
  }

  /**
  * Submit: ajoute un groupe OU à la règle.
  */
  public function addRuleGroup(array &$form, FormStateInterface $form_state): void {
    [$section, $k] = $this->triggerRuleScope($form_state);
    $rules = $this->inputRules($this->cfgValues($form_state), $section);
    if (!isset($rules[$k])) {
      return;
    }
    $rules[$k]['groups'][] = ['conditions' => [['attr' => '', 'op' => 'in', 'values_wrap' => []]]];
    $this->storeRules($form_state, $section, $rules);
  }

  /**
  * Submit: supprime un groupe OU de la règle.
  */
  public function removeRuleGroup(array &$form, FormStateInterface $form_state): void {
    [$section, $k, $i] = $this->triggerRuleScope($form_state);
    $rules = $this->inputRules($this->cfgValues($form_state), $section);
    if (!isset($rules[$k]['groups'][$i])) {
      return;
    }
    unset($rules[$k]['groups'][$i]);
    $rules[$k]['groups'] = array_values($rules[$k]['groups']);
    $this->storeRules($form_state, $section, $rules);
  }

  /**
  * Submit: ajoute une condition ET au groupe de la règle.
  */
  public function addRuleCondition(array &$form, FormStateInterface $form_state): void {
    [$section, $k, $i] = $this->triggerRuleScope($form_state);
    $rules = $this->inputRules($this->cfgValues($form_state), $section);
    if (!isset($rules[$k]['groups'][$i])) {
      return;
    }
    $rules[$k]['groups'][$i]['conditions'][] = ['attr' => '', 'op' => 'in', 'values_wrap' => []];
    $this->storeRules($form_state, $section, $rules);
  }

  /**
  * Submit: supprime une condition ET du groupe de la règle.
  */
  public function removeRuleCondition(array &$form, FormStateInterface $form_state): void {
    [$section, $k, $i, $j] = $this->triggerRuleScope($form_state);
    $rules = $this->inputRules($this->cfgValues($form_state), $section);
    if (!isset($rules[$k]['groups'][$i]['conditions'][$j])) {
      return;
    }
    unset($rules[$k]['groups'][$i]['conditions'][$j]);
    $rules[$k]['groups'][$i]['conditions'] = array_values($rules[$k]['groups'][$i]['conditions']);
    $this->storeRules($form_state, $section, $rules);
  }

  /**
   * TRUE quand au moins une condition porte un attribut (section ouverte).
   */
  protected function hasFilterInput(array $groups): bool {
    foreach ($groups as $group) {
      foreach ((array) ($group['conditions'] ?? []) as $cond) {
        if (trim((string) ($cond['attr'] ?? '')) !== '') {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
  * Construit un groupe OU (conditions en ET + boutons de gestion).
  *
  * @param array $scope
  *   Portée : [] = filtre d'import, ou ['section' => style_rules|label_rules,
  *   'rule' => k] pour une règle conditionnelle (boutons + callbacks AJAX
  *   et identifiants adaptés, même rendu compact).
  */
  protected function buildFilterGroup(array &$container, int $i, array $group, array $attr_options, array $attr_stats, array $scope = []): void {
    $is_rule = isset($scope['section']);
    $section = (string) ($scope['section'] ?? '');
    $k = (int) ($scope['rule'] ?? 0);
    $groups_wrapper = $is_rule ? "geofile-rule-groups-$section-$k" : 'geofile-filter-groups';
    $group_callback = $is_rule ? '::refreshRuleGroups' : '::refreshFilterGroups';
    $values_callback = $is_rule ? '::refreshRuleConditionValues' : '::refreshFilterConditionValues';
    $add_cond = $is_rule ? '::addRuleCondition' : '::addFilterCondition';
    $remove_grp = $is_rule ? '::removeRuleGroup' : '::removeFilterGroup';
    $prefix = $is_rule ? "geofile-rvals-$section-$k" : 'geofile-fvals';
    $container[$i] = [
      '#type' => 'details',
      '#title' => $this->t('Groupe @n — toutes les conditions (ET)', ['@n' => $i + 1]),
      '#open' => TRUE,
      '#attributes' => ['class' => ['geofile-filter-group']],
    ];
    $container[$i]['conditions'] = [
      '#type' => 'container',
      '#tree' => TRUE,
    ];
    foreach (array_values((array) ($group['conditions'] ?? [])) as $j => $cond) {
      $this->buildFilterCondition($container[$i]['conditions'], $i, (int) $j, is_array($cond) ? $cond : [], $attr_options, $attr_stats, [
        'values_callback' => $values_callback,
        'group_callback' => $group_callback,
        'groups_wrapper' => $groups_wrapper,
        'prefix' => $prefix,
        'add_condition_submit' => $add_cond,
        'remove_condition_submit' => $is_rule ? '::removeRuleCondition' : '::removeFilterCondition',
      ]);
    }
    $container[$i]['add_condition'] = [
      '#type' => 'submit',
      '#value' => $this->t('Ajouter une condition (ET)'),
      '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
      '#submit' => [$add_cond],
      // Garde les valeurs de config (style/label/filtre) pour le handler :
      // avec [] le cœur les effacerait toutes avant les submits
      // (FormValidator : seules les valeurs validées subsistent).
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => $group_callback,
        'wrapper' => $groups_wrapper,
      ],
    ];
    $container[$i]['remove_group'] = [
      '#type' => 'submit',
      '#value' => $this->t('Supprimer ce groupe'),
      '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
      '#submit' => [$remove_grp],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => $group_callback,
        'wrapper' => $groups_wrapper,
      ],
    ];
    // Boutons côte à côte, sans marges Drupal généreuses.
    $container[$i]['add_condition']['#prefix'] = '<div class="geofile-filter-actions">';
    $container[$i]['remove_group']['#suffix'] = '</div>';
  }

  /**
  * Construit une ligne de condition (attribut + opérateur + valeur).
  *
  * @param array $scope
  *   Mêmes callbacks/wrappers que buildFilterGroup() quand la condition
  *   appartient à une règle.
  */
  protected function buildFilterCondition(array &$container, int $i, int $j, array $cond, array $attr_options, array $attr_stats, array $scope = []): void {
    $attr = (string) ($cond['attr'] ?? '');
    $op = (string) ($cond['op'] ?? 'in');
    if (!in_array($op, GeofileImporter::FILTER_OPS, TRUE)) {
      $op = 'in';
    }
    $values_callback = (string) ($scope['values_callback'] ?? '::refreshFilterConditionValues');
    $group_callback = (string) ($scope['group_callback'] ?? '::refreshFilterGroups');
    $groups_wrapper = (string) ($scope['groups_wrapper'] ?? 'geofile-filter-groups');
    $prefix = (string) ($scope['prefix'] ?? 'geofile-fvals');
    $remove_submit = (string) ($scope['remove_condition_submit'] ?? '::removeFilterCondition');
    $wrapper_id = $prefix . '-' . $i . '-' . $j;
    $container[$j] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['geofile-filter-condition']],
    ];
    // Une seule ligne : Attribut | Opérateur | Valeur (+ ✕).
    $container[$j]['row'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['geofile-filter-row']],
    ];
    $container[$j]['row']['attr'] = [
      '#type' => 'select',
      '#title' => $this->t('Attribut'),
      '#title_display' => 'invisible',
      '#options' => ['' => $this->t('- Attribut -')] + $attr_options,
      '#default_value' => $attr,
      '#wrapper_attributes' => ['class' => ['geofile-filter-attr']],
      // Simple rafraîchissement de la zone valeur : aucune validation
      // métier (sinon chaque changement rejoue inspect() + le warning CRS
      // + les erreurs de filtre, en boucle, via le messenger).
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => $values_callback,
        'wrapper' => $wrapper_id,
      ],
    ];
    $container[$j]['row']['op'] = [
      '#type' => 'select',
      '#title' => $this->t('Opérateur'),
      '#title_display' => 'invisible',
      '#options' => GeofileImporter::filterOpLabels(),
      '#default_value' => $op,
      '#wrapper_attributes' => ['class' => ['geofile-filter-op']],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => $values_callback,
        'wrapper' => $wrapper_id,
      ],
    ];
    $container[$j]['row']['values_wrap'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['geofile-filter-values']],
      '#prefix' => '<div id="' . $wrapper_id . '">',
      '#suffix' => '</div>',
    ];
    $this->buildFilterConditionValues($container[$j]['row']['values_wrap'], $attr, $op, $cond['values_wrap'] ?? [], $attr_stats, TRUE);
    $container[$j]['row']['remove'] = [
      '#type' => 'submit',
      '#value' => $this->t('✕'),
      '#title' => $this->t('Supprimer cette condition'),
      '#attributes' => ['class' => ['button--small', 'geofile-filter-remove']],
      '#submit' => [$remove_submit],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => $group_callback,
        'wrapper' => $groups_wrapper,
      ],
    ];
  }

  /**
   * Construit la zone de valeur d'une condition selon son opérateur.
   *
   * @param array $wrap
   *   Conteneur values_wrap à remplir.
   * @param array $current
   *   Saisie brute déjà présente (values / value).
   */
  protected function buildFilterConditionValues(array &$wrap, string $attr, string $op, array $current, array $attr_stats, bool $compact = FALSE): void {
    $title_display = $compact ? 'invisible' : NULL;
    if (in_array($op, ['empty', 'not_empty'], TRUE)) {
      $wrap['note'] = ['#markup' => '<p>' . $this->t('Aucune valeur requise.') . '</p>'];
      return;
    }
    if (in_array($op, ['contains', 'not_contains'], TRUE)) {
      $wrap['value'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Texte recherché (insensible à la casse)'),
        '#default_value' => (string) ($current['value'] ?? ''),
        '#maxlength' => 255,
      ];
      if ($title_display) {
        $wrap['value']['#title_display'] = $title_display;
        $wrap['value']['#placeholder'] = $this->t('Texte…');
      }
      return;
    }
    if (in_array($op, ['gt', 'gte', 'lt', 'lte'], TRUE)) {
      $wrap['value'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Nombre de comparaison'),
        '#default_value' => (string) ($current['value'] ?? ''),
        '#size' => 16,
        '#maxlength' => 32,
      ];
      if ($title_display) {
        $wrap['value']['#title_display'] = $title_display;
        $wrap['value']['#placeholder'] = $this->t('Nombre…');
      }
      return;
    }
    // in / not_in : cases à cocher des valeurs distinctes de l'attribut.
    if ($attr === '' || !isset($attr_stats[$attr])) {
      $wrap['note'] = ['#markup' => '<p>' . $this->t('Choisissez d’abord un attribut.') . '</p>'];
      return;
    }
    $shown = array_slice($attr_stats[$attr]['distinct'], 0, static::VALUES_PER_ATTR_MAX, TRUE);
    $options = [];
    foreach ($shown as $val => $count) {
      // La chaîne vide est regroupée dans la case "(vide)" ci-dessous
      // (avec les NULL/absents, sinon non sélectionnables).
      if ((string) $val === '') {
        continue;
      }
      $options[(string) $val] = $val . ' ×' . $count;
    }
    // Case "(vide)" unique : '' + NULL / clé absente (ex. entités sans
    // date_manif). Sans elle, ces entités n'ont aucune case à cocher.
    $empty_total = ($attr_stats[$attr]['distinct'][''] ?? 0) + ($attr_stats[$attr]['nulls'] ?? 0);
    if ($empty_total > 0) {
      $options[static::EMPTY_OPTION_KEY] = $this->t('(vide : vide ou absent) ×@n', ['@n' => $empty_total]);
    }
    $checked = $current['values'] ?? [];
    $wrap['values'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Valeurs de @attr (@n distinctes)', [
        '@attr' => $attr,
        '@n' => count($attr_stats[$attr]['distinct']),
      ]),
      '#options' => $options,
      '#default_value' => $this->checkboxDefault(is_array($checked) ? $checked : []),
    ];
    if ($compact) {
      $wrap['values']['#title_display'] = 'invisible';
    }
    if (count($attr_stats[$attr]['distinct']) > static::VALUES_PER_ATTR_MAX) {
      $wrap['note'] = [
        '#markup' => '<p>' . $this->t('Affichage limité aux @n premières valeurs.', ['@n' => static::VALUES_PER_ATTR_MAX]) . '</p>',
      ];
    }
  }

  /**
   * AJAX callback: styles par valeur pour l'attribut de style choisi.
   */
  public function refreshStyleValues(array &$form, FormStateInterface $form_state): array {
    return $this->formSection($form, $form_state, ['config_wrapper', 'style', 'style_values_wrap']);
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

    // Jeux de règles enregistrés : en tête de configuration pour
    // pré-remplir filtre, styles et labels d'un coup.
    $this->buildPresetSection($section, $form_state);

    // Sélections déjà saisies (imbriquées sous config_wrapper via #tree :
    // section puis clé, ex. style/style_attr ; le filtre utilise
    // inputFilterGroups() vu sa structure dynamique).
    $cfg_values = $this->cfgValues($form_state);
    if (!is_array($cfg_values)) {
      $cfg_values = [];
    }
    $sel = function (string $section, string $key, $default = '') use ($cfg_values) {
      $val = $cfg_values[$section][$key] ?? $default;
      return is_string($val) || is_array($val) ? $val : $default;
    };
    $attr_options = array_combine($attr_names, $attr_names) ?: [];

    // Filtre complexe : groupes reliés par OU, conditions reliées par ET
    // dans chaque groupe. Ex. (type parmi p, o ET boucle = M) OU
    // (date_manif = 2026). Groupes/conditions vides = ignorés ; sans
    // groupe valide : tout importer.
    $filter_groups = $this->inputFilterGroups($cfg_values);
    $section['filter'] = [
      '#type' => 'details',
      '#title' => $this->t('Filtre d’import (optionnel)'),
      '#open' => $this->hasFilterInput($filter_groups),
      '#description' => $this->t('Dans un groupe, toutes les conditions doivent être vérifiées (ET) ; un seul groupe suffit (OU). Les entités rejetées sont comptées ignorées. Sans condition : tout importer.'),
    ];
    $section['filter']['groups'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['geofile-filter-groups']],
      '#prefix' => '<div id="geofile-filter-groups">',
      '#suffix' => '</div>',
    ];
    foreach ($filter_groups as $i => $group) {
      $this->buildFilterGroup($section['filter']['groups'], (int) $i, $group, $attr_options, $attr_stats);
    }
    $section['filter']['add_group'] = [
      '#type' => 'submit',
      '#value' => $this->t('Ajouter un groupe (OU)'),
      '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
      '#submit' => ['::addFilterGroup'],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => '::refreshFilterGroups',
        'wrapper' => 'geofile-filter-groups',
      ],
      '#weight' => 90,
    ];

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
      // Idem : rafraîchissement seul, pas de re-validation (warning CRS).
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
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
      '#attributes' => ['class' => ['geofile-rule-then']],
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

    // Règles de style conditionnel : Si (groupes OU-de-ET) alors style +
    // label optionnel. 1ère règle qui matche gagne (ex. Si (a=1 ET b=2)
    // OU (c=3) alors rouge/3), sinon style par valeur / défaut ci-dessus.
    $this->buildRulesSection($section, $form_state, $cfg_values, 'style_rules', $attr_options, $attr_stats);
    // Règles de label conditionnel : Si (...) alors gabarit "{attr}".
    $this->buildRulesSection($section, $form_state, $cfg_values, 'label_rules', $attr_options, $attr_stats);

    // Label : gabarit "{attr}" (recommandé, ordre libre) ou concaténation
    // d'attributs (vides ignorés). "{1} - {4}" reste compris (N-ième
    // attribut coché), mais "{TEX} - {TEX1}" est plus lisible et ne casse
    // pas quand on recoche la liste.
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
    $label_template_default = $sel('label', 'label_template', '');
    $section['label']['label_template'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Gabarit de label (optionnel, prioritaire)'),
      '#description' => $this->t('Ex. {TEX} - {TEX1} ou {1} - {2} (N-ième attribut coché ci-dessus). Vide = concaténation ci-dessus.'),
      '#default_value' => is_string($label_template_default) ? $label_template_default : '',
      '#maxlength' => 500,
      '#placeholder' => '{TEX} - {TEX1}',
    ];
  }

  /**
  * Construit une section de règles conditionnelles (style ou label).
  *
  * Chaque règle = "Si (groupes OU-de-ET, même grammaire que le filtre)
  * alors style + gabarit de label". Ordre d'évaluation = ordre
  * d'affichage (1ère qui matche gagne).
  */
  protected function buildRulesSection(array &$section, FormStateInterface $form_state, array $cfg_values, string $rule_section, array $attr_options, array $attr_stats): void {
    $is_style = $rule_section === 'style_rules';
    $rules = $this->inputRules($cfg_values, $rule_section);
    $has_input = FALSE;
    foreach ($rules as $rule) {
      if (trim($rule['name'] ?? '') !== '' || trim($rule['label'] ?? '') !== '' || $this->hasFilterInput($rule['groups'] ?? [])) {
        $has_input = TRUE;
        break;
      }
    }
    $section[$rule_section] = [
      '#type' => 'details',
      '#title' => $is_style
        ? $this->t('Styles conditionnels (optionnel, @n règle(s))', ['@n' => count($rules)])
        : $this->t('Labels conditionnels (optionnel, @n règle(s))', ['@n' => count($rules)]),
      '#open' => $has_input,
      '#description' => $is_style
        ? $this->t('Si (attribut1=val1 ET attribut2=val2) OU (attribut3=val3) alors couleur/largeur/type de trait + libellé optionnel. La 1ère règle qui correspond gagne ; sinon style par valeur / défaut ci-dessus.')
        : $this->t('Si (...) alors gabarit de label ({TEX} - {TEX1}, ou {1} - {2} pour le N-ième attribut coché en section Label). La 1ère règle qui correspond gagne ; sinon gabarit global / concaténation ci-dessous.'),
      '#tree' => TRUE,
    ];
    $section[$rule_section]['rules'] = [
      '#type' => 'container',
      '#tree' => TRUE,
    ];
    foreach (array_values($rules) as $k => $rule) {
      $this->buildRule($section[$rule_section]['rules'], (int) $k, $rule, $rule_section, $attr_options, $attr_stats);
    }
    $section[$rule_section]['add_rule'] = [
      '#type' => 'submit',
      '#value' => $is_style ? $this->t('Ajouter une règle de style (SI… ALORS…)') : $this->t('Ajouter une règle de label (SI… ALORS…)'),
      '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
      '#submit' => ['::addRule'],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => '::refreshRulesSection',
        'wrapper' => "geofile-rules-$rule_section",
      ],
      '#prefix' => '<div id="geofile-rules-' . $rule_section . '">',
      '#suffix' => '</div>',
      '#weight' => 90,
    ];
  }

  /**
  * AJAX callback: toute la section de règles (ajout/suppression de règle).
  */
  public function refreshRulesSection(array &$form, FormStateInterface $form_state): array {
    [$section] = $this->triggerRuleScope($form_state);
    if (!in_array($section, self::RULE_SECTIONS, TRUE)) {
      $section = 'style_rules';
    }
    return $this->formSection($form, $form_state, ['config_wrapper', $section]);
  }

  /**
  * Jeux de règles enregistrés (config entities) : appliquer, figer les
  * réglages courants sous un nom, supprimer. De quoi réutiliser un même
  * réglage (filtre, styles, labels, règles) sur des fichiers aux mêmes
  * attributs, sans tout ressaisir.
  */
  protected function buildPresetSection(array &$section, FormStateInterface $form_state): void {
    $cfg_values = $this->cfgValues($form_state);
    $presets = $this->loadPresets();
    $options = ['' => $this->t('- Réglages manuels -')];
    foreach ($presets as $id => $preset) {
      $options[$id] = $preset->label();
    }
    $section['preset'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Jeu de règles enregistré'),
      '#description' => $this->t('Appliquez d’un coup un réglage complet mis au point sur des données aux mêmes attributs, ou figez les réglages courants sous un nom pour les réutiliser. <a href=":url">Lister et contrôler les jeux enregistrés</a>.', [
        ':url' => Url::fromRoute('geofile_field.presets')->toString(),
      ]),
      '#tree' => TRUE,
      '#weight' => -10,
    ];
    $section['preset']['preset_apply'] = [
      '#type' => 'select',
      '#title' => $this->t('Jeu à appliquer'),
      '#options' => $options,
      '#default_value' => (string) ($cfg_values['preset']['preset_apply'] ?? ''),
      '#prefix' => '<div class="geofile-preset-row">',
    ];
    $section['preset']['preset_apply_btn'] = [
      '#type' => 'submit',
      // Bouton explicite plutôt qu'application auto au changement du
      // select : fiabilise l'exécution du handler et évite d'écraser la
      // saisie en explorant la liste.
      '#value' => $this->t('Appliquer le jeu'),
      '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
      '#submit' => ['::applyPreset'],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => '::refreshConfig',
        'wrapper' => 'geofile-attr-config',
      ],
      '#suffix' => '</div>',
    ];
    $section['preset']['preset_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Figer les réglages courants sous le nom'),
      '#default_value' => '',
      '#maxlength' => 120,
      '#size' => 30,
      '#placeholder' => $this->t('Ex. Rando 2026 — boucles'),
    ];
    $section['preset']['preset_save'] = [
      '#type' => 'submit',
      '#value' => $this->t('Enregistrer le jeu'),
      '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
      '#submit' => ['::savePreset'],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => '::refreshConfig',
        'wrapper' => 'geofile-attr-config',
      ],
    ];
    $selected = (string) ($cfg_values['preset']['preset_apply'] ?? '');
    if ($selected !== '' && isset($presets[$selected])) {
      $section['preset']['preset_delete'] = [
        '#type' => 'submit',
        '#value' => $this->t('Supprimer le jeu sélectionné'),
        '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
        '#submit' => ['::deletePreset'],
        '#limit_validation_errors' => [$this->configValidationPath()],
        '#geofile_manage' => TRUE,
        '#ajax' => [
          'callback' => '::refreshConfig',
          'wrapper' => 'geofile-attr-config',
        ],
      ];
    }
  }

  /**
  * Charge les jeux de règles (triés par nom).
  *
  * @return array<string, \Drupal\geofile_field\Entity\GeofileRulesPreset>
  */
  protected function loadPresets(): array {
    try {
      $storage = $this->entityTypeManager->getStorage('geofile_rules_preset');
      $ids = $storage->getQuery()->accessCheck(FALSE)->sort('label')->execute();
      if ($ids === []) {
        return [];
      }
      $out = [];
      foreach ($storage->loadMultiple($ids) as $id => $preset) {
        if ($preset instanceof GeofileRulesPreset) {
          $out[(string) $id] = $preset;
        }
      }
      return $out;
    }
    catch (\Exception) {
      return [];
    }
  }

  /**
  * Submit (select) : applique le jeu choisi aux réglages courants.
  *
  * Écrase filtre, styles, labels et règles par le contenu du jeu, puis
  * reconstruit. Vide (« Réglages manuels ») = on garde la saisie. Les
  * attributs du jeu absents du fichier sont signalés (leurs conditions
  * ne matcheraient jamais).
  */
  public function applyPreset(array &$form, FormStateInterface $form_state): void {
    $cfg = $this->cfgValues($form_state);
    $id = (string) ($cfg['preset']['preset_apply'] ?? '');
    if ($id === '') {
      return;
    }
    try {
      $preset = $this->entityTypeManager->getStorage('geofile_rules_preset')->load($id);
    }
    catch (\Exception) {
      $preset = NULL;
    }
    if (!$preset instanceof GeofileRulesPreset) {
      $this->messenger()->addError($this->t('Jeu de règles introuvable.'));
      return;
    }
    $options = $preset->getImportOptions();
    $this->applyPresetOptions($cfg, $options);
    // Conserve la sélection du jeu (repère) et vide le champ nom.
    $cfg['preset']['preset_apply'] = $id;
    $cfg['preset']['preset_name'] = '';
    $this->setVal($form_state, ['config_wrapper'], $cfg);
    $form_state->setRebuild();
    $unknown = $this->presetUnknownAttrs($form_state, $options);
    if ($unknown !== []) {
      $this->messenger()->addWarning($this->t('Jeu « @name » appliqué, mais ces attributs sont absents du fichier (conditions inopérantes) : @attrs.', [
        '@name' => $preset->label(),
        '@attrs' => implode(', ', $unknown),
      ]));
    }
    else {
      $this->messenger()->addStatus($this->t('Jeu « @name » appliqué (filtre, styles, labels).', ['@name' => $preset->label()]));
    }
  }

  /**
  * Convertit des options normalisées en saisie du formulaire.
  */
  protected function applyPresetOptions(array &$cfg, array $options): void {
    $cfg['style']['style_attr'] = (string) ($options['style_attr'] ?? '');
    $map = [];
    foreach ((array) ($options['styles'] ?? []) as $val => $entry) {
      $val = (string) $val;
      $entry = is_array($entry) ? $entry : [];
      $map['v_' . md5($val)] = [
        'value' => $val,
        'color' => $entry['color'] ?? '#FF0000',
        'weight' => $entry['weight'] ?? 3,
        'dash' => $entry['dashArray'] ?? '',
        'label' => $entry['label'] ?? '',
      ];
    }
    $cfg['style']['style_values_wrap']['style_map'] = $map;
    $def = is_array($options['default_style'] ?? NULL) ? $options['default_style'] : [];
    $cfg['style']['default_style'] = [
      'color' => $def['color'] ?? '#FF0000',
      'weight' => $def['weight'] ?? 3,
      'dash' => $def['dashArray'] ?? '',
    ];
    $cfg['label']['label_attrs'] = array_values(array_map('strval', (array) ($options['label_attrs'] ?? [])));
    $cfg['label']['label_sep'] = (string) ($options['label_sep'] ?? ' ');
    $cfg['label']['label_template'] = (string) ($options['label_template'] ?? '');
    $cfg['filter']['groups'] = $this->presetGroupsToInput((array) ($options['filter_groups'] ?? []));
    $cfg['style_rules']['rules'] = $this->presetRulesToInput((array) ($options['style_rules'] ?? []), TRUE);
    $cfg['label_rules']['rules'] = $this->presetRulesToInput((array) ($options['label_rules'] ?? []), FALSE);
  }

  /**
  * Convertit des groupes normalisés en saisie (conditions + values_wrap).
  */
  protected function presetGroupsToInput(array $groups): array {
    $out = [];
    foreach ($groups as $group) {
      if (!is_array($group)) {
        continue;
      }
      $conds = [];
      foreach ((array) ($group['conditions'] ?? []) as $cond) {
        if (!is_array($cond)) {
          continue;
        }
        $conds[] = $this->presetConditionToInput($cond);
      }
      if ($conds !== []) {
        $out[] = ['conditions' => $conds];
      }
    }
    return $out === [] ? [['conditions' => [['attr' => '', 'op' => 'in', 'values_wrap' => []]]]] : $out;
  }

  /**
  * Convertit une condition normalisée en saisie (values_wrap reconstitué).
  */
  protected function presetConditionToInput(array $cond): array {
    $op = (string) ($cond['op'] ?? 'in');
    if (!in_array($op, GeofileImporter::FILTER_OPS, TRUE)) {
      $op = 'in';
    }
    $values = array_map('strval', (array) ($cond['values'] ?? []));
    if (in_array($op, ['in', 'not_in'], TRUE)) {
      $wrap = ['values' => []];
      foreach ($values as $v) {
        $key = $v === GeofileImporter::FILTER_EMPTY ? static::EMPTY_OPTION_KEY : $v;
        $wrap['values'][$key] = $key;
      }
    }
    elseif (in_array($op, ['contains', 'not_contains', 'gt', 'gte', 'lt', 'lte'], TRUE)) {
      $wrap = ['value' => $values[0] ?? ''];
    }
    else {
      $wrap = [];
    }
    return ['attr' => trim((string) ($cond['attr'] ?? '')), 'op' => $op, 'values_wrap' => $wrap];
  }

  /**
  * Convertit des règles normalisées en saisie (forme plate inputRules).
  */
  protected function presetRulesToInput(array $rules, bool $with_style): array {
    $out = [];
    foreach ($rules as $rule) {
      if (!is_array($rule)) {
        continue;
      }
      $entry = [
        'name' => (string) ($rule['name'] ?? ''),
        'label' => (string) ($rule['label'] ?? ''),
        'groups' => $this->presetGroupsToInput((array) ($rule['filter_groups'] ?? [])),
      ];
      if ($with_style) {
        $style = is_array($rule['style'] ?? NULL) ? $rule['style'] : [];
        $entry['color'] = $style['color'] ?? '';
        $entry['weight'] = $style['weight'] ?? '';
        $entry['dash'] = $style['dashArray'] ?? '';
      }
      $out[] = $entry;
    }
    return $out;
  }

  /**
  * Attributs utilisés par des options mais absents du fichier analysé.
  *
  * @return string[]
  *   Noms triés (style_attr, label_attrs, gabarit, conditions).
  */
  protected function presetUnknownAttrs(FormStateInterface $form_state, array $options): array {
    $analysis = $form_state->get('geofile_analysis');
    $info = is_array($analysis) ? ($analysis['info'] ?? []) : [];
    $attrs = (isset($info['attrs']) && is_array($info['attrs'])) ? $info['attrs'] : [];
    if ($attrs === []) {
      return [];
    }
    $used = [];
    if (trim((string) ($options['style_attr'] ?? '')) !== '') {
      $used[] = trim((string) $options['style_attr']);
    }
    foreach ((array) ($options['label_attrs'] ?? []) as $attr) {
      $used[] = (string) $attr;
    }
    $collect = static function ($groups) use (&$used): void {
      foreach ((array) $groups as $group) {
        $conds = is_array($group) ? ($group['conditions'] ?? []) : [];
        foreach ((array) $conds as $cond) {
          if (is_array($cond) && trim((string) ($cond['attr'] ?? '')) !== '') {
            $used[] = trim((string) $cond['attr']);
          }
        }
      }
    };
    $collect($options['filter_groups'] ?? []);
    foreach ((array) ($options['style_rules'] ?? []) as $rule) {
      if (is_array($rule)) {
        $collect($rule['filter_groups'] ?? []);
      }
    }
    foreach ((array) ($options['label_rules'] ?? []) as $rule) {
      if (is_array($rule)) {
        $collect($rule['filter_groups'] ?? []);
      }
    }
    if (preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', (string) ($options['label_template'] ?? ''), $m)) {
      foreach ($m[1] as $token) {
        $used[] = $token;
      }
    }
    $unknown = array_values(array_unique(array_diff(array_unique($used), array_keys($attrs))));
    sort($unknown);
    return $unknown;
  }

  /**
  * Submit: fige les réglages courants comme jeu (création ou mise à jour).
  *
  * Même nom (même id dérivé) = mise à jour du jeu existant.
  */
  public function savePreset(array &$form, FormStateInterface $form_state): void {
    $cfg = $this->cfgValues($form_state);
    $name = trim((string) ($cfg['preset']['preset_name'] ?? ''));
    if ($name === '') {
      // Submit handler (validation terminée) : setErrorByName() y est
      // interdit (LogicException) → message messenger, pas d'erreur champ.
      $this->messenger()->addError($this->t('Nommez le jeu pour l’enregistrer.'));
      return;
    }
    $options = $this->currentAnalysisImportOptions($form_state);
    if ($options === []) {
      $this->messenger()->addError($this->t('Analysez d’abord un fichier : sans analyse, il n’y a aucun réglage à enregistrer.'));
      return;
    }
    $id = $this->presetId($name);
    try {
      $storage = $this->entityTypeManager->getStorage('geofile_rules_preset');
      $preset = $storage->load($id);
      $updated = $preset instanceof GeofileRulesPreset;
      if (!$updated) {
        $preset = $storage->create(['id' => $id, 'label' => mb_substr($name, 0, 255)]);
      }
      else {
        $preset->set('label', mb_substr($name, 0, 255));
      }
      $preset->setImportOptions($options);
      $preset->save();
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Enregistrement impossible : @msg', ['@msg' => $e->getMessage()]));
      return;
    }
    $cfg['preset']['preset_apply'] = $id;
    $cfg['preset']['preset_name'] = '';
    $this->setVal($form_state, ['config_wrapper'], $cfg);
    $form_state->setRebuild();
    $this->messenger()->addStatus($updated
      ? $this->t('Jeu « @name » mis à jour.', ['@name' => $name])
      : $this->t('Jeu « @name » enregistré : il sera proposé à chaque import sur des données aux mêmes attributs.', ['@name' => $name]));
  }

  /**
  * Submit: supprime le jeu sélectionné (les réglages courants restent).
  */
  public function deletePreset(array &$form, FormStateInterface $form_state): void {
    $cfg = $this->cfgValues($form_state);
    $id = (string) ($cfg['preset']['preset_apply'] ?? '');
    if ($id === '') {
      $this->messenger()->addError($this->t('Sélectionnez d’abord un jeu à supprimer.'));
      return;
    }
    try {
      $preset = $this->entityTypeManager->getStorage('geofile_rules_preset')->load($id);
      if (!$preset instanceof GeofileRulesPreset) {
        $this->messenger()->addError($this->t('Jeu de règles introuvable.'));
        return;
      }
      $label = $preset->label();
      $preset->delete();
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Suppression impossible : @msg', ['@msg' => $e->getMessage()]));
      return;
    }
    $cfg['preset']['preset_apply'] = '';
    $this->setVal($form_state, ['config_wrapper'], $cfg);
    $form_state->setRebuild();
    $this->messenger()->addStatus($this->t('Jeu « @name » supprimé (les réglages courants sont conservés).', ['@name' => $label]));
  }

  /**
  * Dérive un id machine d'un nom de jeu (même nom = mise à jour).
  */
  protected function presetId(string $name): string {
    try {
      $id = mb_strtolower(\Drupal::transliteration()->transliterate($name, 'fr'));
    }
    catch (\Exception) {
      $id = mb_strtolower($name);
    }
    $id = trim((string) preg_replace('/[^a-z0-9_]+/', '_', $id ?? ''), '_');
    if ($id === '') {
      $id = 'jeu';
    }
    return substr($id, 0, 50);
  }

  /**
  * Construit une règle "SI groupes OU-de-ET ALORS style/label".
  */
  protected function buildRule(array &$container, int $k, array $rule, string $rule_section, array $attr_options, array $attr_stats): void {
    $is_style = $rule_section === 'style_rules';
    $title = trim((string) ($rule['name'] ?? ''));
    $container[$k] = [
      '#type' => 'details',
      '#title' => $title !== '' ? $this->t('Règle @n — @name', ['@n' => $k + 1, '@name' => $title]) : $this->t('Règle @n', ['@n' => $k + 1]),
      '#open' => TRUE,
      '#attributes' => ['class' => ['geofile-filter-group']],
    ];
    $container[$k]['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Nom de la règle (repère d’affichage)'),
      '#default_value' => (string) ($rule['name'] ?? ''),
      '#maxlength' => 120,
      '#size' => 30,
      '#placeholder' => $this->t('Ex. Zones rouges épaisses'),
    ];
    $groups_wrapper = "geofile-rule-groups-$rule_section-$k";
    $container[$k]['filter'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('SI (groupes OU, conditions ET — même logique que le filtre)'),
    ];
    $container[$k]['filter']['groups'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['geofile-filter-groups']],
      '#prefix' => '<div id="' . $groups_wrapper . '">',
      '#suffix' => '</div>',
    ];
    foreach (array_values((array) ($rule['groups'] ?? [])) as $i => $group) {
      $this->buildFilterGroup($container[$k]['filter']['groups'], (int) $i, is_array($group) ? $group : [], $attr_options, $attr_stats, [
        'section' => $rule_section,
        'rule' => $k,
      ]);
    }
    $container[$k]['filter']['add_group'] = [
      '#type' => 'submit',
      '#value' => $this->t('Ajouter un groupe (OU)'),
      '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
      '#submit' => ['::addRuleGroup'],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => '::refreshRuleGroups',
        'wrapper' => $groups_wrapper,
      ],
    ];
    $container[$k]['then'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('ALORS'),
      '#attributes' => ['class' => ['geofile-rule-then']],
    ];
    if ($is_style) {
      $container[$k]['then']['color'] = [
        '#type' => 'color',
        '#title' => $this->t('Couleur'),
        '#default_value' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($rule['color'] ?? '')) ? (string) $rule['color'] : '#FF0000',
      ];
      $container[$k]['then']['weight'] = [
        '#type' => 'number',
        '#title' => $this->t('Largeur (px)'),
        '#default_value' => is_numeric($rule['weight'] ?? NULL) ? (int) $rule['weight'] : 3,
        '#min' => 1,
        '#max' => 20,
        '#step' => 1,
      ];
      $container[$k]['then']['dash'] = [
        '#type' => 'select',
        '#title' => $this->t('Type de trait'),
        '#options' => $this->dashOptions(),
        '#default_value' => (string) ($rule['dash'] ?? ''),
      ];
    }
    $container[$k]['then']['label'] = [
      '#type' => 'textfield',
      '#title' => $is_style ? $this->t('Libellé (optionnel, gabarit {attr} accepté)') : $this->t('Gabarit de label'),
      '#description' => $this->t('Ex. {TEX} - {TEX1} ou {1} - {2}. Vide = pas de forçage (style seul).'),
      '#default_value' => (string) ($rule['label'] ?? ''),
      '#maxlength' => 500,
      // Pas de #required ici : il se déclencherait à chaque rebuild AJAX
      // (sélection d'attribut…) alors que la règle est en cours de saisie.
      // L'obligation est contrôlée à la soumission (validateRules()).
    ];
    $container[$k]['remove_rule'] = [
      '#type' => 'submit',
      '#value' => $this->t('Supprimer cette règle'),
      '#attributes' => ['class' => ['button--small', 'geofile-compact-btn']],
      '#submit' => ['::removeRule'],
      '#limit_validation_errors' => [$this->configValidationPath()],
      '#geofile_manage' => TRUE,
      '#ajax' => [
        'callback' => '::refreshRulesSection',
        'wrapper' => "geofile-rules-$rule_section",
      ],
    ];
  }

  /**
  * Extrait les groupes de filtre normalisés de la saisie brute.
   *
   * @return array
   *   Liste de ['conditions' => [['attr', 'op', 'values'], ...]], groupes
   *   et conditions vides écartés (ils sont ignorés à l'import).
   */
  protected function extractFilterGroups(array $groups): array {
    $out = [];
    foreach ($groups as $group) {
      if (!is_array($group)) {
        continue;
      }
      $conds = [];
      foreach (array_values((array) ($group['conditions'] ?? [])) as $row) {
        if (!is_array($row)) {
          continue;
        }
        // Forme saisie (row imbriqué) ou normalisée (à plat) : les deux.
        $cond = (isset($row['row']) && is_array($row['row'])) ? $row['row'] : $row;
        $attr = trim((string) ($cond['attr'] ?? ''));
        $op = (string) ($cond['op'] ?? 'in');
        if ($attr === '' || !in_array($op, GeofileImporter::FILTER_OPS, TRUE)) {
          continue;
        }
        $values = [];
        $wrap = (isset($cond['values_wrap']) && is_array($cond['values_wrap'])) ? $cond['values_wrap'] : [];
        if (in_array($op, ['in', 'not_in'], TRUE)) {
          // Surtout pas array_filter() brut : il avale les valeurs falsy
          // ("0", vide) pourtant valides et bien cochées. La sentinelle
          // "(vide)" devient le marqueur GeofileImporter::FILTER_EMPTY
          // (couvre '' + NULL/absent côté matching).
          $values = [];
          foreach ($this->checkedOptionKeys($wrap['values'] ?? []) as $key) {
            $values[] = $key === '' ? GeofileImporter::FILTER_EMPTY : $key;
          }
        }
        elseif (in_array($op, ['contains', 'not_contains', 'gt', 'gte', 'lt', 'lte'], TRUE)) {
          $text = trim((string) ($wrap['value'] ?? ''));
          if ($text !== '') {
            $values = [$text];
          }
        }
        $conds[] = ['attr' => $attr, 'op' => $op, 'values' => array_values(array_unique($values))];
      }
      if ($conds !== []) {
        $out[] = ['conditions' => $conds];
      }
    }
    return $out;
  }

  /**
  * Extrait les règles conditionnelles d'une section (style ou label).
  *
  * @return array
  *   Règles brutes (format normalizeStyleRules()/normalizeLabelRules()) :
  *   seules les règles avec filtre valide ET (style ou label) sont gardées.
  *   Les règles entièrement vierges (ajoutées puis abandonnées) sont
  *   ignorées silencieusement.
  */
  protected function extractRules(array $cfg, string $rule_section): array {
    $is_style = $rule_section === 'style_rules';
    $out = [];
    $raw = $cfg[$rule_section]['rules'] ?? NULL;
    if (!is_array($raw)) {
      return [];
    }
    foreach (array_values($raw) as $rule) {
      if (!is_array($rule)) {
        continue;
      }
      // Forme saisie : champs à plat + filter/groups imbriqué ; forme
      // normalisée (rebuilds via storeRules) : clés name/color/.../groups.
      $groups_raw = $rule['filter']['groups'] ?? $rule['groups'] ?? [];
      $groups_input = $this->inputGroupsShape(is_array($groups_raw) ? $groups_raw : NULL);
      $filter_groups = $this->extractFilterGroups($groups_input);
      if ($filter_groups === []) {
        continue;
      }
      $label = trim((string) ($rule['then']['label'] ?? $rule['label'] ?? ''));
      if ($is_style) {
        $style = [
          'color' => (string) ($rule['then']['color'] ?? $rule['color'] ?? ''),
          'weight' => $rule['then']['weight'] ?? $rule['weight'] ?? '',
          'dash' => (string) ($rule['then']['dash'] ?? $rule['dash'] ?? ''),
        ];
        $has_style = preg_match('/^#[0-9a-fA-F]{6}$/', $style['color']) || is_numeric($style['weight']) || $style['dash'] !== '';
        if (!$has_style && $label === '') {
          continue;
        }
        $entry = [
          'filter_groups' => $filter_groups,
          'color' => $style['color'],
          'weight' => $style['weight'],
          'dash' => $style['dash'],
        ];
        if ($label !== '') {
          $entry['label'] = $label;
        }
        $name = trim((string) ($rule['name'] ?? ''));
        if ($name !== '') {
          $entry['name'] = $name;
        }
        $out[] = $entry;
      }
      else {
        if ($label === '') {
          continue;
        }
        $entry = ['filter_groups' => $filter_groups, 'label' => $label];
        $name = trim((string) ($rule['name'] ?? ''));
        if ($name !== '') {
          $entry['name'] = $name;
        }
        $out[] = $entry;
      }
    }
    return $out;
  }

  /**
   * Valide les conditions de filtre renseignées (refus précoce).
   *
   * Une condition typée sans valeur ne matcherait jamais (tout serait
   * ignoré) : erreur ciblée sur le champ, comme l'ancien filtre simple.
   */
  protected function validateFilterGroups(FormStateInterface $form_state, array $groups): void {
    $labels = GeofileImporter::filterOpLabels();
    $error_base = $this->errorName($form_state, 'config_wrapper');
    foreach ($groups as $i => $group) {
      foreach (array_values((array) ($group['conditions'] ?? [])) as $j => $row) {
        if (!is_array($row)) {
          continue;
        }
        $attr = trim((string) ($row['attr'] ?? ''));
        $op = (string) ($row['op'] ?? 'in');
        if ($attr === '' || !in_array($op, GeofileImporter::FILTER_OPS, TRUE)) {
          continue;
        }
        $base = "$error_base][filter][groups][$i][conditions][$j][row][values_wrap][";
        if (in_array($op, ['in', 'not_in'], TRUE)) {
          $selected = $this->checkedOptionKeys($row['values_wrap']['values'] ?? []);
          if ($selected === []) {
            $form_state->setErrorByName($base . 'values', $this->t('Filtre @attr (@op) sans valeur retenue : tout serait ignoré. Cochez des valeurs ou supprimez la condition.', [
              '@attr' => $attr,
              '@op' => $labels[$op] ?? $op,
            ]));
          }
        }
        elseif (in_array($op, ['contains', 'not_contains'], TRUE)) {
          if (trim((string) ($row['values_wrap']['value'] ?? '')) === '') {
            $form_state->setErrorByName($base . 'value', $this->t('Filtre @attr (@op) sans texte : tout serait ignoré. Renseignez un texte ou supprimez la condition.', [
              '@attr' => $attr,
              '@op' => $labels[$op] ?? $op,
            ]));
          }
        }
        elseif (in_array($op, ['gt', 'gte', 'lt', 'lte'], TRUE)) {
          if (!is_numeric(trim((string) ($row['values_wrap']['value'] ?? '')))) {
            $form_state->setErrorByName($base . 'value', $this->t('Filtre @attr (@op) : nombre attendu.', [
              '@attr' => $attr,
              '@op' => $labels[$op] ?? $op,
            ]));
          }
        }
      }
    }
  }

  /**
  * Valide les règles conditionnelles d'une section.
  *
  * Mêmes refus précoces que le filtre (condition sans valeur), plus :
  * règle de style sans style ni label, règle de label sans gabarit —
  * dans tous les cas la règle ne s'appliquerait jamais silencieusement.
  * Les règles entièrement vierges sont ignorées (bouton d'ajout).
  */
  protected function validateRules(FormStateInterface $form_state, array $cfg, string $rule_section): void {
    $is_style = $rule_section === 'style_rules';
    $error_base = $this->errorName($form_state, 'config_wrapper');
    $raw = $cfg[$rule_section]['rules'] ?? NULL;
    if (!is_array($raw)) {
      return;
    }
    $labels = GeofileImporter::filterOpLabels();
    foreach (array_values($raw) as $k => $rule) {
      if (!is_array($rule)) {
        continue;
      }
      $groups_raw = $rule['filter']['groups'] ?? $rule['groups'] ?? [];
      $groups = $this->inputGroupsShape(is_array($groups_raw) ? $groups_raw : NULL);
      $blank_rule = !$this->hasFilterInput($groups)
        && trim((string) ($rule['name'] ?? '')) === ''
        && trim((string) ($rule['then']['label'] ?? $rule['label'] ?? '')) === ''
        && trim((string) ($rule['then']['color'] ?? $rule['color'] ?? '')) === '';
      if ($blank_rule) {
        continue;
      }
      $rule_name = trim((string) ($rule['name'] ?? ''));
      $tag = $rule_name !== '' ? $rule_name : $this->t('règle @n', ['@n' => $k + 1]);
      foreach (array_values($groups) as $i => $group) {
        foreach (array_values((array) ($group['conditions'] ?? [])) as $j => $cond) {
          if (!is_array($cond)) {
            continue;
          }
          $row = (isset($cond['row']) && is_array($cond['row'])) ? $cond['row'] : $cond;
          $attr = trim((string) ($row['attr'] ?? ''));
          $op = (string) ($row['op'] ?? 'in');
          if ($attr === '' || !in_array($op, GeofileImporter::FILTER_OPS, TRUE)) {
            continue;
          }
          $base = "$error_base][$rule_section][rules][$k][filter][groups][$i][conditions][$j][row][values_wrap][";
          if (in_array($op, ['in', 'not_in'], TRUE)) {
            $selected = $this->checkedOptionKeys($row['values_wrap']['values'] ?? []);
            if ($selected === []) {
              $form_state->setErrorByName($base . 'values', $this->t('@tag : filtre @attr (@op) sans valeur retenue — la règle ne s’appliquerait jamais.', [
                '@tag' => $tag,
                '@attr' => $attr,
                '@op' => $labels[$op] ?? $op,
              ]));
            }
          }
          elseif (in_array($op, ['contains', 'not_contains'], TRUE)) {
            if (trim((string) ($row['values_wrap']['value'] ?? '')) === '') {
              $form_state->setErrorByName($base . 'value', $this->t('@tag : filtre @attr (@op) sans texte — la règle ne s’appliquerait jamais.', [
                '@tag' => $tag,
                '@attr' => $attr,
                '@op' => $labels[$op] ?? $op,
              ]));
            }
          }
          elseif (in_array($op, ['gt', 'gte', 'lt', 'lte'], TRUE)) {
            if (!is_numeric(trim((string) ($row['values_wrap']['value'] ?? '')))) {
              $form_state->setErrorByName($base . 'value', $this->t('@tag : filtre @attr (@op) : nombre attendu.', [
                '@tag' => $tag,
                '@attr' => $attr,
                '@op' => $labels[$op] ?? $op,
              ]));
            }
          }
        }
      }
      $label = trim((string) ($rule['then']['label'] ?? $rule['label'] ?? ''));
      if ($is_style) {
        $color = (string) ($rule['then']['color'] ?? $rule['color'] ?? '');
        $weight = $rule['then']['weight'] ?? $rule['weight'] ?? '';
        $dash = (string) ($rule['then']['dash'] ?? $rule['dash'] ?? '');
        $has_style = preg_match('/^#[0-9a-fA-F]{6}$/', $color) || is_numeric($weight) || $dash !== '';
        if (!$has_style && $label === '' && $this->hasFilterInput($groups)) {
          $form_state->setErrorByName("$error_base][$rule_section][rules][$k][then][color", $this->t('@tag : aucun style ni libellé — la règle ne ferait rien.', ['@tag' => $tag]));
        }
      }
      elseif ($label === '' && $this->hasFilterInput($groups)) {
        $form_state->setErrorByName("$error_base][$rule_section][rules][$k][then][label", $this->t('@tag : gabarit de label vide — la règle ne ferait rien.', ['@tag' => $tag]));
      }
    }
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
  * Clés d'options cochées d'un élément checkboxes (soumission brute).
  *
  * Strictement : seules les valeurs int 0 / FALSE / NULL / '' (cases non
  * cochées) sont écartées. Un array_filter() brut avalerait aussi les
  * vraies valeurs falsy cochées ("0") et la valeur vide, pourtant valides.
  *
  * @param bool $map_empty
  *   TRUE (défaut) : la clé sentinelle EMPTY_OPTION_KEY est reconvertie
  *   en ''. FALSE : clés d'options brutes (pour les #default_value, qui
  *   doivent reprendre les clés d'options, sentinelle comprise).
  *
  * @return string[]
  *   Clés cochées, uniques, dans l'ordre de soumission.
  */
  protected function checkedOptionKeys($checked, bool $map_empty = TRUE): array {
    if (!is_array($checked)) {
      return [];
    }
    $out = [];
    foreach ($checked as $key => $value) {
      if ($value === 0 || $value === FALSE || $value === NULL || $value === '') {
        continue;
      }
      // Listes plates (ex. label_attrs réinjectés par un jeu : [0 => 'TEX']) :
      // la clé utile est alors la valeur elle-même.
      if (is_int($key) && is_scalar($value)) {
        $key = (string) $value;
      }
      else {
        $key = (string) $key;
      }
      if ($key === static::EMPTY_OPTION_KEY && $map_empty) {
        $key = '';
      }
      $out[] = $key;
    }
    return array_values(array_unique($out));
  }

  /**
  * Normalise une valeur de checkboxes en défaut key => key.
  *
  * Passe par checkedOptionKeys() SANS mapping (les défauts reprennent les
  * clés d'options brutes) : l'ancienne boucle marquait à tort comme cochée
  * l'option "0" dès qu'une autre option était décochée (clé 0 int mappée
  * sur (string) 0).
  */
  protected function checkboxDefault($value): array {
    if (!is_array($value)) {
      return [];
    }
    $out = [];
    foreach ($this->checkedOptionKeys($value, FALSE) as $key) {
      $out[$key] = $key;
    }
    return $out;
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
      $analysis = $this->currentAnalysis($form_state);
      if (is_array($analysis) && ($analysis['fid'] ?? 0) === (int) $fid) {
        $cfg = $this->cfgValues($form_state);
        $this->validateFilterGroups($form_state, $this->inputFilterGroups($cfg));
        $this->validateRules($form_state, $cfg, 'style_rules');
        $this->validateRules($form_state, $cfg, 'label_rules');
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
  * Builds normalized import options from the attribute configuration.
  *
  * Only when the stored analysis matches the submitted file; otherwise
  * defaults (historic behavior, no style/label/filter).
  */
  public function buildImportOptions(FormStateInterface $form_state, int $fid): array {
    $analysis = $this->currentAnalysis($form_state);
    if (!is_array($analysis) || ($analysis['fid'] ?? 0) !== $fid) {
      return [];
    }
    $cfg = $this->cfgValues($form_state);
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
    return GeofileImporter::normalizeImportOptions([
      'style_attr' => $style_attr,
      'styles' => $styles,
      'default_style' => [
        'color' => (string) ($def_style['color'] ?? ''),
        'weight' => $def_style['weight'] ?? '',
        'dash' => (string) ($def_style['dash'] ?? ''),
      ],
      'label_attrs' => $this->checkedOptionKeys($this->nested($cfg, ['label', 'label_attrs'], [])),
      'label_sep' => (string) $this->nested($cfg, ['label', 'label_sep'], ' '),
      'label_template' => trim((string) $this->nested($cfg, ['label', 'label_template'], '')),
      'style_rules' => $this->extractRules($cfg, 'style_rules'),
      'label_rules' => $this->extractRules($cfg, 'label_rules'),
      'filter_groups' => $this->extractFilterGroups($this->inputFilterGroups($cfg)),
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

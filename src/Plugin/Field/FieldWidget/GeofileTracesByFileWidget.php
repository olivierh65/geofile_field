<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Plugin\Field\FieldWidget;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Service\GeofileImporter;
use Drupal\geofile_styles\Entity\GeofileStyle;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Groups geofile traces by source file with per-trace attributes.
 *
 * Renders one collapsible "details" element per import file, each listing
 * its traces as checkboxes (select/deselect) with the trace attributes
 * shown underneath. Replaces the tag-style autocomplete, whose single
 * textfield is capped at #maxlength 1024 and breaks as soon as a map
 * references dozens of traces.
 */
#[FieldWidget(
  id: 'geofile_traces_by_file',
  label: new TranslatableMarkup('Traces grouped by source file'),
  description: new TranslatableMarkup('One collapsible group per import file, one checkbox per trace with its attributes.'),
  field_types: ['entity_reference'],
  multiple_values: TRUE,
)]
class GeofileTracesByFileWidget extends WidgetBase {

  /**
   * Maximum attributes shown per trace before collapsing the remainder.
   */
  private const MAX_ATTRS = 12;

  /**
   * Pickers option value for the "no source file" group (fid 0).
   *
   * Avoids the numeric "0" option value, which Form API select handling
   * treats as empty alongside #empty_value ''.
   */
  private const NO_SOURCE_VALUE = 'no-source';

  /**
   * Custom display names per source file, read from the node's
   * field_geofile_file_links deltas (target_id => display_name).
   *
   * @var array<string, string>
   */
  private array $customLabels = [];

  /**
   * Custom style IDs per source file, read from the node's
   * field_geofile_file_links deltas (target_id => style_id).
   *
   * @var array<string, string>
   */
  private array $customStyles = [];

  public function __construct(
    $plugin_id,
    $plugin_definition,
    FieldDefinitionInterface $field_definition,
    array $settings,
    array $third_party_settings,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $third_party_settings);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['third_party_settings'],
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings(): array {
    return [
      'show_attributes' => TRUE,
    ] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $element['show_attributes'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show trace attributes under each checkbox'),
      '#default_value' => $this->getSetting('show_attributes'),
    ];
    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary(): array {
    return [
      $this->getSetting('show_attributes')
        ? $this->t('Trace attributes: shown')
        : $this->t('Trace attributes: hidden'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function formMultipleElements(FieldItemListInterface $items, array &$form, FormStateInterface $form_state): array {
    $elements = parent::formMultipleElements($items, $form, $form_state);
    // Everything is rendered in delta 0 (grouped checkboxes): the generic
    // "Add another item" button is meaningless here.
    if (isset($elements['add_more'])) {
      $elements['add_more']['#access'] = FALSE;
    }
    return $elements;
  }

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state): array {
    if ($delta > 0) {
      return [];
    }
    if ($this->fieldDefinition->getSetting('target_type') !== 'geofile_trace') {
      $element['unsupported'] = [
        '#markup' => $this->t('The "Traces grouped by source file" widget only supports entity_reference fields targeting geofile traces.'),
      ];
      return $element;
    }

    $fieldName = $this->fieldDefinition->getName();
    $wrapperId = Html::getId('geofile-traces-' . $fieldName);

    // Read custom display names and styles from the node's
    // field_geofile_file_links deltas (target_id => display_name / style_id).
    // Fallback to the legacy keyvalue store for display_name is handled
    // inside fileLabels().
    $this->customLabels = [];
    $this->customStyles = [];
    $node = $items->getEntity();
    if ($node && $node->hasField('field_geofile_file_links')) {
      foreach ($node->get('field_geofile_file_links')->getValue() as $link) {
        $fid = (int) ($link['target_id'] ?? 0);
        if ($fid > 0) {
          if (isset($link['display_name'])) {
            $this->customLabels[(string) $fid] = (string) $link['display_name'];
          }
          if (isset($link['style_id'])) {
            $this->customStyles[(string) $fid] = (string) $link['style_id'];
          }
        }
      }
    }

    // Available geofile styles for the per-file style picker.
    $styles = [];
    if ($this->entityTypeManager->hasDefinition('geofile_style')) {
      $styleEntities = $this->entityTypeManager->getStorage('geofile_style')->loadMultiple();
      foreach ($styleEntities as $styleEntity) {
        $styles[(string) $styleEntity->id()] = (string) $styleEntity->label();
      }
    }

    $element += [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['geofile-traces-by-file']],
      '#attached' => ['library' => ['geofile_field/traces_by_file']],
      '#prefix' => '<div id="' . $wrapperId . '">',
      '#suffix' => '</div>',
    ];

    $selected = [];
    foreach ($items->getValue() as $value) {
      if (!empty($value['target_id'])) {
        $selected[(int) $value['target_id']] = TRUE;
      }
    }

    // Files explicitly picked in this form session (AJAX add-file flow).
    // The initial display is strictly limited to files of traces already
    // attached to the entity: a brand new node shows an empty list.
    $addedFids = $this->getAddedFileIds($form_state, $fieldName);
    $removedFids = $this->getRemovedFileIds($form_state, $fieldName);
    $grouped = $this->loadTracesGroupedByFile(array_keys($selected), $addedFids, $removedFids);
    if ($grouped === []) {
      $element['empty'] = [
        '#markup' => '<p>' . $this->t('No trace attached to this map yet. Add an existing source file or import a GeoJSON / GeoPackage file below.') . '</p>',
      ];
    }

    $showAttributes = (bool) $this->getSetting('show_attributes');
    foreach ($grouped as $group) {
      $detailsKey = 'file_' . $group['fid'];
      $selectedInGroup = 0;
      $element[$detailsKey] = [
        '#type' => 'details',
        '#tree' => TRUE,
        '#attributes' => ['data-filename' => $group['filename']],
      ];
      foreach ($group['traces'] as $trace) {
        $tid = (int) $trace->id();
        $isSelected = isset($selected[$tid]);
        $selectedInGroup += $isSelected ? 1 : 0;
        $checkbox = [
          '#type' => 'checkbox',
          '#title' => $this->traceTitle($trace),
          '#default_value' => $isSelected,
          '#return_value' => $tid,
        ];
        if ($showAttributes) {
          $checkbox['#description'] = $this->traceAttributes($trace);
        }
        $element[$detailsKey]['trace_' . $tid] = $checkbox;
      }
      // Displayed name of the source file (does not rename the file).
      if ($group['fid'] > 0 && empty($group['missing'])) {
        $labels = $this->fileLabels();
        $element[$detailsKey]['display_name'] = [
          '#type' => 'textfield',
          '#title' => $this->t('Displayed name of the source file'),
          '#description' => $this->t('Leave empty to use the actual filename (@filename). Does not rename the file.', ['@filename' => $group['actual_filename'] ?? $group['filename']]),
          '#default_value' => (string) ($labels[(string) $group['fid']] ?? ''),
          '#placeholder' => $group['actual_filename'] ?? $group['filename'],
          '#size' => 40,
          '#maxlength' => 255,
          '#element_validate' => [[static::class, 'validateDisplayName']],
          '#geofile_field' => $fieldName,
          '#geofile_fid' => (int) $group['fid'],
          '#geofile_filename' => (string) ($group['actual_filename'] ?? ''),
        ];
        // Style select for this source file.
        $currentStyle = (string) ($this->customStyles[(string) $group['fid']] ?? '');
        $element[$detailsKey]['style_id'] = [
          '#type' => 'select',
          '#title' => $this->t('Style for this source file'),
          '#description' => $this->t('The style (geofile style) applied when rendering traces of this source file in the map.'),
          '#options' => $styles + ['' => $this->t('- None -')],
          '#default_value' => $currentStyle,
          '#empty_option' => $this->t('- None -'),
          '#empty_value' => '',
          '#element_validate' => [[static::class, 'validateStyleId']],
          '#geofile_field' => $fieldName,
          '#geofile_fid' => (int) $group['fid'],
        ];
      }
      if ($group['fid'] > 0) {
        $element[$detailsKey]['remove'] = [
          '#type' => 'submit',
          '#value' => $this->t('Remove reference'),
          '#button_type' => 'secondary',
          '#limit_validation_errors' => [],
          '#submit' => [[static::class, 'removeFileSubmit']],
          '#ajax' => [
            'callback' => [static::class, 'refreshWidget'],
            'wrapper' => $wrapperId,
          ],
          '#geofile_field' => $fieldName,
          '#geofile_fid' => (int) $group['fid'],
        ];
      }
      $element[$detailsKey]['#title'] = $this->t('@file — @selected/@total sélectionnées', [
        '@file' => $group['filename'],
        '@selected' => $selectedInGroup,
        '@total' => count($group['traces']),
      ]);
      // Always rendered closed for readability: maps routinely reference
      // dozens of traces and open groups push the map settings far down
      // the node form. The title already shows the selected/total count.
      $element[$detailsKey]['#open'] = FALSE;
    }

    // Source file picker: lets the editor pull in the traces of an
    // existing import file, shown unchecked so they can cherry-pick.
    $options = $this->buildFileOptions();
    $element['file_picker'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#weight' => 100,
      '#attributes' => ['class' => ['geofile-file-picker']],
    ];
    if ($options === []) {
      $element['file_picker']['empty'] = [
        '#markup' => '<p>' . $this->t('No source file available in the library yet.') . '</p>',
      ];
    }
    else {
      $element['file_picker']['fid'] = [
        '#type' => 'select',
        '#title' => $this->t('Add traces from an existing source file'),
        '#options' => $options,
        '#empty_option' => $this->t('- Select a source file -'),
        '#empty_value' => '',
        '#default_value' => '',
      ];
      $element['file_picker']['add'] = [
        '#type' => 'submit',
        '#value' => $this->t('Add file'),
        '#button_type' => 'secondary',
        '#limit_validation_errors' => [],
        '#submit' => [[static::class, 'addFileSubmit']],
        '#ajax' => [
          'callback' => [static::class, 'refreshWidget'],
          'wrapper' => $wrapperId,
        ],
        '#geofile_field' => $fieldName,
      ];
    }
    return $element;
  }

  /**
   * Returns the source file IDs added via the picker during this form.
   *
   * @return int[]
   *   Source file IDs (0 = traces without source file).
   */
  protected function getAddedFileIds(FormStateInterface $form_state, string $fieldName): array {
    $added = $form_state->get('geofile_added_files_' . $fieldName);
    if (!is_array($added)) {
      return [];
    }
    return array_values(array_unique(array_map('intval', $added)));
  }

  /**
   * Returns the source file IDs whose reference was removed in this form.
   *
   * @return int[]
   *   Source file IDs temporarily excluded from the widget.
   */
  protected function getRemovedFileIds(FormStateInterface $form_state, string $fieldName): array {
    $removed = $form_state->get('geofile_removed_files_' . $fieldName);
    if (!is_array($removed)) {
      return [];
    }
    return array_values(array_unique(array_map('intval', $removed)));
  }

  /**
   * Loads custom display names of source files (fid => label).
   *
   * @return array<string, string>
   *   Labels keyed by file ID.
   */
  protected function fileLabels(): array {
    $keyvalue = \Drupal::keyValue('geofile_field.source_labels')->getAll();
    $keyvalue = is_array($keyvalue) ? $keyvalue : [];
    // Field deltas take precedence over the legacy keyvalue store.
    return $this->customLabels + $keyvalue;
  }

  /**
   * Element validator: stores or clears the custom displayed name.
   *
   * Persists the value on the node being edited via its
   * field_geofile_file_links deltas (target_id => display_name).
   */
  public static function validateDisplayName(array &$element, FormStateInterface $form_state, array &$complete_form): void {
    $fid = (int) ($element['#geofile_fid'] ?? 0);
    if ($fid <= 0) {
      return;
    }
    $value = trim((string) ($form_state->getValue($element['#parents']) ?? ''));
    $filename = (string) ($element['#geofile_filename'] ?? '');
    $node = $form_state->getFormObject()->getEntity();
    if (!$node || !$node->hasField('field_geofile_file_links')) {
      return;
    }
    $links = $node->get('field_geofile_file_links')->getValue();
    $newLinks = [];
    $found = FALSE;
    foreach ($links as $link) {
      if ((int) ($link['target_id'] ?? 0) === $fid) {
        $found = TRUE;
        if ($value !== '' && $value !== $filename) {
          $link['display_name'] = $value;
          $newLinks[] = $link;
        }
        // else: the reference is removed.
      }
      else {
        $newLinks[] = $link;
      }
    }
    if (!$found && $value !== '' && $value !== $filename) {
      $newLinks[] = ['target_id' => $fid, 'display_name' => $value, 'style_id' => NULL];
    }
    $node->set('field_geofile_file_links', array_values($newLinks));
  }

  /**
   * Element validator: stores or clears the style for a source file.
   *
   * Persists the value on the node being edited via its
   * field_geofile_file_links deltas (target_id => style_id).
   */
  public static function validateStyleId(array &$element, FormStateInterface $form_state, array &$complete_form): void {
    $fid = (int) ($element['#geofile_fid'] ?? 0);
    if ($fid <= 0) {
      return;
    }
    $value = (string) ($form_state->getValue($element['#parents']) ?? '');
    $node = $form_state->getFormObject()->getEntity();
    if (!$node || !$node->hasField('field_geofile_file_links')) {
      return;
    }
    $links = $node->get('field_geofile_file_links')->getValue();
    $newLinks = [];
    $found = FALSE;
    foreach ($links as $link) {
      if ((int) ($link['target_id'] ?? 0) === $fid) {
        $found = TRUE;
        $link['style_id'] = $value === '' ? NULL : $value;
        $newLinks[] = $link;
      }
      else {
        $newLinks[] = $link;
      }
    }
    if (!$found && $value !== '') {
      $newLinks[] = ['target_id' => $fid, 'display_name' => NULL, 'style_id' => $value];
    }
    $node->set('field_geofile_file_links', array_values($newLinks));
  }

  /**
   * Submit handler for the "Remove reference" button (AJAX rebuild).
   *
   * Hides the entire source file group (all its traces) from the widget;
   * traces are detached from the map when the node is saved. The source
   * file and its traces stay in the shared library.
   */
  public static function removeFileSubmit(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $fieldName = $trigger['#geofile_field'] ?? NULL;
    $fid = (int) ($trigger['#geofile_fid'] ?? 0);
    if (!is_string($fieldName) || $fieldName === '' || $fid <= 0) {
      return;
    }
    $removed = $form_state->get('geofile_removed_files_' . $fieldName);
    $removed = is_array($removed) ? array_map('intval', $removed) : [];
    if (!in_array($fid, $removed, TRUE)) {
      $removed[] = $fid;
    }
    $form_state->set('geofile_removed_files_' . $fieldName, array_values(array_unique($removed)));
    // A removed file is no longer "added" in this form session.
    $added = $form_state->get('geofile_added_files_' . $fieldName);
    if (is_array($added)) {
      $form_state->set('geofile_added_files_' . $fieldName, array_values(array_filter(array_map('intval', $added), static fn(int $id): bool => $id !== $fid)));
    }
    // Drop stale submitted values for this group so its traces are not
    // kept when the node is saved after this rebuild.
    $input = $form_state->getUserInput();
    if (isset($input[$fieldName]['file_' . $fid])) {
      unset($input[$fieldName]['file_' . $fid]);
      $form_state->setUserInput($input);
    }
    if ($form_state->hasValue($fieldName)) {
      $values = $form_state->getValue($fieldName);
      if (is_array($values)) {
        unset($values['file_' . $fid]);
        $form_state->setValue($fieldName, $values);
      }
    }
    // Also delete the corresponding field_geofile_file_links delta from the node.
    $node = $form_state->getFormObject()->getEntity();
    if ($node && $node->hasField('field_geofile_file_links')) {
      $links = $node->get('field_geofile_file_links')->getValue();
      $newLinks = [];
      foreach ($links as $link) {
        if ((int) ($link['target_id'] ?? 0) !== $fid) {
          $newLinks[] = $link;
        }
      }
      $node->set('field_geofile_file_links', array_values($newLinks));
    }
    $form_state->setRebuild(TRUE);
  }

  /**
   * Submit handler for the "Add file" picker button (AJAX rebuild).
   *
   * @param array $form
   *   The node form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function addFileSubmit(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement();
    $fieldName = $trigger['#geofile_field'] ?? NULL;
    if (!is_string($fieldName) || $fieldName === '') {
      return;
    }
    $values = $form_state->getValue($fieldName, []);
    $picker = is_array($values) ? ($values['file_picker'] ?? []) : [];
    $raw = is_array($picker) ? ($picker['fid'] ?? '') : '';
    if ($raw === '' || $raw === NULL) {
      // Fallback to raw user input: select values equal to "0" may be
      // dropped from processed values by Form API empty handling.
      $input = $form_state->getUserInput();
      $raw = $input[$fieldName]['file_picker']['fid'] ?? '';
    }
    if ($raw === '' || $raw === NULL) {
      return;
    }
    $fid = $raw === self::NO_SOURCE_VALUE ? 0 : (int) $raw;
    if ($fid > 0) {
      $file = \Drupal::entityTypeManager()->getStorage('file')->load($fid);
      if (!GeofileImporter::isAllowedSourceFile($file)) {
        return;
      }
    }
    $added = $form_state->get('geofile_added_files_' . $fieldName);
    if (!is_array($added)) {
      $added = [];
    }
    $added = array_values(array_unique(array_map('intval', $added)));
    if (!in_array($fid, $added, TRUE)) {
      $added[] = $fid;
    }
    $form_state->set('geofile_added_files_' . $fieldName, $added);
    // Re-adding a previously removed file clears its removal.
    $removed = $form_state->get('geofile_removed_files_' . $fieldName);
    if (is_array($removed) && in_array($fid, array_map('intval', $removed), TRUE)) {
      $form_state->set('geofile_removed_files_' . $fieldName, array_values(array_filter(array_map('intval', $removed), static fn(int $id): bool => $id !== $fid)));
    }
    // Reset the select to its placeholder for the rebuilt form.
    if ($form_state->hasValue($fieldName)) {
      $values = $form_state->getValue($fieldName);
      if (is_array($values)) {
        $values['file_picker']['fid'] = '';
        $form_state->setValue($fieldName, $values);
      }
    }
    $form_state->setRebuild(TRUE);
  }

  /**
   * AJAX callback: returns the rebuilt widget to replace the wrapper.
   *
   * @param array $form
   *   The node form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The widget form element.
   */
  public static function refreshWidget(array &$form, FormStateInterface $form_state): array {
    $trigger = $form_state->getTriggeringElement();
    $parents = $trigger['#parents'] ?? [];
    if (!is_array($parents) || $parents === []) {
      return [];
    }
    // Button parents = [..., field_name, 'file_picker', 'add'].
    $widgetParents = array_slice($parents, 0, -2);
    return NestedArray::getValue($form, $widgetParents) ?? [];
  }

  /**
   * Builds the picker options: source files with viewable traces.
   *
   * Only allowed archive files (public://geofile/*.geojson|gpkg) having
   * at least one viewable trace are offered, plus a "no source file"
   * entry when some traces lack a source archive.
   *
   * @return array<int|string, string>
   *   Labels keyed by source file ID (0 = no source file).
   */
  protected function buildFileOptions(): array {
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    $fileStorage = $this->entityTypeManager->getStorage('file');
    $fileIds = $fileStorage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uri', GeofileImporter::SOURCE_DIRECTORY . '%', 'LIKE')
      ->sort('filename', 'ASC')
      ->execute();
    $options = [];
    if ($fileIds !== []) {
      $files = $fileStorage->loadMultiple($fileIds);
      $labels = [];
      foreach ($files as $fid => $file) {
        if (!$file instanceof File || !GeofileImporter::isAllowedSourceFile($file)) {
          continue;
        }
        $labels[(int) $fid] = $this->resolveFilename((int) $fid, $files);
      }
      natcasesort($labels);
      foreach ($labels as $fid => $filename) {
        $count = (int) $storage->getQuery()
          ->accessCheck(TRUE)
          ->condition('source_file', $fid)
          ->count()
          ->execute();
        if ($count > 0) {
          $options[$fid] = $this->t('@file (@count)', ['@file' => $filename, '@count' => $count]);
        }
      }
    }
    // Traces without any source file (hand-drawn or orphaned).
    $noSource = $this->countIds($this->loadIdsForFile(0, $storage));
    if ($noSource > 0) {
      $options[self::NO_SOURCE_VALUE] = $this->t('No source file (@count)', ['@count' => $noSource]);
    }
    return $options;
  }

  /**
   * Counts a list of trace IDs.
   */
  protected function countIds(array $ids): int {
    return count($ids);
  }

  /**
   * {@inheritdoc}
   *
   * Note: this widget declares multiple_values=TRUE, so WidgetBase::form()
   * merges the delta-0 element directly (no per-delta level): $values is
   * already ['file_<fid>' => ['trace_<tid>' => <tid|0>, ...], ...].
   */
  public function massageFormValues(array $values, array $form, FormStateInterface $form_state): array {
    $selected = [];
    $this->collectChecked($values, $selected);
    // Drop the picker-only form state once the entity is submitted.
    $form_state->set('geofile_added_files_' . $this->fieldDefinition->getName(), []);
    $form_state->set('geofile_removed_files_' . $this->fieldDefinition->getName(), []);
    $result = [];
    foreach (array_keys($selected) as $tid) {
      $result[] = ['target_id' => $tid];
    }
    return $result;
  }

  /**
   * Recursively collects checked trace IDs from the widget values.
   *
   * @param array $values
   *   (Sub-)tree of submitted widget values.
   * @param array $selected
   *   Collected trace IDs, keyed by ID (by reference).
   */
  protected function collectChecked(array $values, array &$selected): void {
    foreach ($values as $key => $value) {
      if (is_array($value)) {
        $this->collectChecked($value, $selected);
      }
      elseif (!empty($value) && is_string($key) && str_starts_with($key, 'trace_')) {
        $selected[(int) $value] = TRUE;
      }
    }
  }

  /**
   * Loads traces grouped by source file for the files in scope.
   *
   * Scope = source files of the already attached traces ($selectedIds)
   * plus files explicitly added via the picker ($addedFids). Nothing
   * else is listed, so a new node renders an empty group list.
   *
   * @param int[] $selectedIds
   *   Trace IDs currently attached to the entity (or checked in form).
   * @param int[] $addedFids
   *   Source file IDs added through the picker during this form session.
   *
   * @return array<int, array{fid: int, filename: string, traces: object[]}>
   *   Groups keyed by source file ID (0 = no file), each with filename and
   *   trace entities ordered by label.
   */
  protected function loadTracesGroupedByFile(array $selectedIds, array $addedFids = [], array $removedFids = []): array {
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    $selectedIds = array_values(array_unique(array_map('intval', $selectedIds)));
    $addedFids = array_values(array_unique(array_map('intval', $addedFids)));
    $removedFids = array_values(array_unique(array_map('intval', $removedFids)));
    if ($selectedIds === [] && $addedFids === []) {
      return [];
    }

    // Source files of the attached traces join the scope (so the editor
    // can also pick other traces of the same file).
    $wantedFids = array_fill_keys($addedFids, TRUE);
    $selectedTraces = $selectedIds !== [] ? $storage->loadMultiple($selectedIds) : [];
    foreach ($selectedTraces as $trace) {
      $traceFid = (int) ($trace->get('source_file')->target_id ?? 0);
      if (in_array($traceFid, $removedFids, TRUE)) {
        continue;
      }
      $wantedFids[$traceFid] = TRUE;
    }

    $ids = array_fill_keys($selectedIds, TRUE);
    foreach (array_keys($wantedFids) as $fid) {
      if (in_array((int) $fid, $removedFids, TRUE)) {
        continue;
      }
      foreach ($this->loadIdsForFile((int) $fid, $storage) as $tid) {
        $ids[(int) $tid] = TRUE;
      }
    }
    if ($ids === []) {
      return [];
    }
    ksort($ids);
    /** @var \Drupal\geofile_field\Entity\GeofileTrace[] $traces */
    $traces = $storage->loadMultiple(array_keys($ids));

    $fileIds = [];
    foreach ($traces as $trace) {
      $fid = (int) ($trace->get('source_file')->target_id ?? 0);
      if ($fid > 0) {
        $fileIds[$fid] = $fid;
      }
    }
    $fileEntities = $fileIds !== [] ? $this->entityTypeManager->getStorage('file')->loadMultiple($fileIds) : [];

    $groups = [];
    foreach ($traces as $trace) {
      $fid = (int) ($trace->get('source_file')->target_id ?? 0);
      if (in_array($fid, $removedFids, TRUE)) {
        continue;
      }
      if (!isset($groups[$fid])) {
        $file = $fileEntities[$fid] ?? NULL;
        $allowed = $file instanceof File && GeofileImporter::isAllowedSourceFile($file);
        $groups[$fid] = [
          'fid' => $fid,
          'filename' => $this->resolveFilename($fid, $fileEntities),
          'actual_filename' => $allowed ? $file->getFilename() : '',
          'missing' => $fid > 0 && !$allowed,
          'traces' => [],
        ];
      }
      $groups[$fid]['traces'][] = $trace;
    }
    // Allowed source files alphabetically; missing files and no-source last.
    uasort($groups, static function (array $a, array $b): int {
      $rank = static fn(array $g): int => $g['fid'] === 0 ? 2 : ($g['missing'] ?? FALSE ? 1 : 0);
      $cmp = $rank($a) <=> $rank($b);
      if ($cmp !== 0) {
        return $cmp;
      }
      return strnatcasecmp((string) $a['filename'], (string) $b['filename']);
    });
    foreach ($groups as &$group) {
      usort($group['traces'], static function ($a, $b): int {
        $cmp = strnatcasecmp((string) $a->label(), (string) $b->label());
        return $cmp !== 0 ? $cmp : ((int) $a->id() <=> (int) $b->id());
      });
    }
    unset($group);
    return $groups;
  }

  /**
   * Resolves the human label of a source file group.
   *
   * Only allowed archive files show their filename; dangling references
   * (e.g. IDs reused by unrelated files like thumbnails) are reported as
   * missing instead of exposing an unrelated filename.
   *
   * @param int $fid
   *   Source file ID (0 = no source file).
   * @param array $fileEntities
   *   Loaded file entities keyed by ID.
   */
  protected function resolveFilename(int $fid, array $fileEntities): string {
    if ($fid === 0) {
      return (string) $this->t('No source file');
    }
    $file = $fileEntities[$fid] ?? NULL;
    if ($file instanceof File && GeofileImporter::isAllowedSourceFile($file)) {
      $labels = $this->fileLabels();
      $custom = trim((string) ($labels[(string) $fid] ?? ''));
      return $custom !== '' ? $custom : $file->getFilename();
    }
    return (string) $this->t('Source file missing (#@fid)', ['@fid' => $fid]);
  }

  /**
   * Returns the viewable trace IDs attached to a source file.
   *
   * @param int $fid
   *   Source file ID (0 = traces without source file).
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   Geofile trace storage.
   *
   * @return int[]
   *   Trace IDs.
   */
  protected function loadIdsForFile(int $fid, $storage): array {
    $ids = [];
    if ($fid > 0) {
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('source_file', $fid)
        ->execute();
    }
    else {
      // Empty entity_reference target is stored as NULL or 0 depending
      // on the field schema history: query both.
      $ids = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('source_file', 0)
        ->execute();
      $notExists = $storage->getQuery()
        ->accessCheck(TRUE)
        ->notExists('source_file')
        ->execute();
      $ids += $notExists;
    }
    return array_map('intval', array_values($ids));
  }

  /**
   * Builds the checkbox title for a trace.
   */
  protected function traceTitle($trace): string {
    $label = trim((string) $trace->label());
    if ($label === '') {
      $label = 'Trace #' . $trace->id();
    }
    $geomType = trim((string) ($trace->get('geom_type')->value ?? ''));
    $title = $geomType !== '' ? $label . ' · ' . $geomType : $label;
    // Grouped layer trace (1 table = 1 Multi* trace): show the part
    // count so editors see the layer size at a glance.
    $raw = (string) ($trace->get('attrs')->value ?? '');
    if ($raw !== '') {
      $attrs = json_decode($raw, TRUE);
      $count = is_array($attrs) ? (int) ($attrs['_merged_count'] ?? 0) : 0;
      if ($count > 1) {
        $title .= ' (' . $count . ')';
      }
    }
    return $title;
  }

  /**
   * Builds the attributes summary for a trace.
   *
   * Flat traces (one feature = one entity) expose their GeoJSON properties
   * directly. Grouped traces (one layer/table = one Multi* trace) only
   * hold internal _* keys at top level plus _part_attrs (one dict per
   * part) : in that case the per-part attributes are summarized instead
   * (same reading as the import analysis), otherwise editors would always
   * see "No attributes" for grouped imports — whatever the source format
   * (GeoJSON or GeoPackage, the conversion being transparent).
   *
   * @return array
   *   An item_list render array (strings are escaped on render).
   */
  protected function traceAttributes($trace): array {
    $items = [];
    $raw = (string) ($trace->get('attrs')->value ?? '');
    if ($raw !== '') {
      try {
        $attrs = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException) {
        $attrs = NULL;
      }
      if (is_array($attrs)) {
        $shown = 0;
        $skipped = 0;
        foreach ($attrs as $key => $value) {
          // Internal bookkeeping keys and empty values carry no meaning
          // for editors.
          if (str_starts_with((string) $key, '_') || $value === NULL || $value === '') {
            continue;
          }
          if ($shown >= self::MAX_ATTRS) {
            $skipped++;
            continue;
          }
          $items[] = $key . ' : ' . $this->formatAttrValue($value);
          $shown++;
        }
        if ($shown === 0 && isset($attrs['_part_attrs']) && is_array($attrs['_part_attrs'])) {
          [$items, $shown, $skipped] = $this->summarizePartAttrs($attrs['_part_attrs']);
        }
        if ($skipped > 0) {
          $items[] = $this->t('+ @n more attributes', ['@n' => $skipped]);
        }
      }
    }
    if ($items === []) {
      $items[] = $this->t('No attributes');
    }
    return [
      '#theme' => 'item_list',
      '#items' => $items,
      '#attributes' => ['class' => ['geofile-trace-attrs']],
    ];
  }

  /**
   * Summarizes the per-part attributes of a grouped trace.
   *
   * @param array $parts
   *   The _part_attrs list (one sanitized properties dict per part).
   *
   * @return array{0: string[], 1: int, 2: int}
   *   Items ("key : coverage + examples"), shown count, skipped count.
   */
  protected function summarizePartAttrs(array $parts): array {
    $union = [];
    $examples = [];
    $count = 0;
    foreach ($parts as $part) {
      if (!is_array($part)) {
        continue;
      }
      $count++;
      foreach ($part as $key => $value) {
        $key = (string) $key;
        if ($key === '' || str_starts_with($key, '_') || $value === NULL || $value === '') {
          continue;
        }
        if (!isset($union[$key])) {
          $union[$key] = 0;
          $examples[$key] = [];
        }
        $union[$key]++;
        if (is_scalar($value) && count($examples[$key]) < 3) {
          $text = $this->formatAttrValue($value);
          if (!in_array($text, $examples[$key], TRUE)) {
            $examples[$key][] = $text;
          }
        }
      }
    }
    ksort($union);
    $items = [];
    $shown = 0;
    $skipped = 0;
    foreach ($union as $key => $covered) {
      if ($shown >= self::MAX_ATTRS) {
        $skipped++;
        continue;
      }
      $suffix = $examples[$key] !== []
        ? ' (ex. ' . implode(', ', $examples[$key]) . ')'
        : '';
      $items[] = $key . ' : ' . $covered . '/' . $count . ' parties' . $suffix;
      $shown++;
    }
    return [$items, $shown, $skipped];
  }

  /**
   * Formats one attribute value for display.
   */
  protected function formatAttrValue(mixed $value): string {
    if (is_bool($value)) {
      return $value ? $this->t('Yes')->render() : $this->t('No')->render();
    }
    if (is_scalar($value)) {
      $text = (string) $value;
    }
    else {
      $text = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if (mb_strlen($text) > 120) {
      $text = mb_substr($text, 0, 120) . '…';
    }
    return $text;
  }

}

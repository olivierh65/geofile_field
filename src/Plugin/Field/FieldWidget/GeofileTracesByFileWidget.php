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

    $element += [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['geofile-traces-by-file']],
      '#attached' => ['library' => ['geofile_field/traces_by_file']],
    ];

    $selected = [];
    foreach ($items->getValue() as $value) {
      if (!empty($value['target_id'])) {
        $selected[(int) $value['target_id']] = TRUE;
      }
    }

    $grouped = $this->loadTracesGroupedByFile(array_keys($selected));
    if ($grouped === []) {
      $element['empty'] = [
        '#markup' => $this->t('No trace imported yet. Import a GeoJSON file first.'),
      ];
      return $element;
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

    return $element;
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
   * Loads all viewable traces, grouped by source file.
   *
   * @param int[] $forceIds
   *   Trace IDs to include even if not viewable (already attached traces
   *   must stay manageable).
   *
   * @return array<int, array{fid: int, filename: string, traces: object[]}>
   *   Groups keyed by source file ID (0 = no file), each with filename and
   *   trace entities ordered by label.
   */
  protected function loadTracesGroupedByFile(array $forceIds): array {
    $storage = $this->entityTypeManager->getStorage('geofile_trace');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->sort('id', 'ASC')
      ->execute();
    $ids = array_map('intval', array_values($ids));
    foreach ($forceIds as $tid) {
      if (!in_array($tid, $ids, TRUE)) {
        $ids[] = $tid;
      }
    }
    if ($ids === []) {
      return [];
    }
    /** @var \Drupal\geofile_field\Entity\GeofileTrace[] $traces */
    $traces = $storage->loadMultiple($ids);

    $fileIds = [];
    foreach ($traces as $trace) {
      $fid = (int) ($trace->get('source_file')->target_id ?? 0);
      $fileIds[$fid] = $fid;
    }
    unset($fileIds[0]);
    $filenames = [];
    if ($fileIds !== []) {
      foreach ($this->entityTypeManager->getStorage('file')->loadMultiple($fileIds) as $fid => $file) {
        $filenames[(int) $fid] = $file->getFilename();
      }
    }

    $groups = [];
    foreach ($traces as $trace) {
      $fid = (int) ($trace->get('source_file')->target_id ?? 0);
      $groups[$fid]['fid'] = $fid;
      $groups[$fid]['filename'] = $filenames[$fid] ?? $this->t('No source file')->render();
      $groups[$fid]['traces'][] = $trace;
    }
    // Files alphabetically (unknown file last), traces by label.
    uasort($groups, static function (array $a, array $b): int {
      if ($a['fid'] === 0) {
        return 1;
      }
      if ($b['fid'] === 0) {
        return -1;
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
   * Builds the checkbox title for a trace.
   */
  protected function traceTitle($trace): string {
    $label = trim((string) $trace->label());
    if ($label === '') {
      $label = 'Trace #' . $trace->id();
    }
    $geomType = trim((string) ($trace->get('geom_type')->value ?? ''));
    return $geomType !== '' ? $label . ' · ' . $geomType : $label;
  }

  /**
   * Builds the attributes summary for a trace.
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

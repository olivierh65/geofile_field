<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\geofile_field\Service\GeofileImporter;

/**
 * Defines a reusable Geofile import rules preset (config entity).
 *
 * Stores normalized import options (filter groups, conditional style and
 * label rules, per-value styles, label settings) so editors can re-apply
 * the same tuning to files carrying the same attributes. Presets are
 * managed from the GeoJSON import form (apply / save-as / delete) and
 * have no standalone UI, hence no links or dedicated handlers.
 *
 * @ConfigEntityType(
 *   id = "geofile_rules_preset",
 *   label = @Translation("Geofile rules preset"),
 *   label_collection = @Translation("Geofile rules presets"),
 *   entity_keys = {
 *     "id" = "id",
 *     "label" = "label",
 *     "uuid" = "uuid"
 *   },
 *   config_prefix = "geofile_rules_preset",
 *   config_export = {
 *     "id",
 *     "label",
 *     "description",
 *     "style_attr",
 *     "styles",
 *     "default_style",
 *     "label_attrs",
 *     "label_sep",
 *     "label_template",
 *     "filter_groups",
 *     "style_rules",
 *     "label_rules",
 *   },
 *   admin_permission = "add geofile traces",
 * )
 */
class GeofileRulesPreset extends ConfigEntityBase {

  /**
   * Free-text description (shown in the import form preset list).
   */
  protected string $description = '';

  /**
   * Style attribute (legacy per-value mapping), or '' (uniform).
   */
  protected string $style_attr = '';

  /**
   * Per-value styles as pairs (config-schema friendly, dynamic keys
   * avoided): [['value', 'color', 'weight', 'dashArray', 'label'], ...].
   */
  protected array $styles = [];

  /**
   * Default style (subset of color/weight/dashArray keys).
   */
  protected array $default_style = [];

  /**
   * Label attributes (ordered) for concatenation fallback.
   */
  protected array $label_attrs = [];

  /**
   * Concatenation separator.
   */
  protected string $label_sep = ' ';

  /**
   * Global label template ("{TEX} - {TEX1}"), or ''.
   */
  protected string $label_template = '';

  /**
   * Import filter groups (OU of ET, normalized).
   */
  protected array $filter_groups = [];

  /**
   * Conditional style rules (normalized, first match wins).
   */
  protected array $style_rules = [];

  /**
   * Conditional label rules (normalized, first match wins).
   */
  protected array $label_rules = [];

  /**
   * Returns stored options as normalized import options.
   *
   * @return array
   *   Same shape as GeofileImporter::normalizeImportOptions().
   */
  public function getImportOptions(): array {
    $styles = [];
    foreach ($this->styles as $row) {
      if (!is_array($row) || !isset($row['value'])) {
        continue;
      }
      // normalizeImportOptions() expects 'dash' (normalized to dashArray).
      $entry = [];
      if (isset($row['color']) && is_string($row['color']) && $row['color'] !== '') {
        $entry['color'] = $row['color'];
      }
      if (isset($row['weight']) && $row['weight'] !== '' && $row['weight'] !== NULL) {
        $entry['weight'] = $row['weight'];
      }
      if (isset($row['dashArray']) && is_string($row['dashArray']) && $row['dashArray'] !== '') {
        $entry['dash'] = $row['dashArray'];
      }
      if (isset($row['label']) && is_string($row['label']) && $row['label'] !== '') {
        $entry['label'] = $row['label'];
      }
      $styles[(string) $row['value']] = $entry;
    }
    $default = [];
    if (isset($this->default_style['color']) && is_string($this->default_style['color'])) {
      $default['color'] = $this->default_style['color'];
    }
    if (isset($this->default_style['weight']) && $this->default_style['weight'] !== '' && $this->default_style['weight'] !== NULL) {
      $default['weight'] = $this->default_style['weight'];
    }
    if (isset($this->default_style['dashArray']) && is_string($this->default_style['dashArray'])) {
      $default['dash'] = $this->default_style['dashArray'];
    }
    return GeofileImporter::normalizeImportOptions([
      'style_attr' => $this->style_attr,
      'styles' => $styles,
      'default_style' => $default,
      'label_attrs' => $this->label_attrs,
      'label_sep' => $this->label_sep,
      'label_template' => $this->label_template,
      'style_rules' => $this->style_rules,
      'label_rules' => $this->label_rules,
      'filter_groups' => $this->filter_groups,
    ]);
  }

  /**
   * Stores normalized import options (as produced at import time).
   *
   * @param array $options
   *   Normalized options (GeofileImporter::normalizeImportOptions()).
   *
   * @return $this
   */
  public function setImportOptions(array $options): static {
    $this->style_attr = trim((string) ($options['style_attr'] ?? ''));
    $pairs = [];
    foreach ((array) ($options['styles'] ?? []) as $val => $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $row = ['value' => (string) $val];
      if (isset($entry['color'])) {
        $row['color'] = $entry['color'];
      }
      if (isset($entry['weight'])) {
        $row['weight'] = $entry['weight'];
      }
      if (isset($entry['dashArray'])) {
        $row['dashArray'] = $entry['dashArray'];
      }
      if (isset($entry['label'])) {
        $row['label'] = $entry['label'];
      }
      $pairs[] = $row;
    }
    $this->styles = $pairs;
    $this->default_style = is_array($options['default_style'] ?? NULL) ? $options['default_style'] : [];
    $this->label_attrs = array_values(array_map('strval', (array) ($options['label_attrs'] ?? [])));
    $this->label_sep = (string) ($options['label_sep'] ?? ' ');
    $this->label_template = (string) ($options['label_template'] ?? '');
    $this->filter_groups = array_values((array) ($options['filter_groups'] ?? []));
    // Stockage fidèle au schéma : le style d'une règle ne porte jamais de
    // libellé imbriqué (le label est frère, pas enfant).
    $this->style_rules = array_map(static function ($rule) {
      if (!is_array($rule)) {
        return $rule;
      }
      if (isset($rule['style']) && is_array($rule['style'])) {
        unset($rule['style']['label']);
      }
      return $rule;
    }, array_values((array) ($options['style_rules'] ?? [])));
    $this->label_rules = array_values((array) ($options['label_rules'] ?? []));
    return $this;
  }

}

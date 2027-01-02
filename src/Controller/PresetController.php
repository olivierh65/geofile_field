<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\geofile_field\Entity\GeofileRulesPreset;
use Drupal\geofile_field\Service\GeofileImporter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the saved Geofile rules presets (inspect before reusing).
 *
 * Each row summarizes the stored tuning (filter, styles, labels) so
 * editors can check a preset's content before applying it from the
 * GeoJSON import form. Presets are created/updated from that form; here
 * they can be opened for use or deleted.
 */
class PresetController extends ControllerBase {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManagerService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Renders the presets overview table.
   *
   * @return array
   *   A render array.
   */
  public function listing(): array {
    $build['#cache'] = [
      'contexts' => ['user.permissions'],
      'tags' => ['config:geofile_rules_preset_list'],
      'max-age' => 0,
    ];
    $build['info'] = [
      '#markup' => '<p>' . $this->t('Saved import tunings (filter, conditional styles and labels). Apply them from the <a href=":url">GeoJSON import form</a> on files carrying the same attributes; the form warns about attributes missing from the file. Same name = update when saving again.', [':url' => Url::fromRoute('geofile_field.import')->toString()]) . '</p>',
    ];
    $presets = $this->loadPresets();
    if ($presets === []) {
      $build['empty'] = [
        '#markup' => '<p>' . $this->t('No saved preset yet. Tune filter, styles and labels in the <a href=":url">GeoJSON import form</a>, then freeze them under a name.', [':url' => Url::fromRoute('geofile_field.import')->toString()]) . '</p>',
      ];
      return $build;
    }
    $rows = [];
    foreach ($presets as $id => $preset) {
      $options = $preset->getImportOptions();
      $operations = [
        'use' => [
          'title' => $this->t('Utiliser (import)'),
          'url' => Url::fromRoute('geofile_field.import'),
        ],
        'delete' => [
          'title' => $this->t('Supprimer'),
          'url' => Url::fromRoute('geofile_field.preset_delete', ['preset' => $id]),
        ],
      ];
      $rows[] = [
        'name' => [
          'data' => [
            '#markup' => '<strong>' . Html::escape((string) $preset->label()) . '</strong><br><small>' . Html::escape((string) $id) . '</small>',
          ],
        ],
        'filter' => $this->describeGroups((array) ($options['filter_groups'] ?? [])),
        'styles' => $this->describeStyles($options),
        'labels' => $this->describeLabels($options),
        'operations' => [
          'data' => [
            '#type' => 'operations',
            '#links' => $operations,
          ],
        ],
      ];
    }
    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Jeu'),
        $this->t('Filtre'),
        $this->t('Styles'),
        $this->t('Labels'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No preset.'),
    ];
    return $build;
  }

  /**
   * Loads presets sorted by label.
   *
   * @return array<string, \Drupal\geofile_field\Entity\GeofileRulesPreset>
   */
  protected function loadPresets(): array {
    $storage = $this->entityTypeManagerService->getStorage('geofile_rules_preset');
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

  /**
   * One-line summary of filter groups (same grammar as the import form).
   */
  protected function describeGroups(array $groups): string {
    $labels = GeofileImporter::filterOpLabels();
    $parts = [];
    foreach ($groups as $group) {
      $conds = is_array($group) ? ($group['conditions'] ?? []) : [];
      $bits = [];
      foreach ((array) $conds as $cond) {
        if (!is_array($cond) || trim((string) ($cond['attr'] ?? '')) === '') {
          continue;
        }
        $bits[] = $this->describeCondition($cond, $labels);
      }
      if ($bits !== []) {
        $parts[] = '(' . implode(' ET ', $bits) . ')';
      }
    }
    return $parts === [] ? '—' : implode(' OU ', $parts);
  }

  /**
   * One-line summary of a filter condition.
   */
  protected function describeCondition(array $cond, array $labels): string {
    $attr = (string) ($cond['attr'] ?? '');
    $op = (string) ($cond['op'] ?? 'in');
    $values = array_map(
      static fn($v) => $v === GeofileImporter::FILTER_EMPTY ? '(vide)' : (string) $v,
      (array) ($cond['values'] ?? [])
    );
    switch ($op) {
      case 'in':
        return $attr . ' parmi (' . implode(', ', $values) . ')';

      case 'not_in':
        return $attr . ' ' . ($labels[$op] ?? $op) . ' (' . implode(', ', $values) . ')';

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

  /**
   * Summarizes the style tuning (base mapping + conditional rules).
   */
  protected function describeStyles(array $options): string {
    $bits = [];
    if (($options['style_attr'] ?? '') !== '') {
      $bits[] = $this->t('par @attr (@n val.)', [
        '@attr' => $options['style_attr'],
        '@n' => count($options['styles'] ?? []),
      ]);
    }
    elseif (($options['default_style'] ?? []) !== []) {
      $bits[] = $this->t('défaut @style', ['@style' => $this->describeStyle($options['default_style'])]);
    }
    foreach ((array) ($options['style_rules'] ?? []) as $rule) {
      if (!is_array($rule) || empty($rule['filter_groups'])) {
        continue;
      }
      $then = $this->describeStyle($rule['style'] ?? []);
      if (isset($rule['label']) && trim((string) $rule['label']) !== '') {
        $then .= ' « ' . trim((string) $rule['label']) . ' »';
      }
      $name = trim((string) ($rule['name'] ?? ''));
      $bits[] = ($name !== '' ? $name . ' : ' : '') . 'SI ' . $this->describeGroups($rule['filter_groups']) . ' → ' . ($then !== '' ? $then : '—');
    }
    $texts = array_map(static fn($b) => (string) $b, $bits);
    return $texts === [] ? '—' : implode(' ; ', $texts);
  }

  /**
   * Summarizes the label tuning (template, concatenation, rules).
   */
  protected function describeLabels(array $options): string {
    $bits = [];
    foreach ((array) ($options['label_rules'] ?? []) as $rule) {
      if (!is_array($rule) || trim((string) ($rule['label'] ?? '')) === '') {
        continue;
      }
      $name = trim((string) ($rule['name'] ?? ''));
      $where = !empty($rule['filter_groups']) ? 'SI ' . $this->describeGroups($rule['filter_groups']) . ' → ' : '';
      $bits[] = ($name !== '' ? $name . ' : ' : '') . $where . trim((string) $rule['label']);
    }
    if (trim((string) ($options['label_template'] ?? '')) !== '') {
      $bits[] = $this->t('gabarit @tpl', ['@tpl' => trim((string) $options['label_template'])]);
    }
    if (($options['label_attrs'] ?? []) !== []) {
      $bits[] = implode(' + ', array_map('strval', (array) $options['label_attrs']));
    }
    $texts = array_map(static fn($b) => (string) $b, $bits);
    return $texts === [] ? '—' : implode(' ; ', $texts);
  }

  /**
   * Summarizes a Leaflet style entry (color/weight/dashArray).
   */
  protected function describeStyle(array $style): string {
    $bits = [];
    if (isset($style['color']) && is_string($style['color']) && $style['color'] !== '') {
      $bits[] = $style['color'];
    }
    if (isset($style['weight'])) {
      $bits[] = 'l' . (int) $style['weight'];
    }
    if (isset($style['dashArray']) && is_string($style['dashArray']) && $style['dashArray'] !== '') {
      $bits[] = $style['dashArray'];
    }
    return implode('/', $bits);
  }

}

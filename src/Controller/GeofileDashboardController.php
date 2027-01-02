<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofile_field\Service\GeofileImporter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Dashboard page aggregating Geofile admin operations.
 *
 * Shows key stats, action cards for the four admin pages, and a recent
 * files table with quick operations. The dashboard itself is permission-
 * gated: any of 'view geofile traces', 'add geofile traces', or
 * 'delete geofile traces' grants access (OR logic via comma delimiter).
 */
class GeofileDashboardController extends ControllerBase {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManagerService,
    protected GeofileImporter $importer,
    protected AccountProxyInterface $currentUserService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('geofile_field.importer'),
      $container->get('current_user'),
    );
  }

  /**
   * Renders the Geofile admin dashboard.
   *
   * @return array
   *   A render array.
   */
  public function overview(): array {
    $stats = $this->computeStats();
    $recent = $this->getRecentFiles();

    $build['#cache'] = [
      'contexts' => ['user.permissions'],
      'tags' => ['geofile_trace_list', 'geofile_rules_preset_list'],
      'max-age' => 60,
    ];

    // Header + stats cards.
    $build['header'] = [
      '#markup' => '<h1>' . $this->t('Geofile dashboard') . '</h1>',
    ];

    $build['stats'] = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Source files: @n', ['@n' => $stats['source_files']]),
        $this->t('Editable traces: @n', ['@n' => $stats['editable_traces']]),
        $this->t('Background traces: @n', ['@n' => $stats['background_traces']]),
        $this->t('Files without traces: @n', ['@n' => $stats['no_source_files']]),
        $this->t('Rules presets: @n', ['@n' => $stats['presets']]),
      ],
      '#attributes' => ['class' => ['geofile-dashboard-stats']],
    ];

    // Action cards (permission-filtered).
    $build['actions'] = $this->buildActionCards();

    // Recent files table (last 10, most recent first).
    if ($recent !== []) {
      $build['recent'] = $this->buildRecentTable($recent);
    }
    else {
      $build['recent'] = [
        '#markup' => '<p>' . $this->t('No source file yet. <a href=":url">Import a GeoJSON file</a> first.', [':url' => Url::fromRoute('geofile_field.import')->toString()]) . '</p>',
      ];
    }

    return $build;
  }

  /**
   * Computes aggregate statistics for the dashboard.
   */
  protected function computeStats(): array {
    // Source files in public://geofile/
    $fids = $this->entityTypeManagerService->getStorage('file')->getQuery()
      ->accessCheck(TRUE)
      ->condition('uri', 'public://geofile/%')
      ->execute();
    $source_files = count($fids);

    $editable_traces = 0;
    $background_traces = 0;
    $no_source_files = 0;

    if ($fids !== []) {
      $trace_storage = $this->entityTypeManagerService->getStorage('geofile_trace');
      foreach ($fids as $fid) {
        $trace_count = $trace_storage->getQuery()
          ->accessCheck(TRUE)
          ->condition('source_file', $fid)
          ->count()
          ->execute();
        if ($trace_count === 0) {
          $no_source_files++;
        }
        else {
          $editable_traces += $trace_storage->getQuery()
            ->accessCheck(TRUE)
            ->condition('source_file', $fid)
            ->condition('kind', GeofileTrace::KIND_TRACE)
            ->count()
            ->execute();
          $background_traces += $trace_storage->getQuery()
            ->accessCheck(TRUE)
            ->condition('source_file', $fid)
            ->condition('kind', GeofileTrace::KIND_BACKGROUND)
            ->count()
            ->execute();
        }
      }
    }

    // Config entity presets (provided by geofile_styles; count only when
    // the module is present so the dashboard works without it).
    $presets = NULL;
    if (\Drupal::moduleHandler()->moduleExists('geofile_styles')) {
      $preset_storage = $this->entityTypeManagerService->getStorage('geofile_rules_preset');
      $preset_ids = $preset_storage->getQuery()
        ->accessCheck(FALSE)
        ->execute();
      $presets = count($preset_ids);
    }

    return [
      'source_files' => $source_files,
      'editable_traces' => $editable_traces,
      'background_traces' => $background_traces,
      'no_source_files' => $no_source_files,
      'presets' => $presets,
    ];
  }

  /**
   * Returns the 10 most recent source files (by file ID descending).
   */
  protected function getRecentFiles(): array {
    $fids = $this->entityTypeManagerService->getStorage('file')->getQuery()
      ->accessCheck(TRUE)
      ->condition('uri', 'public://geofile/%')
      ->sort('fid', 'DESC')
      ->range(0, 10)
      ->execute();
    if ($fids === []) {
      return [];
    }
    $files = $this->entityTypeManagerService->getStorage('file')->loadMultiple($fids);
    $result = [];
    foreach ($files as $fid => $file) {
      $trace_storage = $this->entityTypeManagerService->getStorage('geofile_trace');
      $total = $trace_storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('source_file', $fid)
        ->count()
        ->execute();
      $editable = $trace_storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('source_file', $fid)
        ->condition('kind', GeofileTrace::KIND_TRACE)
        ->count()
        ->execute();
      $background = $trace_storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('source_file', $fid)
        ->condition('kind', GeofileTrace::KIND_BACKGROUND)
        ->count()
        ->execute();
      $result[] = [
        'file' => $file,
        'total_traces' => $total,
        'editable_traces' => $editable,
        'background_traces' => $background,
      ];
    }
    return $result;
  }

  /**
   * Builds the action cards area (permission-aware).
   */
  protected function buildActionCards(): array {
    $can_import = $this->currentUserService->hasPermission('add geofile traces');
    $can_delete = $this->currentUserService->hasPermission('delete geofile traces');
    $can_view = $this->currentUserService->hasPermission('view geofile traces');

    $cards = [];

    if ($can_import) {
      $cards[] = [
        'title' => $this->t('Import GeoJSON traces'),
        'description' => $this->t('Upload a GeoJSON FeatureCollection or GeoPackage; create editable traces, background layers, or merged layers.'),
        'route' => 'geofile_field.import',
        'icon' => 'cloud-upload',
      ];
    }
    if ($can_delete || $can_view) {
      $cards[] = [
        'title' => $this->t('Source files'),
        'description' => $this->t('Manage GeoJSON source archives: view details, inspect traces, rename display name, delete unused files.'),
        'route' => 'geofile_field.files_admin',
        'icon' => 'file',
      ];
    }
    if ($can_view) {
      $cards[] = [
        'title' => $this->t('Traces (control)'),
        'description' => $this->t('Browse all traces across files: geometry, attributes, style, preview, compare revisions, download source.'),
        'route' => 'geofile_field.traces_admin',
        'icon' => 'search',
      ];
    }
    if ($can_import && \Drupal::moduleHandler()->moduleExists('geofile_styles')) {
      $cards[] = [
        'title' => $this->t('Rules presets'),
        'description' => $this->t('Saved import rules (filters, styles, labels). Apply, edit, or delete presets used during import.'),
        'route' => 'geofile_styles.presets',
        'icon' => 'settings',
      ];
    }

    $build = [];
    foreach ($cards as $card) {
      $build[] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['geofile-dashboard-card']],
        'icon' => ['#markup' => '<span class="geofile-card-icon ' . $card['icon'] . '"></span>'],
        'title' => ['#markup' => '<h3>' . $card['title'] . '</h3>'],
        'description' => ['#markup' => '<p>' . $card['description'] . '</p>'],
        'link' => [
          '#type' => 'link',
          '#title' => $this->t('Open'),
          '#url' => Url::fromRoute($card['route']),
          '#attributes' => ['class' => ['button', 'button--primary']],
        ],
      ];
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['geofile-dashboard-action-cards']],
      'cards' => $build,
    ];
  }

  /**
   * Builds the recent files table.
   */
  protected function buildRecentTable(array $recent): array {
    $can_delete = $this->currentUserService->hasPermission('delete geofile traces');
    $can_view = $this->currentUserService->hasPermission('view geofile traces');
      $labels = $this->loadCustomLabels();

    $rows = [];
    foreach ($recent as $item) {
      $file = $item['file'];
      $fid = (int) $file->id();
      $display_name = $labels[(string) $fid] ?? $file->getFilename();
      $operations = [];
      if ($can_view) {
        $operations['detail'] = [
          'title' => $this->t('Détail (@n)', ['@n' => $item['total_traces']]),
          'url' => Url::fromRoute('geofile_field.file_detail', ['file' => $fid]),
        ];
      }
      if ($can_delete) {
        $operations['rename'] = [
          'title' => $this->t('Renommer l\'affichage'),
          'url' => Url::fromRoute('geofile_field.file_rename', ['file' => $fid]),
        ];
        $operations['delete_unused'] = [
          'title' => $this->t('Supprimer le fichier (si inutilisé)'),
          'url' => Url::fromRoute('geofile_field.file_delete_unused', ['file' => $fid]),
        ];
      }
      $rows[] = [
        'name' => [
          'data' => [
            '#type' => 'link',
            '#title' => $display_name,
            '#url' => Url::fromRoute('geofile_field.file_detail', ['file' => $fid]),
          ],
        ],
        'size' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create((int) $file->getSize()), fn() => format_size((int) $file->getSize())),
        'changed' => \Drupal::service('date.formatter')->format((int) $file->getChangedTime(), 'short'),
        'total' => $item['total_traces'],
        'editable' => $item['editable_traces'],
        'background' => $item['background_traces'],
        'operations' => [
          'data' => [
            '#type' => 'operations',
            '#links' => $operations,
          ],
        ],
      ];
    }

    return [
      '#type' => 'table',
      '#header' => [
        $this->t('File (display name)'),
        $this->t('Size'),
        $this->t('Updated'),
        $this->t('Traces (total)'),
        $this->t('Editable'),
        $this->t('Background'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#caption' => $this->t('10 most recent source files (by file ID).'),
      '#empty' => $this->t('No source file.'),
    ];
  }

  /**
   * Loads all custom display labels from the keyvalue store.
   *
   * @return array<int, string>
   */
  protected function loadCustomLabels(): array {
    $labels = \Drupal::keyValue('geofile_field.source_labels')->getAll();
    return is_array($labels) ? $labels : [];
  }

}

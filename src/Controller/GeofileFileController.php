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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lists GeoJSON source files with their trace counts and delete operations.
 *
 * Files are the permanent archives in public://geofile/ referenced by
 * traces via source_file. From here editors can delete the traces of a
 * file only (the archive is kept for re-import) or the file together with
 * all its traces.
 */
class GeofileFileController extends ControllerBase {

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
   * Renders the source files overview table.
   *
   * @return array
   *   A render array.
   */
  public function overview(): array {
    $fids = $this->entityTypeManagerService->getStorage('file')->getQuery()
      ->accessCheck(TRUE)
      ->condition('uri', 'public://geofile/%', 'LIKE')
      ->sort('filename')
      ->execute();
    // Cache : les compteurs changent à chaque import/suppression.
    $build['#cache'] = [
      'contexts' => ['user.permissions'],
      'tags' => ['geofile_trace_list'],
      'max-age' => 60,
    ];
    $build['info'] = [
      '#markup' => '<p>' . $this->t('Source archives imported as traces. Deleting traces detaches them from every map first. Deleting a file also removes its physical file when nothing else uses it.') . '</p>',
    ];
    if ($fids === []) {
      $build['empty'] = [
        '#markup' => '<p>' . $this->t('No source file yet. <a href=":url">Import a GeoJSON file</a> first.', [':url' => Url::fromRoute('geofile_field.import')->toString()]) . '</p>',
      ];
      return $build;
    }
    /** @var \Drupal\file\Entity\File[] $files */
    $files = $this->entityTypeManagerService->getStorage('file')->loadMultiple($fids);
    $can_rename = $this->currentUserService->hasPermission('add geofile traces');
    $rows = [];
    foreach ($files as $fid => $file) {
      $traces = $this->countByKind((int) $fid, GeofileTrace::KIND_TRACE);
      $background = $this->countByKind((int) $fid, GeofileTrace::KIND_BACKGROUND);
      $crs = $this->detectCrsLabel($file);
      $operations = [];
      $operations['detail'] = [
        'title' => $this->t('Détail (@n)', ['@n' => $traces + $background]),
        'url' => Url::fromRoute('geofile_field.file_detail', ['file' => $fid]),
      ];
      if ($can_rename) {
        $operations['rename'] = [
          'title' => $this->t('Renommer l’affichage'),
          'url' => Url::fromRoute('geofile_field.file_rename', ['file' => $fid]),
        ];
      }
      if ($traces + $background > 0) {
        $operations['inspect'] = [
          'title' => $this->t('Contrôler les traces (@n)', ['@n' => $traces + $background]),
          'url' => Url::fromRoute('geofile_field.traces_admin', [], ['query' => ['fid' => $fid]]),
        ];
        $operations['delete_traces'] = [
          'title' => $this->t('Delete traces (@n)', ['@n' => $traces + $background]),
          'url' => Url::fromRoute('geofile_field.file_delete_traces', ['file' => $fid]),
        ];
      }
      else {
        $operations['delete_unused'] = [
          'title' => $this->t('Delete unused file'),
          'url' => Url::fromRoute('geofile_field.file_delete_unused', ['file' => $fid]),
        ];
      }
      $operations['delete_file'] = [
        'title' => $this->t('Delete file + traces'),
        'url' => Url::fromRoute('geofile_field.file_delete', ['file' => $fid]),
      ];
      $rows[] = [
        'file' => ['data' => $this->renderFileCell($file)],
        'size' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create((int) $file->getSize()), fn() => format_size((int) $file->getSize())),
        'changed' => \Drupal::service('date.formatter')->format((int) $file->getChangedTime(), 'short'),
        'crs' => $crs,
        'traces' => $traces,
        'background' => $background,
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
        $this->t('File'),
        $this->t('Size'),
        $this->t('Updated'),
        $this->t('CRS'),
        $this->t('Editable traces'),
        $this->t('Background traces'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No source file.'),
    ];
    return $build;
  }

  /**
   * Détail d'un fichier source : infos + liste de ses traces.
   *
   * Chaque trace a un bouton "Détails" (popup modale : infos + géométrie)
   * et un bouton "Supprimer" (confirmation, détachée des cartes avant
   * suppression, archive conservée).
   */
  public function detail(int $file, Request $request): array {
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $file_entity = $this->entityTypeManagerService->getStorage('file')->load($file);
    if (!$file_entity instanceof File || !GeofileImporter::isAllowedSourceFile($file_entity)) {
      throw new NotFoundHttpException();
    }
    $fid = (int) $file_entity->id();
    $can_delete = $this->currentUserService->hasPermission('delete geofile traces');

    $build['#attached']['library'][] = 'core/drupal.dialog.ajax';
    $build['#attached']['library'][] = 'geofile_field/trace_inspect';
    // Cache : pager (page=…) + contenu sensible aux suppressions.
    $build['#cache'] = [
      'contexts' => ['url.query_args', 'user.permissions'],
      'tags' => ['geofile_trace_list'],
      'max-age' => 60,
    ];
    $build['back'] = [
      '#type' => 'link',
      '#title' => $this->t('← Retour aux fichiers'),
      '#url' => Url::fromRoute('geofile_field.files_admin'),
      '#attributes' => ['class' => ['geofile-inspect-back']],
    ];

    $traces_total = $this->countByKind($fid, GeofileTrace::KIND_TRACE);
    $background_total = $this->countByKind($fid, GeofileTrace::KIND_BACKGROUND);
    $file_crs = $this->detectCrsLabel($file_entity);
    $needs_reproject = $file_crs !== 'EPSG:4326' && $file_crs !== '—' && ($traces_total + $background_total) > 0;
    $build['info'] = [
      '#type' => 'table',
      '#caption' => $this->t('Fichier : @name', ['@name' => $file_entity->getFilename()]),
      '#rows' => [
        [$this->t('Nom'), $this->customDisplayName($file_entity)],
        [$this->t('Taille'), \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create((int) $file_entity->getSize()), fn() => format_size((int) $file_entity->getSize()))],
        [$this->t('URI'), (string) $file_entity->getFileUri()],
        [$this->t('Modifié'), \Drupal::service('date.formatter')->format((int) $file_entity->getChangedTime(), 'short')],
        [$this->t('CRS déclaré'), $file_crs . ($needs_reproject ? ' ' . $this->t('(coordonnées natives : reprojection requise pour affichage)') : ' ' . $this->t('(stockage EPSG:4326)') )],
        [$this->t('Traces éditables (SVG)'), $traces_total],
        [$this->t('Fonds (Canvas)'), $background_total],
      ],
    ];

    // File-level operations: rename display name (add permission) and
    // delete-unused (delete permission).
    $can_rename = $this->currentUserService->hasPermission('add geofile traces');
    $file_ops = [];
    if ($can_rename) {
      $file_ops['rename'] = [
        'title' => $this->t('Renommer l’affichage'),
        'url' => Url::fromRoute('geofile_field.file_rename', ['file' => $fid]),
      ];
    }
    if ($can_delete) {
      $file_ops['delete_unused'] = [
        'title' => $this->t('Delete unused file'),
        'url' => Url::fromRoute('geofile_field.file_delete_unused', ['file' => $fid]),
      ];
    }
    if ($file_ops !== []) {
      $build['file_operations'] = [
        'data' => [
          '#type' => 'operations',
          '#links' => $file_ops,
        ],
      ];
    }
    if ($needs_reproject && $this->currentUserService->hasPermission('edit geofile traces')) {
      $build['reproject'] = [
        '#type' => 'link',
        '#title' => $this->t('Reprojeter les traces vers EPSG:4326 (@crs → WGS84)', ['@crs' => $file_crs]),
        '#url' => Url::fromRoute('geofile_field.file_reproject', ['file' => $fid]),
        '#attributes' => ['class' => ['button', 'button--primary']],
      ];
    }

    $storage = $this->entityTypeManagerService->getStorage('geofile_trace');
    $ids = array_values($storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('source_file', $fid)
      ->sort('weight')
      ->sort('id')
      ->pager(50)
      ->execute());
    /** @var \Drupal\geofile_field\Entity\GeofileTrace[] $traces */
    $traces = $ids !== [] ? $storage->loadMultiple($ids) : [];

    $rows = [];
    foreach ($ids as $tid) {
      $trace = $traces[$tid] ?? NULL;
      if (!$trace instanceof GeofileTrace) {
        continue;
      }
      $is_background = $trace->get('kind')->value === GeofileTrace::KIND_BACKGROUND;
      $attrs = $this->decodeJson($trace->get('attrs')->value);
      $style = $this->decodeJson($trace->get('style')->value);
      $wkt_len = strlen((string) ($trace->get('geom_wkt')->value ?? ''));

      $links = [
        'details' => [
          'title' => $this->t('Détails'),
          'url' => Url::fromRoute('geofile_field.trace_dialog', ['trace' => $trace->id()]),
          'attributes' => [
            'class' => ['use-ajax'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => json_encode(['width' => 700]),
          ],
        ],
      ];
      if ($can_delete && $trace->access('delete', $this->currentUserService)) {
        $links['delete'] = [
          'title' => $this->t('Supprimer'),
          'url' => Url::fromRoute('geofile_field.trace_delete', ['file' => $fid, 'trace' => $trace->id()]),
        ];
      }
      $rows[] = [
        'id' => '#' . $trace->id(),
        'label' => $trace->label(),
        'kind' => $is_background ? $this->t('Fond (Canvas)') : $this->t('Trace (SVG)'),
        'geom' => ($trace->get('geom_type')->value ?? '?') . ' · ' . $this->formatBytes($wkt_len),
        'bbox' => $this->formatBbox($trace),
        'attrs' => $this->partAttrsLabel($attrs),
        'style' => $this->summarizeStyle($style),
        'changed' => \Drupal::service('date.formatter')->format((int) $trace->getChangedTime(), 'short'),
        'operations' => [
          'data' => [
            '#type' => 'operations',
            '#links' => $links,
          ],
        ],
      ];
    }

    $build['count'] = [
      '#markup' => '<p>' . $this->t('Traces du fichier : @shown affichée(s), @total au total. « Détails » ouvre la fiche de contrôle en popup (infos + géométrie), « Supprimer » détache puis supprime la trace après confirmation.', [
        '@shown' => count($rows),
        '@total' => $traces_total + $background_total,
      ]) . '</p>',
    ];
    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('ID'),
        $this->t('Label'),
        $this->t('Kind / rendu'),
        $this->t('Géométrie'),
        $this->t('BBox'),
        $this->t('Attributs'),
        $this->t('Style'),
        $this->t('MAJ'),
        $this->t('Opérations'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('Aucune trace pour ce fichier.'),
    ];
    $build['pager'] = ['#type' => 'pager'];

    return $build;
  }

  /**
   * Libellé CRS d'un fichier (canonique, jamais fatal).
   *
   * @return string
   *   'EPSG:4326', 'EPSG:2154', '—' (illisible) ou nom brut + ⚠ si non
   *   supporté.
   */
  protected function detectCrsLabel(File $file): string {
    try {
      return $this->importer->detectFileCrs($file);
    }
    catch (\RuntimeException $e) {
      try {
        $raw = \Drupal\geofile_field\GeoJsonStreamReader::detectCrs($file->getFileUri());
      }
      catch (\Exception) {
        $raw = NULL;
      }
      return $raw ? $raw . ' ⚠' : '—';
    }
    catch (\Exception) {
      return '—';
    }
  }

  /**
   * Display name of a source file: the custom label (keyvalue
   * geofile_field.source_labels) or the actual filename.
   */
  protected function customDisplayName(File $file): string {
    $labels = \Drupal::keyValue('geofile_field.source_labels')->getAll();
    $custom = $labels[(string) $file->id()] ?? '';
    return $custom !== '' ? $custom : $file->getFilename();
  }

  /**
   * Counts the traces of one file for one kind.
   */
  protected function countByKind(int $fid, string $kind): int {
    return (int) $this->entityTypeManagerService->getStorage('geofile_trace')->getQuery()
      ->accessCheck(TRUE)
      ->condition('source_file', $fid)
      ->condition('kind', $kind)
      ->count()
      ->execute();
  }

  /**
   * Render cell for the file column: custom display name (strong) with
   * the actual filename (small) when they differ; plain filename
   * otherwise.
   *
   * @param \Drupal\file\Entity\File $file
   *   Source file entity.
   *
   * @return array
   *   Render array for the table cell.
   */
  protected function renderFileCell(File $file): array {
    $labels = \Drupal::keyValue('geofile_field.source_labels')->getAll();
    $custom = $labels[(string) $file->id()] ?? '';
    $filename = $file->getFilename();
    if ($custom === '' || $custom === $filename) {
      return ['#plain_text' => $filename];
    }
    return [
      'label' => [
        '#markup' => '<strong>' . htmlspecialchars($custom, ENT_QUOTES) . '</strong>',
      ],
      'name' => [
        '#markup' => '<br><small>' . htmlspecialchars($filename, ENT_QUOTES) . '</small>',
      ],
    ];
  }

  /**
   * Décode un JSON champ (tolère NULL / déjà-décodé).
   */
  protected function decodeJson(mixed $raw): array {
    if (is_array($raw)) {
      return $raw;
    }
    if (is_string($raw) && $raw !== '') {
      $decoded = json_decode($raw, TRUE);
      if (is_array($decoded)) {
        return $decoded;
      }
    }
    return [];
  }

  /**
   * Synthèse des attributs d'origine d'une trace groupée (_part_attrs).
   *
   * @return array{count: int, stats: array<string, array{total: int, nulls: int, distinct: array<string, int>, truncated: bool}>}|null
   */
  protected function partAttrStats(array $attrs): ?array {
    $parts = $attrs['_part_attrs'] ?? NULL;
    if (!is_array($parts) || $parts === []) {
      return NULL;
    }
    $stats = [];
    $count = 0;
    foreach ($parts as $part) {
      if (!is_array($part)) {
        continue;
      }
      $count++;
      foreach ($part as $key => $val) {
        $key = (string) $key;
        if ($key === '') {
          continue;
        }
        if (!isset($stats[$key])) {
          $stats[$key] = ['total' => 0, 'nulls' => 0, 'distinct' => [], 'truncated' => FALSE];
        }
        $stat = &$stats[$key];
        if ($val === NULL) {
          $stat['nulls']++;
          unset($stat);
          continue;
        }
        $stat['total']++;
        $vkey = is_scalar($val) ? (string) $val : '(non-scalaire)';
        if (strlen($vkey) > 120) {
          $vkey = substr($vkey, 0, 120) . '…';
        }
        if (isset($stat['distinct'][$vkey])) {
          $stat['distinct'][$vkey]++;
        }
        elseif (count($stat['distinct']) < 100) {
          $stat['distinct'][$vkey] = 1;
        }
        else {
          $stat['truncated'] = TRUE;
        }
        unset($stat);
      }
    }
    if ($stats === [] || $count === 0) {
      return NULL;
    }
    ksort($stats);
    return ['count' => $count, 'stats' => $stats];
  }

  /**
   * Libellé compact de la colonne Attributs (traces groupées ou simples).
   *
   * @return string|\Stringable
   */
  protected function partAttrsLabel(array $attrs): string|\Stringable {
    $synthesis = $this->partAttrStats($attrs);
    if ($synthesis !== NULL) {
      $keys = array_keys($synthesis['stats']);
      return $synthesis['count'] . ' parties : ' . implode(', ', array_slice($keys, 0, 4)) . (count($keys) > 4 ? '…' : '');
    }
    $keys = array_keys($attrs);
    return count($keys) > 0
      ? count($keys) . ' : ' . implode(', ', array_slice($keys, 0, 4)) . (count($keys) > 4 ? '…' : '')
      : $this->t('—');
  }

  /**
   * BBox courte d'une trace.
   */
  protected function formatBbox(GeofileTrace $trace): string {
    try {
      $vals = [
        (float) $trace->get('bbox_minx')->value,
        (float) $trace->get('bbox_miny')->value,
        (float) $trace->get('bbox_maxx')->value,
        (float) $trace->get('bbox_maxy')->value,
      ];
    }
    catch (\Exception) {
      return '—';
    }
    return sprintf('%s,%s → %s,%s', round($vals[0], 3), round($vals[1], 3), round($vals[2], 3), round($vals[3], 3));
  }

  /**
   * Résumé style pour tableau.
   */
  protected function summarizeStyle(array $style): string|\Stringable {
    if ($style === []) {
      return $this->t('défaut');
    }
    $parts = [];
    foreach (['color', 'weight', 'opacity'] as $key) {
      if (isset($style[$key])) {
        $parts[] = $key . '=' . (is_scalar($style[$key]) ? (string) $style[$key] : '…');
      }
    }
    return $parts !== [] ? implode(', ', $parts) : $this->t('@n prop(s)', ['@n' => count($style)]);
  }

  /**
   * Octets formatés.
   */
  protected function formatBytes(int $bytes): string {
    if ($bytes < 1024) {
      return $bytes . ' o';
    }
    if ($bytes < 1048576) {
      return round($bytes / 1024, 1) . ' Ko';
    }
    return round($bytes / 1048576, 2) . ' Mo';
  }

}

<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofield\GeoPHP\GeoPHPInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\OpenModalDialogCommand;
use Drupal\geofile_field\Service\TraceManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Visualise les informations des traces pour contrôle.
 *
 * Liste filtrable (optionskind, type géométrique, fichier source, recherche)
 * + fiche détail par trace : identité/options, géométrie (WKT, bbox,
 * sommets, centroïde), attributs, style, fichier source, révisions,
 * cartes attachées et aperçu Leaflet (SVG si éditable, Canvas si fond).
 */
class TraceInspectController extends ControllerBase {

  /**
   * Nombre de traces par page admin.
   */
  public const PAGE_SIZE = 50;

  /**
   * Seuil WKT pour l'aperçu carte complet (au-delà : rectangle bbox).
   */
  public const PREVIEW_WKT_LIMIT = 500000;

  /**
   * Troncature d'affichage WKT inline.
   */
  public const WKT_DISPLAY_LIMIT = 2000;

  /**
   * Troncature WKT embarquée dans ?output=json.
   */
  public const JSON_WKT_LIMIT = 100000;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManagerService,
    protected GeoPHPInterface $geoPhp,
    protected AccountProxyInterface $currentUserService,
    protected TraceManager $traceManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('geofield.geophp'),
      $container->get('current_user'),
      $container->get('geofile_field.trace_manager'),
    );
  }

  /**
   * Cap de traces affichées par fichier (détail replié).
   */
  public const TRACES_PER_FILE = 200;

  /**
   * Liste de contrôle : fichiers sources, chacun avec ses traces en détail
   * replié (même format de lignes qu'avant, sans la colonne Fichier).
   */
  public function listing(Request $request): array {
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $kind = trim((string) $request->query->get('kind', 'all'));
    if (!in_array($kind, ['all', GeofileTrace::KIND_TRACE, GeofileTrace::KIND_BACKGROUND], TRUE)) {
      $kind = 'all';
    }
    $geom_type = trim((string) $request->query->get('geom_type', ''));
    $fid = max(0, (int) $request->query->get('fid', 0));
    $search = trim((string) $request->query->get('search', ''));

    $build['#attached']['library'][] = 'geofile_field/trace_inspect';
    // Cache : la page dépend des arguments de requête (sans ces contextes,
    // le rendu restait figé et les filtres semblaient inopérants).
    $build['#cache'] = [
      'contexts' => ['url.query_args', 'user.permissions'],
      'tags' => ['geofile_trace_list'],
      'max-age' => 60,
    ];
    $build['filters'] = [
      '#type' => 'details',
      '#title' => $this->t('Filtres (@count actives)', ['@count' => ($kind !== 'all' ? 1 : 0) + ($geom_type !== '' ? 1 : 0) + ($fid > 0 ? 1 : 0) + ($search !== '' ? 1 : 0)]),
      '#open' => ($kind !== 'all' || $geom_type !== '' || $fid > 0 || $search !== ''),
      'form' => [
        '#markup' => $this->filterFormMarkup($kind, $geom_type, $fid, $search),
      ],
    ];

    $storage = $this->entityTypeManagerService->getStorage('geofile_trace');
    $file_storage = $this->entityTypeManagerService->getStorage('file');

    // Fichiers concernés : un seul si fid filtré, sinon tous les archives
    // geofile triées par nom. Chaque fichier = un <details> replié.
    $files = [];
    if ($fid > 0) {
      $single = $file_storage->load($fid);
      if ($single instanceof File) {
        $files[$fid] = $single;
      }
    }
    else {
      $all_fids = $file_storage->getQuery()
        ->accessCheck(TRUE)
        ->condition('uri', 'public://geofile/%', 'LIKE')
        ->sort('filename')
        ->execute();
      if ($all_fids !== []) {
        $files = $file_storage->loadMultiple($all_fids);
      }
    }

    $groups = [];
    $total_matching = 0;
    foreach ($files as $file_fid => $file) {
      $file_fid = (int) $file_fid;
      $matching = (int) $this->traceQuery($storage, $kind, $geom_type, $search, $file_fid)->count()->execute();
      if ($matching === 0) {
        continue;
      }
      $ids = array_values($this->traceQuery($storage, $kind, $geom_type, $search, $file_fid)
        ->sort('changed', 'DESC')
        ->range(0, static::TRACES_PER_FILE)
        ->execute());
      $traces = $ids !== [] ? $storage->loadMultiple($ids) : [];
      $rows = [];
      foreach ($ids as $tid) {
        $trace = $traces[$tid] ?? NULL;
        if ($trace instanceof GeofileTrace) {
          $rows[] = $this->traceRow($trace, $file_fid);
        }
      }
      $total_matching += $matching;
      $groups[$file_fid] = [
        'file' => $file,
        'matching' => $matching,
        'truncated' => $matching > count($rows),
        'rows' => $rows,
      ];
    }

    // Traces sans fichier ("Sans fichier"), sauf filtre fid spécifique.
    if ($fid === 0) {
      $matching = (int) $this->traceQuery($storage, $kind, $geom_type, $search, 0)->count()->execute();
      if ($matching > 0) {
        $ids = array_values($this->traceQuery($storage, $kind, $geom_type, $search, 0)
          ->sort('changed', 'DESC')
          ->range(0, static::TRACES_PER_FILE)
          ->execute());
        $traces = $ids !== [] ? $storage->loadMultiple($ids) : [];
        $rows = [];
        foreach ($ids as $tid) {
          $trace = $traces[$tid] ?? NULL;
          if ($trace instanceof GeofileTrace) {
            $rows[] = $this->traceRow($trace, 0);
          }
        }
        $total_matching += $matching;
        $groups[0] = [
          'file' => NULL,
          'matching' => $matching,
          'truncated' => $matching > count($rows),
          'rows' => $rows,
        ];
      }
    }

    $build['count'] = [
      '#markup' => '<p>' . $this->t('@files fichier(s), @n trace(s) correspondante(s). Cliquez un ID pour la fiche de contrôle complète (options, géométrie, attributs, style, aperçu).', [
        '@files' => count($groups),
        '@n' => $total_matching,
      ]) . '</p>',
    ];

    if ($groups === []) {
      $build['empty'] = ['#markup' => '<p>' . $this->t('Aucune trace pour ces filtres.') . '</p>'];
      return $build;
    }

    // Ouvert d'office si un seul groupe (ex. filtre fid) pour éviter un
    // clic superflu ; sinon tout replié.
    $single_group = count($groups) === 1;
    foreach ($groups as $group_fid => $group) {
      $file = $group['file'];
      if ($file instanceof File) {
        $title = $this->t('@name (@n trace(s))', ['@name' => $file->getFilename(), '@n' => $group['matching']]);
      }
      else {
        $title = $this->t('Sans fichier (@n trace(s))', ['@n' => $group['matching']]);
      }
      $key = 'file_' . $group_fid;
      $build[$key] = [
        '#type' => 'details',
        '#title' => $title,
        '#open' => $single_group,
      ];
      if ($file instanceof File) {
        $build[$key]['info'] = [
          '#markup' => '<p>' . $this->t('Taille : @size · CRS : @crs · Modifié : @date · <a href=":url">Détail du fichier</a>', [
            '@size' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create((int) $file->getSize()), fn() => format_size((int) $file->getSize())),
            '@crs' => $this->fileCrsLabel($file),
            '@date' => \Drupal::service('date.formatter')->format((int) $file->getChangedTime(), 'short'),
            ':url' => Url::fromRoute('geofile_field.file_detail', ['file' => $group_fid])->toString(),
          ]) . '</p>',
        ];
      }
      $build[$key]['table'] = [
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
        '#rows' => $group['rows'],
      ];
      if ($group['truncated']) {
        $build[$key]['more'] = [
          '#markup' => '<p>' . $this->t('Affichage limité aux @n premières traces. <a href=":url">Détail du fichier</a> pour la liste complète paginée.', [
            '@n' => static::TRACES_PER_FILE,
            ':url' => $file instanceof File ? Url::fromRoute('geofile_field.file_detail', ['file' => $group_fid])->toString() : Url::fromRoute('geofile_field.traces_admin')->toString(),
          ]) . '</p>',
        ];
      }
    }

    return $build;
  }

  /**
   * Requête traces avec filtres de contrôle.
   *
   * @param int $file_fid
   *   Fid source (> 0), ou 0 pour les traces sans fichier.
   */
  protected function traceQuery($storage, string $kind, string $geom_type, string $search, int $file_fid) {
    $query = $storage->getQuery()->accessCheck(TRUE);
    if ($file_fid > 0) {
      $query->condition('source_file', $file_fid);
    }
    else {
      $query->notExists('source_file');
    }
    if ($kind !== 'all') {
      $query->condition('kind', $kind);
    }
    if ($geom_type !== '') {
      $query->condition('geom_type', $geom_type);
    }
    if ($search !== '') {
      $group = $query->orConditionGroup();
      if (ctype_digit($search)) {
        $group->condition('id', (int) $search);
      }
      $group->condition('label', '%' . $search . '%', 'LIKE');
      $query->condition($group);
    }
    return $query;
  }

  /**
   * Ligne de trace au format actuel (sans colonne Fichier).
   */
  protected function traceRow(GeofileTrace $trace, int $file_fid): array {
    $trace_kind = (string) $trace->get('kind')->value;
    $attrs = $this->decodeJson($trace->get('attrs')->value);
    $style = $this->decodeJson($trace->get('style')->value);
    $wkt = (string) ($trace->get('geom_wkt')->value ?? '');
    return [
      'id' => [
        'data' => [
          '#type' => 'link',
          '#title' => '#' . $trace->id(),
          '#url' => Url::fromRoute('geofile_field.trace_inspect', ['trace' => $trace->id()]),
        ],
      ],
      'label' => $trace->label(),
      'kind' => $trace_kind === GeofileTrace::KIND_BACKGROUND
        ? $this->t('Fond (Canvas)')
        : $this->t('Trace (SVG)'),
      'geom' => ($trace->get('geom_type')->value ?? '?') . ' · ' . $this->formatBytes(strlen($wkt)),
      'bbox' => $this->formatBbox($trace),
      'attrs' => $this->partAttrsLabel($attrs),
      'style' => $this->summarizeStyle($style),
      'changed' => \Drupal::service('date.formatter')->format((int) $trace->getChangedTime(), 'short'),
      'operations' => [
        'data' => [
          '#type' => 'operations',
          '#links' => $this->traceOperations($trace, $file_fid),
        ],
      ],
    ];
  }

  /**
   * Libellé CRS d'un fichier (jamais fatal).
   */
  protected function fileCrsLabel(File $file): string {
    try {
      return \Drupal::service('geofile_field.importer')->detectFileCrs($file);
    }
    catch (\Exception) {
      return '—';
    }
  }

  /**
   * Fiche de contrôle complète d'une trace.
   */
  public function detail(int $trace, Request $request) {
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $entity = $this->entityTypeManagerService->getStorage('geofile_trace')->load($trace);
    if (!$entity instanceof GeofileTrace) {
      throw new NotFoundHttpException('Trace not found.');
    }
    if (!$entity->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }

    // Sortie JSON de contrôle (?output=json) : dump borné, jamais de
    // géométrie multi-Mo inline.
    if ($request->query->get('output') === 'json') {
      return $this->detailJson($entity);
    }

    $kind = (string) $entity->get('kind')->value;
    $is_background = $kind === GeofileTrace::KIND_BACKGROUND;
    $wkt = (string) ($entity->get('geom_wkt')->value ?? '');
    $attrs = $this->decodeJson($entity->get('attrs')->value);
    $style = $this->decodeJson($entity->get('style')->value);
    $geo_summary = $this->summarizeGeometry($wkt);
    $fid = (int) ($entity->get('source_file')->target_id ?? 0);

    $build['#attached']['library'][] = 'geofile_field/trace_inspect';
    // Cache : sortie JSON (?output=…) + contenu invalidé à chaque révision
    // (tag geofile_trace:{id}, déjà invalidé par save/update).
    $build['#cache'] = [
      'contexts' => ['url.query_args', 'user.permissions'],
      'tags' => ['geofile_trace:' . $entity->id()],
      'max-age' => 60,
    ];
    $build['back'] = [
      '#type' => 'link',
      '#title' => $this->t('← Retour à la liste'),
      '#url' => Url::fromRoute('geofile_field.traces_admin'),
      '#attributes' => ['class' => ['geofile-inspect-back']],
    ];
    $build['title'] = [
      '#markup' => '<h2>' . $this->t('Trace #@id — @label (@kind, rendu @renderer)', [
        '@id' => $entity->id(),
        '@label' => $entity->label(),
        '@kind' => $is_background ? $this->t('fond') : $this->t('trace'),
        '@renderer' => $is_background ? 'Canvas' : 'SVG',
      ]) . '</h2>',
    ];

    // 1) Identité & options.
    $build['identity'] = [
      '#type' => 'details',
      '#title' => $this->t('1. Identité & options'),
      '#open' => TRUE,
      'table' => [
        '#type' => 'table',
        '#rows' => $this->identityRows($entity, $kind, $is_background, $wkt),
      ],
    ];

    // 2) Géométrie.
    $geom_rows = [
      [$this->t('Type'), $entity->get('geom_type')->value ?? $this->t('?')],
      [$this->t('BBox'), $this->formatBbox($entity, TRUE)],
      [$this->t('Taille WKT'), $this->formatBytes(strlen($wkt)) . ' (' . number_format(strlen($wkt), 0, ',', ' ') . ' ' . $this->t('car.') . ')'],
      [$this->t('Sommets (estim.)'), $geo_summary['vertices'] ?? $this->t('n/a')],
      [$this->t('Centroïde (bbox)'), $geo_summary['centroid'] ?? $this->t('n/a')],
      [$this->t('Géométrie valide'), !empty($geo_summary['valid']) ? $this->t('Oui') : $this->t('Non / illisible')],
    ];
    $build['geometry'] = [
      '#type' => 'details',
      '#title' => $this->t('2. Géométrie'),
      '#open' => TRUE,
      'table' => ['#type' => 'table', '#rows' => $geom_rows],
      'wkt_preview' => [
        '#markup' => '<p><strong>WKT (aperçu) :</strong><br><code>' . htmlspecialchars(mb_substr($wkt, 0, static::WKT_DISPLAY_LIMIT), ENT_QUOTES, 'UTF-8') . (strlen($wkt) > static::WKT_DISPLAY_LIMIT ? '…' : '') . '</code></p>',
      ],
      'wkt_full' => [
        '#type' => 'details',
        '#title' => $this->t('WKT complet (@size)', ['@size' => $this->formatBytes(strlen($wkt))]),
        '#open' => FALSE,
        'dump' => ['#markup' => $this->fullWktMarkup($wkt)],
      ],
    ];

    // 3) Attributs (tableaux fusionnés _part_* résumés : N éléments).
    // Traces groupées (couches/fonds) : les attributs d'origine vivent
    // dans _part_attrs (1 entrée par partie) — on affiche leur synthèse
    // (même présentation que "Analyser les attributs" à l'import), pas
    // les seules clés internes _*.
    $part_synthesis = $this->partAttrStats($attrs);
    $attr_rows = [];
    foreach ($attrs as $key => $value) {
      $attr_rows[] = [
        (string) $key,
        $this->summarizeAttrValue($value),
        is_scalar($value) ? gettype($value) : 'json',
      ];
    }
    $build['attrs'] = [
      '#type' => 'details',
      '#title' => $this->t('3. Attributs (@n)', ['@n' => $part_synthesis !== NULL ? count($part_synthesis['stats']) : count($attrs)]),
      '#open' => TRUE,
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Clé'), $this->t('Valeur'), $this->t('Type')],
        '#rows' => $attr_rows,
        '#empty' => $this->t('Aucun attribut stocké.'),
      ],
    ];
    if ($part_synthesis !== NULL) {
      $build['attrs']['parts'] = [
        '#type' => 'details',
        '#title' => $this->t('Attributs par partie (synthèse, @n parties)', ['@n' => $part_synthesis['count']]),
        '#open' => TRUE,
        'table' => [
          '#type' => 'table',
          '#header' => [$this->t('Attribut'), $this->t('Parties'), $this->t('Valeurs distinctes'), $this->t('Synthèse des valeurs')],
          '#rows' => $this->partAttrSynthesisRows($part_synthesis['stats'], $part_synthesis['count']),
          '#empty' => $this->t('Aucun attribut par partie.'),
        ],
      ];
    }
    $build['attrs']['json'] = [
      '#type' => 'details',
      '#title' => $this->t('JSON brut'),
      '#open' => FALSE,
      'dump' => ['#markup' => '<pre>' . htmlspecialchars(json_encode($this->truncateAttrArrays($attrs), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', ENT_QUOTES, 'UTF-8') . '</pre>'],
    ];

    // 4) Style.
    $style_rows = [];
    foreach ($style as $key => $value) {
      $style_rows[] = [(string) $key, is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE)];
    }
    $build['style'] = [
      '#type' => 'details',
      '#title' => $this->t('4. Style'),
      '#open' => TRUE,
      'swatch' => ['#markup' => $this->styleSwatchMarkup($style)],
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Propriété'), $this->t('Valeur')],
        '#rows' => $style_rows,
        '#empty' => $this->t('Style vide : rendu par défaut (trace rouge / fond gris).'),
      ],
      'json' => [
        '#type' => 'details',
        '#title' => $this->t('JSON brut'),
        '#open' => FALSE,
        'dump' => ['#markup' => '<pre>' . htmlspecialchars(json_encode($style, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', ENT_QUOTES, 'UTF-8') . '</pre>'],
      ],
    ];

    // 5) Source, révisions, cartes.
    $build['source'] = [
      '#type' => 'details',
      '#title' => $this->t('5. Source, révisions & cartes'),
      '#open' => FALSE,
      'table' => ['#type' => 'table', '#rows' => $this->sourceRows($entity, $fid)],
    ];

    // 6) Aperçu carte.
    $map_id = 'geofile-inspect-map-' . $entity->id();
    $preview = $this->previewPayload($entity, $wkt, $style, $geo_summary);
    $build['preview'] = [
      '#type' => 'details',
      '#title' => $this->t('6. Aperçu carte (@renderer)', ['@renderer' => $is_background ? 'Canvas' : 'SVG']),
      '#open' => TRUE,
      'map' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['id' => $map_id, 'class' => ['geofile-inspect-map'], 'data-renderer' => $is_background ? 'canvas' : 'svg'],
      ],
      'note' => ['#markup' => '<p class="geofile-inspect-note">' . $preview['note'] . '</p>'],
      '#attached' => [
        'drupalSettings' => ['geofileTraceInspect' => [$map_id => $preview['settings']]],
      ],
    ];

    $build['json_link'] = [
      '#markup' => '<p>' . $this->t('Dump machine : <a href=":url">?output=json</a> (WKT borné à @n ko).', [
        ':url' => Url::fromRoute('geofile_field.trace_inspect', ['trace' => $entity->id()], ['query' => ['output' => 'json']])->toString(),
        '@n' => (int) (static::JSON_WKT_LIMIT / 1024),
      ]) . '</p>',
    ];

    return $build;
  }

  /**
   * Palette de couleurs des versions (cyclée si plus de 10 révisions).
   */
  public const COMPARE_COLORS = [
    '#d73027', '#0571b0', '#1a9850', '#762a83', '#f46d43',
    '#e6ab02', '#e7298a', '#66a61e', '#7570b3', '#1b9e77',
  ];

  /**
   * Comparaison des versions (révisions) d'une trace sur une carte.
   *
   * Liste les révisions — même contenu que l'historique
   * /geofile-trace/{id}/revisions — avec une case à cocher par version ;
   * les versions cochées s'affichent sur une carte Leaflet, chacune avec
   * sa couleur (voir js/trace-compare.js).
   */
  public function compare(int $trace): array {
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $storage = $this->entityTypeManagerService->getStorage('geofile_trace');
    $entity = $storage->load($trace);
    if (!$entity instanceof GeofileTrace) {
      throw new NotFoundHttpException('Trace not found.');
    }
    if (!$entity->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }

    $build['#attached']['library'][] = 'geofile_field/trace_compare';
    $build['#cache'] = [
      'contexts' => ['url.query_args', 'user.permissions'],
      'tags' => ['geofile_trace:' . $entity->id()],
      'max-age' => 60,
    ];
    $build['back'] = [
      '#type' => 'link',
      '#title' => $this->t('← Retour à la liste'),
      '#url' => Url::fromRoute('geofile_field.traces_admin'),
      '#attributes' => ['class' => ['geofile-inspect-back']],
    ];
    $build['title'] = [
      '#markup' => '<h2>' . $this->t('Comparer les versions — Trace #@id — @label', [
        '@id' => $entity->id(),
        '@label' => $entity->label(),
      ]) . '</h2>',
    ];

    // Révisions en ordre chronologique (plus ancienne → plus récente).
    // (Pas de revisionIds() sur le stockage SQL : requête allRevisions +
    // loadMultipleRevisions, comme VersionHistoryController du core.)
    $revisions = [];
    try {
      $result = $storage->getQuery()
        ->accessCheck(FALSE)
        ->allRevisions()
        ->condition($entity->getEntityType()->getKey('id'), $entity->id())
        ->sort($entity->getEntityType()->getKey('revision'), 'ASC')
        ->execute();
      if ($result !== []) {
        $revisions = $storage->loadMultipleRevisions(array_keys($result));
      }
    }
    catch (\Exception) {
    }
    $current_vid = (int) $entity->getRevisionId();
    $date_formatter = \Drupal::service('date.formatter');

    $versions = [];
    $i = 0;
    foreach ($revisions as $rev) {
      if (!$rev instanceof GeofileTrace) {
        continue;
      }
      $vid = (int) $rev->getRevisionId();
      $wkt = (string) ($rev->get('geom_wkt')->value ?? '');
      $color = static::COMPARE_COLORS[$i % count(static::COMPARE_COLORS)];
      $i++;
      $created = 0;
      try {
        $created = (int) $rev->getRevisionCreationTime();
      }
      catch (\Exception) {
      }
      $author = '—';
      try {
        $account = $rev->getRevisionUser();
        if ($account) {
          $author = $account->getDisplayName();
        }
      }
      catch (\Exception) {
      }
      $log = '';
      try {
        $log = (string) ($rev->getRevisionLogMessage() ?? '');
      }
      catch (\Exception) {
      }
      $rev_url = NULL;
      try {
        $rev_url = $rev->toUrl('revision')->toString();
      }
      catch (\Exception) {
      }
      $versions[] = [
        'vid' => $vid,
        'current' => $vid === $current_vid,
        'date' => $created > 0 ? $date_formatter->format($created, 'medium') : $this->t('—'),
        'date_sort' => $created,
        'author' => $author,
        'log' => $log !== '' ? $log : $this->t('—'),
        'geom_label' => ($rev->get('geom_type')->value ?? '?') . ' · ' . $this->formatBytes(strlen($wkt)),
        'revision_url' => $rev_url,
        'color' => $color,
        'map' => $this->compareVersionPayload($rev, $wkt, $color, $vid, $created > 0 ? $date_formatter->format($created, 'short') : ''),
      ];
    }

    // Pré-sélection : les 2 versions les plus récentes (ou l'unique).
    $checked_vids = [];
    if ($versions !== []) {
      foreach (array_slice($versions, -2) as $v) {
        $checked_vids[] = $v['vid'];
      }
    }

    $map_id = 'geofile-compare-map-' . $entity->id();
    $rows = [];
    $map_versions = [];
    foreach ($versions as $v) {
      $checked = in_array($v['vid'], $checked_vids, TRUE);
      $rows[] = [
        // NB : en tableau Drupal, une cellule render-array DOIT être
        // enveloppée dans ['data' => ...], sinon elle est interprétée
        // comme des attributs HTML (plantage Attribute sur l'objet Url).
        // Case à cocher en élément Form API (rendu garanti + label
        // accessible) plutôt qu'en HTML brut.
        'check' => [
          'data' => [
            '#type' => 'checkbox',
            '#title' => $this->t('Afficher la révision @vid', ['@vid' => $v['vid']]),
            '#title_display' => 'invisible',
            '#checked' => $checked,
            '#id' => 'geofile-compare-' . $v['vid'],
            '#attributes' => [
              'class' => ['geofile-compare-toggle'],
              'data-compare-map' => $map_id,
              'data-vid' => (string) $v['vid'],
            ],
          ],
        ],
        // Sélecteur de couleur : recolorie la version sur la carte.
        'color' => [
          'data' => [
            '#type' => 'color',
            '#title' => $this->t('Couleur de la révision @vid', ['@vid' => $v['vid']]),
            '#title_display' => 'invisible',
            '#value' => $v['color'],
            '#id' => 'geofile-compare-color-' . $v['vid'],
            '#attributes' => [
              'class' => ['geofile-compare-color'],
              'data-compare-map' => $map_id,
              'data-vid' => (string) $v['vid'],
            ],
          ],
        ],
        'revision' => [
          'data' => [
            '#markup' => '#' . $v['vid'] . ($v['current'] ? ' <span class="geofile-compare-current">' . $this->t('(courante)') . '</span>' : ''),
          ],
        ],
        'date' => (string) $v['date'],
        'author' => $v['author'],
        'log' => $v['log'],
        'geom' => $v['geom_label'],
        'view' => [
          'data' => $v['revision_url']
            ? ['#type' => 'link', '#title' => $this->t('Voir'), '#url' => Url::fromUserInput($v['revision_url'])]
            : $this->t('—'),
        ],
      ];
      $map_payload = $v['map'];
      $map_payload['vid'] = $v['vid'];
      $map_payload['checked'] = $checked;
      $map_versions[] = $map_payload;
    }

    $build['versions'] = [
      '#type' => 'details',
      '#title' => $this->t('Versions (@n) — cochez celles à afficher', ['@n' => count($versions)]),
      '#open' => TRUE,
      'table' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Afficher'), $this->t('Couleur'), $this->t('Révision'),
          $this->t('Date'), $this->t('Auteur'), $this->t('Message'),
          $this->t('Géométrie'), $this->t('Fiche'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('Aucune révision trouvée.'),
      ],
    ];

    $build['map'] = [
      '#type' => 'details',
      '#title' => $this->t('Carte comparative'),
      '#open' => TRUE,
      'canvas' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['id' => $map_id, 'class' => ['geofile-compare-map']],
      ],
      'note' => [
        '#markup' => '<p class="geofile-inspect-note">' . $this->t('Chaque version cochée est dessinée dans sa couleur (modifiable dans la colonne Couleur). Les très grosses géométries sont remplacées par leur rectangle de bbox.') . '</p>',
      ],
      // Mode "différences uniquement" : ne montre que les parties
      // modifiées par rapport à la version affichée la plus ancienne.
      'diff' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['geofile-compare-diff']],
        'toggle' => [
          '#type' => 'button',
          '#value' => $this->t('Afficher uniquement les différences'),
          '#id' => $map_id . '-diff-toggle',
          '#attributes' => [
            'class' => ['button--small', 'geofile-compare-diff-toggle'],
            'data-compare-map' => $map_id,
          ],
        ],
        'tolerance' => [
          '#type' => 'number',
          '#title' => $this->t('Tolérance (m)'),
          '#value' => 10,
          '#min' => 0,
          '#step' => 1,
          '#id' => $map_id . '-diff-tolerance',
          '#attributes' => [
            'class' => ['geofile-compare-tolerance'],
            'data-compare-map' => $map_id,
          ],
        ],
        'result' => [
          '#type' => 'container',
          '#attributes' => [
            'class' => ['geofile-compare-diff-result'],
            'data-compare-map' => $map_id,
          ],
        ],
      ],
      '#attached' => [
        'drupalSettings' => ['geofileTraceCompare' => [$map_id => ['versions' => $map_versions]]],
      ],
    ];

    $history_url = NULL;
    try {
      $history_url = $entity->toUrl('version-history')->toString();
    }
    catch (\Exception) {
    }
    if ($history_url) {
      $build['history_link'] = [
        '#markup' => '<p>' . $this->t('Historique natif (annuler / restaurer) : <a href=":url">/geofile-trace/@id/revisions</a>.', [
          ':url' => $history_url,
          '@id' => $entity->id(),
        ]) . '</p>',
      ];
    }

    return $build;
  }

  /**
   * Payload carte d'une version (GeoJSON complet ou rectangle bbox).
   */
  protected function compareVersionPayload(GeofileTrace $rev, string $wkt, string $color, int $vid, string $date_label): array {
    $bbox = NULL;
    try {
      $bbox = [
        (float) $rev->get('bbox_minx')->value,
        (float) $rev->get('bbox_miny')->value,
        (float) $rev->get('bbox_maxx')->value,
        (float) $rev->get('bbox_maxy')->value,
      ];
    }
    catch (\Exception) {
    }
    $payload = [
      'label' => trim('Rév #' . $vid . ($date_label !== '' ? ' · ' . $date_label : '')),
      'color' => $color,
      'geojson' => NULL,
      'bbox' => $bbox,
      'bboxOnly' => FALSE,
    ];
    if ($wkt === '' || strlen($wkt) > static::PREVIEW_WKT_LIMIT) {
      $payload['bboxOnly'] = TRUE;
      return $payload;
    }
    try {
      $geom = $this->geoPhp->load($wkt, 'wkt');
      $geojson = $geom ? json_decode($geom->out('json'), TRUE) : NULL;
      if (is_array($geojson) && !empty($geojson['type'])) {
        $payload['geojson'] = $geojson;
      }
      else {
        $payload['bboxOnly'] = TRUE;
      }
    }
    catch (\Exception) {
      $payload['bboxOnly'] = TRUE;
    }
    return $payload;
  }

  /**
   * Télécharge le fichier source archivé d'une trace.
   */
  public function source(int $trace): Response {
    if (!$this->currentUserService->hasPermission('download geofile source')) {
      throw new AccessDeniedHttpException();
    }
    $data = $this->traceManager->getSourceDownloadData($trace);
    $response = new BinaryFileResponse($data['path']);
    $response->setContentDisposition('attachment', $data['filename']);
    $response->headers->set('Content-Type', 'application/octet-stream');
    $response->setPrivate();
    return $response;
  }

  /**
   * Popup modale de contrôle d'une trace (depuis le détail fichier).
   *
   * Affiche identité/options, géométrie (résumé + WKT aperçu), attributs,
   * style, fichier et cartes — avec lien vers la fiche complète (aperçu
   * carte). Pas de carte live dans la modale (initialisation Leaflet
   * non fiable en dialogue) : la géométrie y est montrée en texte.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   Réponse AJAX ouvrant la modale.
   */
  public function dialog(int $trace) {
    if (!$this->currentUserService->hasPermission('view geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $entity = $this->entityTypeManagerService->getStorage('geofile_trace')->load($trace);
    if (!$entity instanceof GeofileTrace) {
      throw new NotFoundHttpException('Trace not found.');
    }
    if (!$entity->access('view', $this->currentUserService)) {
      throw new AccessDeniedHttpException();
    }

    $kind = (string) $entity->get('kind')->value;
    $is_background = $kind === GeofileTrace::KIND_BACKGROUND;
    $wkt = (string) ($entity->get('geom_wkt')->value ?? '');
    $attrs = $this->decodeJson($entity->get('attrs')->value);
    $style = $this->decodeJson($entity->get('style')->value);
    $geo_summary = $this->summarizeGeometry($wkt);
    $fid = (int) ($entity->get('source_file')->target_id ?? 0);
    $maps = $this->attachedMapIds($entity, 20);

    $attr_rows = [];
    $part_synthesis = $this->partAttrStats($attrs);
    if ($part_synthesis !== NULL) {
      // Trace groupée : synthèse par attribut d'origine (même lecture
      // que "Analyser les attributs" à l'import), pas les clés _*.
      foreach (array_slice($part_synthesis['stats'], 0, 30, TRUE) as $key => $stat) {
        $top = [];
        foreach (array_slice($stat['distinct'], 0, 4, TRUE) as $val => $count) {
          $top[] = ($val === '' ? '(vide)' : $val) . ' ×' . $count;
        }
        $attr_rows[] = [
          (string) $key,
          $stat['total'] . '/' . $part_synthesis['count'] . ' parties' . ($top !== [] ? ' — ' . implode(', ', $top) : ''),
        ];
      }
    }
    else {
      foreach (array_slice($attrs, 0, 30, TRUE) as $key => $value) {
        $attr_rows[] = [
          (string) $key,
          $this->summarizeAttrValue($value),
        ];
      }
    }
    $attr_total = $part_synthesis !== NULL ? count($part_synthesis['stats']) : count($attrs);

    $content = [
      '#type' => 'container',
      '#attributes' => ['class' => ['geofile-trace-dialog']],
      'identity' => [
        '#type' => 'table',
        '#caption' => $this->t('Identité & options'),
        '#rows' => [
          [$this->t('ID'), '#' . $entity->id()],
          [$this->t('Label'), $entity->label()],
          [$this->t('Kind / rendu'), $is_background ? $this->t('Fond (Canvas, non éditable)') : $this->t('Trace (SVG, éditable)')],
          [$this->t('CRS'), (string) ($entity->get('crs')->value ?? 'EPSG:4326')],
          [$this->t('Type géométrique'), $entity->get('geom_type')->value ?? '—'],
          [$this->t('Poids'), (string) ((int) $entity->get('weight')->value)],
          [$this->t('BBox'), $this->formatBbox($entity, TRUE)],
          [$this->t('Taille WKT'), $this->formatBytes(strlen($wkt))],
          [$this->t('Sommets (estim.)'), $geo_summary['vertices'] ?? 'n/a'],
          [$this->t('Style'), $this->summarizeStyle($style)],
          [$this->t('Fichier source'), $fid > 0 ? $this->t('fid @fid', ['@fid' => $fid]) : $this->t('—')],
          [$this->t('Cartes attachées'), $maps !== [] ? implode(', ', array_map(fn($nid) => '#' . $nid, $maps)) : $this->t('Aucune')],
        ],
      ],
      'wkt' => [
        '#markup' => '<p><strong>WKT (aperçu) :</strong><br><code>' . htmlspecialchars(mb_substr($wkt, 0, static::WKT_DISPLAY_LIMIT), ENT_QUOTES, 'UTF-8') . (strlen($wkt) > static::WKT_DISPLAY_LIMIT ? '…' : '') . '</code></p>',
      ],
      'attrs' => [
        '#type' => 'table',
        '#caption' => $part_synthesis !== NULL
          ? $this->t('Attributs par partie (@shown/@total, @n parties)', ['@shown' => count($attr_rows), '@total' => $attr_total, '@n' => $part_synthesis['count']])
          : $this->t('Attributs (@shown/@total)', ['@shown' => count($attr_rows), '@total' => $attr_total]),
        '#header' => [$this->t('Clé'), $this->t('Valeur')],
        '#rows' => $attr_rows,
        '#empty' => $this->t('Aucun attribut stocké.'),
      ],
      'full' => [
        '#type' => 'link',
        '#title' => $this->t('Ouvrir la fiche complète (avec aperçu carte)'),
        '#url' => Url::fromRoute('geofile_field.trace_inspect', ['trace' => $entity->id()]),
        '#attributes' => ['class' => ['button', 'button--small']],
      ],
    ];

    $response = new AjaxResponse();
    $response->addCommand(new OpenModalDialogCommand(
      $this->t('Trace #@id — @label', ['@id' => $entity->id(), '@label' => $entity->label()]),
      $content,
      ['width' => '700']
    ));
    return $response;
  }

  /**
   * Dump JSON borné d'une trace (contrôle machine).
   */
  protected function detailJson(GeofileTrace $entity): JsonResponse {
    $wkt = (string) ($entity->get('geom_wkt')->value ?? '');
    $truncated = strlen($wkt) > static::JSON_WKT_LIMIT;
    $geo_summary = $this->summarizeGeometry($wkt);
    $fid = (int) ($entity->get('source_file')->target_id ?? 0);
    $payload = [
      'id' => (int) $entity->id(),
      'uuid' => $entity->uuid(),
      'label' => $entity->label(),
      'kind' => $entity->get('kind')->value,
      'crs' => $entity->get('crs')->value ?? 'EPSG:4326',
      'renderer' => $entity->get('kind')->value === GeofileTrace::KIND_BACKGROUND ? 'canvas' : 'svg',
      'editable' => $entity->get('kind')->value !== GeofileTrace::KIND_BACKGROUND,
      'geom_type' => $entity->get('geom_type')->value,
      'bbox' => [
        'minx' => (float) $entity->get('bbox_minx')->value,
        'miny' => (float) $entity->get('bbox_miny')->value,
        'maxx' => (float) $entity->get('bbox_maxx')->value,
        'maxy' => (float) $entity->get('bbox_maxy')->value,
      ],
      'geometry_summary' => $geo_summary,
      'wkt_bytes' => strlen($wkt),
      'wkt_truncated' => $truncated,
      'wkt' => $truncated ? mb_substr($wkt, 0, static::JSON_WKT_LIMIT) . '…[tronqué]' : $wkt,
      'attrs' => $this->decodeJson($entity->get('attrs')->value),
      'style' => $this->decodeJson($entity->get('style')->value),
      'style_group' => $entity->get('style_group')->target_id ? (int) $entity->get('style_group')->target_id : NULL,
      'source_fid' => $fid ?: NULL,
      'source_format' => $entity->get('source_format')->value,
      'weight' => (int) $entity->get('weight')->value,
      'revision_id' => (int) $entity->getRevisionId(),
      'created' => (int) ($entity->get('created')->value ?? 0),
      'changed' => (int) $entity->getChangedTime(),
      'maps' => array_values($this->attachedMapIds($entity, 100)),
    ];
    return new JsonResponse($payload);
  }

  /**
   * Formulaire de filtres (GET simple, sans Form API).
   */
  protected function filterFormMarkup(string $kind, string $geom_type, int $fid, string $search): string {
    $base = Url::fromRoute('geofile_field.traces_admin')->toString();
    $kinds = ['all' => 'Tous', GeofileTrace::KIND_TRACE => 'Traces (SVG)', GeofileTrace::KIND_BACKGROUND => 'Fonds (Canvas)'];
    $options = '';
    foreach ($kinds as $value => $label) {
      $options .= '<option value="' . htmlspecialchars($value, ENT_QUOTES) . '"' . ($kind === $value ? ' selected' : '') . '>' . htmlspecialchars($label, ENT_QUOTES) . '</option>';
    }
    return '<form method="get" action="' . htmlspecialchars($base, ENT_QUOTES) . '" class="geofile-inspect-filters">'
      . '<label>Kind <select name="kind">' . $options . '</select></label> '
      . '<label>Type géom. <input type="text" name="geom_type" value="' . htmlspecialchars($geom_type, ENT_QUOTES) . '" placeholder="LineString…" size="14"></label> '
      . '<label>Fichier fid <input type="number" name="fid" value="' . ($fid > 0 ? $fid : '') . '" min="0" step="1" style="width:7em"></label> '
      . '<label>Recherche <input type="text" name="search" value="' . htmlspecialchars($search, ENT_QUOTES) . '" placeholder="id ou label…" size="18"></label> '
      . '<button type="submit" class="button button--primary">Filtrer</button> '
      . '<a class="button" href="' . htmlspecialchars($base, ENT_QUOTES) . '">Réinitialiser</a>'
      . '</form>';
  }

  /**
   * Opérations par trace dans la liste.
   */
  protected function traceOperations(GeofileTrace $trace, int $fid): array {
    $links = [
      'inspect' => [
        'title' => $this->t('Contrôler'),
        'url' => Url::fromRoute('geofile_field.trace_inspect', ['trace' => $trace->id()]),
      ],
      'compare' => [
        'title' => $this->t('Comparer'),
        'url' => Url::fromRoute('geofile_field.trace_compare', ['trace' => $trace->id()]),
      ],
    ];
    if ($trace->access('update', $this->currentUserService)) {
      $links['edit'] = [
        'title' => $this->t('Éditer'),
        'url' => $trace->toUrl('edit-form'),
      ];
    }
    if ($fid > 0 && $this->currentUserService->hasPermission('download geofile source')) {
      $links['source'] = [
        'title' => $this->t('Source'),
        'url' => Url::fromRoute('geofile_field.trace_source', ['trace' => $trace->id()]),
      ];
    }
    return $links;
  }

  /**
   * Lignes identité & options.
   */
  protected function identityRows(GeofileTrace $entity, string $kind, bool $is_background, string $wkt): array {
    try {
      $uid = (int) ($entity->get('uid')->target_id ?? 0);
      $account = $uid > 0 ? $this->entityTypeManagerService->getStorage('user')->load($uid) : NULL;
      $author = $account ? $account->getDisplayName() . ' (#' . $uid . ')' : ($uid > 0 ? '#' . $uid : '—');
    }
    catch (\Exception) {
      $author = '—';
    }
    try {
      $rev_log = $entity->getRevisionLogMessage() ?? '—';
    }
    catch (\Exception) {
      $rev_log = '—';
    }
    $maps = $this->attachedMapIds($entity, 20);
    $map_links = [];
    if ($maps !== []) {
      $nodes = $this->entityTypeManagerService->getStorage('node')->loadMultiple($maps);
      foreach ($nodes as $nid => $node) {
        $map_links[] = '#' . $nid . ' ' . $node->label();
      }
    }
    return [
      [$this->t('ID'), '#' . $entity->id()],
      [$this->t('UUID'), $entity->uuid()],
      [$this->t('Label'), $entity->label()],
      [$this->t('Kind'), $is_background ? 'background (fond, non éditable)' : 'trace (éditable)'],
      [$this->t("CRS d'origine"), (string) ($entity->get('crs')->value ?? 'EPSG:4326') . ' (stockage EPSG:4326)'],
      [$this->t('Rendu conseillé'), $is_background ? 'Canvas' : 'SVG'],
      [$this->t('Type géométrique'), $entity->get('geom_type')->value ?? '—'],
      [$this->t('Poids (ordre)'), (string) ((int) $entity->get('weight')->value)],
      [$this->t('Groupe de style'), $entity->get('style_group')->target_id ? '#' . (int) $entity->get('style_group')->target_id : '—'],
      [$this->t('Format source'), (string) ($entity->get('source_format')->value ?? '—')],
      [$this->t('Auteur'), (string) $author],
      [$this->t('Créé'), \Drupal::service('date.formatter')->format((int) ($entity->get('created')->value ?? 0), 'medium')],
      [$this->t('Modifié'), \Drupal::service('date.formatter')->format((int) $entity->getChangedTime(), 'medium')],
      [$this->t('Révision courante'), '#' . (int) $entity->getRevisionId() . ' — ' . (string) $rev_log],
      [$this->t('Cartes attachées (@n)', ['@n' => count($maps)]), $map_links !== [] ? implode(' · ', array_map('htmlspecialchars', $map_links)) : $this->t('Aucune (bibliothèque)')],
    ];
  }

  /**
   * Lignes source / révisions / cartes.
   */
  protected function sourceRows(GeofileTrace $entity, int $fid): array {
    $rows = [];
    if ($fid > 0) {
      $file = $this->entityTypeManagerService->getStorage('file')->load($fid);
      if ($file instanceof File) {
        $rows[] = [$this->t('Fichier source'), '#' . $fid . ' — ' . $file->getFilename() . ' (' . $this->formatBytes((int) $file->getSize()) . ')'];
        $rows[] = [$this->t('URI'), (string) $file->getFileUri()];
      }
      else {
        $rows[] = [$this->t('Fichier source'), $this->t('fid @fid (supprimé)', ['@fid' => $fid])];
      }
    }
    else {
      $rows[] = [$this->t('Fichier source'), $this->t('Aucun (trace dessinée / sans fichier)')];
    }
    $rows[] = [$this->t('Historique'), $entity->toUrl('version-history')->toString()];
    $rows[] = [$this->t('Édition entité'), $entity->access('update', $this->currentUserService) ? $entity->toUrl('edit-form')->toString() : $this->t('Non autorisé')];
    return $rows;
  }

  /**
   * Résumé géométrique (validité, sommets, centroïde bbox).
   */
  protected function summarizeGeometry(string $wkt): array {
    $out = ['valid' => FALSE, 'vertices' => 'n/a', 'centroid' => 'n/a'];
    if ($wkt === '') {
      return $out;
    }
    try {
      $geom = $this->geoPhp->load($wkt, 'wkt');
    }
    catch (\Exception) {
      return $out;
    }
    if ($geom === NULL) {
      return $out;
    }
    $out['valid'] = TRUE;
    try {
      $geojson = json_decode($geom->out('json'), TRUE);
      $coords = $geojson['coordinates'] ?? NULL;
      $count = $this->countPositions($coords, 1000000);
      $out['vertices'] = is_int($count) ? number_format($count, 0, ',', ' ') : $count;
    }
    catch (\Exception) {
    }
    return $out;
  }

  /**
   * Compte récursivement les positions (cap anti-saturation).
   *
   * @return int|string
   *   Nombre, ou "1000000+" si cap dépassé.
   */
  protected function countPositions(mixed $coords, int $cap): int|string {
    $stack = [$coords];
    $count = 0;
    while ($stack !== []) {
      $item = array_pop($stack);
      if (!is_array($item)) {
        continue;
      }
      if (isset($item[0]) && is_numeric($item[0]) && isset($item[1]) && is_numeric($item[1])) {
        $count++;
        if ($count > $cap) {
          return $cap . '+';
        }
        continue;
      }
      foreach ($item as $sub) {
        $stack[] = $sub;
      }
    }
    return $count;
  }

  /**
   * Payload d'aperçu carte (géométrie complète ou rectangle bbox).
   */
  protected function previewPayload(GeofileTrace $entity, string $wkt, array $style, array $geo_summary): array {
    $is_background = $entity->get('kind')->value === GeofileTrace::KIND_BACKGROUND;
    $bbox = [
      (float) $entity->get('bbox_minx')->value,
      (float) $entity->get('bbox_miny')->value,
      (float) $entity->get('bbox_maxx')->value,
      (float) $entity->get('bbox_maxy')->value,
    ];
    $settings = [
      'renderer' => $is_background ? 'canvas' : 'svg',
      'style' => $style,
      'bbox' => $bbox,
      'label' => $entity->label(),
      'geojson' => NULL,
      'bboxOnly' => FALSE,
    ];
    $note = $this->t('Aperçu Leaflet avec le renderer de production (@r).', ['@r' => $is_background ? 'Canvas' : 'SVG']);
    if (strlen($wkt) > static::PREVIEW_WKT_LIMIT) {
      $settings['bboxOnly'] = TRUE;
      $note = $this->t('Géométrie volumineuse (@s) : aperçu restreint au rectangle de bbox.', ['@s' => $this->formatBytes(strlen($wkt))]);
      return ['settings' => $settings, 'note' => $note];
    }
    try {
      $geom = $this->geoPhp->load($wkt, 'wkt');
      $geojson = $geom ? json_decode($geom->out('json'), TRUE) : NULL;
      if (is_array($geojson) && !empty($geojson['type'])) {
        $settings['geojson'] = $geojson;
      }
      else {
        $settings['bboxOnly'] = TRUE;
        $note = $this->t('Géométrie illisible : rectangle de bbox affiché.');
      }
    }
    catch (\Exception) {
      $settings['bboxOnly'] = TRUE;
      $note = $this->t('Géométrie illisible : rectangle de bbox affiché.');
    }
    return ['settings' => $settings, 'note' => (string) $note];
  }

  /**
   * IDs des cartes référençant la trace (borné).
   *
   * @return int[]
   */
  protected function attachedMapIds(GeofileTrace $entity, int $limit): array {
    $bundles = $this->traceManager->nodeBundlesWithTraces();
    if ($bundles === []) {
      return [];
    }
    try {
      return array_values(array_map('intval', $this->entityTypeManagerService->getStorage('node')->getQuery()
        ->accessCheck(TRUE)
        ->condition('type', $bundles, 'IN')
        ->condition('field_geofile_traces', (int) $entity->id())
        ->range(0, max(1, $limit))
        ->execute()));
    }
    catch (\Exception) {
      return [];
    }
  }

  /**
   * Pastille couleur + résumé style.
   */
  protected function styleSwatchMarkup(array $style): string {
    $color = (string) ($style['color'] ?? '#cccccc');
    $weight = (string) ($style['weight'] ?? '—');
    // $this->t() avec placeholders @c/@w échappe déjà les valeurs : le
    // rendu en string suffit (htmlspecialchars() refuserait l'objet
    // TranslatableMarkup).
    return '<p><span style="display:inline-block;width:1.2em;height:1.2em;background:'
      . htmlspecialchars($color, ENT_QUOTES) . ';border:1px solid #333;vertical-align:middle"></span> '
      . (string) $this->t('Couleur @c, épaisseur @w', ['@c' => $color, '@w' => $weight]) . '</p>';
  }

  /**
   * Résumé style pour la liste.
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
   * BBox formatée.
   */
  protected function formatBbox(GeofileTrace $trace, bool $long = FALSE): string {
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
    return $long
      ? sprintf('minx=%s, miny=%s, maxx=%s, maxy=%s', $vals[0], $vals[1], $vals[2], $vals[3])
      : sprintf('%s,%s → %s,%s', round($vals[0], 3), round($vals[1], 3), round($vals[2], 3), round($vals[3], 3));
  }

  /**
   * WKT complet borné pour affichage admin.
   */
  protected function fullWktMarkup(string $wkt): string {
    $limit = 200000;
    if (strlen($wkt) > $limit) {
      return '<p>' . $this->t('WKT trop volumineux pour affichage complet (@s, limite @l).', [
        '@s' => $this->formatBytes(strlen($wkt)),
        '@l' => $this->formatBytes($limit),
      ]) . '</p><pre>' . htmlspecialchars(mb_substr($wkt, 0, $limit), ENT_QUOTES, 'UTF-8') . '…[tronqué]</pre>';
    }
    return '<pre>' . htmlspecialchars($wkt, ENT_QUOTES, 'UTF-8') . '</pre>';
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
   * Octets formatés (sans dépendre de format_size en contexte CLI).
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

  /**
   * Résumé d'une valeur d'attribut pour affichage (tableaux fusionnés).
   *
   * Les tableaux parallèles des traces groupées (_part_labels à N
   * entrées…) ne sont jamais dumpés en entier : "[N éléments, ex. …]"
   * suffit au contrôle (le détail par partie vit dans la synthèse
   * dédiée + sur la carte). Pour _part_attrs (tableau de dicts), affiche
   * les clés d'origine plutôt que "…".
   */
  protected function summarizeAttrValue(mixed $value): string {
    if (is_scalar($value) || $value === NULL) {
      return (string) $value;
    }
    if (is_array($value)) {
      $n = count($value);
      if ($n > 0 && $this->isPartAttrsArray($value)) {
        $keys = [];
        foreach ($value as $part) {
          if (!is_array($part)) {
            continue;
          }
          foreach (array_keys($part) as $k) {
            $keys[(string) $k] = TRUE;
          }
        }
        $names = array_keys($keys);
        sort($names);
        return '[' . $n . ' parties : ' . implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ', …' : '') . ']';
      }
      if ($n > 25) {
        $head = [];
        foreach (array_slice($value, 0, 5) as $item) {
          $head[] = is_scalar($item) ? (string) $item : '…';
        }
        return '[' . $n . ' éléments, ex. ' . implode(', ', $head) . ', …]';
      }
      return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return gettype($value);
  }

  /**
   * Détecte un tableau _part_attrs (liste de dicts de propriétés).
   */
  protected function isPartAttrsArray(array $value): bool {
    $checked = 0;
    foreach ($value as $item) {
      if (!is_array($item)) {
        return FALSE;
      }
      $checked++;
      if ($checked >= 3) {
        break;
      }
    }
    return $checked > 0;
  }

  /**
   * Synthèse des attributs d'origine d'une trace groupée.
   *
   * Regroupe les entrées de attrs._part_attrs (1 dict par partie, imports
   * "couches" / "fond fusionné") en stats par attribut — même présentation
   * que "Analyser les attributs" du formulaire d'import.
   *
   * @return array{count: int, stats: array<string, array{total: int, nulls: int, distinct: array<string, int>, truncated: bool}>}|null
   *   NULL quand la trace n'est pas groupée (pas de _part_attrs).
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
    foreach ($stats as &$stat) {
      arsort($stat['distinct']);
    }
    unset($stat);
    ksort($stats);
    return ['count' => $count, 'stats' => $stats];
  }

  /**
   * Libellé compact de la colonne Attributs (liste + détail fichier).
   *
   * Traces groupées : "67 parties : fid, valeur_km, …" (clés d'origine).
   * Traces simples : "13 : fid, revetement, …" (clés stockées).
   *
   * @return string|\Stringable
   *   Le libellé (traduit "—" si vide).
   */
  protected function partAttrsLabel(array $attrs): string|\Stringable {
    $synthesis = $this->partAttrStats($attrs);
    if ($synthesis !== NULL) {
      $keys = array_keys($synthesis['stats']);
      return $synthesis['count'] . ' parties : ' . implode(', ', array_slice($keys, 0, 5)) . (count($keys) > 5 ? '…' : '');
    }
    $keys = array_keys($attrs);
    return count($keys) > 0
      ? count($keys) . ' : ' . implode(', ', array_slice($keys, 0, 5)) . (count($keys) > 5 ? '…' : '')
      : $this->t('—');
  }

  /**
   * Lignes de la synthèse par partie (tableau de la fiche de contrôle).
   *
   * @param array<string, array{total: int, nulls: int, distinct: array<string, int>, truncated: bool}> $stats
   *
   * @return array
   *   Lignes [attribut, parties, distinctes, exemples].
   */
  protected function partAttrSynthesisRows(array $stats, int $count): array {
    $rows = [];
    foreach ($stats as $attr => $stat) {
      $top = [];
      foreach (array_slice($stat['distinct'], 0, 8, TRUE) as $val => $c) {
        $top[] = ($val === '' ? '(vide)' : $val) . ' ×' . $c;
      }
      if (count($stat['distinct']) > 8) {
        $top[] = '…';
      }
      $distinct = (string) count($stat['distinct']);
      if (!empty($stat['truncated'])) {
        $distinct .= ' (100 premières)';
      }
      $rows[] = [
        (string) $attr,
        $stat['total'] . '/' . $count . ($stat['nulls'] ? ' (' . $stat['nulls'] . ' nulles)' : ''),
        $distinct,
        implode(', ', $top),
      ];
    }
    return $rows;
  }

  /**
   * Tronque les gros tableaux d'attributs pour les dumps JSON.
   */
  protected function truncateAttrArrays(array $attrs): array {
    foreach ($attrs as $key => $value) {
      if (is_array($value) && count($value) > 25) {
        $attrs[$key] = '[TRONQUÉ : ' . count($value) . ' éléments, voir la carte pour le détail par ligne]';
      }
    }
    return $attrs;
  }

}

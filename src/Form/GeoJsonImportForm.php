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
 * Imports a GeoJSON file into Geofile trace entities (streaming + Batch).
 *
 * One feature = one revisionable trace, attached to the selected map node.
 * The uploaded file is kept as a permanent archive referenced by traces.
 */
class GeoJsonImportForm extends FormBase {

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
      '#title' => $this->t('Map'),
      '#description' => $this->t('Leaflet map node the imported traces will be attached to.'),
      '#target_type' => 'node',
      '#selection_settings' => [
        'target_bundles' => ['leaflet_map_editor'],
      ],
      '#required' => TRUE,
    ];
    $form['file'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('GeoJSON file'),
      '#description' => $this->t('FeatureCollection (.geojson only), up to 50 MB. Parsed in streaming mode.'),
      '#upload_location' => 'public://geofile/',
      '#upload_validators' => [
        'file_validate_extensions' => ['geojson'],
        'file_validate_size' => [50 * 1024 * 1024],
      ],
      '#accept' => '.geojson',
      '#required' => TRUE,
    ];
    $form['kind'] = [
      '#type' => 'radios',
      '#title' => $this->t('Import as'),
      '#options' => [
        GeofileTrace::KIND_TRACE => $this->t('Editable traces'),
        GeofileTrace::KIND_BACKGROUND => $this->t('Background layer (readonly)'),
      ],
      '#default_value' => GeofileTrace::KIND_TRACE,
      '#required' => TRUE,
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $fids = $form_state->getValue('file') ?? [];
    $fid = is_array($fids) ? reset($fids) : $fids;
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
    }
    catch (\Exception $e) {
      $form_state->setErrorByName('file', $this->t('Invalid GeoJSON: @msg', ['@msg' => $e->getMessage()]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $fids = $form_state->getValue('file') ?? [];
    $fid = (int) (is_array($fids) ? reset($fids) : $fids);
    $nid = (int) $form_state->getValue('node');
    $kind = (string) $form_state->getValue('kind');
    $info = $form_state->get('geofile_inspect') ?? ['count' => 0, 'types' => []];

    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    if ($file instanceof File) {
      $file->setPermanent();
      $file->save();
    }

    $total = (int) ($info['count'] ?? 0);
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Importing @n features', ['@n' => $total]))
      ->setInitMessage($this->t('Starting import…'))
      ->setProgressMessage($this->t('Processed @current of @total features.'))
      ->setErrorMessage($this->t('Import failed.'))
      ->setFile(\Drupal::service('extension.list.module')->getPath('geofile_field') . '/src/Batch/GeofileImportBatch.php');

    $offset = 0;
    while ($offset < $total) {
      $batch->addOperation(
        [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'process'],
        [$fid, $nid, $kind, $offset, GeofileImporter::BATCH_CHUNK]
      );
      $offset += GeofileImporter::BATCH_CHUNK;
    }
    $batch->addOperation(
      [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'finish'],
      [$fid, $nid]
    );
    batch_set($batch->toArray());
    $form_state->setRedirect('geofile_field.import');
    $this->messenger()->addStatus($this->t('@n features queued for import (@types).', [
      '@n' => $total,
      '@types' => implode(', ', array_keys($info['types'] ?? [])),
    ]));
  }

}

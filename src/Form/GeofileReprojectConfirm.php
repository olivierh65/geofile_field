<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Service\GeofileImporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms reprojection of a file's stored traces to EPSG:4326.
 *
 * Repair path for files imported before CRS support with native
 * coordinates (e.g. Lambert-93): each trace gets its WKT + bbox rewritten
 * in lon/lat with one new revision. Idempotent (lon/lat traces skipped).
 * The source archive is untouched.
 */
class GeofileReprojectConfirm extends ConfirmFormBase {

  protected ?File $file = NULL;

  protected string $fromCrs = 'EPSG:4326';

  protected int $traceCount = 0;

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
    return 'geofile_field_reproject_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): \Stringable|string {
    return $this->t('Reproject the @n traces of @file (@from → EPSG:4326)?', [
      '@n' => $this->traceCount,
      '@file' => $this->file?->getFilename() ?? '',
      '@from' => $this->fromCrs,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return new Url('geofile_field.file_detail', ['file' => (int) $this->file?->id()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): \Stringable|string {
    return $this->t('Stored WKT and bounding boxes are rewritten in lon/lat (one new revision per reprojected trace). Traces already in lon/lat are skipped. The source archive is kept untouched. This action cannot be undone (restore via revisions if needed).');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): \Stringable|string {
    return $this->t('Reproject to WGS84');
  }

  /**
   * {@inheritdoc}
   *
   * @param mixed $file
   *   Source file entity ID (route parameter).
   */
  public function buildForm(array $form, FormStateInterface $form_state, $file = 0) {
    $entity = $this->entityTypeManager->getStorage('file')->load((int) $file);
    if (!$entity instanceof File || !GeofileImporter::isAllowedSourceFile($entity)) {
      throw new NotFoundHttpException();
    }
    $this->file = $entity;
    try {
      $this->fromCrs = $this->importer->detectFileCrs($entity);
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Cannot reproject: @msg', ['@msg' => $e->getMessage()]));
      return $this->redirect('geofile_field.file_detail', ['file' => (int) $entity->id()]);
    }
    if ($this->fromCrs === 'EPSG:4326') {
      $this->messenger()->addWarning($this->t('File is already EPSG:4326: nothing to reproject.'));
      return $this->redirect('geofile_field.file_detail', ['file' => (int) $entity->id()]);
    }
    $this->traceCount = $this->importer->countTracesOfFile((int) $file);
    if ($this->traceCount === 0) {
      $this->messenger()->addWarning($this->t('No trace references @file.', ['@file' => $entity->getFilename()]));
      return $this->redirect('geofile_field.file_detail', ['file' => (int) $entity->id()]);
    }
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $fid = (int) $this->file->id();
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Reprojecting @n traces (@from → EPSG:4326)', ['@n' => $this->traceCount, '@from' => $this->fromCrs]))
      ->setInitMessage($this->t('Starting reprojection…'))
      ->setProgressMessage($this->t('Processed @current of @total.'))
      ->setErrorMessage($this->t('Reprojection failed.'))
      ->setFile(\Drupal::service('extension.list.module')->getPath('geofile_field') . '/src/Batch/GeofileImportBatch.php');
    $batch->addOperation(
      [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'reprojectFileContent'],
      [$fid]
    );
    batch_set($batch->toArray());
    $form_state->setRedirect('geofile_field.file_detail', ['file' => $fid]);
  }

}

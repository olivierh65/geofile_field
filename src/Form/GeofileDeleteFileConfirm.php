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
 * Confirms deletion of a source file together with all its traces.
 *
 * Traces are detached from every map before deletion, then the file entity
 * is deleted (and its physical file when nothing else uses it).
 */
class GeofileDeleteFileConfirm extends ConfirmFormBase {

  protected ?File $file = NULL;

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
    return 'geofile_field_delete_file_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): \Stringable|string {
    return $this->t('Delete @file and its @n traces?', [
      '@file' => $this->file?->getFilename() ?? '',
      '@n' => $this->traceCount,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return new Url('geofile_field.files_admin');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): \Stringable|string {
    return $this->t('The traces will be detached from every map and permanently deleted (all revisions), then the source file and its archive will be removed. This action cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): \Stringable|string {
    return $this->t('Delete file + traces');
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
    $this->traceCount = $this->importer->countTracesOfFile((int) $file);
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $fid = (int) $this->file->id();
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Deleting @file', ['@file' => $this->file->getFilename()]))
      ->setInitMessage($this->t('Starting deletion…'))
      ->setProgressMessage($this->t('Processed @current of @total.'))
      ->setErrorMessage($this->t('Deletion failed.'))
      ->setFile(\Drupal::service('extension.list.module')->getPath('geofile_field') . '/src/Batch/GeofileImportBatch.php');
    $batch->addOperation(
      [\Drupal\geofile_field\Batch\GeofileImportBatch::class, 'deleteFileContent'],
      [$fid, TRUE]
    );
    batch_set($batch->toArray());
    $form_state->setRedirect('geofile_field.files_admin');
  }

}

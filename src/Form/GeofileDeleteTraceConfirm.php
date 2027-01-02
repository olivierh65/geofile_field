<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Entity\GeofileTrace;
use Drupal\geofile_field\Service\GeofileImporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms deletion of a single trace of a source file.
 *
 * The trace is detached from every map before deletion (all revisions
 * removed). The source file archive is kept.
 */
class GeofileDeleteTraceConfirm extends ConfirmFormBase {

  protected ?File $file = NULL;

  protected ?GeofileTrace $trace = NULL;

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
    return 'geofile_field_delete_trace_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): \Stringable|string {
    return $this->t('Delete trace #@tid "@label"?', [
      '@tid' => $this->trace?->id(),
      '@label' => $this->trace?->label() ?? '',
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
    return $this->t('The trace will be detached from every map and permanently deleted (all revisions). The source file @file is kept. This action cannot be undone.', [
      '@file' => $this->file?->getFilename() ?? '',
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): \Stringable|string {
    return $this->t('Delete trace');
  }

  /**
   * {@inheritdoc}
   *
   * @param mixed $file
   *   Source file entity ID (route parameter).
   * @param mixed $trace
   *   Trace entity ID (route parameter).
   */
  public function buildForm(array $form, FormStateInterface $form_state, $file = 0, $trace = 0) {
    $file_entity = $this->entityTypeManager->getStorage('file')->load((int) $file);
    $trace_entity = $this->entityTypeManager->getStorage('geofile_trace')->load((int) $trace);
    if (!$file_entity instanceof File || !$trace_entity instanceof GeofileTrace || !GeofileImporter::isAllowedSourceFile($file_entity)) {
      throw new NotFoundHttpException();
    }
    // Garde-fou : la trace doit appartenir au fichier affiché.
    if ((int) ($trace_entity->get('source_file')->target_id ?? 0) !== (int) $file_entity->id()) {
      throw new NotFoundHttpException();
    }
    $this->file = $file_entity;
    $this->trace = $trace_entity;
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $tid = (int) $this->trace->id();
    $fid = (int) $this->file->id();
    $label = $this->importer->deleteSingleTrace($tid);
    $this->messenger()->addStatus($this->t('Trace #@tid "@label" deleted.', [
      '@tid' => $tid,
      '@label' => $label,
    ]));
    $form_state->setRedirect('geofile_field.file_detail', ['file' => $fid]);
  }

}

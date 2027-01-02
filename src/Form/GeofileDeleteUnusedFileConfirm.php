<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\geofile_field\Service\GeofileImporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms deletion of a source file ONLY when it is no longer used.
 *
 * "Used" means the file still has traces, or any file_usage entry from
 * other modules. While the file is in use, the form shows a warning and
 * hides the confirm button (no destructive path). Once unused, the
 * confirmation clears the custom display label (keyvalue
 * geofile_field.source_labels) then deletes the file entity and its
 * physical archive.
 */
class GeofileDeleteUnusedFileConfirm extends ConfirmFormBase {

  protected ?File $file = NULL;

  protected int $traceCount = 0;

  protected bool $inUse = FALSE;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected GeofileImporter $importer,
    protected FileUsageInterface $fileUsage,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('geofile_field.importer'),
      $container->get('file.usage'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'geofile_field_delete_unused_file_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): \Stringable|string {
    $name = $this->file?->getFilename() ?? '';
    if ($this->inUse) {
      return $this->t('@file is still in use and cannot be deleted.', ['@file' => $name]);
    }
    return $this->t('Delete @file?', ['@file' => $name]);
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
    if ($this->inUse) {
      return $this->t('This file is still referenced by @n trace(s) and/or other content (file usage). Delete its traces or remove the references first; the archive is kept.', ['@n' => $this->traceCount]);
    }
    return $this->t('The file is unused (no trace, no file usage). The file entity, its physical archive and its custom display name will be removed. This action cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): \Stringable|string {
    return $this->t('Delete file');
  }

  /**
   * {@inheritdoc}
   *
   * @param mixed $file
   *   Source file entity ID (route parameter).
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $file = null) {
    $entity = $this->entityTypeManager->getStorage('file')->load((int) ($file ?? 0));
    if (!$entity instanceof File || !GeofileImporter::isAllowedSourceFile($entity)) {
      throw new NotFoundHttpException();
    }
    $this->file = $entity;
    $this->traceCount = $this->importer->countTracesOfFile((int) $this->file->id());
    $this->inUse = $this->traceCount > 0 || !empty($this->fileUsage->listUsage($entity));
    $form = parent::buildForm($form, $form_state);
    // Hide the destructive button while the file is still in use: only
    // the "cancel" link remains, the warning explains why.
    if ($this->inUse) {
      $form['actions']['submit']['#access'] = FALSE;
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $fid = (int) $this->file->id();
    // Re-check at submit time: the file may have been (re)used between the
    // form build and this submission (race protection).
    $trace_count = $this->importer->countTracesOfFile($fid);
    $usage = $this->fileUsage->listUsage($this->file);
    if ($trace_count > 0 || !empty($usage)) {
      $this->messenger()->addWarning($this->t('@file is still in use (@n trace(s) and/or file usage): deletion aborted, nothing was removed.', [
        '@file' => $this->file->getFilename(),
        '@n' => $trace_count,
      ]));
      $form_state->setRedirect('geofile_field.files_admin');
      return;
    }
    // Drop the custom display label so no stale entry remains.
    \Drupal::keyValue('geofile_field.source_labels')->delete((string) $fid);
    // No traces remain: this deletes the file entity + the physical
    // archive (deleteFileAndTraces tolerates 0 traces).
    $this->importer->deleteFileAndTraces($fid);
    $this->messenger()->addStatus($this->t('@file has been deleted.', ['@file' => $this->file->getFilename()]));
    $form_state->setRedirect('geofile_field.files_admin');
  }

}

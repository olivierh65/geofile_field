<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\geofile_field\Service\GeofileImporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Form to rename the displayed name of a Geofile source file.
 *
 * The display name is stored in the keyvalue store 'geofile_field.source_labels'
 * (fid => custom label). Empty value falls back to the actual filename.
 * This mirrors the widget's "Displayed name" textfield behaviour.
 */
class GeofileFileRenameForm extends FormBase {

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
    return 'geofile_field_file_rename';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $file = null): array {
    if (!$this->currentUser()->hasPermission('add geofile traces')) {
      throw new AccessDeniedHttpException();
    }
    $id = (int) ($file ?? 0);
    $entity = $this->entityTypeManager->getStorage('file')->load($id);
    if (!$entity instanceof File || !GeofileImporter::isAllowedSourceFile($entity)) {
      throw new NotFoundHttpException();
    }
    $labels = \Drupal::keyValue('geofile_field.source_labels')->getAll();
    $current_label = $labels[(string) ($id ?? 0)] ?? '';
    $actual_filename = $entity->getFilename();

    $form['fid'] = [
      '#type' => 'value',
      '#value' => $id,
    ];
    $form['display_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Displayed name of the source file'),
      '#description' => $this->t('Leave empty to use the actual filename (@filename). Does not rename the physical file.', ['@filename' => $actual_filename]),
      '#default_value' => $current_label,
      '#placeholder' => $actual_filename,
      '#size' => 40,
      '#maxlength' => 255,
      '#required' => FALSE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('geofile_field.files_admin'),
      '#attributes' => ['class' => ['button', 'button--secondary']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $fid = (int) $form_state->getValue('fid');
    $value = trim((string) $form_state->getValue('display_name'));
    $store = \Drupal::keyValue('geofile_field.source_labels');

    if ($value === '') {
      $store->delete((string) $fid);
      $this->messenger()->addStatus($this->t('Display name reset to filename.'));
    }
    else {
      $store->set((string) $fid, $value);
      $this->messenger()->addStatus($this->t('Display name saved as @name.', ['@name' => $value]));
    }
    $form_state->setRedirect('geofile_field.files_admin');
  }

}

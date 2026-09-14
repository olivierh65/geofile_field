<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\geofile_field\Entity\GeofileRulesPreset;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms the deletion of a Geofile rules preset.
 *
 * Current tuning edited in the import form is untouched: only the saved
 * preset is removed.
 */
class PresetDeleteForm extends ConfirmFormBase {

  /**
   * The preset to delete.
   */
  protected ?GeofileRulesPreset $preset = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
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
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'geofile_field_preset_delete';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Supprimer le jeu « @name » ?', ['@name' => $this->preset ? $this->preset->label() : '']);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('Seul le jeu enregistré est supprimé. Les réglages en cours dans le formulaire d’import sont conservés.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return new Url('geofile_field.presets');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Supprimer');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $preset = ''): array {
    if ($preset === '') {
      throw new NotFoundHttpException();
    }
    $entity = $this->entityTypeManager->getStorage('geofile_rules_preset')->load($preset);
    if (!$entity instanceof GeofileRulesPreset) {
      throw new NotFoundHttpException();
    }
    $this->preset = $entity;
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->preset instanceof GeofileRulesPreset) {
      $label = $this->preset->label();
      $this->preset->delete();
      $this->messenger()->addStatus($this->t('Jeu « @name » supprimé.', ['@name' => $label]));
    }
    $form_state->setRedirect('geofile_field.presets');
  }

}

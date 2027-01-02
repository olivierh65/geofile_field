<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Entity;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Defines the Geofile style group entity (shared point styling).
 *
 * Points can either carry their own style or reference a group for a
 * mutualized style (icon, color, size). Resolution at import time or
 * manually from the "Infos / Style" UI.
 *
 * @ContentEntityType(
 *   id = "geofile_style_group",
 *   label = @Translation("Geofile style group"),
 *   label_collection = @Translation("Geofile style groups"),
 *   handlers = {
 *     "access" = "Drupal\geofile_field\GeofileStyleGroupAccessControlHandler",
 *     "form" = {
 *       "default" = "Drupal\Core\Entity\ContentEntityForm",
 *       "delete" = "Drupal\Core\Entity\ContentEntityDeleteForm",
 *     },
 *     "route_provider" = {
 *       "html" = "Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider",
 *     },
 *   },
 *   base_table = "geofile_style_group",
 *   translatable = FALSE,
 *   admin_permission = "administer geofile traces",
 *   entity_keys = {
 *     "id" = "id",
 *     "uuid" = "uuid",
 *     "label" = "label",
 *     "owner" = "uid",
 *   },
 *   links = {
 *     "canonical" = "/geofile-style-group/{geofile_style_group}",
 *     "add-form" = "/geofile-style-group/add",
 *     "edit-form" = "/geofile-style-group/{geofile_style_group}/edit",
 *     "delete-form" = "/geofile-style-group/{geofile_style_group}/delete",
 *   },
 * )
 */
class GeofileStyleGroup extends ContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['label'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Label'))
      ->setSetting('max_length', 255)
      ->setDisplayOptions('view', [
        'label' => 'hidden',
        'type' => 'string',
        'weight' => -5,
      ])
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => -5,
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['icon'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Icon'))
      ->setDescription(t('Icon name, class or SVG reference.'))
      ->setSetting('max_length', 255)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['color'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Color'))
      ->setDescription(t('Hex color, e.g. #3388ff.'))
      ->setSetting('max_length', 16)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['size'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Size'))
      ->setDescription(t('Marker size in pixels.'))
      ->setDefaultValue(24)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['match_rules'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Match rules (JSON)'))
      ->setDescription(t('Attribute rules for auto-grouping at import, e.g. {"type": "ravitaillement"}.'))
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', FALSE);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Authored by'))
      ->setSetting('target_type', 'user')
      ->setDefaultValueCallback(GeofileTrace::class . '::getCurrentUserId')
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'))
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'))
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    return $fields;
  }

}

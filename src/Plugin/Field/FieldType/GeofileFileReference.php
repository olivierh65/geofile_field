<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Plugin\Field\FieldType;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\Core\TypedData\DataDefinition;

/**
 * Field type for linking a GeoFile source file to a map node.
 *
 * A single link per file (delta), carrying:
 *   - style_id       : ID of the geofile_style config entity that renders this file in its map.
 *   - display_name   : custom display name shown next to the file in the map.
 *
 * When display_name is empty or NULL, it falls back to the file's own filename.
 *
 * This mirrors the existing media_album_av_media_reference field pattern
 * but targets geofile source files instead of media entities.
 *
 * @FieldType(
 *   id = "geofile_file_reference",
 *   label = @Translation("Geofile file reference"),
 *   description = @Translation("Entity reference to a GeoFile source file, with per-link style and display name."),
 *   category = "reference",
 *   default_widget = "entity_reference_autocomplete",
 *   default_formatter = "entity_reference_label",
 *   list_class = "\Drupal\Core\Field\EntityReferenceFieldItemList",
 * )
 */
class GeofileFileReference extends EntityReferenceItem {

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    $schema = parent::schema($field_definition);

    // Style applied to the map rendering of this file.
    $schema['columns']['style_id'] = [
      'type' => 'text',
      'size' => 'medium',
      'not null' => FALSE,
      'description' => 'ID of the geofile_style config entity used to render this file in its map.',
    ];
    $schema['columns']['display_name'] = [
      'type' => 'text',
      'size' => 'medium',
      'not null' => FALSE,
      'description' => 'Name displayed next to the file in the map. If left blank or NULL, falls back to the file\'s own filename.',
    ];

    return $schema;
  }

  /**
   * Property definitions.
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    $properties = parent::propertyDefinitions($field_definition);

    $properties['style_id'] = DataDefinition::create('string')
      ->setLabel(\Drupal::t('Style ID'))
      ->setDescription(\Drupal::t('ID of the geofile_style config entity used to render this file in its map.'));

    $properties['display_name'] = DataDefinition::create('string')
      ->setLabel(\Drupal::t('Display Name'))
      ->setDescription(\Drupal::t('Name displayed next to the file in the map. If left blank or NULL, falls back to the file\'s own filename.'));

    return $properties;
  }

  /**
   * Normalises target_id before saving (handles nested arrays like media_album_av_common).
   */
  public function setValue($values, $notify = TRUE) {
    if (is_array($values) && array_key_exists('target_id', $values)) {
      $target_id = $values['target_id'];
      while (is_array($target_id) && isset($target_id['target_id'])) {
        $target_id = $target_id['target_id'];
      }
      if ($target_id !== NULL && !is_scalar($target_id) && !($target_id instanceof \Drupal\Core\Entity\EntityInterface)) {
        $target_id = NULL;
      }
      $values['target_id'] = $target_id;
    }
    parent::setValue($values, $notify);
  }

}

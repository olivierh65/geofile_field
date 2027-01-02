<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Entity;

use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\RevisionableContentEntityBase;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Defines the Geofile trace entity (one GeoJSON feature = one entity).
 *
 * Each trace is natively revisionable: saving creates a new revision,
 * nodes reference traces by ID only and always resolve the latest
 * revision by default. Geometry is stored as exact WKT, bounding box
 * is materialized in 4 float columns (no SPATIAL index required).
 *
 * @ContentEntityType(
 *   id = "geofile_trace",
 *   label = @Translation("Geofile trace"),
 *   label_collection = @Translation("Geofile traces"),
 *   handlers = {
 *     "access" = "Drupal\geofile_field\GeofileTraceAccessControlHandler",
 *     "form" = {
 *       "default" = "Drupal\geofile_field\Form\GeofileTraceForm",
 *       "delete" = "Drupal\Core\Entity\ContentEntityDeleteForm",
 *       "revision-delete" = "Drupal\Core\Entity\Form\RevisionDeleteForm",
 *       "revision-revert" = "Drupal\Core\Entity\Form\RevisionRevertForm",
 *     },
 *     "route_provider" = {
 *       "html" = "Drupal\Core\Entity\Routing\DefaultHtmlRouteProvider",
 *       "revision" = "Drupal\Core\Entity\Routing\RevisionHtmlRouteProvider",
 *     },
 *   },
 *   base_table = "geofile_trace",
 *   revision_table = "geofile_trace_revision",
 *   translatable = FALSE,
 *   admin_permission = "administer geofile traces",
 *   entity_keys = {
 *     "id" = "id",
 *     "uuid" = "uuid",
 *     "revision" = "revision_id",
 *     "label" = "label",
 *     "owner" = "uid",
 *   },
 *   revision_metadata_keys = {
 *     "revision_user" = "revision_user",
 *     "revision_created" = "revision_created",
 *     "revision_log_message" = "revision_log_message"
 *   },
 *   links = {
 *     "canonical" = "/geofile-trace/{geofile_trace}",
 *     "add-form" = "/geofile-trace/add",
 *     "edit-form" = "/geofile-trace/{geofile_trace}/edit",
 *     "delete-form" = "/geofile-trace/{geofile_trace}/delete",
 *     "version-history" = "/geofile-trace/{geofile_trace}/revisions",
 *     "revision" = "/geofile-trace/{geofile_trace}/revision/{geofile_trace_revision}/view",
 *     "revision-delete-form" = "/geofile-trace/{geofile_trace}/revision/{geofile_trace_revision}/delete",
 *     "revision-revert-form" = "/geofile-trace/{geofile_trace}/revision/{geofile_trace_revision}/revert",
 *   },
 * )
 */
class GeofileTrace extends RevisionableContentEntityBase {

  use EntityChangedTrait;

  /**
   * Trace kinds.
   */
  public const KIND_TRACE = 'trace';
  public const KIND_BACKGROUND = 'background';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['label'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Label'))
      ->setDescription(t('Trace name (feature name property, fallback "Trace <id>").'))
      ->setRevisionable(TRUE)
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

    $fields['kind'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Kind'))
      ->setDescription(t('Editable trace vs readonly background layer.'))
      ->setRevisionable(TRUE)
      ->setSetting('allowed_values', [
        self::KIND_TRACE => 'Trace (editable)',
        self::KIND_BACKGROUND => 'Background (readonly)',
      ])
      ->setDefaultValue(self::KIND_TRACE)
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => 0,
      ])
      ->setDisplayConfigurable('form', TRUE);

    $fields['geom_wkt'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Geometry (WKT)'))
      ->setDescription(t('Exact geometry in WKT, one feature per entity.'))
      ->setRevisionable(TRUE)
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    $fields['geom_type'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Geometry type'))
      ->setDescription(t('LineString, MultiLineString, Point, Polygon...'))
      ->setRevisionable(TRUE)
      ->setSetting('max_length', 32)
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', TRUE);

    // Materialized bounding box (no SPATIAL index required).
    foreach (['bbox_minx', 'bbox_miny', 'bbox_maxx', 'bbox_maxy'] as $bbox_field) {
      $fields[$bbox_field] = BaseFieldDefinition::create('float')
        ->setLabel(t($bbox_field))
        ->setDescription(t('Materialized bounding box coordinate.'))
        ->setRevisionable(TRUE)
        ->setDisplayConfigurable('form', FALSE)
        ->setDisplayConfigurable('view', FALSE);
    }

    $fields['attrs'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Attributes (JSON)'))
      ->setDescription(t('Per-entity attribute set (original GeoJSON properties).'))
      ->setRevisionable(TRUE)
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    $fields['style'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Style (JSON)'))
      ->setDescription(t('Per-entity Leaflet style (color, weight, dash, icon).'))
      ->setRevisionable(TRUE)
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    $fields['crs'] = BaseFieldDefinition::create('string')
      ->setLabel(t('CRS'))
      ->setDescription(t('Original CRS of the imported geometry (normalized, e.g. EPSG:4326, EPSG:2154). Geometries are always stored reprojected to EPSG:4326.'))
      ->setRevisionable(TRUE)
      ->setSetting('max_length', 32)
      ->setDefaultValue('EPSG:4326')
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['style_group'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Style group'))
      ->setDescription(t('Legacy shared style group (points grouping). Kept for storage only, hidden from the form.'))
      ->setRevisionable(TRUE)
      ->setSetting('target_type', 'geofile_style_group')
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['source_file'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Source file'))
      ->setDescription(t('Original archived import file (downloadable under rights).'))
      ->setRevisionable(FALSE)
      ->setSetting('target_type', 'file')
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['source_format'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Source format'))
      ->setDescription(t('geojson, gpx, kml.'))
      ->setRevisionable(FALSE)
      ->setSetting('max_length', 16)
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', TRUE);

    $fields['weight'] = BaseFieldDefinition::create('integer')
      ->setLabel(t('Weight'))
      ->setDescription(t('Legacy display order (kept for storage only, hidden from the form).'))
      ->setRevisionable(TRUE)
      ->setDefaultValue(0)
      ->setDisplayConfigurable('form', FALSE);

    $fields['uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Authored by'))
      ->setSetting('target_type', 'user')
      ->setDefaultValueCallback(static::class . '::getCurrentUserId')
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

    $fields['description'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Description'))
      ->setDescription(t('Free-form description of the trace.'))
      ->setRevisionable(TRUE)
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    $fields['trace_date'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(t('Survey date'))
      ->setDescription(t('Date of the trace survey / relevé (not the database creation date).'))
      ->setRevisionable(TRUE)
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Status'))
      ->setDescription(t('Type of survey: GPS survey or map survey.'))
      ->setRevisionable(TRUE)
      ->setSetting('allowed_values', [
        'gps' => 'Relevé GPS',
        'map' => 'Relevé sur carte',
        'other' => 'Autre',
      ])
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);

    return $fields;
  }

  /**
   * Default value callback for the uid base field.
   *
   * @return int
   *   The current user ID.
   */
  public static function getCurrentUserId(): int {
    return (int) \Drupal::currentUser()->id();
  }

}

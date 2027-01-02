<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Core\Form\FormStateInterface;

/**
 * Static callback proxy to the shared GeoJsonImportForm service.
 *
 * Builds the inline import section inside other forms (node form) with
 * the same AJAX/submit callbacks as the admin import form. Drupal passes
 * the parent form by reference, so each callback is mirrored here.
 */
class GeoJsonImportFormProxy {

  /**
   * Returns the shared import form service.
   */
  protected static function form(): GeoJsonImportForm {
    return \Drupal::service('geofile_field.geojson_import_form');
  }

  public static function analyzeAttributes(array &$form, FormStateInterface $form_state): void {
    static::form()->analyzeAttributes($form, $form_state);
  }

  public static function refreshConfig(array &$form, FormStateInterface $form_state): array {
    return static::form()->refreshConfig($form, $form_state);
  }

  public static function refreshFilterGroups(array &$form, FormStateInterface $form_state): array {
    return static::form()->refreshFilterGroups($form, $form_state);
  }

  public static function refreshRuleGroups(array &$form, FormStateInterface $form_state): array {
    return static::form()->refreshRuleGroups($form, $form_state);
  }

  public static function refreshFilterConditionValues(array &$form, FormStateInterface $form_state): array {
    return static::form()->refreshFilterConditionValues($form, $form_state);
  }

  public static function refreshRuleConditionValues(array &$form, FormStateInterface $form_state): array {
    return static::form()->refreshRuleConditionValues($form, $form_state);
  }

  public static function refreshStyleValues(array &$form, FormStateInterface $form_state): array {
    return static::form()->refreshStyleValues($form, $form_state);
  }

  public static function refreshRulesSection(array &$form, FormStateInterface $form_state): array {
    return static::form()->refreshRulesSection($form, $form_state);
  }

  public static function addFilterGroup(array &$form, FormStateInterface $form_state): void {
    static::form()->addFilterGroup($form, $form_state);
  }

  public static function removeFilterGroup(array &$form, FormStateInterface $form_state): void {
    static::form()->removeFilterGroup($form, $form_state);
  }

  public static function addFilterCondition(array &$form, FormStateInterface $form_state): void {
    static::form()->addFilterCondition($form, $form_state);
  }

  public static function removeFilterCondition(array &$form, FormStateInterface $form_state): void {
    static::form()->removeFilterCondition($form, $form_state);
  }

  public static function addRule(array &$form, FormStateInterface $form_state): void {
    static::form()->addRule($form, $form_state);
  }

  public static function removeRule(array &$form, FormStateInterface $form_state): void {
    static::form()->removeRule($form, $form_state);
  }

  public static function addRuleGroup(array &$form, FormStateInterface $form_state): void {
    static::form()->addRuleGroup($form, $form_state);
  }

  public static function removeRuleGroup(array &$form, FormStateInterface $form_state): void {
    static::form()->removeRuleGroup($form, $form_state);
  }

  public static function addRuleCondition(array &$form, FormStateInterface $form_state): void {
    static::form()->addRuleCondition($form, $form_state);
  }

  public static function removeRuleCondition(array &$form, FormStateInterface $form_state): void {
    static::form()->removeRuleCondition($form, $form_state);
  }

  public static function applyPreset(array &$form, FormStateInterface $form_state): void {
    static::form()->applyPreset($form, $form_state);
  }

  public static function savePreset(array &$form, FormStateInterface $form_state): void {
    static::form()->savePreset($form, $form_state);
  }

  public static function deletePreset(array &$form, FormStateInterface $form_state): void {
    static::form()->deletePreset($form, $form_state);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\geofile_field\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\geofile_field\Entity\GeofileTrace;

/**
 * Formulaire d'édition d'une trace Geofile.
 *
 * - "Kind" modifiable à la création uniquement : en édition le champ est
 *   désactivé et la valeur d'origine est réimposée à la sauvegarde (les
 *   imports trace vs fond fusionné sont structurellement différents).
 * - "Style group" et "Poids (ordre)" masqués (champs historiques devenus
 *   inutiles, conservés en stockage pour compatibilité).
 * - Style Leaflet éditable : couleur, largeur, type de trait, stockés dans
 *   le JSON "style" (color, weight, dashArray). Le label reste le champ
 *   "label" natif de l'entité.
 */
class GeofileTraceForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    /** @var \Drupal\geofile_field\Entity\GeofileTrace $entity */
    $entity = $this->entity;

    // Kind : non modifiable en édition (import vraiment différent).
    if (isset($form['kind'])) {
      if (!$entity->isNew()) {
        $form['kind']['#disabled'] = TRUE;
        $form['kind']['#description'] = $this->t('Kind cannot be changed after import (trace vs background handling differs).');
      }
    }

    // Champs historiques : masqués du formulaire, stockage conservé.
    foreach (['style_group', 'weight'] as $hidden_field) {
      if (isset($form[$hidden_field])) {
        $form[$hidden_field]['#access'] = FALSE;
      }
    }
    // Le JSON brut n'est jamais édité directement.
    if (isset($form['style'])) {
      $form['style']['#access'] = FALSE;
    }

    $style = $this->decodeStyle($entity);

    $dash_options = $this->dashOptions();
    $current_dash = (string) ($style['dashArray'] ?? '');
    // Préserve un motif personnalisé existant (hors liste) sans perte.
    if ($current_dash !== '' && !isset($dash_options[$current_dash])) {
      $dash_options[$current_dash] = $this->t('Personnalisé (@pattern)', ['@pattern' => $current_dash]);
    }

    $form['style_fields'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Style de la trace'),
      '#weight' => 5,
    ];
    $form['style_fields']['style_color'] = [
      '#type' => 'color',
      '#title' => $this->t('Couleur'),
      '#default_value' => $this->normalizeColor($style['color'] ?? '#FF0000'),
    ];
    $form['style_fields']['style_width'] = [
      '#type' => 'number',
      '#title' => $this->t('Largeur (px)'),
      '#default_value' => isset($style['weight']) && is_numeric($style['weight']) ? (int) $style['weight'] : 3,
      '#min' => 1,
      '#max' => 20,
      '#step' => 1,
    ];
    $form['style_fields']['style_dash'] = [
      '#type' => 'select',
      '#title' => $this->t('Type de trait'),
      '#options' => $dash_options,
      '#default_value' => $current_dash,
    ];

    // Rappel des attributs (lecture seule) : aide l'éditeur à appliquer
    // manuellement le bon style conditionnel ("Si attr=val alors rouge/3").
    // Les règles automatiques (même grammaire OU/ET que le filtre d'import)
    // s'évaluent via GeofileImporter::matchesFilterGroups() +
    // renderLabelTemplate() dès qu'elles seront stockées au niveau du node.
    $attr_rows = $this->attributeRows($entity);
    if ($attr_rows !== []) {
      $form['attrs_preview'] = [
        '#type' => 'details',
        '#title' => $this->t('Attributs de la trace (@n)', ['@n' => count($attr_rows)]),
        '#open' => FALSE,
        '#weight' => 6,
      ];
      $form['attrs_preview']['table'] = [
        '#type' => 'table',
        '#header' => [$this->t('Attribut'), $this->t('Valeur')],
        '#rows' => array_slice($attr_rows, 0, 30),
        '#empty' => $this->t('Aucun attribut.'),
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    $color = (string) $this->submittedValue($form_state, 'style_color', '');
    if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
      $form_state->setErrorByName('style_color', $this->t('Couleur invalide (format #RRVVBB attendu).'));
    }
    $width = $this->submittedValue($form_state, 'style_width');
    if ($width !== NULL && $width !== '' && (!is_numeric($width) || (int) $width < 1 || (int) $width > 20)) {
      $form_state->setErrorByName('style_width', $this->t('Largeur invalide (1 à 20 px).'));
    }
    $dash = (string) $this->submittedValue($form_state, 'style_dash', '');
    if ($dash !== '' && !preg_match('/^\d+(,\d+)+$/', $dash)) {
      $form_state->setErrorByName('style_dash', $this->t('Type de trait invalide.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    /** @var \Drupal\geofile_field\Entity\GeofileTrace $entity */
    $entity = $this->entity;

    // Sécurité : mémorise le kind d'origine en édition avant que
    // parent::submitForm() ne reconstruise l'entité (il clone $this->entity
    // et réassigne $this->entity : toute modification faite ici sur
    // l'ancien objet serait perdue).
    $original_kind = NULL;
    if (!$entity->isNew() && $entity->id()) {
      try {
        $original = $this->entityTypeManager->getStorage('geofile_trace')->loadUnchanged((int) $entity->id());
        if ($original instanceof GeofileTrace) {
          $original_kind = $original->get('kind')->value;
        }
      }
      catch (\Exception) {
      }
    }

    parent::submitForm($form, $form_state);

    // parent::submitForm() a cloné l'entité : on reprend l'objet à jour.
    $entity = $this->entity;

    // Réimpose le kind d'origine (champ #disabled non soumis normalement,
    // mais le POST peut être bidouillé).
    if (is_string($original_kind) && $original_kind !== '') {
      $entity->set('kind', $original_kind);
    }

    // Fusionne les champs de style dans le JSON existant (préserve les
    // autres clés éventuelles : opacity, icon...).
    $style = $this->decodeStyle($entity);
    $color = (string) $this->submittedValue($form_state, 'style_color', '');
    if (preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
      $style['color'] = strtoupper($color);
    }
    $width = $this->submittedValue($form_state, 'style_width');
    if (is_numeric($width)) {
      $style['weight'] = max(1, min(20, (int) $width));
    }
    $dash = (string) $this->submittedValue($form_state, 'style_dash', '');
    if ($dash !== '' && preg_match('/^\d+(,\d+)+$/', $dash)) {
      $style['dashArray'] = $dash;
    }
    else {
      unset($style['dashArray']);
    }
    $entity->set('style', json_encode($style, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  }

  /**
  * Lignes d'attributs (lecture seule) pour l'aide à la saisie du style.
  *
  * @return array
  *   Lignes [attribut, valeur] (plats + résumé _part_attrs groupés).
  */
  protected function attributeRows(GeofileTrace $entity): array {
    try {
      $raw = $entity->get('attrs')->value;
    }
    catch (\Exception) {
      return [];
    }
    if (!is_string($raw) || $raw === '') {
      return [];
    }
    $attrs = json_decode($raw, TRUE);
    if (!is_array($attrs)) {
      return [];
    }
    $rows = [];
    foreach ($attrs as $key => $value) {
      $key = (string) $key;
      if (str_starts_with($key, '_') || $value === NULL || $value === '') {
        continue;
      }
      $rows[] = [$key, is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }
    if ($rows === [] && isset($attrs['_part_attrs']) && is_array($attrs['_part_attrs'])) {
      $union = [];
      foreach ($attrs['_part_attrs'] as $part) {
        if (!is_array($part)) {
          continue;
        }
        foreach ($part as $key => $value) {
          $key = (string) $key;
          if ($key === '' || str_starts_with($key, '_') || $value === NULL || $value === '') {
            continue;
          }
          $union[$key] = is_scalar($value) ? (string) $value : $union[$key] ?? '[…]';
        }
      }
      ksort($union);
      foreach ($union as $key => $example) {
        $rows[] = [$key . ' ' . $this->t('(ex. par partie)'), (string) $example];
      }
    }
    return $rows;
  }

  /**
  * Options de type de trait (motifs dashArray Leaflet).
   *
   * @return array
   *   Valeur dashArray ('' = plein) => libellé.
   */
  protected function dashOptions(): array {
    return [
      '' => $this->t('- Plein -'),
      '2,6' => $this->t('Pointillé'),
      '12,8' => $this->t('Tirets longs'),
      '12,6,2,6' => $this->t('Mixte (tiret-point)'),
    ];
  }

  /**
   * Décode le JSON de style de l'entité.
   *
   * @return array
   *   Style décodé (tableau vide si absent/invalide).
   */
  protected function decodeStyle(GeofileTrace $entity): array {
    try {
      $raw = $entity->get('style')->value;
    }
    catch (\Exception) {
      return [];
    }
    if (is_string($raw) && $raw !== '') {
      $decoded = json_decode($raw, TRUE);
      if (is_array($decoded)) {
        return $decoded;
      }
    }
    return [];
  }

  /**
   * Lit une valeur soumise (niveau racine ou imbriquée sous style_fields).
   *
   * Le fieldset n'a pas #tree = TRUE donc les valeurs remontent
   * normalement à la racine, mais on couvre les deux cas.
   *
   * @return mixed
   *   La valeur soumise ou $default si absente.
   */
  protected function submittedValue(FormStateInterface $form_state, string $name, mixed $default = NULL): mixed {
    $values = $form_state->getValues();
    if (array_key_exists($name, $values)) {
      return $values[$name];
    }
    if (isset($values['style_fields']) && is_array($values['style_fields']) && array_key_exists($name, $values['style_fields'])) {
      return $values['style_fields'][$name];
    }
    return $default;
  }

  /**
   * Normalise une couleur hex pour l'input color.
   */
  protected function normalizeColor(mixed $color): string {
    if (is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
      return $color;
    }
    return '#FF0000';
  }

}

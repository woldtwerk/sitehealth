<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Hook;

use Drupal\asset_pipeline\Build\Builder;
use Drupal\asset_pipeline\Minifier\MinifierInterface;
use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\SubformState;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * The CSS and JavaScript minifier choices on the performance settings form.
 *
 * The pattern of core's ImageToolkitForm: radios with #config_target for the
 * selection, each plugin's subform behind #states, validation and submission
 * delegated to the plugins, which store their settings in their own config
 * objects. Only the subforms of selected plugins are validated and
 * submitted: a hidden subform must not block saving the page.
 *
 * Also keeps compiled files from the aggregate clean-up that saving the page
 * runs.
 */
final class PerformanceFormHooks {

  use StringTranslationTrait;

  /**
   * The parents of the plugin subforms' values.
   */
  private const SETTINGS = 'asset_pipeline_minifier_settings';

  public function __construct(
    private readonly MinifierPluginManager $minifiers,
    private readonly Builder $builder,
  ) {}

  /**
   * Adds the minifier radios and the plugins' subforms.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  #[Hook('form_system_performance_settings_alter')]
  public function formSystemPerformanceSettingsAlter(array &$form, FormStateInterface $form_state): void {
    $minifiers = $this->allMinifiers();
    $placed = [];
    $bandwidth = \is_array($form['bandwidth_optimization'] ?? NULL) ? $form['bandwidth_optimization'] : [];
    foreach (['css' => 'preprocess_css', 'js' => 'preprocess_js'] as $type => $checkbox) {
      $elements = [$this->radioName($type) => $this->radios($type, $checkbox, $minifiers)];
      // A plugin for both types shows its subform once, below the first.
      foreach (array_keys($this->minifiers->getDefinitionsForAssetType($type)) as $id) {
        if (isset($placed[$id]) || !isset($minifiers[$id])) {
          continue;
        }
        $placed[$id] = TRUE;
        $subform = $this->subform($minifiers[$id], $form, $form_state);
        if ($subform !== NULL) {
          $elements[self::SETTINGS . '_' . $id] = $subform;
        }
      }
      // Right below the aggregation checkbox of the asset type.
      $position = array_search($checkbox, array_keys($bandwidth), TRUE);
      $position = $position === FALSE ? \count($bandwidth) : $position + 1;
      $bandwidth = \array_slice($bandwidth, 0, $position, TRUE) + $elements + \array_slice($bandwidth, $position, NULL, TRUE);
    }
    $form['bandwidth_optimization'] = $bandwidth;
    $validate = \is_array($form['#validate'] ?? NULL) ? $form['#validate'] : [];
    $validate[] = [$this, 'validateMinifierSettings'];
    $form['#validate'] = $validate;
    // Before core's handler saves the selection: plugins only save their own
    // config objects, so the order does not matter otherwise.
    $submit = \is_array($form['#submit'] ?? NULL) ? $form['#submit'] : [];
    array_unshift($submit, [$this, 'submitMinifierSettings']);
    // Before core's submitForm(), which deletes old aggregates from the JS
    // and CSS directories without invoking hook_cache_flush().
    array_unshift($submit, [$this, 'refreshCompiledFiles']);
    $form['#submit'] = $submit;
  }

  /**
   * Refreshes the current build's files before core's aggregate clean-up.
   *
   * See Builder::cleanup().
   */
  public function refreshCompiledFiles(): void {
    $this->builder->cleanup();
  }

  /**
   * Validates the subforms of the selected minifiers.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateMinifierSettings(array &$form, FormStateInterface $form_state): void {
    foreach ($this->selected($form_state) as $id => $minifier) {
      $subform = $this->builtSubform($form, $id);
      if ($subform !== NULL) {
        $minifier->validateConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
      }
    }
  }

  /**
   * Submits the subforms of the selected minifiers.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitMinifierSettings(array &$form, FormStateInterface $form_state): void {
    foreach ($this->selected($form_state) as $id => $minifier) {
      $subform = $this->builtSubform($form, $id);
      if ($subform !== NULL) {
        $minifier->submitConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
      }
    }
  }

  /**
   * The radios of one asset type.
   *
   * @param string $type
   *   The asset type: 'css' or 'js'.
   * @param string $checkbox
   *   The aggregation checkbox the radios depend on.
   * @param array<string, \Drupal\asset_pipeline\Minifier\MinifierInterface> $minifiers
   *   Every minifier, keyed by plugin ID.
   *
   * @return array<mixed>
   *   The radios element.
   */
  private function radios(string $type, string $checkbox, array $minifiers): array {
    $options = [];
    $descriptions = [];
    foreach ($this->minifiers->getDefinitionsForAssetType($type) as $id => $definition) {
      $minifier = $minifiers[$id];
      $options[$id] = $minifier->label();
      $descriptions[$id]['#description'] = $minifier->isAvailable()
        ? ($definition['description'] ?? '')
        : $this->t('Not available here; Drupal core minifies instead while it is selected.');
    }
    return [
      '#type' => 'radios',
      '#title' => $type === 'css' ? $this->t('CSS minifier') : $this->t('JavaScript minifier'),
      '#description' => $type === 'css'
        ? $this->t('Minifies aggregated CSS files after Drupal core has inlined @import rules and rewritten url() paths.')
        : $this->t('Minifies aggregated JavaScript files instead of Drupal core.'),
      '#config_target' => 'asset_pipeline.settings:minifier.' . $type,
      '#options' => $options,
      '#states' => [
        'visible' => [
          ':input[name="' . $checkbox . '"]' => ['checked' => TRUE],
        ],
      ],
    ] + $descriptions;
  }

  /**
   * One minifier's subform, NULL when it has none.
   *
   * @param \Drupal\asset_pipeline\Minifier\MinifierInterface $minifier
   *   The minifier.
   * @param array<mixed> $form
   *   The complete form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<mixed>|null
   *   The subform in a details element.
   */
  private function subform(MinifierInterface $minifier, array &$form, FormStateInterface $form_state): ?array {
    $id = $minifier->getPluginId();
    $visible = [];
    foreach ([['css', 'preprocess_css'], ['js', 'preprocess_js']] as [$type, $checkbox]) {
      if ($this->minifiers->supports($id, $type)) {
        if ($visible !== []) {
          $visible[] = 'or';
        }
        $visible[] = [
          ':input[name="' . $checkbox . '"]' => ['checked' => TRUE],
          ':input[name="' . $this->radioName($type) . '"]' => ['value' => $id],
        ];
      }
    }
    // One condition set needs no "or" list around it.
    if (\count($visible) === 1) {
      $visible = $visible[0];
    }
    $details = [
      '#type' => 'details',
      '#title' => $this->t('@minifier settings', ['@minifier' => $minifier->label()]),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#parents' => [self::SETTINGS, $id],
      '#states' => ['visible' => $visible],
    ];
    $subform = $minifier->buildConfigurationForm([], SubformState::createForSubform($details, $form, $form_state));
    return $subform === [] ? NULL : $details + $subform;
  }

  /**
   * The built subform of one minifier, NULL when it has none.
   *
   * A copy is enough: SubformState reads values by the element's #parents.
   *
   * @param array<mixed> $form
   *   The complete form.
   * @param string $id
   *   The plugin ID.
   *
   * @return array<mixed>|null
   *   The subform.
   */
  private function builtSubform(array $form, string $id): ?array {
    $bandwidth = \is_array($form['bandwidth_optimization'] ?? NULL) ? $form['bandwidth_optimization'] : [];
    $subform = $bandwidth[self::SETTINGS . '_' . $id] ?? NULL;
    return \is_array($subform) ? $subform : NULL;
  }

  /**
   * The minifiers selected in the submitted form, keyed by plugin ID.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, \Drupal\asset_pipeline\Minifier\MinifierInterface>
   *   The minifiers.
   */
  private function selected(FormStateInterface $form_state): array {
    $selected = [];
    foreach (MinifierPluginManager::ASSET_TYPES as $type) {
      $id = $form_state->getValue($this->radioName($type));
      if (\is_string($id) && $this->minifiers->hasDefinition($id)) {
        $selected[$id] ??= $this->minifiers->createMinifier($id);
      }
    }
    return $selected;
  }

  /**
   * Every minifier, keyed by plugin ID.
   *
   * @return array<string, \Drupal\asset_pipeline\Minifier\MinifierInterface>
   *   The minifiers.
   */
  private function allMinifiers(): array {
    $minifiers = [];
    foreach (array_keys($this->minifiers->getDefinitions()) as $id) {
      $minifiers[(string) $id] = $this->minifiers->createMinifier((string) $id);
    }
    return $minifiers;
  }

  /**
   * The form element name of an asset type's radios.
   *
   * @param string $type
   *   The asset type: 'css' or 'js'.
   */
  private function radioName(string $type): string {
    return 'asset_pipeline_minifier_' . $type;
  }

}

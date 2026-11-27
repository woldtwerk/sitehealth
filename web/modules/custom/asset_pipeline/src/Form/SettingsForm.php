<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Form;

use Drupal\asset_pipeline\Transpiler\TranspilerPluginManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\RedundantEditableConfigNamesTrait;
use Drupal\Core\Form\SubformState;

/**
 * Selects the transpiler and shows each transpiler's own settings.
 *
 * The pattern of core's ImageToolkitForm: radios for the selection, each
 * plugin's subform behind #states, validation and submission delegated to the
 * plugins, which store their settings in their own config objects.
 */
final class SettingsForm extends ConfigFormBase {

  use RedundantEditableConfigNamesTrait;

  /**
   * Constructs the form; autowired by FormBase::create().
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typedConfigManager
   *   The typed config manager, needed by #config_target.
   * @param \Drupal\asset_pipeline\Transpiler\TranspilerPluginManager $transpilers
   *   The transpiler plugin manager.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected TranspilerPluginManager $transpilers,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'asset_pipeline_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = [];
    $radio_descriptions = [];
    $settings = ['#tree' => TRUE];
    foreach ($this->transpilers() as $id => $transpiler) {
      $definition = $transpiler->getPluginDefinition();
      $options[$id] = $transpiler->label();
      $radio_descriptions[$id]['#description'] = $transpiler->isAvailable()
        ? (\is_array($definition) ? ($definition['description'] ?? '') : '')
        : $this->t('Not available here; esbuild builds instead while it is selected.');
      $details = [
        '#type' => 'details',
        '#title' => $this->t('@transpiler settings', ['@transpiler' => $transpiler->label()]),
        '#open' => TRUE,
        '#states' => [
          'visible' => [
            ':radio[name="transpiler"]' => ['value' => $id],
          ],
        ],
        '#parents' => ['transpiler_settings', $id],
      ];
      $subform = $transpiler->buildConfigurationForm([], SubformState::createForSubform($details, $form, $form_state));
      if ($subform !== []) {
        $settings[$id] = $details + $subform;
      }
    }
    $form['transpiler'] = [
      '#type' => 'radios',
      '#title' => $this->t('Transpiler'),
      '#description' => $this->t('Bundles the .ts/.tsx/.jsx sources of libraries and components into ES modules. A change takes effect with the next build: run <code>drush asset-pipeline:build</code> (dev mode rebuilds by itself).'),
      '#config_target' => 'asset_pipeline.settings:transpiler',
      '#options' => $options,
    ] + $radio_descriptions;
    $form['transpiler_settings'] = $settings;
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    foreach ($this->transpilers() as $id => $transpiler) {
      $subform = $this->subform($form, $id);
      if ($subform !== NULL) {
        $transpiler->validateConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    foreach ($this->transpilers() as $id => $transpiler) {
      $subform = $this->subform($form, $id);
      if ($subform !== NULL) {
        $transpiler->submitConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
      }
    }
    parent::submitForm($form, $form_state);
  }

  /**
   * The built subform of one transpiler, NULL when it has none.
   *
   * A copy is enough: SubformState reads values by the element's #parents.
   *
   * @param array<mixed> $form
   *   The form.
   * @param string $id
   *   The plugin ID.
   *
   * @return array<mixed>|null
   *   The subform.
   */
  private function subform(array $form, string $id): ?array {
    $settings = \is_array($form['transpiler_settings'] ?? NULL) ? $form['transpiler_settings'] : [];
    return \is_array($settings[$id] ?? NULL) ? $settings[$id] : NULL;
  }

  /**
   * All transpilers, keyed by plugin ID.
   *
   * @return array<string, \Drupal\asset_pipeline\Transpiler\TranspilerInterface>
   *   The transpilers.
   */
  private function transpilers(): array {
    $transpilers = [];
    foreach (array_keys($this->transpilers->getDefinitions()) as $id) {
      $transpilers[(string) $id] = $this->transpilers->createTranspiler((string) $id);
    }
    return $transpilers;
  }

}

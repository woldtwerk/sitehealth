<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Minifier;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Base class for Minifier plugins.
 *
 * Plugins without settings need nothing from the configurable and form
 * methods; the defaults here are empty. Subclasses implement create().
 */
abstract class MinifierBase extends PluginBase implements MinifierInterface, ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup|string {
    $definition = $this->getPluginDefinition();
    $label = \is_array($definition) ? ($definition['label'] ?? NULL) : NULL;
    return $label instanceof TranslatableMarkup || \is_string($label) ? $label : $this->getPluginId();
  }

  /**
   * {@inheritdoc}
   */
  public function getRequirements(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function fingerprint(): string {
    return '';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<mixed>
   *   The configuration.
   */
  public function getConfiguration(): array {
    return $this->configuration;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $configuration
   *   The configuration.
   */
  public function setConfiguration(array $configuration): static {
    $this->configuration = $configuration + $this->defaultConfiguration();
    return $this;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   *
   * @return array<string, mixed>
   *   The subform.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {}

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {}

}

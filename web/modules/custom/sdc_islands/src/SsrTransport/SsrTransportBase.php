<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\SsrTransport;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface;

/**
 * Base class for SsrTransport plugins.
 *
 * Transports have no settings of their own; the defaults for the configurable
 * and form methods are empty. Subclasses implement create().
 */
abstract class SsrTransportBase extends PluginBase implements SsrTransportInterface, ContainerFactoryPluginInterface {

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
  public function isAvailable(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function isEnabled(SsrRuntimeInterface $runtime): bool {
    return TRUE;
  }

  /**
   * The render timeout in seconds.
   *
   * $settings['sdc_islands_ssr_timeout'] overrides sdc_islands.ssr:timeout.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Site\Settings $settings
   *   The site settings.
   */
  public static function timeout(ConfigFactoryInterface $config_factory, Settings $settings): float {
    $timeout = $settings->get('sdc_islands_ssr_timeout') ?? $config_factory->get('sdc_islands.ssr')->get('timeout');
    return is_numeric($timeout) && (float) $timeout > 0 ? (float) $timeout : 2.0;
  }

  /**
   * The key of one transport and runtime in the circuit breaker.
   *
   * @param \Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface $runtime
   *   The runtime.
   */
  protected function breakerKey(SsrRuntimeInterface $runtime): string {
    return $this->getPluginId() . ':' . $runtime->getPluginId();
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

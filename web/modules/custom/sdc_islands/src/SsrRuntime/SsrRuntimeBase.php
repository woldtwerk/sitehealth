<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\SsrRuntime;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\Ssr\SidecarEndpoint;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base class for SsrRuntime plugins.
 *
 * A runtime keeps two settings in its own config object (CONFIG): the
 * executable the CLI transport starts and the endpoint of its sidecar. The
 * endpoint can be overridden per deployment in settings.php, see
 * ::sidecarEndpoint().
 */
abstract class SsrRuntimeBase extends PluginBase implements SsrRuntimeInterface, ContainerFactoryPluginInterface {

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Reads and writes the plugin's config object.
   * @param \Drupal\Core\Site\Settings $settings
   *   The deployment overrides of the sidecar endpoint.
   */
  final public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly Settings $settings,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $config_factory = $container->get('config.factory');
    $settings = $container->get('settings');
    \assert($config_factory instanceof ConfigFactoryInterface && $settings instanceof Settings);
    return new static($configuration, $plugin_id, $plugin_definition, $config_factory, $settings);
  }

  /**
   * The name of the config object holding this plugin's settings.
   */
  abstract protected function configName(): string;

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
    return $this->configuredExecutable() !== '' || $this->sidecarEndpoint() !== NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function fingerprint(): string {
    $key = $this->getPluginId() . "\0" . $this->configuredExecutable() . "\0" . ($this->sidecarEndpoint() ?? '');
    return substr(hash('xxh64', $key), 0, 8);
  }

  /**
   * {@inheritdoc}
   *
   * Only the executable: whether the sidecar answers is the transport's
   * question, and only the transport in use asks it.
   */
  public function getRequirements(): array {
    $executable = $this->executable();
    return [
      'sdc_islands_ssr_runtime_' . $this->getPluginId() => [
        'title' => $this->t('SSR runtime: @runtime', ['@runtime' => $this->label()]),
        'value' => $executable ?? $this->t('Executable not found'),
        'description' => $executable !== NULL
          ? ''
          : $this->t('The executable "@executable" is not in the PATH of the PHP process. Transports that start the runtime themselves (CLI) cannot render; a sidecar is not affected.', ['@executable' => $this->configuredExecutable()]),
        'severity' => $executable !== NULL ? RequirementSeverity::Info : RequirementSeverity::Warning,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function executable(): ?string {
    $configured = $this->configuredExecutable();
    if ($configured === '') {
      return NULL;
    }
    if (str_contains($configured, '/')) {
      return is_file($configured) && is_executable($configured) ? $configured : NULL;
    }
    $path = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';
    foreach (explode(PATH_SEPARATOR, $path) as $directory) {
      if ($directory !== '' && is_file($directory . '/' . $configured) && is_executable($directory . '/' . $configured)) {
        return $directory . '/' . $configured;
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function command(string $script): array {
    return [$this->executable() ?? $this->configuredExecutable(), $script];
  }

  /**
   * {@inheritdoc}
   *
   * Where the daemon listens is a deployment decision, so settings.php wins:
   * $settings['sdc_islands_ssr_endpoint_<plugin ID>'] for this runtime, else
   * $settings['sdc_islands_ssr_endpoint'] for all runtimes. FALSE switches
   * server rendering off.
   */
  public function sidecarEndpoint(): ?string {
    $override = $this->settings->get(
      'sdc_islands_ssr_endpoint_' . $this->getPluginId(),
      $this->settings->get('sdc_islands_ssr_endpoint')
    );
    if ($override === FALSE) {
      return NULL;
    }
    if (\is_string($override) && $override !== '') {
      return $override;
    }
    $endpoint = $this->configFactory->get($this->configName())->get('sidecar_endpoint');
    return \is_string($endpoint) && $endpoint !== '' ? $endpoint : NULL;
  }

  /**
   * The configured executable name or path, as the settings form shows it.
   */
  public function configuredExecutable(): string {
    $executable = $this->configFactory->get($this->configName())->get('executable');
    return \is_string($executable) ? trim($executable) : '';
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
    $config = $this->configFactory->get($this->configName());
    $form['executable'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Executable'),
      '#default_value' => $this->configuredExecutable(),
      '#description' => $this->t('Started by transports that run one process per render (CLI). A bare name is looked up in the PATH of the PHP process; an absolute path is used as is.'),
    ];
    $form['sidecar_endpoint'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Sidecar endpoint'),
      '#default_value' => $config->get('sidecar_endpoint'),
      '#description' => $this->t("Base URL of this runtime's long-running SSR daemon: an http:// or https:// URL, or <code>unix:///absolute/path/to.sock</code> for HTTP over a Unix socket (requires PHP cURL with Unix-socket support). Start the daemon with <code>SDC_SSR_SOCKET</code> set to the same path. settings.php overrides it with <code>\$settings['sdc_islands_ssr_endpoint_@id']</code>, or for all runtimes with <code>\$settings['sdc_islands_ssr_endpoint']</code>; <code>FALSE</code> switches server rendering off.", ['@id' => $this->getPluginId()]),
    ];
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
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $endpoint = $form_state->getValue('sidecar_endpoint');
    if (\is_string($endpoint) && trim($endpoint) !== '' && !SidecarEndpoint::isValid(trim($endpoint))) {
      $form_state->setErrorByName('sidecar_endpoint', $this->t('The sidecar endpoint must be an http:// or https:// URL, or a unix:// URL with an absolute socket path (for example unix:///run/sdc-islands/node.sock).'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The subform state.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $executable = $form_state->getValue('executable');
    $endpoint = $form_state->getValue('sidecar_endpoint');
    $this->configFactory->getEditable($this->configName())
      ->set('executable', \is_string($executable) ? trim($executable) : '')
      ->set('sidecar_endpoint', \is_string($endpoint) ? trim($endpoint) : '')
      ->save();
  }

}

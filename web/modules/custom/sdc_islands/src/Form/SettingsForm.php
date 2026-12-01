<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\RedundantEditableConfigNamesTrait;
use Drupal\Core\Form\SubformState;
use Drupal\Core\Url;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimePluginManager;
use Drupal\sdc_islands\SsrTransport\SsrTransportPluginManager;

/**
 * Server rendering settings: transport, runtime and data prefetching.
 *
 * The pattern of core's ImageToolkitForm: radios for the transport and the
 * runtime, each plugin's subform behind #states, validation and submission
 * delegated to the plugins, which store their settings in their own config
 * objects.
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
   * @param \Drupal\sdc_islands\SsrTransport\SsrTransportPluginManager $transports
   *   The transport plugin manager.
   * @param \Drupal\sdc_islands\SsrRuntime\SsrRuntimePluginManager $runtimes
   *   The runtime plugin manager.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected SsrTransportPluginManager $transports,
    protected SsrRuntimePluginManager $runtimes,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'sdc_islands_ssr_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form build array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current form state.
   *
   * @return array<mixed>
   *   The form build array.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['fetch_replay'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Prefetch plain fetch() requests during server rendering'),
      '#description' => $this->t('Components that fetch a same-origin URL with <code>useFetch()</code> (or a plain <code>fetch()</code> behind <code>useSWR</code>) get the data in their server HTML: the SSR runtime reports the URL, Drupal answers it as an internal sub-request in the visitor’s session, and the component renders again with the response. Only <code>GET</code>/<code>HEAD</code> below the allowed prefixes, never the island, administrative, core, reserved or session routes, and never the current page. Prefetched bodies are capped at 512&nbsp;KB and a render asks for at most 20 URLs. Requests below a prefix add the <code>user</code> cache context, because menus and other listings depend on the visitor’s roles; anonymous visitors all share uid 0, so the anonymous page cache still serves one entry. When off, only JSON:API requests are prefetched and everything else loads in the browser.'),
      '#config_target' => 'sdc_islands.ssr:fetch_replay',
    ];
    $form['fetch_prefixes'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Prefetch path prefixes'),
      '#rows' => 4,
      '#description' => $this->t('One prefix per line; a request path must start with one of them. Keep this list small: a prefix lets component code make Drupal fetch any same-origin GET below it as the current user, including sub-resources a component did not intend. The JSON:API base path and core menu linkset endpoints are the defaults.'),
      '#config_target' => new ConfigTarget(
        'sdc_islands.ssr',
        'fetch_prefixes',
        fromConfig: static fn (mixed $value): string => implode("\n", \is_array($value) ? array_filter($value, 'is_string') : []),
        toConfig: static fn (mixed $value): array => array_values(array_unique(array_filter(
          array_map('trim', preg_split('/\R/', \is_string($value) ? $value : '') ?: []),
          static fn (string $prefix): bool => $prefix !== '',
        ))),
      ),
    ];
    $form['timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Timeout in seconds'),
      '#min' => 0.1,
      '#step' => 0.1,
      '#description' => $this->t("Per island. When the runtime takes longer, the island renders in the browser instead. Override with <code>\$settings['sdc_islands_ssr_timeout']</code>."),
      '#config_target' => 'sdc_islands.ssr:timeout',
    ];
    $form['page_budget'] = [
      '#type' => 'number',
      '#title' => $this->t('Time budget per page in seconds'),
      '#min' => 0.1,
      '#step' => 0.1,
      '#description' => $this->t('The total time one page may spend in server rendering. When it is used up, the remaining islands of the page render in the browser.'),
      '#config_target' => 'sdc_islands.ssr:page_budget',
    ];
    $form['breaker_ttl'] = [
      '#type' => 'number',
      '#title' => $this->t('Retry a failing runtime after (seconds)'),
      '#min' => 1,
      '#step' => 1,
      '#description' => $this->t('When the runtime could not be reached in several requests in a row, islands render in the browser without trying, until this time has passed. Pages rendered in the meantime are cached briefly and render on the server again once the runtime answers.'),
      '#config_target' => 'sdc_islands.ssr:breaker_ttl',
    ];

    $this->pluginRadios($form, $form_state, 'transport', $this->t('Transport'), $this->t('How Drupal reaches the runtime. The sidecar is the production transport; the others exist for measurement and one-off work.'), $this->transportPlugins());
    $this->pluginRadios(
      $form,
      $form_state,
      'runtime',
      $this->t('Runtime'),
      $this->t('The JavaScript runtime that executes the server renderers.'),
      $this->runtimePlugins()
    );

    $form['minifiers'] = [
      '#type' => 'item',
      '#title' => $this->t('Minifiers'),
      '#markup' => $this->t('The CSS and JavaScript minifiers are configured on the <a href=":url">performance page</a>, the transpiler on the <a href=":pipeline">asset pipeline page</a>.', [
        ':url' => Url::fromRoute('system.performance_settings')->toString(),
        ':pipeline' => Url::fromRoute('asset_pipeline.settings')->toString(),
      ]),
    ];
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
    foreach ($this->plugins() as [$key, $id, $plugin]) {
      $subform = $this->subform($form, $key, $id);
      if ($subform !== NULL) {
        $plugin->validateConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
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
    foreach ($this->plugins() as [$key, $id, $plugin]) {
      $subform = $this->subform($form, $key, $id);
      if ($subform !== NULL) {
        $plugin->submitConfigurationForm($subform, SubformState::createForSubform($subform, $form, $form_state));
      }
    }
    parent::submitForm($form, $form_state);
  }

  /**
   * Adds the radios of one plugin type and each plugin's subform.
   *
   * @param array<mixed> $form
   *   The form, by reference.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $key
   *   The config key in sdc_islands.ssr and the form element name.
   * @param \Stringable $title
   *   The radios' title.
   * @param \Stringable $description
   *   The radios' description.
   * @param array<string, \Drupal\sdc_islands\SsrTransport\SsrTransportInterface|\Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface> $plugins
   *   The plugins, keyed by ID.
   */
  private function pluginRadios(
    array &$form,
    FormStateInterface $form_state,
    string $key,
    \Stringable $title,
    \Stringable $description,
    array $plugins,
  ): void {
    $options = [];
    $radio_descriptions = [];
    $settings = ['#tree' => TRUE];
    foreach ($plugins as $id => $plugin) {
      $definition = $plugin->getPluginDefinition();
      $options[$id] = $plugin->label();
      $radio_descriptions[$id]['#description'] = $plugin->isAvailable()
        ? (\is_array($definition) ? ($definition['description'] ?? '') : '')
        : $this->t('Not available here; the default is used instead while it is selected.');
      $details = [
        '#type' => 'details',
        '#title' => $this->t('@plugin settings', ['@plugin' => $plugin->label()]),
        '#open' => TRUE,
        '#states' => [
          'visible' => [
            ':radio[name="' . $key . '"]' => ['value' => $id],
          ],
        ],
        '#parents' => [$key . '_settings', $id],
      ];
      $subform = $plugin->buildConfigurationForm([], SubformState::createForSubform($details, $form, $form_state));
      if ($subform !== []) {
        $settings[$id] = $details + $subform;
      }
    }
    $form[$key] = [
      '#type' => 'radios',
      '#title' => $title,
      '#description' => $description,
      '#config_target' => 'sdc_islands.ssr:' . $key,
      '#options' => $options,
    ] + $radio_descriptions;
    $form[$key . '_settings'] = $settings;
  }

  /**
   * The built subform of one plugin, NULL when it has none.
   *
   * A copy is enough: SubformState reads values by the element's #parents.
   *
   * @param array<mixed> $form
   *   The form.
   * @param string $key
   *   The plugin type's form key, "transport" or "runtime".
   * @param string $id
   *   The plugin ID.
   *
   * @return array<mixed>|null
   *   The subform.
   */
  private function subform(array $form, string $key, string $id): ?array {
    $settings = \is_array($form[$key . '_settings'] ?? NULL) ? $form[$key . '_settings'] : [];
    return \is_array($settings[$id] ?? NULL) ? $settings[$id] : NULL;
  }

  /**
   * All plugins of both types, with their form key and ID.
   *
   * @return list<array{0: string, 1: string, 2: \Drupal\Core\Plugin\PluginFormInterface}>
   *   Tuples of form key, plugin ID and plugin.
   */
  private function plugins(): array {
    $plugins = [];
    foreach ($this->transportPlugins() as $id => $plugin) {
      $plugins[] = ['transport', $id, $plugin];
    }
    foreach ($this->runtimePlugins() as $id => $plugin) {
      $plugins[] = ['runtime', $id, $plugin];
    }
    return $plugins;
  }

  /**
   * All transports, keyed by plugin ID.
   *
   * @return array<string, \Drupal\sdc_islands\SsrTransport\SsrTransportInterface>
   *   The transports.
   */
  private function transportPlugins(): array {
    $plugins = [];
    foreach (array_keys($this->transports->getDefinitions()) as $id) {
      $plugins[(string) $id] = $this->transports->createTransport((string) $id);
    }
    return $plugins;
  }

  /**
   * All runtimes, keyed by plugin ID.
   *
   * @return array<string, \Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface>
   *   The runtimes.
   */
  private function runtimePlugins(): array {
    $plugins = [];
    foreach (array_keys($this->runtimes->getDefinitions()) as $id) {
      $plugins[(string) $id] = $this->runtimes->createRuntime((string) $id);
    }
    return $plugins;
  }

}

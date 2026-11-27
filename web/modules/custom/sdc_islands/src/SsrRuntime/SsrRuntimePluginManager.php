<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\SsrRuntime;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\sdc_islands\Attribute\SsrRuntime;
use Psr\Log\LoggerInterface;

/**
 * Discovers SsrRuntime plugins and selects the active one.
 *
 * Modelled on ImageToolkitManager: the configured ID lives in
 * sdc_islands.ssr:runtime, and a missing or unavailable plugin falls back to
 * the default instead of taking server rendering down. Nothing is memoized on
 * the service (FrankenPHP worker mode).
 *
 * @see \Drupal\sdc_islands\Attribute\SsrRuntime
 * @see \Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface
 * @see plugin_api
 */
class SsrRuntimePluginManager extends DefaultPluginManager {

  /**
   * The plugin used when the configuration names none that can run.
   */
  public const DEFAULT = 'node';

  /**
   * Constructs the manager.
   *
   * @param \Traversable<string, list<string>|string> $namespaces
   *   The namespaces to search for plugins.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler, for the alter hook.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   Reads the configured plugin ID.
   * @param \Psr\Log\LoggerInterface $logger
   *   Logs a configured plugin that cannot be used.
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
  ) {
    parent::__construct('Plugin/SsrRuntime', $namespaces, $module_handler, SsrRuntimeInterface::class, SsrRuntime::class);
    $this->alterInfo('sdc_islands_ssr_runtime_info');
    $this->setCacheBackend($cache_backend, 'sdc_islands_ssr_runtime_plugins');
  }

  /**
   * The configured plugin ID, without any fallback.
   */
  public function getConfiguredPluginId(): string {
    $id = $this->configFactory->get('sdc_islands.ssr')->get('runtime');
    return \is_string($id) && $id !== '' ? $id : self::DEFAULT;
  }

  /**
   * The ID of the runtime the site renders with.
   *
   * The configured plugin when it exists and is available, else the default.
   * The default is returned even when it is unavailable itself: rendering
   * then fails with its own, specific log message.
   */
  public function getActivePluginId(): string {
    $id = $this->getConfiguredPluginId();
    if ($id === self::DEFAULT) {
      return $id;
    }
    if (!$this->hasDefinition($id)) {
      $this->logger->warning('The configured SSR runtime "@id" does not exist; using "@default" instead.', [
        '@id' => $id,
        '@default' => self::DEFAULT,
      ]);
      return self::DEFAULT;
    }
    if (!$this->createRuntime($id)->isAvailable()) {
      $this->logger->warning('The configured SSR runtime "@id" is not available here; using "@default" instead.', [
        '@id' => $id,
        '@default' => self::DEFAULT,
      ]);
      return self::DEFAULT;
    }
    return $id;
  }

  /**
   * The runtime the site renders with.
   */
  public function getActiveRuntime(): SsrRuntimeInterface {
    return $this->createRuntime($this->getActivePluginId());
  }

  /**
   * Creates a runtime.
   *
   * @param string $id
   *   The plugin ID.
   */
  public function createRuntime(string $id): SsrRuntimeInterface {
    $runtime = $this->createInstance($id);
    \assert($runtime instanceof SsrRuntimeInterface);
    return $runtime;
  }

}

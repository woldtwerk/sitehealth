<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\SsrTransport;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\sdc_islands\Attribute\SsrTransport;
use Psr\Log\LoggerInterface;

/**
 * Discovers SsrTransport plugins and selects the active one.
 *
 * Modelled on ImageToolkitManager: the configured ID lives in
 * sdc_islands.ssr:transport, and a missing or unavailable plugin falls back to
 * the default instead of taking server rendering down. Nothing is memoized on
 * the service (FrankenPHP worker mode).
 *
 * @see \Drupal\sdc_islands\Attribute\SsrTransport
 * @see \Drupal\sdc_islands\SsrTransport\SsrTransportInterface
 * @see plugin_api
 */
class SsrTransportPluginManager extends DefaultPluginManager {

  /**
   * The plugin used when the configuration names none that can run.
   */
  public const DEFAULT = 'sidecar';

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
    parent::__construct('Plugin/SsrTransport', $namespaces, $module_handler, SsrTransportInterface::class, SsrTransport::class);
    $this->alterInfo('sdc_islands_ssr_transport_info');
    $this->setCacheBackend($cache_backend, 'sdc_islands_ssr_transport_plugins');
  }

  /**
   * The configured plugin ID, without any fallback.
   */
  public function getConfiguredPluginId(): string {
    $id = $this->configFactory->get('sdc_islands.ssr')->get('transport');
    return \is_string($id) && $id !== '' ? $id : self::DEFAULT;
  }

  /**
   * The ID of the transport the site renders with.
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
      $this->logger->warning('The configured SSR transport "@id" does not exist; using "@default" instead.', [
        '@id' => $id,
        '@default' => self::DEFAULT,
      ]);
      return self::DEFAULT;
    }
    if (!$this->createTransport($id)->isAvailable()) {
      $this->logger->warning('The configured SSR transport "@id" is not available here; using "@default" instead.', [
        '@id' => $id,
        '@default' => self::DEFAULT,
      ]);
      return self::DEFAULT;
    }
    return $id;
  }

  /**
   * The transport the site renders through.
   */
  public function getActiveTransport(): SsrTransportInterface {
    return $this->createTransport($this->getActivePluginId());
  }

  /**
   * Creates a transport.
   *
   * @param string $id
   *   The plugin ID.
   */
  public function createTransport(string $id): SsrTransportInterface {
    $transport = $this->createInstance($id);
    \assert($transport instanceof SsrTransportInterface);
    return $transport;
  }

}

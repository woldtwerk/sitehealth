<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Transpiler;

use Drupal\asset_pipeline\Attribute\Transpiler;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Psr\Log\LoggerInterface;

/**
 * Discovers Transpiler plugins and selects the active one.
 *
 * Modelled on ImageToolkitManager: the configured ID lives in
 * asset_pipeline.settings:transpiler, and a missing or unavailable plugin
 * falls back to the default instead of taking the site down. Nothing is
 * memoized on the service (FrankenPHP worker mode); the definitions come from
 * the plugin definition cache.
 *
 * @see \Drupal\asset_pipeline\Attribute\Transpiler
 * @see \Drupal\asset_pipeline\Transpiler\TranspilerInterface
 * @see plugin_api
 */
class TranspilerPluginManager extends DefaultPluginManager {

  /**
   * The plugin used when the configuration names none that can run.
   */
  public const DEFAULT = 'esbuild';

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
    parent::__construct('Plugin/Transpiler', $namespaces, $module_handler, TranspilerInterface::class, Transpiler::class);
    $this->alterInfo('asset_pipeline_transpiler_info');
    $this->setCacheBackend($cache_backend, 'asset_pipeline_transpiler_plugins');
  }

  /**
   * The configured plugin ID, without any fallback.
   */
  public function getConfiguredPluginId(): string {
    $id = $this->configFactory->get('asset_pipeline.settings')->get('transpiler');
    return \is_string($id) && $id !== '' ? $id : self::DEFAULT;
  }

  /**
   * The ID of the plugin the site builds with.
   *
   * The configured plugin when it exists and is available, else the default.
   * The default is returned even when it is unavailable itself: building
   * then fails with its own, specific error.
   */
  public function getActivePluginId(): string {
    $id = $this->getConfiguredPluginId();
    if ($id === self::DEFAULT) {
      return $id;
    }
    if (!$this->hasDefinition($id)) {
      $this->logger->warning('The configured transpiler "@id" does not exist; using "@default" instead.', [
        '@id' => $id,
        '@default' => self::DEFAULT,
      ]);
      return self::DEFAULT;
    }
    if (!$this->createTranspiler($id)->isAvailable()) {
      $this->logger->warning('The configured transpiler "@id" is not available here; using "@default" instead.', [
        '@id' => $id,
        '@default' => self::DEFAULT,
      ]);
      return self::DEFAULT;
    }
    return $id;
  }

  /**
   * The plugin the site builds with.
   */
  public function getActiveTranspiler(): TranspilerInterface {
    return $this->createTranspiler($this->getActivePluginId());
  }

  /**
   * Creates a transpiler with its configuration.
   *
   * @param string $id
   *   The plugin ID.
   */
  public function createTranspiler(string $id): TranspilerInterface {
    $transpiler = $this->createInstance($id);
    \assert($transpiler instanceof TranspilerInterface);
    return $transpiler;
  }

}

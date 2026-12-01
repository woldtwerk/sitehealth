<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\CssPreprocessor;

use Drupal\asset_pipeline\Attribute\CssPreprocessor;
use Drupal\Component\Plugin\Factory\DefaultFactory;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;

/**
 * Discovers CssPreprocessor plugins; every installed one is active.
 *
 * There is no selection: installing the module that provides a preprocessor
 * turns it on. Nothing is memoized on the service (FrankenPHP worker mode).
 *
 * @see \Drupal\asset_pipeline\Attribute\CssPreprocessor
 * @see \Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorInterface
 * @see plugin_api
 */
class CssPreprocessorPluginManager extends DefaultPluginManager {

  /**
   * Constructs the manager.
   *
   * @param \Traversable<string, list<string>|string> $namespaces
   *   The namespaces to search for plugins.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler, for the alter hook.
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/CssPreprocessor',
      $namespaces,
      $module_handler,
      CssPreprocessorInterface::class,
      CssPreprocessor::class,
    );
    $this->alterInfo('asset_pipeline_css_preprocessor_info');
    $this->setCacheBackend($cache_backend, 'asset_pipeline_css_preprocessor_plugins');
  }

  /**
   * Every preprocessor, available or not, ordered by weight.
   *
   * @return list<\Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorInterface>
   *   The preprocessors.
   */
  public function getPreprocessors(): array {
    $weights = [];
    foreach ($this->getDefinitions() as $id => $definition) {
      $weight = \is_array($definition) ? ($definition['weight'] ?? 0) : 0;
      $weights[(string) $id] = is_numeric($weight) ? (int) $weight : 0;
    }
    // Stable: equal weights keep the discovery order.
    asort($weights);
    $preprocessors = [];
    foreach (array_keys($weights) as $id) {
      $preprocessor = $this->createInstance($id);
      \assert($preprocessor instanceof CssPreprocessorInterface);
      $preprocessors[] = $preprocessor;
    }
    return $preprocessors;
  }

  /**
   * The available preprocessors that run while aggregating, by weight.
   *
   * @return list<\Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorInterface>
   *   The preprocessors without BuildAwareInterface.
   */
  public function getAggregationPreprocessors(): array {
    return array_values(array_filter(
      $this->getPreprocessors(),
      static fn(CssPreprocessorInterface $preprocessor): bool => !$preprocessor instanceof BuildAwareInterface
        && $preprocessor->isAvailable(),
    ));
  }

  /**
   * The preprocessors that compile in the build, available or not, by weight.
   *
   * Unavailable ones are included: the build records their sources as failed,
   * so pages leave them out instead of shipping them uncompiled.
   *
   * @return list<\Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorInterface&\Drupal\asset_pipeline\CssPreprocessor\BuildAwareInterface>
   *   The build-aware preprocessors.
   */
  public function getBuildAwarePreprocessors(): array {
    $preprocessors = [];
    foreach ($this->getPreprocessors() as $preprocessor) {
      if ($preprocessor instanceof BuildAwareInterface) {
        $preprocessors[] = $preprocessor;
      }
    }
    return $preprocessors;
  }

  /**
   * Whether any installed preprocessor compiles in the build.
   *
   * From the definitions, without creating instances.
   */
  public function hasBuildAwarePreprocessors(): bool {
    foreach ($this->getDefinitions() as $id => $definition) {
      if (\is_array($definition)
        && is_a(DefaultFactory::getPluginClass((string) $id, $definition), BuildAwareInterface::class, TRUE)
      ) {
        return TRUE;
      }
    }
    return FALSE;
  }

}

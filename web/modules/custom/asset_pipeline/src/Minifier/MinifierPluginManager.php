<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Minifier;

use Drupal\asset_pipeline\Attribute\Minifier;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Psr\Log\LoggerInterface;

/**
 * Discovers Minifier plugins and selects the active one per asset type.
 *
 * Modelled on ImageToolkitManager: the configured IDs live in
 * asset_pipeline.settings:minifier.css and minifier.js, and a missing,
 * unsuitable or unavailable plugin falls back to "core" (Drupal core's own
 * minification) instead of breaking aggregation. Nothing is memoized on the
 * service (FrankenPHP worker mode); the definitions come from the plugin
 * definition cache.
 *
 * @see \Drupal\asset_pipeline\Attribute\Minifier
 * @see \Drupal\asset_pipeline\Minifier\MinifierInterface
 * @see plugin_api
 */
class MinifierPluginManager extends DefaultPluginManager {

  /**
   * The plugin used when the configuration names none that can run.
   *
   * Assets of this plugin carry no marker, so core's optimizer handles them.
   */
  public const DEFAULT = 'core';

  /**
   * The asset types a minifier can be selected for.
   */
  public const ASSET_TYPES = ['css', 'js'];

  /**
   * The asset key that selects a minifier, set in css_alter and js_alter.
   *
   * Its value is the plugin ID, followed by ':' and the plugin's fingerprint
   * when it has one, e.g. 'esbuild' or 'lightningcss:1a2b3c4d'. Core's
   * aggregate file name hashes every asset key (AssetGroupSetHashTrait), so
   * the marker gives each minifier and option set its own aggregate URLs.
   */
  public const MARKER = 'asset_pipeline_minifier';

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
   *   Reads the configured plugin IDs.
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
    parent::__construct('Plugin/Minifier', $namespaces, $module_handler, MinifierInterface::class, Minifier::class);
    $this->alterInfo('asset_pipeline_minifier_info');
    $this->setCacheBackend($cache_backend, 'asset_pipeline_minifier_plugins');
  }

  /**
   * The configured plugin ID of an asset type, without any fallback.
   *
   * @param string $asset_type
   *   The asset type: 'css' or 'js'.
   */
  public function getConfiguredPluginId(string $asset_type): string {
    $id = $this->configFactory->get('asset_pipeline.settings')->get('minifier.' . $asset_type);
    return \is_string($id) && $id !== '' ? $id : self::DEFAULT;
  }

  /**
   * The ID of the plugin that minifies an asset type.
   *
   * The configured plugin when it exists, supports the asset type and is
   * available, else the default.
   *
   * @param string $asset_type
   *   The asset type: 'css' or 'js'.
   */
  public function getActivePluginId(string $asset_type): string {
    $id = $this->getConfiguredPluginId($asset_type);
    if ($id === self::DEFAULT) {
      return $id;
    }
    $reason = match (TRUE) {
      !$this->hasDefinition($id) => 'does not exist',
      !$this->supports($id, $asset_type) => 'cannot minify ' . $asset_type,
      !$this->createMinifier($id)->isAvailable() => 'is not available here',
      default => NULL,
    };
    if ($reason === NULL) {
      return $id;
    }
    $this->logger->warning('The configured @type minifier "@id" @reason; using "@default" instead.', [
      '@type' => $asset_type,
      '@id' => $id,
      '@reason' => $reason,
      '@default' => self::DEFAULT,
    ]);
    return self::DEFAULT;
  }

  /**
   * The marker value for an asset type, NULL when core minifies.
   *
   * NULL as well when the configured plugin cannot be used, so core's output
   * never lands under a minifier's aggregate name.
   *
   * @param string $asset_type
   *   The asset type: 'css' or 'js'.
   */
  public function marker(string $asset_type): ?string {
    $id = $this->getActivePluginId($asset_type);
    if ($id === self::DEFAULT) {
      return NULL;
    }
    $fingerprint = $this->createMinifier($id)->fingerprint();
    return $id . ($fingerprint === '' ? '' : ':' . $fingerprint);
  }

  /**
   * The plugin a marker names, NULL when it cannot minify the asset type.
   *
   * The marker, not the current configuration, decides: the asset list that
   * carries it may have been cached before a configuration change, and the
   * output must match the aggregate URL.
   *
   * @param mixed $marker
   *   The value of the MARKER key of an asset.
   * @param string $asset_type
   *   The asset type: 'css' or 'js'.
   */
  public function fromMarker(mixed $marker, string $asset_type): ?MinifierInterface {
    if (!\is_string($marker) || $marker === '') {
      return NULL;
    }
    $id = explode(':', $marker, 2)[0];
    if ($id === self::DEFAULT || !$this->hasDefinition($id) || !$this->supports($id, $asset_type)) {
      return NULL;
    }
    $minifier = $this->createMinifier($id);
    return $minifier->isAvailable() ? $minifier : NULL;
  }

  /**
   * Whether a plugin declares an asset type.
   *
   * @param string $id
   *   The plugin ID.
   * @param string $asset_type
   *   The asset type: 'css' or 'js'.
   */
  public function supports(string $id, string $asset_type): bool {
    $definition = $this->getDefinition($id, FALSE);
    $types = \is_array($definition) ? ($definition['asset_types'] ?? []) : [];
    return \is_array($types) && \in_array($asset_type, $types, TRUE);
  }

  /**
   * The definitions of the plugins that minify an asset type.
   *
   * @param string $asset_type
   *   The asset type: 'css' or 'js'.
   *
   * @return array<string, array<mixed>>
   *   The definitions, keyed by plugin ID.
   */
  public function getDefinitionsForAssetType(string $asset_type): array {
    $definitions = [];
    foreach (array_keys($this->getDefinitions()) as $id) {
      if ($this->supports((string) $id, $asset_type)) {
        $definition = $this->getDefinition($id);
        \assert(\is_array($definition));
        $definitions[(string) $id] = $definition;
      }
    }
    return $definitions;
  }

  /**
   * Creates a minifier with its configuration.
   *
   * @param string $id
   *   The plugin ID.
   */
  public function createMinifier(string $id): MinifierInterface {
    $minifier = $this->createInstance($id);
    \assert($minifier instanceof MinifierInterface);
    return $minifier;
  }

}

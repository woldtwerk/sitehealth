<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\IslandRenderer;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\sdc_islands\Attribute\IslandRenderer;

/**
 * Discovers IslandRenderer plugins, sorted by weight.
 *
 * There is no selection to configure: each component picks the renderer of
 * its source file (ComponentSource). Render elements a renderer module builds
 * without island() name theirs (e.g. #framework of an astro_island).
 *
 * @see \Drupal\sdc_islands\Attribute\IslandRenderer
 * @see \Drupal\sdc_islands\IslandRenderer\IslandRendererInterface
 * @see plugin_api
 */
class IslandRendererPluginManager extends DefaultPluginManager {

  /**
   * Constructs the manager.
   *
   * @param \Traversable<string, list<string>|string> $namespaces
   *   The namespaces to search for plugins.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler, for the alter hook.
   * @param \Drupal\Core\Extension\ExtensionPathResolver $extensionPathResolver
   *   Resolves the directory of the module that provides a renderer.
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
    private readonly ExtensionPathResolver $extensionPathResolver,
  ) {
    parent::__construct(
      'Plugin/IslandRenderer',
      $namespaces,
      $module_handler,
      IslandRendererInterface::class,
      IslandRenderer::class,
    );
    $this->alterInfo('sdc_islands_island_renderer_info');
    $this->setCacheBackend($cache_backend, 'sdc_islands_island_renderer_plugins');
  }

  /**
   * {@inheritdoc}
   *
   * Sorted by weight, then ID: the order ComponentSource tries extensions in
   * must not depend on the order of class files on disk.
   *
   * @return array<string, array<string, mixed>>
   *   The definitions.
   */
  protected function findDefinitions(): array {
    /** @var array<string, array<string, mixed>> $definitions */
    $definitions = parent::findDefinitions();
    $key = static fn (array $definition): array => [
      is_numeric($definition['weight'] ?? NULL) ? (int) $definition['weight'] : 0,
      \is_string($definition['id'] ?? NULL) ? $definition['id'] : '',
    ];
    uasort($definitions, static fn (array $a, array $b): int => $key($a) <=> $key($b));
    return $definitions;
  }

  /**
   * Creates a renderer.
   *
   * @param string $id
   *   The plugin ID.
   */
  public function createRenderer(string $id): IslandRendererInterface {
    $renderer = $this->createInstance($id);
    \assert($renderer instanceof IslandRendererInterface);
    return $renderer;
  }

  /**
   * The keys a server render needs to load this renderer, NULL if unknown.
   *
   * @param string $id
   *   The plugin ID.
   *
   * @return array{renderer: string, ssr_module: string}|null
   *   The renderer ID and the server module as a path relative to the Drupal
   *   root with a leading slash, the way the runtime resolves module URLs.
   */
  public function ssrPayload(string $id): ?array {
    $definition = $this->getDefinition($id, FALSE);
    if (!\is_array($definition)
      || !\is_string($definition['ssr_module'] ?? NULL)
      || !\is_string($definition['provider'] ?? NULL)
    ) {
      return NULL;
    }
    $module = $this->extensionPathResolver->getPath('module', $definition['provider']);
    return [
      'renderer' => $id,
      'ssr_module' => '/' . $module . '/' . ltrim($definition['ssr_module'], '/'),
    ];
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\ClientDirective;

use Drupal\Component\Plugin\Discovery\DiscoveryInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\Core\Plugin\Discovery\YamlDiscovery;

/**
 * Discovers client directives from MODULE.client_directives.yml files.
 *
 * Data-only plugins, like layouts in *.layouts.yml: a directive is a name and
 * what it means for rendering, so there is no class to instantiate. Callers
 * read the definitions.
 *
 * Definition keys: id, label, description, defers_hydration (bool) and
 * server_render (bool). The browser libraries a directive needs belong to the
 * island renderer (IslandRendererInterface::libraries()).
 *
 * @see sdc_islands.client_directives.yml
 * @see \Drupal\sdc_islands\Component\ClientDirective
 */
class ClientDirectivePluginManager extends DefaultPluginManager {

  /**
   * {@inheritdoc}
   *
   * @var array<string, mixed>
   */
  protected $defaults = [
    'id' => '',
    'label' => '',
    'description' => '',
    'defers_hydration' => FALSE,
    'server_render' => TRUE,
  ];

  /**
   * Constructs the manager.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler: the directories to search and the alter hook.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   */
  public function __construct(ModuleHandlerInterface $module_handler, CacheBackendInterface $cache_backend) {
    $this->moduleHandler = $module_handler;
    $this->alterInfo('sdc_islands_client_directive_info');
    $this->setCacheBackend($cache_backend, 'sdc_islands_client_directive_plugins');
  }

  /**
   * {@inheritdoc}
   */
  protected function getDiscovery(): DiscoveryInterface {
    if (!$this->discovery instanceof YamlDiscovery) {
      $discovery = new YamlDiscovery('client_directives', $this->moduleHandler->getModuleDirectories());
      $discovery->addTranslatableProperty('label');
      $discovery->addTranslatableProperty('description');
      $this->discovery = $discovery;
    }
    return $this->discovery;
  }

  /**
   * A directive's definition, NULL for an unknown ID or NULL.
   *
   * @param string|null $id
   *   The directive ID.
   *
   * @return array<mixed>|null
   *   The definition.
   */
  public function directive(?string $id): ?array {
    $definition = $id === NULL ? NULL : $this->getDefinition($id, FALSE);
    return \is_array($definition) ? $definition : NULL;
  }

}

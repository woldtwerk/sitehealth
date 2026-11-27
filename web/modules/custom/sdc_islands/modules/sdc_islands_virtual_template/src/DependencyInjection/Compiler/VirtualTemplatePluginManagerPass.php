<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_virtual_template\DependencyInjection\Compiler;

use Drupal\canvas\Plugin\ComponentPluginManager;
use Drupal\sdc_islands_virtual_template\Theme\CanvasVirtualTemplateComponentPluginManager;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Keeps the virtual template names when Canvas swaps the SDC manager's class.
 *
 * SdcIslandsVirtualTemplateServiceProvider::alter() picks the class, but
 * Canvas sets its own class on plugin.manager.sdc in its alter(), and the
 * order of alter() calls follows module order. When Canvas ran last, its bare
 * class is set here; this pass runs after every alter() and replaces it with
 * the subclass that keeps Canvas' behaviour (JSON schema references).
 *
 * @see \Drupal\sdc_islands_virtual_template\SdcIslandsVirtualTemplateServiceProvider
 */
final class VirtualTemplatePluginManagerPass implements CompilerPassInterface {

  /**
   * {@inheritdoc}
   */
  public function process(ContainerBuilder $container): void {
    if (!$container->hasDefinition('plugin.manager.sdc')) {
      return;
    }
    $definition = $container->getDefinition('plugin.manager.sdc');
    if ($definition->getClass() === ComponentPluginManager::class) {
      $definition->setClass(CanvasVirtualTemplateComponentPluginManager::class);
    }
  }

}

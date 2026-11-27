<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_virtual_template;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\canvas\Plugin\ComponentPluginManager as CanvasComponentPluginManager;
use Drupal\sdc_islands_virtual_template\DependencyInjection\Compiler\VirtualTemplatePluginManagerPass;
use Drupal\sdc_islands_virtual_template\Theme\CanvasVirtualTemplateComponentPluginManager;
use Drupal\sdc_islands_virtual_template\Theme\VirtualTemplateComponentPluginManager;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Lets core's SDC plugin manager name virtual templates.
 *
 * Only the class of plugin.manager.sdc changes, plus one argument: the
 * virtual template source, appended to core's arguments. Everything else
 * about the service stays core's (or Canvas').
 */
final class SdcIslandsVirtualTemplateServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    $container->addCompilerPass(
      new VirtualTemplatePluginManagerPass(),
      PassConfig::TYPE_BEFORE_OPTIMIZATION,
      -100,
    );
  }

  /**
   * {@inheritdoc}
   *
   * Canvas replaces the class too, and whether its alter() runs before or
   * after this one depends on module order: a Canvas class set already gets
   * the Canvas subclass here, and VirtualTemplatePluginManagerPass handles
   * the other order.
   */
  public function alter(ContainerBuilder $container): void {
    if (!$container->hasDefinition('plugin.manager.sdc')) {
      return;
    }
    $definition = $container->getDefinition('plugin.manager.sdc');
    $class = $definition->getClass();
    $definition->setClass(
      \is_string($class) && is_a($class, CanvasComponentPluginManager::class, TRUE)
        ? CanvasVirtualTemplateComponentPluginManager::class
        : VirtualTemplateComponentPluginManager::class,
    );
    // After core's ten arguments, see VirtualTemplateDefinitionTrait.
    $definition->setArgument(10, new Reference('sdc_islands_virtual_template.virtual_twig'));
  }

}

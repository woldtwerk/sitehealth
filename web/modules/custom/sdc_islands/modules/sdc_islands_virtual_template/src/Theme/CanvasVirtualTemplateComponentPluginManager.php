<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_virtual_template\Theme;

use Drupal\canvas\Plugin\ComponentPluginManager;

/**
 * Adds virtual template names on Canvas sites.
 *
 * Canvas replaces the class of plugin.manager.sdc with its own subclass, which
 * resolves JSON schema references. Subclassing that class keeps that behaviour
 * and adds the virtual template names on top.
 *
 * @see \Drupal\sdc_islands_virtual_template\Theme\VirtualTemplateDefinitionTrait
 *
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass (Canvas swaps the SDC manager class, so virtual templates must subclass Canvas' manager.)
 */
final class CanvasVirtualTemplateComponentPluginManager extends ComponentPluginManager {

  use VirtualTemplateDefinitionTrait;

}

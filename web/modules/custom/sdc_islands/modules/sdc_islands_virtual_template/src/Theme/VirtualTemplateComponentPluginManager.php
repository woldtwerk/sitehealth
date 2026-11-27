<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_virtual_template\Theme;

use Drupal\Core\Theme\ComponentPluginManager;

/**
 * Adds virtual template names to core's component plugin manager.
 *
 * @see \Drupal\sdc_islands_virtual_template\Theme\VirtualTemplateDefinitionTrait
 */
final class VirtualTemplateComponentPluginManager extends ComponentPluginManager {

  use VirtualTemplateDefinitionTrait;

}

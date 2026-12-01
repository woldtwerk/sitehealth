<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Component;

/**
 * Reads a component's thirdPartySettings.sdc_islands from component.yml.
 *
 * The one reader of the keys this module and its renderers define there:
 * client (ClientDirective), tag (Lit) and title (IslandRendererBase).
 */
final class IslandSettings {

  /**
   * The sdc_islands settings of a component plugin definition.
   *
   * @param mixed $definition
   *   The component plugin definition.
   *
   * @return array<mixed>
   *   The settings, empty when the component has none.
   */
  public static function fromDefinition(mixed $definition): array {
    $third_party = \is_array($definition) && \is_array($definition['thirdPartySettings'] ?? NULL)
      ? $definition['thirdPartySettings']
      : [];
    return \is_array($third_party['sdc_islands'] ?? NULL) ? $third_party['sdc_islands'] : [];
  }

}

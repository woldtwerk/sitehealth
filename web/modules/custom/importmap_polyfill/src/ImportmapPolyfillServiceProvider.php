<?php

declare(strict_types=1);

namespace Drupal\importmap_polyfill;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;

/**
 * Removes the polyfill's map output when core provides the import map API.
 *
 * Core then emits the map itself; a second one would be ignored by browsers.
 * ImportMapResolver::getImportMap() reads core's map in that case.
 */
final class ImportmapPolyfillServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if (ImportMapResolver::coreProvidesImportMap()) {
      $container->removeDefinition('importmap_polyfill.html_response.attachments_processor');
    }
  }

}

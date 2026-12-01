<?php

declare(strict_types=1);

namespace Drupal\sdc_islands;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;

/**
 * Provides the JSON:API base path parameter.
 */
final class SdcIslandsServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   *
   * Copies jsonapi.base_path into sdc_islands.jsonapi_base_path, so
   * DataFetcher gets it injected whether or not JSON:API is installed.
   */
  public function alter(ContainerBuilder $container): void {
    $base_path = $container->hasParameter('jsonapi.base_path') ? $container->getParameter('jsonapi.base_path') : NULL;
    $container->setParameter(
      'sdc_islands.jsonapi_base_path',
      \is_string($base_path) && $base_path !== '' ? $base_path : '/jsonapi'
    );
  }

}

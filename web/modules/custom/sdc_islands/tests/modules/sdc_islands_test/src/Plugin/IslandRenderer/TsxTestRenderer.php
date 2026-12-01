<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_test\Plugin\IslandRenderer;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\Component;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\Attribute\IslandRenderer;
use Drupal\sdc_islands\IslandRenderer\IslandRendererBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A renderer for NAME.tsx with the default weight, listed before "test".
 *
 * @see \Drupal\sdc_islands_test\Hook\TestHooks::islandRendererInfoAlter()
 */
#[IslandRenderer(
  id: 'test_tsx',
  label: new TranslatableMarkup('Test TSX'),
  extensions: ['tsx'],
  ssr_module: 'ssr/renderers/test_tsx.mjs',
)]
final class TsxTestRenderer extends IslandRendererBase {

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function build(
    Component $component,
    string $source,
    array $props,
    array $slots,
    ?string $directive,
    CacheableMetadata $cacheability,
  ): array {
    return [];
  }

}

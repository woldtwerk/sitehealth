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
 * A renderer for sources of asset_pipeline_test_compiler's "test_compiler".
 *
 * Shares "tsx" with test_tsx and is weighted before it, like Solid and
 * Preact: NAME.tsx is only its source when the compiler claims it (by the
 * nearest tsconfig's jsxImportSource), NAME.testc.tsx always.
 */
#[IslandRenderer(
  id: 'test_compiled',
  label: new TranslatableMarkup('Test compiled'),
  extensions: ['testc.tsx', 'tsx'],
  ssr_module: 'ssr/renderers/test_compiled.mjs',
  weight: -5,
  compiler: 'test_compiler',
)]
final class CompiledTestRenderer extends IslandRendererBase {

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

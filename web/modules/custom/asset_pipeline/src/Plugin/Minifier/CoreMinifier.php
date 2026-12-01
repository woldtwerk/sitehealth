<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Plugin\Minifier;

use Drupal\asset_pipeline\Attribute\Minifier;
use Drupal\asset_pipeline\Minifier\MinifierBase;
use Drupal\asset_pipeline\Minifier\MinifierException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Leaves minification to Drupal core's optimizers (the default).
 *
 * Assets of this plugin carry no marker (MinifierPluginManager::marker()), so
 * the optimizer decorators hand them to core's CssOptimizer or JsOptimizer
 * (Peast) unchanged. minify() is therefore never called on a page; it throws,
 * which the optimizers answer with core's output as well.
 */
#[Minifier(
  id: 'core',
  label: new TranslatableMarkup('Drupal core'),
  asset_types: ['css', 'js'],
  description: new TranslatableMarkup("Drupal core's own minification."),
)]
final class CoreMinifier extends MinifierBase {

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
  public function isAvailable(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function minify(string $data, string $type, string $path): string {
    throw new MinifierException(
      "Drupal core minifies in its own optimizer; assets selected for "
      . "'core' are never passed to a minifier plugin."
    );
  }

}

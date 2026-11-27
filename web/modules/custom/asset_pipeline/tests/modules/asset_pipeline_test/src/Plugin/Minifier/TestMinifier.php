<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline_test\Plugin\Minifier;

use Drupal\asset_pipeline\Attribute\Minifier;
use Drupal\asset_pipeline\Minifier\MinifierBase;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A CSS-only minifier that is available while state says so.
 */
#[Minifier(
  id: 'test_css',
  label: new TranslatableMarkup('Test CSS'),
  asset_types: ['css'],
)]
final class TestMinifier extends MinifierBase {

  /**
   * The state key of the availability flag.
   */
  public const AVAILABLE = 'asset_pipeline_test.minifier_available';

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\State\StateInterface $state
   *   Holds the availability flag.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly StateInterface $state,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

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
    $state = $container->get('state');
    \assert($state instanceof StateInterface);
    return new static($configuration, $plugin_id, $plugin_definition, $state);
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return (bool) $this->state->get(self::AVAILABLE, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function fingerprint(): string {
    return 'f00d';
  }

  /**
   * {@inheritdoc}
   */
  public function minify(string $data, string $type, string $path): string {
    return trim($data);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_test\Plugin\SsrTransport;

use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\Attribute\SsrTransport;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface;
use Drupal\sdc_islands\SsrTransport\SsrTransportBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A transport that is available while state says so; renders nothing.
 */
#[SsrTransport(
  id: 'test',
  label: new TranslatableMarkup('Test'),
)]
final class TestTransport extends SsrTransportBase {

  /**
   * The state key of the availability flag.
   */
  public const AVAILABLE = 'sdc_islands_test.transport_available';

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
  public function getRequirements(SsrRuntimeInterface $runtime): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function render(array $payload, SsrRuntimeInterface $runtime): ?array {
    return NULL;
  }

}

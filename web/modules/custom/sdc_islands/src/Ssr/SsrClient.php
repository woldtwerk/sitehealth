<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\sdc_islands\SsrRuntime\SsrRuntimePluginManager;
use Drupal\sdc_islands\SsrTransport\SsrTransportPluginManager;

/**
 * Renders through the active SSR transport in the active runtime.
 *
 * Which transport and runtime run is configuration (sdc_islands.ssr), resolved
 * by the plugin managers on each call; nothing is kept between calls, so a
 * configuration change applies to the next render, also in a long-running
 * worker. The payload cache decorates this service, so only renders that
 * reach the runtime spend from the page's SSR budget.
 */
final class SsrClient implements SsrClientInterface {

  public function __construct(
    private readonly SsrTransportPluginManager $transports,
    private readonly SsrRuntimePluginManager $runtimes,
    private readonly SsrBudget $budget,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function render(array $payload): ?array {
    if ($this->budget->isExhausted()) {
      return NULL;
    }
    $started = microtime(TRUE);
    try {
      return $this->transports->getActiveTransport()->render($payload, $this->runtimes->getActiveRuntime());
    }
    finally {
      $this->budget->spend(microtime(TRUE) - $started);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function isEnabled(): bool {
    return $this->transports->getActiveTransport()->isEnabled($this->runtimes->getActiveRuntime());
  }

}

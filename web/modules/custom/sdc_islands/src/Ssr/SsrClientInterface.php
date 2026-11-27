<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

/**
 * Renders one component in the configured JS SSR runtime.
 *
 * Callers depend on this interface: the service sdc_islands.ssr_client picks
 * the active SsrTransport and SsrRuntime plugins and is decorated by the
 * payload cache.
 */
interface SsrClientInterface {

  /**
   * Renders a component.
   *
   * @param array<string, mixed> $payload
   *   The payload, see SsrTransportInterface::render().
   *
   * @return array{html: string, requests?: array<int, array{url: string, method: string, accept: string|null}>, fallback?: array<mixed>, head?: list<array{tag: string, attributes: array<string, string>, content: string}>}|null
   *   NULL when SSR is unavailable or failed.
   *
   * @see \Drupal\sdc_islands\SsrTransport\SsrTransportInterface::render()
   */
  public function render(array $payload): ?array;

  /**
   * Whether server rendering is switched on at all.
   *
   * FALSE when the configuration switches it off (e.g. no sidecar endpoint),
   * so a NULL from render() is the intended client-only rendering and not a
   * failure that needs SsrFallback's cacheability.
   */
  public function isEnabled(): bool;

}

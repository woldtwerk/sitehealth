<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Render\BubbleableMetadata;

/**
 * The cacheability of an island whose server render failed.
 *
 * A failed render falls back to client-only markup. Cached like a successful
 * one, a moment of runtime downtime would leave the page without server markup
 * until the next cache rebuild. So the fallback
 * - carries the cache tag TAG, which CircuitBreaker invalidates once the
 *   runtime answers again;
 * - expires after MAX_AGE seconds in the render cache and Dynamic Page Cache,
 *   which also covers failures the breaker never sees (a component that
 *   timed out once);
 * - is page-cached only until its max-age: the page cache ignores max-age, so
 *   SsrFallbackExpiry sets the Expires header of every response carrying TAG
 *   (also when the island came from the render cache) to the max-age, and
 *   keeps a max-age of 0 out of the page cache.
 *
 * The tag also marks markup rendered after a failed prefetch (see
 * DataFetcher), which is just as transient.
 *
 * The one place callers ask, so the island types cannot drift apart.
 */
final class SsrFallback {

  /**
   * The cache tag of output rendered with the client-only fallback.
   */
  public const TAG = 'sdc_islands_ssr_fallback';

  /**
   * Seconds the fallback may be cached before server rendering is retried.
   */
  public const MAX_AGE = 60;

  public function __construct(
    private readonly SsrClientInterface $ssrClient,
  ) {}

  /**
   * Applies the fallback cacheability when an attempted render failed.
   *
   * Nothing happens for a result, nor when server rendering is switched off
   * by configuration: then client-only is the intended output and caches
   * like any other.
   *
   * @param array<mixed> $element
   *   The render array of the island.
   * @param array<mixed>|null $result
   *   What SsrClientInterface::render() returned.
   */
  public function apply(array &$element, ?array $result): void {
    if ($result !== NULL || !$this->ssrClient->isEnabled()) {
      return;
    }
    $metadata = BubbleableMetadata::createFromRenderArray($element);
    self::markTransient($metadata);
    $metadata->applyTo($element);
  }

  /**
   * Marks cacheability as transient: tagged and short-lived.
   *
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   The cacheability to refine.
   */
  public static function markTransient(RefinableCacheableDependencyInterface $cacheability): void {
    $cacheability->addCacheTags([self::TAG]);
    $cacheability->mergeCacheMaxAge(self::MAX_AGE);
  }

}

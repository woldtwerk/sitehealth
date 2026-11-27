<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Site\Settings;

/**
 * Caches SSR results by payload, independently of the transport.
 *
 * Decorates sdc_islands.ssr_client. The transport decides how a component is
 * rendered; whether an identical payload needs rendering again at all is the
 * same question for every transport, so it lives in this decorator instead of
 * inside each transport plugin. Failed renders (a SsrResult::failure() or NULL)
 * are passed through and not cached: the runtime may be down for a moment, and
 * the next island should try again rather than pin an empty result.
 *
 * The key is a hash of the whole payload: renderer, module URL, export, props,
 * rendered slots, import map (vendored package versions live in its URLs and
 * change the output without changing the module URL), renderer data (such
 * as canvasData) and the replay toggle. Only the first round is cached, i.e.
 * payloads without "responses": later rounds carry the bodies of
 * DataFetcher's sub-requests, which were answered for the current user and
 * must not be kept at rest, and their result is cached anyway in the render
 * cache of the island. Round 0
 * holds what the placement passed (props, rendered slots), which the render
 * cache of the page keeps as well.
 *
 * Entries live in their own bin and expire, so the bin cannot grow without
 * bound when props change: $settings['sdc_islands_ssr_payload_cache_ttl']
 * (seconds, default one hour).
 */
final class PayloadCache implements SsrClientInterface {

  private const DEFAULT_TTL = 3600;

  public function __construct(
    private readonly SsrClientInterface $inner,
    private readonly CacheBackendInterface $cache,
    private readonly Settings $settings,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function render(array $payload): ?array {
    if (isset($payload['responses'])) {
      return $this->inner->render($payload);
    }
    $cid = 'payload:' . hash('xxh128', serialize($payload));
    $cached = $this->cache->get($cid);
    if ($cached && ($result = SsrResult::fromData($cached->data)) !== NULL) {
      return $result;
    }

    $result = $this->inner->render($payload);
    // Neither an outage (NULL) nor a failure of the component is cached: the
    // runtime may be back by the next island, and a fixed component must not
    // stay failed for the TTL. A failure is cached by IslandSsr like a render.
    if ($result === NULL || SsrResult::isFailure($result)) {
      return $result;
    }
    $ttl = $this->settings->get('sdc_islands_ssr_payload_cache_ttl', self::DEFAULT_TTL);
    $ttl = is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : self::DEFAULT_TTL;
    $this->cache->set($cid, $result, $this->time->getRequestTime() + $ttl, ['sdc_islands_ssr']);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function isEnabled(): bool {
    return $this->inner->isEnabled();
  }

}

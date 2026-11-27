<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\PageCache;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\sdc_islands\Ssr\SsrFallback;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps responses with a client-only SSR fallback out of the page cache.
 *
 * The page cache ignores max-age, so a page with a fallback island would be
 * kept until a cache rebuild. Every such page carries the island's cache tag,
 * also when the island came from the render cache, so this policy denies it.
 * Dynamic Page Cache is not affected: it honours the fallback's max-age.
 *
 * @see \Drupal\sdc_islands\Ssr\SsrFallback
 */
final class DenySsrFallback implements ResponsePolicyInterface {

  /**
   * {@inheritdoc}
   */
  public function check(Response $response, Request $request): ?string {
    if ($response instanceof CacheableResponseInterface
      && \in_array(SsrFallback::TAG, $response->getCacheableMetadata()->getCacheTags(), TRUE)) {
      return self::DENY;
    }
    return NULL;
  }

}

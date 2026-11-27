<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\PageCache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\sdc_islands\Ssr\SsrFallback;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Makes a page with a transient SSR fallback expire with its max-age.
 *
 * The page cache ignores max-age, so an anonymous visitor would get a page
 * with a client-only fallback island until something invalidates it. Denying
 * such pages the page cache altogether kept pages with a briefly failed
 * island out of it for as long as the runtime was down. Instead, only pages
 * carrying SsrFallback::TAG change, also when the island came from the render
 * cache. A max-age of 0 keeps the page out of the page cache (kill switch,
 * like Drupal does for a server error); otherwise Expires is set to the
 * max-age from now, which the page cache uses, and a public Cache-Control
 * max-age is lowered to it, which other caches use. CircuitBreaker still
 * invalidates SsrFallback::TAG when the runtime answers again, which clears
 * those entries early.
 *
 * It runs after FinishResponseSubscriber, which sets those headers, and
 * HtmlResponseSubscriber, whose placeholders add to the page's cacheability.
 * The page cache stores a response only after every subscriber has run.
 *
 * @see \Drupal\sdc_islands\Ssr\SsrFallback
 * @see \Drupal\Core\EventSubscriber\FinishResponseSubscriber
 */
final class SsrFallbackExpiry implements EventSubscriberInterface {

  /**
   * The priority it runs at, after Drupal's subscribers at 0.
   */
  public const PRIORITY = -50;

  /**
   * The Expires date Drupal gives a response that must not be cached.
   *
   * @see \Drupal\Core\EventSubscriber\FinishResponseSubscriber::setExpiresNoCache()
   */
  private const EXPIRED = 'Sun, 19 Nov 1978 05:00:00 GMT';

  public function __construct(
    private readonly KillSwitch $killSwitch,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse', self::PRIORITY]];
  }

  /**
   * Sets how long caches keep a page with a transient SSR fallback.
   *
   * @param \Symfony\Component\HttpKernel\Event\ResponseEvent $event
   *   The response event.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$event->isMainRequest() || !$response instanceof CacheableResponseInterface) {
      return;
    }
    $cacheability = $response->getCacheableMetadata();
    $max_age = $cacheability->getCacheMaxAge();
    if ($max_age === Cache::PERMANENT || !\in_array(SsrFallback::TAG, $cacheability->getCacheTags(), TRUE)) {
      return;
    }

    if ($max_age === 0) {
      $this->killSwitch->trigger();
      $response->headers->set('Cache-Control', 'must-revalidate, no-cache, private');
      $response->headers->set('Expires', self::EXPIRED);
      return;
    }

    $expires = \DateTimeImmutable::createFromFormat('U', (string) ($this->time->getRequestTime() + $max_age));
    \assert($expires instanceof \DateTimeImmutable);
    $response->setExpires($expires);
    if ($response->headers->hasCacheControlDirective('public')) {
      foreach (['max-age', 's-maxage'] as $directive) {
        $current = $response->headers->getCacheControlDirective($directive);
        if ($current !== NULL && (int) $current > $max_age) {
          $response->headers->addCacheControlDirective($directive, (string) $max_age);
        }
      }
    }
  }

}

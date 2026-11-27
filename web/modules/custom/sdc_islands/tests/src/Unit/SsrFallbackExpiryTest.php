<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\PageCache\SsrFallbackExpiry;
use Drupal\sdc_islands\Ssr\SsrFallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests how long caches keep a page with a transient SSR fallback.
 *
 * Bug this catches: the page cache (which ignores max-age) keeping a page
 * with a briefly failed island until a cache rebuild, or keeping every such
 * page out of the cache while the runtime is down, or touching other pages.
 */
#[CoversClass(SsrFallbackExpiry::class)]
#[Group('sdc_islands')]
final class SsrFallbackExpiryTest extends UnitTestCase {

  /**
   * Expires follows the max-age; 0 kills the page cache; others are left.
   */
  public function testExpiry(): void {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1_000_000);

    // A tagged max-age of 60: Expires and the public max-age follow it.
    $kill_switch = $this->createMock(KillSwitch::class);
    $kill_switch->expects($this->never())->method('trigger');
    $response = $this->response([SsrFallback::TAG], 60);
    $response->headers->set('Cache-Control', 'max-age=3600, public');
    $this->dispatch($response, $kill_switch, $time);
    $this->assertSame(1_000_060, $response->getExpires()?->getTimestamp());
    $this->assertSame('60', $response->headers->getCacheControlDirective('max-age'));

    // A tagged max-age of 0: out of the page cache.
    $kill_switch = $this->createMock(KillSwitch::class);
    $kill_switch->expects($this->once())->method('trigger');
    $response = $this->response([SsrFallback::TAG], 0);
    $this->dispatch($response, $kill_switch, $time);
    $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));

    // An untagged response, and a tagged one without max-age, stay as they are.
    $kill_switch = $this->createMock(KillSwitch::class);
    $kill_switch->expects($this->never())->method('trigger');
    foreach ([[[], 60], [[SsrFallback::TAG], -1]] as [$tags, $max_age]) {
      $response = $this->response($tags, $max_age);
      $response->headers->set('Cache-Control', 'max-age=3600, public');
      $this->dispatch($response, $kill_switch, $time);
      $this->assertNull($response->getExpires());
      $this->assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
    }
  }

  /**
   * A cacheable response with the given tags and max-age.
   *
   * @param list<string> $tags
   *   The cache tags.
   * @param int $max_age
   *   The max-age.
   */
  private function response(array $tags, int $max_age): HtmlResponse {
    $response = new HtmlResponse('<p>x</p>');
    $response->addCacheableDependency((new CacheableMetadata())->setCacheTags($tags)->setCacheMaxAge($max_age));
    return $response;
  }

  /**
   * Runs the subscriber for a main request.
   */
  private function dispatch(Response $response, KillSwitch $kill_switch, TimeInterface $time): void {
    $kernel = $this->createMock(HttpKernelInterface::class);
    $event = new ResponseEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, $response);
    (new SsrFallbackExpiry($kill_switch, $time))->onResponse($event);
  }

}

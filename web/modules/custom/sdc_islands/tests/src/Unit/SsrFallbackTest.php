<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\PageCache\DenySsrFallback;
use Drupal\sdc_islands\Ssr\SsrClientInterface;
use Drupal\sdc_islands\Ssr\SsrFallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the cacheability of an island whose server render failed.
 *
 * Catches a failed render being cached like a successful one: without the
 * tag and max-age the render cache and Dynamic Page Cache keep the client-only
 * island until a cache rebuild, and without the policy the page cache (which
 * ignores max-age) does. And the opposite: successful renders or a site with
 * SSR switched off losing their page cache.
 *
 * @see \Drupal\sdc_islands\Ssr\SsrFallback
 * @see \Drupal\sdc_islands\PageCache\DenySsrFallback
 */
#[CoversClass(SsrFallback::class)]
#[CoversClass(DenySsrFallback::class)]
#[Group('sdc_islands')]
final class SsrFallbackTest extends UnitTestCase {

  /**
   * Only an attempted, failed render gets the tag, max-age and no page cache.
   */
  public function testOnlyFailedRenderBubblesFallbackCacheability(): void {
    $request = new Request();
    $policy = new DenySsrFallback();

    // Failed: the tag and max-age bubble to the render cache and Dynamic Page
    // Cache, and the page cache denies the response that carries them.
    $element = ['#cache' => ['tags' => ['node:1'], 'max-age' => -1]];
    $this->fallback(TRUE)->apply($element, NULL);
    $this->assertSame(['node:1', SsrFallback::TAG], $element['#cache']['tags']);
    $this->assertSame(SsrFallback::MAX_AGE, $element['#cache']['max-age']);
    $this->assertSame(ResponsePolicyInterface::DENY, $policy->check($this->response($element), $request));

    // Successful, and switched off by configuration: unchanged and cacheable.
    foreach ([[TRUE, ['html' => '<p>ok</p>']], [FALSE, NULL]] as [$enabled, $result]) {
      $element = ['#cache' => ['tags' => ['node:1'], 'max-age' => -1]];
      $this->fallback($enabled)->apply($element, $result);
      $this->assertSame(['tags' => ['node:1'], 'max-age' => -1], $element['#cache']);
      $this->assertNull($policy->check($this->response($element), $request));
    }
  }

  /**
   * Builds the service with a client that is switched on or off.
   */
  private function fallback(bool $enabled): SsrFallback {
    $client = $this->createMock(SsrClientInterface::class);
    $client->method('isEnabled')->willReturn($enabled);
    return new SsrFallback($client);
  }

  /**
   * A page response carrying the cacheability of a rendered element.
   *
   * @param array<mixed> $element
   *   The rendered element.
   */
  private function response(array $element): CacheableResponse {
    return (new CacheableResponse())->addCacheableDependency(CacheableMetadata::createFromRenderArray($element));
  }

}

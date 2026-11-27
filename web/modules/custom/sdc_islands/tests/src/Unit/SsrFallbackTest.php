<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\Ssr\SsrClientInterface;
use Drupal\sdc_islands\Ssr\SsrFallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the cacheability of an island whose server render failed.
 *
 * Catches a failed render being cached like a successful one: without the
 * tag and max-age the render cache and Dynamic Page Cache keep the client-only
 * island until a cache rebuild. And the opposite: successful renders or a site
 * with SSR switched off getting a short lifetime.
 *
 * @see \Drupal\sdc_islands\Ssr\SsrFallback
 */
#[CoversClass(SsrFallback::class)]
#[Group('sdc_islands')]
final class SsrFallbackTest extends UnitTestCase {

  /**
   * Only an attempted, failed render gets the tag and max-age.
   */
  public function testOnlyFailedRenderBubblesFallbackCacheability(): void {
    // Failed: the tag and max-age bubble to the render cache and Dynamic Page
    // Cache.
    $element = ['#cache' => ['tags' => ['node:1'], 'max-age' => -1]];
    $this->fallback(TRUE)->apply($element, NULL);
    $this->assertSame(['node:1', SsrFallback::TAG], $element['#cache']['tags']);
    $this->assertSame(SsrFallback::MAX_AGE, $element['#cache']['max-age']);

    // Successful, and switched off by configuration: unchanged and cacheable.
    foreach ([[TRUE, ['html' => '<p>ok</p>']], [FALSE, NULL]] as [$enabled, $result]) {
      $element = ['#cache' => ['tags' => ['node:1'], 'max-age' => -1]];
      $this->fallback($enabled)->apply($element, $result);
      $this->assertSame(['tags' => ['node:1'], 'max-age' => -1], $element['#cache']);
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

}

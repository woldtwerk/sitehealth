<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\Ssr\CircuitBreaker;
use Drupal\sdc_islands\Ssr\SsrFallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the SSR circuit breaker shared across requests.
 *
 * Catches: a down runtime costing a timeout on every request (never opens),
 * a recovered runtime never being tried again (no half-open), every request
 * probing at once after the TTL, and pages that keep their client-only
 * fallback after recovery (tag not invalidated, or invalidated on every
 * healthy render).
 *
 * @see \Drupal\sdc_islands\Ssr\CircuitBreaker
 */
#[CoversClass(CircuitBreaker::class)]
#[Group('sdc_islands')]
final class CircuitBreakerTest extends UnitTestCase {

  /**
   * Opens after N failing requests, half-opens after the TTL, then closes.
   */
  public function testLifecycle(): void {
    $now = 1000.0;
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentMicroTime')->willReturnCallback(static function () use (&$now): float {
      return $now;
    });
    $invalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $invalidator->expects($this->once())->method('invalidateTags')->with([SsrFallback::TAG]);
    // One storage, two breakers: two PHP workers sharing the state.
    $storage = new KeyValueMemoryFactory();
    $config = $this->getConfigFactoryStub(['sdc_islands.ssr' => ['breaker_ttl' => 30]]);
    $worker = new CircuitBreaker($storage, $invalidator, $config, $time, $this->createMock(LoggerInterface::class));
    $other = new CircuitBreaker($storage, $invalidator, $config, $time, $this->createMock(LoggerInterface::class));
    $key = 'sidecar:node';

    for ($request = 1; $request <= CircuitBreaker::FAILURE_THRESHOLD; $request++) {
      $this->newRequest($worker);
      $this->assertFalse($worker->isOpen($key), "Request $request tries the target.");
      $worker->recordFailure($key);
      // The rest of the request skips it; a second failure is the same one.
      $this->assertTrue($worker->isOpen($key));
      $worker->recordFailure($key);
    }

    // Open for every request, also in another worker.
    $now += 29;
    $this->newRequest($worker);
    $this->newRequest($other);
    $this->assertTrue($worker->isOpen($key));
    $this->assertTrue($other->isOpen($key));

    // Half-open: one request probes, a concurrent one keeps skipping. The
    // probe renders all of its islands.
    $now += 2;
    $this->newRequest($worker);
    $this->newRequest($other);
    $this->assertFalse($worker->isOpen($key));
    $this->assertTrue($other->isOpen($key));
    $this->assertFalse($worker->isOpen($key));

    // A failed probe keeps it open for another TTL.
    $worker->recordFailure($key);
    $now += 29;
    $this->newRequest($worker);
    $this->assertTrue($worker->isOpen($key));

    // A healthy probe closes it and invalidates the fallback tag once, also
    // when more islands of the page answer.
    $now += 2;
    $this->newRequest($worker);
    $this->assertFalse($worker->isOpen($key));
    $worker->recordSuccess($key);
    $worker->recordSuccess($key);
    $this->newRequest($other);
    $this->assertFalse($other->isOpen($key));
    $other->recordSuccess($key);
  }

  /**
   * Starts a main request for a breaker, as the kernel does.
   */
  private function newRequest(CircuitBreaker $breaker): void {
    $breaker->onRequest(new RequestEvent(
      $this->createMock(HttpKernelInterface::class),
      new Request(),
      HttpKernelInterface::MAIN_REQUEST
    ));
  }

}

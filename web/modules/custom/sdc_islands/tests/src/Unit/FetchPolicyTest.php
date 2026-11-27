<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\sdc_islands\Ssr\FetchPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the plain fetch() prefetch policy.
 *
 * Every case here would otherwise be a security or availability bug: a
 * component (which an editor writes) could make Drupal fetch a foreign host,
 * an administrative page or the page being rendered, or log the visitor out.
 *
 * @see \Drupal\sdc_islands\Ssr\FetchPolicy
 */
#[CoversClass(FetchPolicy::class)]
#[Group('sdc_islands')]
final class FetchPolicyTest extends UnitTestCase {

  /**
   * Requests the policy must refuse.
   *
   * @return array<string, array{0: array<string, string>, 1: string}>
   *   Request and the reason it is refused.
   */
  public static function refusedRequests(): array {
    return [
      'foreign host' => [
        ['url' => 'https://evil.example/system/menu/main/linkset', 'method' => 'GET'],
        'same-origin only',
      ],
      'foreign host with port' => [
        ['url' => 'https://example.com:8443/system/menu/main/linkset', 'method' => 'GET'],
        'host and port must match',
      ],
      'protocol-relative URL' => [
        ['url' => '//evil.example/system/menu/main/linkset', 'method' => 'GET'],
        'protocol-relative is not root-relative',
      ],
      'POST' => [
        ['url' => '/system/menu/main/linkset', 'method' => 'POST'],
        'only GET and HEAD are replayable',
      ],
      'prefix miss' => [
        ['url' => '/node/1', 'method' => 'GET'],
        'the path is not below an allowed prefix',
      ],
      'path traversal' => [
        ['url' => '/system/menu/../../admin/config', 'method' => 'GET'],
        'dot segments are rejected',
      ],
      'encoded path traversal' => [
        ['url' => '/system/menu/%2e%2e/%2e%2e/admin/config', 'method' => 'GET'],
        'encoded dot segments are decoded first',
      ],
      'current page' => [
        ['url' => '/demos/data-fetching', 'method' => 'GET'],
        'the page being rendered must not fetch itself',
      ],
      'admin' => [
        ['url' => '/admin/config', 'method' => 'GET'],
        'administrative routes are never prefetched',
      ],
      'logout' => [
        ['url' => '/user/logout', 'method' => 'GET'],
        'logging the visitor out is never a prefetch',
      ],
      'core assets' => [
        ['url' => '/core/misc/drupal.js', 'method' => 'GET'],
        'core routes are never prefetched',
      ],
      'reserved prefix' => [
        ['url' => '/_/status', 'method' => 'GET'],
        'Drupal reserves the underscore prefix',
      ],
      'not a URL' => [
        ['url' => 'data:text/plain,hello', 'method' => 'GET'],
        'only http(s) and root-relative URLs are reported',
      ],
    ];
  }

  /**
   * Refused requests.
   *
   * @param array<string, string> $request
   *   The reported request.
   * @param string $reason
   *   Why the request must be refused.
   */
  #[DataProvider('refusedRequests')]
  public function testRefused(array $request, string $reason): void {
    $this->assertFalse($this->policy()->allows($request), $reason);
  }

  /**
   * Allowed JSON:API and menu requests, absolute or root-relative.
   */
  public function testAllowedRequests(): void {
    $policy = $this->policy();
    foreach ([
      '/jsonapi/node/page',
      'https://example.com/jsonapi/node/page?sort=title',
      '/system/menu/main/linkset',
      'https://example.com/system/menu/footer/linkset',
      '/jsonapi/node/page#fragment',
      '/system/menu/main/linkset?foo=bar',
    ] as $url) {
      $this->assertTrue($policy->allows(['url' => $url, 'method' => 'GET']), "Allowed: $url");
    }
    // HEAD is replayable too; the response body is simply empty.
    $this->assertTrue($policy->allows(['url' => '/system/menu/main/linkset', 'method' => 'HEAD']));
  }

  /**
   * A request below a configured prefix that is also a rejected route.
   */
  public function testRejectedRouteWinsOverPrefix(): void {
    $policy = new FetchPolicy(
      'example.com',
      '/',
      '/demos/data-fetching',
      ['/admin/', '/jsonapi/', '/system/menu/'],
    );
    $this->assertFalse($policy->allows(['url' => '/admin/config', 'method' => 'GET']));
  }

  /**
   * Disabling ssr_fetch_replay refuses everything, even a JSON:API request.
   */
  public function testReplayDisabled(): void {
    $policy = new FetchPolicy(
      'example.com',
      '/',
      '/demos/data-fetching',
      ['/jsonapi/', '/system/menu/'],
      FALSE,
    );
    $this->assertFalse($policy->allows(['url' => '/jsonapi/node/page', 'method' => 'GET']));
    $this->assertFalse($policy->allows(['url' => '/system/menu/main/linkset', 'method' => 'GET']));
  }

  /**
   * Prefixes and the current page are relative to the base path.
   */
  public function testBasePath(): void {
    $policy = new FetchPolicy(
      'example.com',
      '/subsite/',
      '/subsite/demos/data-fetching',
      ['/system/menu/'],
    );
    $this->assertTrue($policy->allows(['url' => '/subsite/system/menu/main/linkset', 'method' => 'GET']));
    $this->assertFalse($policy->allows(['url' => '/system/menu/main/linkset', 'method' => 'GET']));
    $this->assertFalse($policy->allows(['url' => '/subsite/demos/data-fetching', 'method' => 'GET']));
  }

  /**
   * Builds the policy under test.
   *
   * The site is at the document root and the island is on the data fetching
   * demo page, i.e. exactly the deployment in the README.
   */
  private function policy(): FetchPolicy {
    return new FetchPolicy(
      'example.com',
      '/',
      '/demos/data-fetching',
      ['/jsonapi/', '/system/menu/'],
    );
  }

}

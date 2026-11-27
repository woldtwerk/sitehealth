<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\Ssr\DataFetcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\Route;

/**
 * Tests which sub-requests SSR prefetching makes, and how.
 *
 * A route that renders islands itself (sdc_islands_defer's fragment route)
 * would start another render when prefetched, and FetchPolicy cannot see
 * routes: with a permissive prefix it allows the path. A render inside a
 * prefetched response must not prefetch again. And the sub-request must not
 * inherit headers of the page request that change its answer (htmx, ETag).
 *
 * @see \Drupal\sdc_islands\Ssr\DataFetcher
 */
#[CoversClass(DataFetcher::class)]
#[Group('sdc_islands')]
final class DataFetcherTest extends UnitTestCase {

  /**
   * Refuses opted-out routes and nested prefetches, and sends clean requests.
   */
  public function testRouteOptOut(): void {
    require_once $this->root . '/core/includes/common.inc';
    $GLOBALS['base_path'] = '/';
    // The menu response adds the "user" cache context, which is validated.
    $contexts = $this->createMock(CacheContextsManager::class);
    $contexts->method('assertValidTokens')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $contexts);
    \Drupal::setContainer($container);

    $requestStack = new RequestStack();
    $page = Request::create('https://example.com/page', server: [
      'HTTP_HX_REQUEST' => 'true',
      'HTTP_IF_NONE_MATCH' => '"etag"',
      'HTTP_ACCEPT' => 'text/html',
    ]);
    $requestStack->push($page);

    $router = $this->createMock(RequestMatcherInterface::class);
    $router->method('matchRequest')->willReturnCallback(static fn (Request $request): array => [
      RouteObjectInterface::ROUTE_OBJECT => new Route($request->getPathInfo(), options: str_starts_with($request->getPathInfo(), '/fragment/')
        ? [DataFetcher::NO_SSR_FETCH_OPTION => TRUE]
        : []),
    ]);

    $kernel = $this->createMock(HttpKernelInterface::class);
    $kernel->expects($this->once())
      ->method('handle')
      ->with($this->callback(static fn (Request $request): bool => $request->getPathInfo() === '/system/menu/main'
        && $request->getHttpHost() === 'example.com'
        && !$request->headers->has('HX-Request')
        && !$request->headers->has('If-None-Match')
        && $request->headers->get('Accept') === '*/*'))
      ->willReturnCallback(static function (Request $request) use ($requestStack): Response {
        // A render inside the prefetched response reports a request too; it
        // is refused without another sub-request (the kernel runs once).
        $requestStack->push($request);
        return new Response('menu');
      });

    $fetcher = new DataFetcher(
      $kernel,
      $requestStack,
      $this->createMock(LoggerInterface::class),
      $this->getConfigFactoryStub(['sdc_islands.ssr' => ['fetch_replay' => TRUE, 'fetch_prefixes' => ['/']]]),
      'jsonapi',
      $router,
    );
    $responses = $fetcher->fetch([
      ['url' => '/fragment/abc.def', 'method' => 'GET'],
      ['url' => '/system/menu/main', 'method' => 'GET'],
    ], new CacheableMetadata());

    $this->assertSame(403, $responses['/fragment/abc.def']['status']);
    $this->assertSame('menu', $responses['/system/menu/main']['body']);

    // The sub-request is now the current request, as during its rendering.
    $nested = $fetcher->fetch([['url' => '/system/menu/footer', 'method' => 'GET']], new CacheableMetadata());
    $this->assertSame(403, $nested['/system/menu/footer']['status']);
  }

}

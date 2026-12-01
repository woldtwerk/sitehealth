<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\Route;

/**
 * Answers the requests a server render asked for, as the current user.
 *
 * The SSR runtime never fetches: it has no session and would see what an
 * anonymous visitor sees. Instead it reports the URLs its components
 * requested, e.g. JSON:API calls and plain fetch() calls that a renderer's
 * server module replays (see sdc_islands_preact). Drupal answers them with
 * internal sub-requests in the current session, so entity access, field
 * access, menu access and query access apply exactly as for the same request
 * from the browser. The responses' cacheability (tags such as node:1, contexts
 * such as user.permissions) is bubbled into the island, so cached pages vary
 * correctly. Every response that is not JSON:API also varies by "user",
 * because a custom prefix may build per-user output without declaring it; only
 * core's menu linkset endpoint is exempt, as it declares the access
 * cacheability of every link itself.
 *
 * A failed or server-error (5xx) prefetch is transient: the island is marked
 * with SsrFallback::markTransient(), so what was rendered from it is cached
 * only briefly. A failed prefetch is answered with a 500 entry, so later
 * render rounds do not request it again. A response of unknown cacheability
 * also gets the mark, because the page cache ignores max-age 0.
 *
 * Plain fetch() has no client library that could constrain it, so FetchPolicy
 * decides what may be prefetched: same-origin GET/HEAD below the configured
 * path prefixes, never administrative routes, and never a route that sets the
 * option NO_SSR_FETCH_OPTION (one that renders islands itself, where a
 * prefetch would start another render).
 *
 * A sub-request is built from scratch, not cloned from the page request: it
 * carries the session and cookies (the same access as the browser would
 * have), the server keys that identify host, scheme, client and script (for
 * routing, the base path and trusted proxies) and an explicit Accept header.
 * Everything else the browser sent for the page (HX-* headers, conditional
 * headers such as If-None-Match, Content-*) is left out, because it described
 * the page request and would change what the sub-request answers. A request
 * that is itself an SSR prefetch never prefetches again: an island rendered
 * inside a prefetched response renders without data instead of starting a
 * chain of sub-requests.
 */
final class DataFetcher {

  private const MAX_REQUESTS = 20;

  /**
   * Upper bound for one prefetched body.
   *
   * A component that requests a large page must not hold the bytes twice
   * (sub-response and render payload) and stream them into every cached page.
   */
  private const MAX_BODY_BYTES = 512 * 1024;

  /**
   * Default prefixes when the setting is missing.
   */
  private const DEFAULT_PREFIXES = ['/jsonapi/', '/system/menu/'];

  /**
   * The route option that keeps a route out of SSR prefetching.
   */
  public const NO_SSR_FETCH_OPTION = '_sdc_islands_no_ssr_fetch';

  /**
   * The route of core's menu linkset endpoint (/system/menu/{menu}/linkset).
   */
  private const MENU_LINKSET_ROUTE = 'system.menu.linkset';

  /**
   * The request attribute that marks a sub-request made by this class.
   */
  private const PREFETCH_ATTRIBUTE = '_sdc_islands_ssr_prefetch';

  /**
   * The server keys a sub-request takes over from the page request.
   *
   * Host, port and scheme (also as a trusted proxy reports them), the client
   * address (trusted-proxy checks, flood control) and the script, from which
   * Symfony derives the base path of a subdirectory install. Request::create()
   * fills in defaults for the rest.
   */
  private const SERVER_KEYS = [
    'HTTP_HOST',
    'SERVER_NAME',
    'SERVER_PORT',
    'SERVER_ADDR',
    'SERVER_PROTOCOL',
    'HTTPS',
    'REMOTE_ADDR',
    'SCRIPT_NAME',
    'SCRIPT_FILENAME',
    'PHP_SELF',
    'DOCUMENT_ROOT',
    'HTTP_X_FORWARDED_FOR',
    'HTTP_X_FORWARDED_HOST',
    'HTTP_X_FORWARDED_PORT',
    'HTTP_X_FORWARDED_PROTO',
    'HTTP_FORWARDED',
  ];

  public function __construct(
    private readonly HttpKernelInterface $httpKernel,
    private readonly RequestStack $requestStack,
    private readonly LoggerInterface $logger,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly string $jsonApiBasePath,
    private readonly RequestMatcherInterface $router,
  ) {}

  /**
   * Fetches the reported requests as sub-requests.
   *
   * @param array<int, array{url?: mixed, method?: mixed, accept?: mixed}> $requests
   *   Requests reported by the SSR runtime.
   * @param \Drupal\Core\Cache\RefinableCacheableDependencyInterface $cacheability
   *   Collects the sub-responses' cacheability for the island.
   *
   * @return array<string, array{status: int, contentType: string, body: string}>
   *   Responses keyed by the URL exactly as requested. Refused requests
   *   get a 403 and failed ones a 500 text entry, so the next render round
   *   does not request them again.
   */
  public function fetch(array $requests, RefinableCacheableDependencyInterface $cacheability): array {
    $current = $this->requestStack->getCurrentRequest();
    if ($current === NULL) {
      return [];
    }
    if ($current->attributes->get(self::PREFETCH_ATTRIBUTE) === TRUE) {
      // Rendering inside a prefetched response: answer every request as
      // refused, so the render loop stops and the island renders without data.
      $refused = [];
      foreach ($requests as $request) {
        if (\is_array($request) && \is_string($request['url'] ?? NULL)) {
          $refused[$request['url']] = ['status' => 403, 'contentType' => 'text/plain', 'body' => ''];
        }
      }
      return $refused;
    }
    $config = $this->configFactory->get('sdc_islands.ssr');
    $replay_setting = $config->get('fetch_replay');
    $replay = $replay_setting === NULL ? TRUE : (bool) $replay_setting;
    $prefixes = $config->get('fetch_prefixes');
    if (!\is_array($prefixes)) {
      $prefixes = self::DEFAULT_PREFIXES;
    }
    // fetch_replay: FALSE keeps the historical contract: only JSON:API
    // requests are answered, and every other plain fetch() waits for the
    // browser.
    $policy = new FetchPolicy(
      $current->getHttpHost(),
      $this->basePath(),
      $current->getPathInfo(),
      array_values(array_filter($prefixes, \is_string(...))),
      $replay,
    );
    $jsonapi_prefix = $this->jsonApiPrefix();
    $server = array_intersect_key($current->server->all(), array_flip(self::SERVER_KEYS));
    $cookies = $current->cookies->all();

    $responses = [];
    $seen = [];
    foreach ($requests as $request) {
      $url = \is_array($request) && \is_string($request['url'] ?? NULL) ? $request['url'] : NULL;
      if ($url === NULL || isset($seen[$url])) {
        continue;
      }
      // The cap counts distinct URLs, not report entries: both the JSON:API
      // client and the plain-fetch replayer can report the same URL.
      if (\count($seen) >= self::MAX_REQUESTS) {
        break;
      }
      $seen[$url] = TRUE;
      $reported = [
        'url' => $url,
        'method' => \is_string($request['method'] ?? NULL) ? $request['method'] : 'GET',
        'accept' => \is_string($request['accept'] ?? NULL) ? $request['accept'] : NULL,
      ];
      $target = $this->localPath($url, $current);
      $is_jsonapi = $target !== NULL && str_starts_with(parse_url($target, PHP_URL_PATH) ?: '', $jsonapi_prefix);
      $allowed = $replay ? $policy->allows($reported) : $is_jsonapi;
      if ($target === NULL || !$allowed) {
        $this->logger->warning(
          'SSR prefetch refused for @url: not allowed by the current SSR prefetch policy.',
          ['@url' => $url]
        );
        $responses[$url] = ['status' => 403, 'contentType' => 'text/plain', 'body' => ''];
        continue;
      }

      // With replay off, every allowed request is JSON:API and was always a
      // GET; keep that identical instead of forwarding methods the old path
      // never saw.
      $method = $replay ? strtoupper($reported['method']) : 'GET';
      $sub = Request::create($target, $method, [], $cookies, [], $server);
      $sub->attributes->set(self::PREFETCH_ATTRIBUTE, TRUE);
      if ($this->isOptedOut($sub)) {
        $this->logger->warning('SSR prefetch refused for @url: its route opts out of SSR prefetching.', ['@url' => $url]);
        $responses[$url] = ['status' => 403, 'contentType' => 'text/plain', 'body' => ''];
        continue;
      }
      $sub->headers->set('Accept', $this->accept($reported['accept'], $is_jsonapi, $replay));
      if ($current->hasSession()) {
        $sub->setSession($current->getSession());
      }
      try {
        $response = $this->httpKernel->handle($sub, HttpKernelInterface::SUB_REQUEST);
      }
      catch (\Throwable $e) {
        $this->logger->error('SSR prefetch of @url failed: @message', ['@url' => $url, '@message' => $e->getMessage()]);
        // Answer as a server error, so the next render round does not request
        // the URL again, and keep what is rendered from it short-lived.
        $responses[$url] = ['status' => 500, 'contentType' => 'text/plain', 'body' => ''];
        SsrFallback::markTransient($cacheability);
        continue;
      }
      if ($response instanceof CacheableResponseInterface) {
        $cacheability->addCacheableDependency($response->getCacheableMetadata());
      }
      else {
        // Unknown cacheability: never cache what was rendered from it. The
        // page cache ignores max-age, so the tag lets SsrFallbackExpiry keep
        // the page out of it.
        $cacheability->mergeCacheMaxAge(0);
        SsrFallback::markTransient($cacheability);
      }
      if ($response->getStatusCode() >= 500) {
        // A server error is transient: do not cache the page for long.
        SsrFallback::markTransient($cacheability);
      }
      if (!$is_jsonapi && $sub->attributes->get(RouteObjectInterface::ROUTE_NAME) !== self::MENU_LINKSET_ROUTE) {
        // Menus and other pages are built for the current user: which links
        // and entities are visible depends on the roles (and their
        // permissions), not just on the entity's own access metadata. Without
        // this context a menu rendered for an editor could be cached and
        // served to anonymous visitors. Anonymous users all have uid 0, so
        // they still share one page-cache entry. Core's menu linkset
        // endpoint is exempt: it adds the access result cacheability of every
        // link and of the menu, so the response already varies correctly and
        // "user" would only render the menu once per logged-in user.
        $cacheability->addCacheContexts(['user']);
      }
      if ($response->getStatusCode() >= 400) {
        $this->logger->warning('SSR prefetch of @url answered @status: @body', [
          '@url' => $url,
          '@status' => $response->getStatusCode(),
          '@body' => mb_substr((string) $response->getContent(), 0, 300),
        ]);
      }
      $body = (string) $response->getContent();
      if (\strlen($body) > self::MAX_BODY_BYTES) {
        $this->logger->warning('SSR prefetch of @url returned @size bytes; truncated to the @max byte cap.', [
          '@url' => $url,
          '@size' => \strlen($body),
          '@max' => self::MAX_BODY_BYTES,
        ]);
        $body = substr($body, 0, self::MAX_BODY_BYTES);
      }
      $responses[$url] = [
        'status' => $response->getStatusCode(),
        'contentType' => (string) $response->headers->get(
          'Content-Type',
          $is_jsonapi ? 'application/vnd.api+json' : 'text/plain'
        ),
        'body' => $body,
      ];
    }
    return $responses;
  }

  /**
   * The Accept header to send for a reported request.
   *
   * A component's own Accept header wins, because a plain fetch() may ask for
   * a specific representation (for example text/plain or a vendor type).
   * The browser's default "*\/*" is not a preference: forwarding it would let
   * core content-negotiate HTML where the component expects JSON:API, so it
   * counts as "no Accept" and the endpoint's default applies. The header is
   * always set: Request::create() would otherwise send a browser's HTML
   * Accept header, which no fetch() call sends.
   *
   * @param string|null $reported
   *   The Accept header the runtime recorded, if any.
   * @param bool $is_jsonapi
   *   Whether the target is a JSON:API route.
   * @param bool $replay
   *   Whether plain fetch() replay is enabled.
   *
   * @return string
   *   The header value: JSON:API's media type for JSON:API, else what fetch()
   *   sends by default.
   */
  private function accept(?string $reported, bool $is_jsonapi, bool $replay): string {
    if ($replay && $reported !== NULL && $reported !== '' && !str_contains($reported, '*/*')) {
      return $reported;
    }
    return $is_jsonapi ? 'application/vnd.api+json' : '*/*';
  }

  /**
   * Whether the route of a sub-request sets NO_SSR_FETCH_OPTION.
   *
   * A path the router cannot match (no route, wrong method, a parameter that
   * does not convert) is left to the sub-request, which answers it with its
   * own 404 or 405. The router's enhancers throw more than the interface
   * declares, hence the broad catch.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The sub-request about to be handled.
   */
  private function isOptedOut(Request $request): bool {
    try {
      $route = $this->router->matchRequest($request)[RouteObjectInterface::ROUTE_OBJECT] ?? NULL;
    }
    catch (\Exception) {
      return FALSE;
    }
    return $route instanceof Route && $route->getOption(self::NO_SSR_FETCH_OPTION) === TRUE;
  }

  /**
   * The JSON:API base path prefix, including Drupal's base path.
   *
   * The container parameter sdc_islands.jsonapi_base_path mirrors
   * jsonapi.base_path, or "/jsonapi" without JSON:API (see
   * SdcIslandsServiceProvider).
   */
  private function jsonApiPrefix(): string {
    return $this->basePath() . trim($this->jsonApiBasePath, '/') . '/';
  }

  /**
   * Drupal's base path, "/" or "/subdir/".
   */
  private function basePath(): string {
    $base_path = base_path();
    return \is_string($base_path) ? $base_path : '/';
  }

  /**
   * Maps a URL to a path + query on this site, or NULL for foreign URLs.
   */
  private function localPath(string $url, Request $current): ?string {
    $parts = parse_url($url);
    if ($parts === FALSE || !isset($parts['path']) || str_contains($parts['path'], '..')) {
      return NULL;
    }
    if (isset($parts['host'])
      && strcasecmp(
        $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''),
        $current->getHttpHost()
      ) !== 0
    ) {
      return NULL;
    }
    if (!isset($parts['host']) && !str_starts_with($url, '/')) {
      return NULL;
    }
    return $parts['path'] . (isset($parts['query']) ? '?' . $parts['query'] : '');
  }

}

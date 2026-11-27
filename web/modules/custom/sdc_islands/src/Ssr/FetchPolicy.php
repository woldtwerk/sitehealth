<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

/**
 * Decides which requests a server render may ask Drupal to prefetch.
 *
 * Plain fetch() in component code is replayed during SSR: the runtime reports
 * the URL it wanted, DataFetcher answers it as an internal sub-request in the
 * visitor's session, and the runtime renders again with the data. That is
 * powerful, so the decision is deliberately a pure function of the current
 * request and configuration: no container, no services, and therefore
 * unit-testable without bootstrapping Drupal.
 *
 * The allow-list is conservative: same-origin GET/HEAD only, paths below one
 * of the configured prefixes, and never Drupal's administrative, asset or
 * session routes. A component can still fetch anything else in the browser;
 * it just does not get it into the server HTML. Routes that render islands
 * themselves opt out with the route option _sdc_islands_no_ssr_fetch, which
 * DataFetcher checks, because only a route match can tell.
 */
final class FetchPolicy {

  /**
   * Route prefixes that must never be prefetched.
   *
   * /admin/ and /core/ are administrative and asset routes; /_ is Drupal's
   * reserved prefix (status, batch, update, ...).
   */
  private const REJECTED_PREFIXES = ['/admin/', '/core/', '/_'];

  /**
   * Exact paths that must never be prefetched.
   *
   * /user/logout destroys the session (a GET with a CSRF token), and the
   * prefix-less admin/core paths are the same rule for the bare route.
   */
  private const REJECTED_PATHS = ['/admin', '/core', '/user/logout'];

  /**
   * Constructs the policy for one request.
   *
   * @param string $host
   *   The current request's host with its port, as Request::getHttpHost()
   *   returns it. Absolute request URLs must carry exactly this host + port.
   * @param string $basePath
   *   Drupal's base path ("/" or "/subdir/"), so prefixes stay independent of
   *   where the site is installed.
   * @param string $pagePath
   *   The current page's path below the base path. Fetching it again would
   *   render the island recursively and never terminate.
   * @param string[] $prefixes
   *   The allowed path prefixes (sdc_islands.ssr:fetch_prefixes).
   * @param bool $enabled
   *   FALSE when ssr_fetch_replay is off: nothing is prefetched, and
   *   DataFetcher falls back to the JSON:API-only behaviour of earlier
   *   versions.
   */
  public function __construct(
    private readonly string $host,
    private readonly string $basePath,
    private readonly string $pagePath,
    private readonly array $prefixes,
    private readonly bool $enabled = TRUE,
  ) {}

  /**
   * Whether this request may be prefetched.
   *
   * @param array{url?: mixed, method?: mixed, accept?: mixed} $request
   *   A request reported by the SSR runtime.
   *
   * @return bool
   *   TRUE when Drupal may answer it as a sub-request.
   */
  public function allows(array $request): bool {
    if (!$this->enabled) {
      return FALSE;
    }
    $method = strtoupper(\is_string($request['method'] ?? NULL) ? $request['method'] : 'GET');
    if (!\in_array($method, ['GET', 'HEAD'], TRUE)) {
      return FALSE;
    }
    $url = \is_string($request['url'] ?? NULL) ? $request['url'] : '';
    if ($url === '' || str_contains($url, '\\')) {
      return FALSE;
    }

    $parts = parse_url($url);
    if ($parts === FALSE || !isset($parts['path'])) {
      return FALSE;
    }
    // URL userinfo (https://user:pass@host/) has no place in a component
    // request, and parse_url() would silently hide it in the host check.
    if (isset($parts['user']) || isset($parts['pass'])) {
      return FALSE;
    }
    if (isset($parts['scheme'])) {
      if (!\in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE)) {
        return FALSE;
      }
      $host = $parts['host'] ?? '';
      if ($host === '') {
        return FALSE;
      }
      $host .= isset($parts['port']) ? ':' . $parts['port'] : '';
      if (strcasecmp($host, $this->host) !== 0) {
        return FALSE;
      }
    }
    elseif (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
      // Only root-relative URLs are accepted without a scheme; "//host/path"
      // is protocol-relative and points somewhere else.
      return FALSE;
    }

    // Decode before inspecting: "%2e%2e" is ".." once the browser or Symfony
    // normalizes it, and path traversal must not slip through encoded.
    $path = rawurldecode($parts['path']);
    if (str_contains($path, '..')) {
      return FALSE;
    }
    $relative = $this->relativePath($path);
    if ($relative === NULL || $relative === '') {
      return FALSE;
    }
    // Recursion: fetching the page being rendered starts another render of
    // this same island.
    if (rtrim($relative, '/') === rtrim($this->pagePath, '/')) {
      return FALSE;
    }
    foreach (self::REJECTED_PREFIXES as $prefix) {
      if (str_starts_with($relative, $prefix)) {
        return FALSE;
      }
    }
    if (\in_array(rtrim($relative, '/'), self::REJECTED_PATHS, TRUE)) {
      return FALSE;
    }
    foreach ($this->prefixes as $prefix) {
      if (!\is_string($prefix) || $prefix === '') {
        continue;
      }
      if (str_starts_with($relative, '/' . ltrim($prefix, '/'))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Strips the base path from a request path.
   *
   * @param string $path
   *   The decoded path of the requested URL.
   *
   * @return string|null
   *   The path below the base path, starting with "/", or NULL when the URL is
   *   not on this install (for example a subdirectory site's URL without the
   *   subdirectory).
   */
  private function relativePath(string $path): ?string {
    $base = rtrim($this->basePath, '/');
    if ($base === '') {
      return $path;
    }
    if ($path === $base) {
      return '/';
    }
    return str_starts_with($path, $base . '/') ? substr($path, \strlen($base)) : NULL;
  }

}

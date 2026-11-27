<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\EventSubscriber;

use Drupal\Core\Routing\AdminContext;
use Drupal\sitehealth_ui\Hook\ProjectHooks;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Matcher\RequestMatcherInterface;
use Symfony\Component\Routing\Route;

/**
 * Turns a redirect to an htmx request into an htmx navigation.
 *
 * An XHR follows a 302 silently: htmx would swap the page behind it, but the
 * browser URL stays and a destination without the main-content-only parameter
 * comes back as a full page. So a redirect for a request with the `HX-Request`
 * header becomes a 200 response with.
 *
 * - `HX-Location` {path, target #main, swap} when the destination is a page
 *   of the shell (app route or admin route of this site): htmx loads it like
 *   a boosted link, pushes the URL and needs no reload, or
 * - `HX-Redirect` otherwise (another site, /batch, the login page, a file):
 *   a normal browser navigation. Whether a form ends in a batch is decided by
 *   its submit handlers, so this cannot be known when the form is built.
 *
 * Status messages are in the session and show on the next page. Requests that
 * are not htmx requests, history restores and responses that are not redirects
 * are untouched. Runs after core's RedirectResponseSubscriber, so the target
 * is final (absolute, `destination` applied).
 */
final class HtmxRedirectSubscriber implements EventSubscriberInterface {

  /**
   * The event shell.ts listens to: the sidebar's project list is stale.
   */
  public const PROJECTS_CHANGED_EVENT = 'sitehealth:projects-changed';

  /**
   * Paths that never render in #main, whatever their route says.
   *
   * The same list as NO_BOOST_PATH in js/shell.ts: /batch is an admin route,
   * but its progress page needs its own page load.
   */
  private const NOT_SWAPPABLE = '#^(?:user/logout|batch(?:/|$)|update\.php|core/|cron/|system/(?:files|temporary)/'
    . '|sites/[^/]+/files/)|\.(?:pdf|zip|gz|tgz|tar|csv|xlsx?|docx?|pptx?|txt|json|xml|po|pot|png|jpe?g|gif|svg|webp'
    . '|ico|mp[34]|webm)$#i';

  public function __construct(
    private readonly RequestMatcherInterface $router,
    private readonly AdminContext $adminContext,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse', -10]];
  }

  /**
   * Converts the redirect.
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    $response = $event->getResponse();
    if (!$event->isMainRequest()
      || !$response instanceof RedirectResponse
      || !$request->headers->has('HX-Request')
      || $request->headers->get('HX-History-Restore-Request') === 'true') {
      return;
    }

    $headers = $response->headers;
    $converted = new Response('', Response::HTTP_OK);
    $converted->headers = $headers;
    $headers->remove('Location');
    // A cache must not hand this empty response to a client that is not htmx.
    $headers->set('Vary', 'HX-Request', FALSE);

    $path = $this->shellPath($request, $response->getTargetUrl());
    if ($path === NULL) {
      $headers->set('HX-Redirect', $response->getTargetUrl());
    }
    else {
      $headers->set('HX-Location', json_encode([
        'path' => $path,
        'target' => '#main',
        'swap' => 'innerHTML transition:true',
      ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
    if ($request->attributes->get(ProjectHooks::CHANGED_ATTRIBUTE) === TRUE) {
      $headers->set('HX-Trigger', self::PROJECTS_CHANGED_EVENT);
    }
    $event->setResponse($converted);
  }

  /**
   * Returns path and query of a destination that renders in the shell.
   *
   * @return string|null
   *   NULL for another host or a route outside the shell.
   */
  private function shellPath(Request $request, string $target): ?string {
    $parts = parse_url($target);
    if ($parts === FALSE || isset($parts['user']) || isset($parts['pass'])) {
      return NULL;
    }
    if (isset($parts['host']) && strtolower($parts['host']) !== strtolower($request->getHost())) {
      return NULL;
    }
    if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE)) {
      return NULL;
    }
    $path = $parts['path'] ?? '/';
    if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
      return NULL;
    }
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';

    // Is the destination a page of the shell? Match it like a request would be.
    $base = $request->getBasePath();
    $relative = $base !== '' && str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    if (preg_match(self::NOT_SWAPPABLE, ltrim($relative, '/')) === 1) {
      return NULL;
    }
    try {
      $match = $this->router->matchRequest(Request::create($relative . $query));
    }
    catch (\Exception) {
      // Not found, or a parameter that does not upcast (a deleted project):
      // let the browser load it and show the real error page.
      return NULL;
    }
    $route = $match['_route_object'] ?? NULL;
    if (!$route instanceof Route
      || (!$route->getOption('_sitehealth_ui_app') && !$this->adminContext->isAdminRoute($route))) {
      return NULL;
    }
    return $path . $query;
  }

}

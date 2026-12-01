<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\EventSubscriber;

use Drupal\Core\Session\AccountInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_ui\Live\SubscriberToken;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sets the Mercure subscriber cookie on the dashboard responses.
 *
 * The cookie is set on the response, never in the page: it must not become
 * part of a Dynamic Page Cache entry, so the subscriber runs after core's
 * DynamicPageCacheSubscriber, which stores the response at priority 7 in this
 * core version. It is only set for a successful dashboard request with a
 * project and only while the hub is configured.
 */
final class LiveCookieSubscriber implements EventSubscriberInterface {

  /**
   * The cookie the hub accepts; its value is the bare JWT.
   */
  public const COOKIE = '__Secure-mercure_access_token';

  /**
   * The routes that render a live dashboard.
   */
  private const ROUTES = ['sitehealth_ui.project', 'sitehealth_ui.dashboard'];

  public function __construct(
    private readonly SubscriberToken $tokens,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse', 0]];
  }

  /**
   * Adds the cookie to a successful dashboard response.
   */
  public function onResponse(ResponseEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    $request = $event->getRequest();
    $route = $request->attributes->get('_route');
    if (!is_string($route) || !in_array($route, self::ROUTES, TRUE)) {
      return;
    }
    $response = $event->getResponse();
    if (!$response->isSuccessful()) {
      return;
    }
    $project = $request->attributes->get('project');
    if (!$project instanceof Project) {
      return;
    }
    $token = $this->tokens->token($this->currentUser, (int) $project->id());
    if ($token === NULL) {
      return;
    }
    $response->headers->setCookie(new Cookie(
      self::COOKIE,
      $token['token'],
      $token['expires'],
      '/.well-known/mercure',
      NULL,
      TRUE,
      TRUE,
      FALSE,
      Cookie::SAMESITE_STRICT,
    ));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\EventSubscriber;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends logged-in users from the front page to the project list.
 *
 * Not system.site:page.front: setting that to /projects would turn "/" into
 * "access denied" for anonymous users, who now get the login form.
 */
final class FrontPageRedirectSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * Redirects "/" for authenticated users.
   */
  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest() || !$this->currentUser->isAuthenticated()) {
      return;
    }
    $request = $event->getRequest();
    if ($request->getPathInfo() === '/' && $request->isMethodCacheable()) {
      // 302: the target may change per user later.
      $event->setResponse(new RedirectResponse(Url::fromRoute('entity.sitehealth_project.collection')->toString(), 302));
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After authentication (300), so the current user is known.
    return [KernelEvents::REQUEST => ['onRequest', 100]];
  }

}

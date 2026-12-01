<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_ui\EventSubscriber\LiveCookieSubscriber;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the Mercure subscriber cookie of the dashboard.
 */
#[Group('sitehealth_ui')]
final class LiveCookieSubscriberTest extends LiveKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $account = User::load(1);
    $this->assertInstanceOf(UserInterface::class, $account);
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Both dashboard routes get the cookie with all its attributes.
   */
  public function testCookieOnBothRoutes(): void {
    $this->configureLive();
    $project = $this->createProject();
    foreach (['sitehealth_ui.project', 'sitehealth_ui.dashboard'] as $route) {
      $response = $this->respond($route, $project);
      $cookie = $this->cookie($response);
      $this->assertNotNull($cookie, $route);
      $this->assertSame('/.well-known/mercure', $cookie->getPath());
      $this->assertTrue($cookie->isSecure());
      $this->assertTrue($cookie->isHttpOnly());
      $this->assertSame('strict', $cookie->getSameSite());
      $this->assertGreaterThan(time() + 800, $cookie->getExpiresTime());
      $this->assertLessThanOrEqual(time() + 901, $cookie->getExpiresTime());
      $this->assertCount(3, explode('.', (string) $cookie->getValue()));
    }
  }

  /**
   * A dashboard served from Dynamic Page Cache gets the cookie too.
   */
  public function testCachedResponse(): void {
    $this->configureLive();
    $project = $this->createProject();
    $response = $this->respond('sitehealth_ui.dashboard', $project, 200, ['X-Drupal-Dynamic-Cache' => 'HIT']);
    $this->assertNotNull($this->cookie($response));
  }

  /**
   * Other routes, errors and a response without the project get no cookie.
   */
  public function testNoCookie(): void {
    $this->configureLive();
    $project = $this->createProject();
    $this->assertNull($this->cookie($this->respond('sitehealth_ui.pages', $project)));
    $this->assertNull($this->cookie($this->respond('sitehealth_ui.links', $project)));
    $this->assertNull($this->cookie($this->respond('sitehealth_ui.dashboard', $project, 403)));
    $this->assertNull($this->cookie($this->respond('sitehealth_ui.dashboard', NULL)));

    // Without the settings entry the dashboard stays as before.
    $this->setSetting('sitehealth_mercure', NULL);
    $this->assertNull($this->cookie($this->respond('sitehealth_ui.dashboard', $project)));
  }

  /**
   * Runs the subscriber and returns the response.
   *
   * @param array<string, string> $headers
   *   Response headers.
   */
  private function respond(string $route, ?Project $project, int $status = 200, array $headers = []): Response {
    $request = Request::create('/projects/1');
    $request->attributes->set('_route', $route);
    if ($project !== NULL) {
      $request->attributes->set('project', $project);
    }
    $response = new Response('', $status, $headers);
    $event = new ResponseEvent(
      $this->container->get('http_kernel'),
      $request,
      HttpKernelInterface::MAIN_REQUEST,
      $response,
    );
    $this->container->get('sitehealth_ui.live_cookie')->onResponse($event);
    return $event->getResponse();
  }

  /**
   * Returns the subscriber cookie of a response, if there is one.
   */
  private function cookie(Response $response): ?Cookie {
    foreach ($response->headers->getCookies() as $cookie) {
      if ($cookie->getName() === LiveCookieSubscriber::COOKIE) {
        return $cookie;
      }
    }
    return NULL;
  }

}

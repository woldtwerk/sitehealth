<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\KernelEvents;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\sdc_islands\Ssr\DataFetcher;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_ui\EventSubscriber\HtmxRedirectSubscriber;
use Drupal\sitehealth_ui\Hook\ProjectHooks;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the conversion of redirects for htmx requests.
 *
 * @group sitehealth_ui
 */
class HtmxRedirectSubscriberTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options', 'sitehealth_core', 'sitehealth_ui'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(DataFetcher::class)->setSynthetic(TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('sitehealth_project');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Runs the subscriber for a redirect and returns the response it leaves.
   *
   * @param array<string, string> $headers
   *   Request headers.
   * @param array<string, mixed> $attributes
   *   Request attributes.
   */
  private function respond(Response $response, array $headers = ['HX-Request' => 'true'], array $attributes = []): Response {
    $request = Request::create('/projects/add', 'POST');
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }
    $request->attributes->add($attributes);
    $event = new ResponseEvent(
      $this->container->get('http_kernel'),
      $request,
      HttpKernelInterface::MAIN_REQUEST,
      $response,
    );
    // The subscriber alone: the other response subscribers (core's redirect
    // check, authentication) need a full request.
    $subscriber = $this->container->get('sitehealth_ui.htmx_redirect');
    $this->assertInstanceOf(HtmxRedirectSubscriber::class, $subscriber);
    $subscriber->onResponse($event);
    return $event->getResponse();
  }

  /**
   * The subscriber listens to the response event, after core's redirect check.
   */
  public function testSubscribedEvent(): void {
    $this->assertSame(
      [KernelEvents::RESPONSE => ['onResponse', -10]],
      HtmxRedirectSubscriber::getSubscribedEvents(),
    );
  }

  /**
   * A redirect to a shell page becomes HX-Location: no 3xx, no Location.
   */
  public function testRedirectToShellPageBecomesLocation(): void {
    $project = Project::create(['name' => 'Alpha', 'base_url' => 'https://www.example.com']);
    $project->save();

    $redirect = new RedirectResponse('http://localhost/projects/' . $project->id() . '?foo=bar#x', 303);
    $redirect->headers->setCookie(new Cookie('SESS', 'value'));
    $response = $this->respond($redirect);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertFalse($response->headers->has('Location'));
    $this->assertFalse($response->headers->has('HX-Redirect'));
    $this->assertSame(
      ['path' => '/projects/' . $project->id() . '?foo=bar', 'target' => '#main', 'swap' => 'innerHTML transition:true'],
      json_decode((string) $response->headers->get('HX-Location'), TRUE),
    );
    $this->assertSame('', $response->getContent());
    // The session cookie of the response survives.
    $this->assertCount(1, $response->headers->getCookies());
    $this->assertContains('HX-Request', $response->getVary());
    $this->assertFalse($response->headers->has('HX-Trigger'));

    // The project list is a shell page too.
    $response = $this->respond(new RedirectResponse('http://localhost/projects'));
    $location = json_decode((string) $response->headers->get('HX-Location'), TRUE);
    $this->assertIsArray($location);
    $this->assertSame('/projects', $location['path']);
  }

  /**
   * Anything that is not a shell page is a normal browser navigation.
   *
   * @dataProvider hardRedirectProvider
   */
  public function testOtherDestinationsGetHxRedirect(string $target): void {
    $response = $this->respond(new RedirectResponse($target));
    $this->assertSame(200, $response->getStatusCode());
    $this->assertFalse($response->headers->has('Location'));
    $this->assertFalse($response->headers->has('HX-Location'));
    $this->assertSame($target, $response->headers->get('HX-Redirect'));
  }

  /**
   * Destinations that must not be swapped into #main.
   *
   * @return array<string, array{string}>
   *   The targets.
   */
  public static function hardRedirectProvider(): array {
    return [
      'batch' => ['http://localhost/batch?id=1&op=start'],
      'login page' => ['http://localhost/user/login'],
      'another site' => ['https://example.com/projects'],
      'a project that does not exist' => ['http://localhost/projects/999'],
      'unknown path' => ['http://localhost/nope'],
    ];
  }

  /**
   * A changed project list asks the shell to refresh its sidebar.
   */
  public function testProjectsChangedTrigger(): void {
    $response = $this->respond(
      new RedirectResponse('http://localhost/projects'),
      ['HX-Request' => 'true'],
      [ProjectHooks::CHANGED_ATTRIBUTE => TRUE],
    );
    $this->assertSame(HtmxRedirectSubscriber::PROJECTS_CHANGED_EVENT, $response->headers->get('HX-Trigger'));
  }

  /**
   * Requests that are not htmx, history restores and non-redirects: untouched.
   */
  public function testOtherResponsesAreUntouched(): void {
    $redirect = new RedirectResponse('http://localhost/projects', 302);
    $response = $this->respond($redirect, []);
    $this->assertSame($redirect, $response);
    $this->assertSame(302, $response->getStatusCode());
    $this->assertSame('http://localhost/projects', $response->headers->get('Location'));

    $redirect = new RedirectResponse('http://localhost/projects', 302);
    $restore = ['HX-Request' => 'true', 'HX-History-Restore-Request' => 'true'];
    $this->assertSame($redirect, $this->respond($redirect, $restore));

    $ok = new Response('form');
    $this->assertSame($ok, $this->respond($ok));
    $this->assertSame('form', $ok->getContent());
  }

}

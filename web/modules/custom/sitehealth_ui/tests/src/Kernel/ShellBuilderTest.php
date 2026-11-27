<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\sdc_islands\Ssr\DataFetcher;
use Drupal\sitehealth_ui\Navigation\MenuBuilder;
use Drupal\sitehealth_ui\Navigation\ShellBuilder;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the lazy builders of the shell.
 *
 * @group sitehealth_ui
 */
class ShellBuilderTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'sitehealth_ui'];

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
    $this->installConfig(['system', 'sitehealth_ui']);
    $this->container->get('router.builder')->rebuild();
    $this->container->get('plugin.manager.menu.link')->rebuild();
  }

  /**
   * Pushes a request for a route, optionally with the admin menu header.
   */
  private function request(string $route, bool $header = FALSE, ?string $project = NULL): void {
    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $route);
    $routeObject = $this->container->get('router.route_provider')->getRouteByName($route);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $routeObject);
    if ($project !== NULL) {
      $request->attributes->set('_raw_variables', new InputBag(['project' => $project]));
    }
    if ($header) {
      $request->headers->set(ShellBuilder::ADMIN_MENU_HEADER, '1');
    }
    $this->container->get('request_stack')->push($request);
  }

  /**
   * The builder, with a data fetcher that fails on any use.
   */
  private function builder(): ShellBuilder {
    // DataFetcher is final: an instance without its constructor throws when
    // used, which proves it is not.
    $fetcher = (new \ReflectionClass(DataFetcher::class))->newInstanceWithoutConstructor();
    return new ShellBuilder(
      $this->container->get('current_route_match'),
      $this->container->get('request_stack'),
      $this->container->get('current_user'),
      $this->container->get('config.factory'),
      $this->container->get(MenuBuilder::class),
      $this->container->get(ProjectProviderInterface::class),
      $this->container->get('router.admin_context'),
      $fetcher,
    );
  }

  /**
   * The admin menu is empty (and nothing is fetched) unless it is needed.
   */
  public function testAdminMenuIsSkipped(): void {
    $this->setUpCurrentUser([], ['access administration pages', 'administer site configuration']);

    // Not an admin route.
    $this->request('sitehealth_ui.projects');
    $this->assertSame([], $this->builder()->adminMenu());
    $this->container->get('request_stack')->pop();

    // An admin route, and the client already has the menu.
    $this->request('system.admin_config', TRUE);
    $this->assertSame([], $this->builder()->adminMenu());
  }

  /**
   * Without access to the admin area there is no menu to fetch.
   */
  public function testAdminMenuNeedsAccess(): void {
    $this->setUpCurrentUser();
    $this->request('system.admin_config');
    $result = $this->builder()->adminMenu();
    $this->assertArrayNotHasKey('#type', $result);
  }

  /**
   * The sidebar: groups from the menus, the user menu from the account menu.
   */
  public function testSidebar(): void {
    $this->setUpCurrentUser();
    $this->request('sitehealth_ui.settings', FALSE, 'demo');
    $sidebar = $this->builder()->sidebar();

    $this->assertSame('sitehealth:app-sidebar', $sidebar['#component']);
    $props = $sidebar['#props'];
    $this->assertIsArray($props);
    $groups = $props['groups'];
    $this->assertIsArray($groups);
    $this->assertSame(['project', 'main'], array_column($groups, 'id'));
    $this->assertSame([TRUE, FALSE], array_column($groups, 'projectScoped'));
    $user = $props['user'];
    $this->assertIsArray($user);
    $this->assertIsArray($user['items']);
    $this->assertSame(['user.page', 'user.logout'], array_column($user['items'], 'id'));
    $this->assertIsArray($props['labels']);
    $this->assertArrayNotHasKey('logOut', $props['labels']);

    $cache = $sidebar['#cache'];
    $this->assertIsArray($cache);
    $this->assertIsArray($cache['contexts']);
    $this->assertContains('user', $cache['contexts']);
    $this->assertContains('route', $cache['contexts']);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\sdc_islands\Ssr\DataFetcher;
use Drupal\sitehealth_ui\Navigation\MenuBuilder;
use Drupal\sitehealth_ui\Plugin\Menu\ProjectMenuLink;
use Drupal\sitehealth_ui\Project\DemoProjectProvider;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the sidebar menus: items, access, icons, the {project} parameter.
 *
 * @group sitehealth_ui
 */
class MenuBuilderTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'sitehealth_ui'];

  /**
   * {@inheritdoc}
   *
   * ShellBuilder autowires sdc_islands' DataFetcher, which this test does not
   * use (and sdc_islands needs Canvas): a synthetic service lets the container
   * compile.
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
   * Makes a route the current one, with its {project} value if it has one.
   */
  private function setCurrentRoute(string $name, ?string $project = NULL): void {
    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $name);
    $route = $this->container->get('router.route_provider')->getRouteByName($name);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    if ($project !== NULL) {
      $request->attributes->set('project', $project);
      $request->attributes->set('_raw_variables', new InputBag(['project' => $project]));
    }
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Anonymous users get no items: every app route needs a login.
   */
  public function testAnonymousSeesNothing(): void {
    $this->setUpCurrentUser();
    // setUpCurrentUser() creates an authenticated user; switch back.
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $builder = $this->container->get(MenuBuilder::class);
    $cacheability = new CacheableMetadata();
    $this->assertSame([], $builder->items('sitehealth-project', $cacheability));
    $this->assertSame([], $builder->items('sitehealth', $cacheability));
    $this->assertContains('user.roles:authenticated', $cacheability->getCacheContexts());
  }

  /**
   * The project menu: order, icons, hrefs with the placeholder, aliases.
   */
  public function testProjectItems(): void {
    $this->setUpCurrentUser();
    $this->setCurrentRoute('sitehealth_ui.pages', 'demo');

    $cacheability = new CacheableMetadata();
    $items = $this->container->get(MenuBuilder::class)->items('sitehealth-project', $cacheability);

    $this->assertSame(
      ['dashboard', 'pages', 'accessibility', 'links', 'scans', 'settings'],
      array_map(static fn (array $item): string => substr($item['id'], strlen('sitehealth_ui.menu.')), $items),
    );
    // The href is built with the placeholder whatever the current project is:
    // the island survives navigation and swaps the slug on the client.
    $this->assertSame('/projects/' . ProjectMenuLink::PLACEHOLDER . '/dashboard', $items[0]['href']);
    $this->assertSame(['/projects/' . ProjectMenuLink::PLACEHOLDER], $items[0]['aliases']);
    $this->assertSame('layout-dashboard', $items[0]['icon']);
    $this->assertSame('Broken links', $items[3]['label']);
    $this->assertTrue($items[0]['boost']);

    $contexts = $cacheability->getCacheContexts();
    $this->assertContains('route', $contexts);
    $this->assertContains('languages:language_interface', $contexts);
    $this->assertContains('config:system.menu.sitehealth-project', $cacheability->getCacheTags());
  }

  /**
   * The link plugin fills {project} from the current route.
   */
  public function testProjectParameterFromRoute(): void {
    $manager = $this->container->get('plugin.manager.menu.link');

    // Not on a project route: the placeholder, so the link still has a URL.
    $this->setCurrentRoute('sitehealth_ui.projects');
    $link = $manager->createInstance('sitehealth_ui.menu.dashboard');
    $this->assertSame(['project' => ProjectMenuLink::PLACEHOLDER], $link->getRouteParameters());
    $this->assertSame('/projects/' . ProjectMenuLink::PLACEHOLDER . '/dashboard', $link->getUrlObject()->toString());

    $this->container->get('request_stack')->pop();
    $this->setCurrentRoute('sitehealth_ui.settings', 'demo');
    $link = $manager->createInstance('sitehealth_ui.menu.dashboard');
    $this->assertSame(['project' => 'demo'], $link->getRouteParameters());
    $this->assertSame('/projects/demo/dashboard', $link->getUrlObject()->toString());
    $this->assertSame(['route'], $link->getCacheContexts());
  }

  /**
   * The global menu has the project list, without a project parameter.
   */
  public function testGlobalMenu(): void {
    $this->setUpCurrentUser();
    $this->setCurrentRoute('sitehealth_ui.projects');
    $items = $this->container->get(MenuBuilder::class)->items('sitehealth', new CacheableMetadata());
    $this->assertCount(1, $items);
    $this->assertSame('/projects', $items[0]['href']);
    $this->assertSame('folder-kanban', $items[0]['icon']);
    $this->assertSame('Projects', $items[0]['label']);
  }

  /**
   * The account menu: icons by route, log out without a CSRF token.
   */
  public function testAccountMenu(): void {
    $this->setCurrentRoute('sitehealth_ui.projects');
    $builder = $this->container->get(MenuBuilder::class);

    $this->setUpCurrentUser();
    $items = $builder->items('account', new CacheableMetadata());
    $this->assertSame(['user.page', 'user.logout'], array_column($items, 'id'));
    $this->assertSame(['user', 'log-out'], array_column($items, 'icon'));
    // user.logout carries a CSRF token, which cannot sit in cached markup.
    $this->assertSame('/user/logout/confirm', $items[1]['href']);
    // Account pages are not shell pages: normal page loads.
    $this->assertSame([FALSE, FALSE], array_column($items, 'boost'));
  }

  /**
   * Administration is in the account menu for users who may open system.admin.
   */
  public function testAccountMenuWithAdministration(): void {
    $this->setCurrentRoute('sitehealth_ui.projects');
    // system.admin also needs an accessible child link in the admin menu.
    $this->setUpCurrentUser([], ['access administration pages', 'administer site configuration']);
    $builder = $this->container->get(MenuBuilder::class);
    $cacheability = new CacheableMetadata();
    $items = $builder->items('account', $cacheability);
    $this->assertSame(['user.page', 'sitehealth_ui.menu.administration', 'user.logout'], array_column($items, 'id'));
    $this->assertSame('wrench', $items[1]['icon']);
    $this->assertSame('/admin', $items[1]['href']);
    $this->assertTrue($items[1]['boost']);
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
  }

  /**
   * The demo provider lists two projects and finds them by slug.
   */
  public function testDemoProjects(): void {
    $provider = $this->container->get(ProjectProviderInterface::class);
    $this->assertInstanceOf(DemoProjectProvider::class, $provider);
    $this->assertCount(2, $provider->getProjects());
    $this->assertSame('Demo project', $provider->getProject('demo')?->name);
    $this->assertNull($provider->getProject('nope'));
  }

}

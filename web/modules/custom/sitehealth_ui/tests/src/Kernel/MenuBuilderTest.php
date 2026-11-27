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
use Drupal\sitehealth_core\Entity\Project;
use Drupal\user\Entity\User;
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
  protected static $modules = ['system', 'user', 'field', 'options', 'sitehealth_core', 'sitehealth_ui'];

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
    $this->installEntitySchema('user');
    $this->installEntitySchema('sitehealth_project');
    // Takes uid 1, which bypasses every access check.
    User::create(['name' => 'root', 'status' => 1])->save();
    $this->installConfig(['system', 'sitehealth_ui']);
    $this->container->get('router.builder')->rebuild();
    $this->container->get('plugin.manager.menu.link')->rebuild();
  }

  /**
   * Makes a route the current one, with its {project} value if it has one.
   */
  private function setCurrentRoute(string $name, int|string|null $project = NULL): void {
    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $name);
    $route = $this->container->get('router.route_provider')->getRouteByName($name);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    if ($project !== NULL) {
      $request->attributes->set('_raw_variables', new InputBag(['project' => (string) $project]));
    }
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Creates a project with the members.
   *
   * @param array<int|string|null> $members
   *   The member user IDs.
   */
  private function createProject(string $name, array $members = []): Project {
    $project = Project::create(['name' => $name, 'base_url' => 'https://www.example.com', 'members' => $members]);
    $project->save();
    return $project;
  }

  /**
   * Anonymous users get no items: every app route needs a permission.
   */
  public function testAnonymousSeesNothing(): void {
    $this->createProject('Alpha');
    $this->setUpCurrentUser();
    // setUpCurrentUser() creates an authenticated user; switch back.
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());

    $builder = $this->container->get(MenuBuilder::class);
    $cacheability = new CacheableMetadata();
    $this->assertSame([], $builder->items('sitehealth-project', $cacheability));
    $this->assertSame([], $builder->items('sitehealth', $cacheability));
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
  }

  /**
   * The project menu of a member: order, icons, placeholder hrefs, no Settings.
   */
  public function testProjectItemsOfMember(): void {
    $user = $this->setUpCurrentUser([], ['access sitehealth']);
    $project = $this->createProject('Alpha', [$user->id()]);
    $this->setCurrentRoute('sitehealth_ui.pages', $project->id());

    $cacheability = new CacheableMetadata();
    $items = $this->container->get(MenuBuilder::class)->items('sitehealth-project', $cacheability);

    // Settings is the edit form: administrators only.
    $this->assertSame(
      ['dashboard', 'pages', 'accessibility', 'links', 'scans'],
      array_map(static fn (array $item): string => substr($item['id'], strlen('sitehealth_ui.menu.')), $items),
    );
    // The href is built with the placeholder whatever the current project is:
    // the island survives navigation and swaps the ID on the client.
    $this->assertSame('/projects/' . ProjectMenuLink::PLACEHOLDER . '/dashboard', $items[0]['href']);
    $this->assertSame(['/projects/' . ProjectMenuLink::PLACEHOLDER], $items[0]['aliases']);
    $this->assertSame('layout-dashboard', $items[0]['icon']);
    $this->assertSame('Broken links', $items[3]['label']);
    $this->assertTrue($items[0]['boost']);

    $contexts = $cacheability->getCacheContexts();
    $this->assertContains('route', $contexts);
    $this->assertContains('user', $contexts);
    $this->assertContains('languages:language_interface', $contexts);
    $this->assertContains('config:system.menu.sitehealth-project', $cacheability->getCacheTags());
    $this->assertContains('sitehealth_project_list', $cacheability->getCacheTags());
  }

  /**
   * Administrators also get Settings, with the entity route's parameter name.
   */
  public function testProjectItemsOfAnAdministrator(): void {
    $this->setUpCurrentUser([], ['administer sitehealth projects']);
    $project = $this->createProject('Alpha');
    $this->setCurrentRoute('entity.sitehealth_project.edit_form', $project->id());

    $items = $this->container->get(MenuBuilder::class)->items('sitehealth-project', new CacheableMetadata());
    $this->assertCount(6, $items);
    $this->assertSame('sitehealth_ui.menu.settings', $items[5]['id']);
    $this->assertSame('/projects/' . ProjectMenuLink::PLACEHOLDER . '/settings', $items[5]['href']);
  }

  /**
   * Outside a project the links still exist.
   *
   * The first accessible project's ID makes the access check of the menu tree
   * upcast; the hrefs hide it.
   */
  public function testProjectItemsOutsideProject(): void {
    $user = $this->setUpCurrentUser([], ['access sitehealth']);
    $this->createProject('Other');
    $mine = $this->createProject('Mine', [$user->id()]);
    $this->setCurrentRoute('entity.sitehealth_project.collection');

    $link = $this->container->get('plugin.manager.menu.link')->createInstance('sitehealth_ui.menu.dashboard');
    $this->assertSame(['project' => (string) $mine->id()], $link->getRouteParameters());

    $items = $this->container->get(MenuBuilder::class)->items('sitehealth-project', new CacheableMetadata());
    $this->assertCount(5, $items);
    $this->assertSame('/projects/' . ProjectMenuLink::PLACEHOLDER . '/pages', $items[1]['href']);
  }

  /**
   * Without a project there is no project navigation (nothing to check).
   */
  public function testNoProjectNoProjectItems(): void {
    $this->setUpCurrentUser([], ['access sitehealth']);
    $this->setCurrentRoute('entity.sitehealth_project.collection');
    $this->assertSame([], $this->container->get(MenuBuilder::class)->items('sitehealth-project', new CacheableMetadata()));
  }

  /**
   * The link plugin fills the project from the current route.
   */
  public function testProjectParameterFromRoute(): void {
    $user = $this->setUpCurrentUser([], ['administer sitehealth projects']);
    $project = $this->createProject('Alpha', [$user->id()]);
    $manager = $this->container->get('plugin.manager.menu.link');

    $this->setCurrentRoute('sitehealth_ui.pages', $project->id());
    $link = $manager->createInstance('sitehealth_ui.menu.dashboard');
    $this->assertSame(['project' => (string) $project->id()], $link->getRouteParameters());
    $this->assertSame('/projects/' . $project->id() . '/dashboard', $link->getUrlObject()->toString());
    $this->assertSame(['route', 'user', 'user.permissions'], $link->getCacheContexts());
    $this->assertSame(['sitehealth_project_list'], $link->getCacheTags());

    // On the edit form the raw parameter is sitehealth_project.
    $this->container->get('request_stack')->pop();
    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $route = $this->container->get('router.route_provider')->getRouteByName('entity.sitehealth_project.edit_form');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'entity.sitehealth_project.edit_form');
    $request->attributes->set('_raw_variables', new InputBag(['sitehealth_project' => (string) $project->id()]));
    $this->container->get('request_stack')->push($request);
    $settings = $manager->createInstance('sitehealth_ui.menu.settings');
    $this->assertSame(['sitehealth_project' => (string) $project->id()], $settings->getRouteParameters());
    $this->assertSame('/projects/' . $project->id() . '/settings', $settings->getUrlObject()->toString());
  }

  /**
   * The global menu has the project list, without a project parameter.
   */
  public function testGlobalMenu(): void {
    $this->setUpCurrentUser([], ['access sitehealth']);
    $this->setCurrentRoute('entity.sitehealth_project.collection');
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
    $this->setCurrentRoute('entity.sitehealth_project.collection');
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
    $this->setCurrentRoute('entity.sitehealth_project.collection');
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

}

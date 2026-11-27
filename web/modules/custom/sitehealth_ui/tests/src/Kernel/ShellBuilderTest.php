<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\sdc_islands\Ssr\DataFetcher;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_ui\Navigation\MenuBuilder;
use Drupal\sitehealth_ui\Navigation\ShellBuilder;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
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
    // Takes uid 1, which bypasses every access check.
    User::create(['name' => 'root', 'status' => 1])->save();
    $this->installConfig(['system', 'sitehealth_ui']);
    $this->container->get('router.builder')->rebuild();
    $this->container->get('plugin.manager.menu.link')->rebuild();
  }

  /**
   * Pushes a request for a route, optionally with the admin menu header.
   */
  private function request(string $route, bool $header = FALSE, int|string|null $project = NULL): void {
    $request = Request::create('/');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $route);
    $routeObject = $this->container->get('router.route_provider')->getRouteByName($route);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $routeObject);
    if ($project !== NULL) {
      $request->attributes->set('_raw_variables', new InputBag(['project' => (string) $project]));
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
      $this->container->get('entity_type.manager'),
      $this->container->get('file_url_generator'),
    );
  }

  /**
   * The admin menu is empty (and nothing is fetched) unless it is needed.
   */
  public function testAdminMenuIsSkipped(): void {
    $this->setUpCurrentUser([], ['access administration pages', 'administer site configuration']);

    // Not an admin route.
    $this->request('entity.sitehealth_project.collection');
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
   * The sidebar props of the current user.
   *
   * @return array<string, mixed>
   *   The component props.
   */
  private function sidebarProps(): array {
    $props = $this->builder()->sidebar()['#props'];
    $this->assertIsArray($props);
    return array_combine(array_map(strval(...), array_keys($props)), $props);
  }

  /**
   * The sidebar: groups from the menus, the user menu from the account menu.
   */
  public function testSidebar(): void {
    $user = $this->setUpCurrentUser([], ['access sitehealth']);
    $project = $this->createProject('Alpha', [$user->id()]);
    $this->request('sitehealth_ui.pages', FALSE, $project->id());
    $sidebar = $this->builder()->sidebar();

    $this->assertSame('sitehealth:app-sidebar', $sidebar['#component']);
    $props = $this->sidebarProps();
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
    // A member may not create projects: no "Add project" (not even NULL).
    $this->assertArrayNotHasKey('addProjectUrl', $props);

    $cache = $sidebar['#cache'];
    $this->assertIsArray($cache);
    $this->assertIsArray($cache['contexts']);
    $this->assertContains('user', $cache['contexts']);
    $this->assertContains('route', $cache['contexts']);
    $this->assertIsArray($cache['tags']);
    $this->assertContains('sitehealth_project_list', $cache['tags']);
    $this->assertContains($project->getCacheTags()[0], $cache['tags']);
  }

  /**
   * The switcher offers the local favicon of a project, or NULL without one.
   */
  public function testSwitcherIcon(): void {
    $user = $this->createUser(['access sitehealth']);
    $with = $this->createProject('With', [$user->id()]);
    $without = $this->createProject('Without', [$user->id()]);
    $with->set('favicon', 'public://sitehealth/favicons/abc.png')->save();

    $this->request('entity.sitehealth_project.collection');
    $this->container->get('current_user')->setAccount($user);
    $projects = $this->sidebarProps()['projects'];
    $this->assertIsArray($projects);
    $icons = array_column($projects, 'icon', 'slug');
    $this->assertSame(
      [
        (string) $with->id() => $this->container->get('file_url_generator')->generateString('public://sitehealth/favicons/abc.png'),
        (string) $without->id() => NULL,
      ],
      $icons,
    );
    $this->assertStringStartsWith('/', (string) $icons[(string) $with->id()]);
    $this->assertStringEndsWith('/sitehealth/favicons/abc.png', (string) $icons[(string) $with->id()]);
  }

  /**
   * The switcher lists the projects the user may view, sorted by name.
   */
  public function testSwitcherShowsOnlyOwnProjects(): void {
    $a = $this->createUser(['access sitehealth']);
    $b = $this->createUser(['access sitehealth']);
    $alpha = $this->createProject('alpha', [$a->id()]);
    $beta = $this->createProject('Beta', [$b->id()]);
    $both = $this->createProject('Both', [$a->id(), $b->id()]);

    $this->request('entity.sitehealth_project.collection');
    $this->container->get('current_user')->setAccount($a);
    $this->assertSame(
      [
        ['slug' => (string) $alpha->id(), 'name' => 'alpha', 'icon' => NULL],
        ['slug' => (string) $both->id(), 'name' => 'Both', 'icon' => NULL],
      ],
      $this->sidebarProps()['projects'],
    );
    $this->assertNotContains((string) $beta->id(), array_column($this->sidebarProps()['projects'], 'slug'));
  }

  /**
   * Nothing to switch to: administrators are offered "Add project".
   */
  public function testEmptySwitcher(): void {
    $this->request('entity.sitehealth_project.collection');

    $this->setUpCurrentUser([], ['access sitehealth']);
    $props = $this->sidebarProps();
    $this->assertSame([], $props['projects']);
    $this->assertArrayNotHasKey('addProjectUrl', $props);
    $this->assertIsArray($props['labels']);
    $this->assertSame('No projects', $props['labels']['noProjects']);

    $admin = $this->createUser(['administer sitehealth projects']);
    $this->container->get('current_user')->setAccount($admin);
    $props = $this->builder()->sidebar()['#props'];
    $this->assertIsArray($props);
    $this->assertSame('/projects/add', $props['addProjectUrl']);
  }

}

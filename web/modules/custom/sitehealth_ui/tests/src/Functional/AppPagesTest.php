<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;

/**
 * Tests the routes of the app shell.
 *
 * @group sitehealth_ui
 */
class AppPagesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'sitehealth_ui',
    'dynamic_page_cache',
    'sdc_islands_react',
    'sdc_islands_virtual_template',
    'asset_pipeline_tailwind',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A member of the project, with "access sitehealth".
   */
  private UserInterface $member;

  /**
   * The project.
   */
  private Project $project;

  /**
   * {@inheritdoc}
   *
   * The test base installs the default theme before the modules it depends on,
   * so sitehealth is installed here.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('theme_installer')->install(['sitehealth']);
    $this->config('system.theme')->set('default', 'sitehealth')->save();

    $this->member = $this->drupalCreateUser(['access sitehealth']);
    $this->project = Project::create([
      'name' => 'Alpha <b>site</b>',
      'base_url' => 'https://www.example.com',
      'members' => [$this->member->id()],
    ]);
    $this->project->save();
  }

  /**
   * Every route: 403 for anonymous, 200 with title and shell for a member.
   */
  public function testRoutes(): void {
    $id = $this->project->id();
    // The title is "Section – Project name"; the <h1> is the section.
    $pages = [
      '/projects' => ['Projects', 'Projects'],
      "/projects/$id" => ['Dashboard', 'Dashboard – Alpha <b>site</b>'],
      "/projects/$id/dashboard" => ['Dashboard', 'Dashboard – Alpha <b>site</b>'],
      "/projects/$id/pages" => ['Pages', 'Pages – Alpha <b>site</b>'],
      "/projects/$id/accessibility" => ['Accessibility', 'Accessibility – Alpha <b>site</b>'],
      "/projects/$id/links" => ['Broken links', 'Broken links – Alpha <b>site</b>'],
      "/projects/$id/scans" => ['Scan history', 'Scan history – Alpha <b>site</b>'],
    ];

    foreach (array_keys($pages) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    // Logged in without the permission: still no access.
    $this->drupalLogin($this->drupalCreateUser());
    foreach (array_keys($pages) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($this->member);
    foreach ($pages as $path => [$heading, $title]) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementTextEquals('css', 'main#main h1', $heading);
      $this->assertSession()->elementExists('css', '#app-shell main#main');
      // The label is user input: escaped in the title and the breadcrumb.
      $this->assertEquals($title . ' | Drupal', $this->getSession()->getPage()->find('css', 'title')?->getText());
      $this->assertSession()->responseNotContains('<b>site</b>');
      // Exactly one <h1>: the page title block is removed on app routes.
      $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'h1'));
    }

    // The breadcrumb: Projects / name / section.
    $this->drupalGet("/projects/$id/pages");
    $crumbs = $this->getSession()->getPage()->findAll('css', 'main#main nav ol li');
    $texts = array_map(static fn ($li): string => $li->getText(), $crumbs);
    $this->assertSame(['Projects /', 'Alpha <b>site</b> /', 'Pages'], $texts);
    $this->assertSession()->linkByHrefExists("/projects/$id/dashboard");

    $this->drupalGet('/projects/9999/dashboard');
    $this->assertSession()->statusCodeEquals(404);
    // The old placeholder route is gone: the settings are the entity's form.
    $this->drupalGet("/projects/$id/settings");
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * An htmx request gets the main content only, still with the heading.
   */
  public function testMainContentOnly(): void {
    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/pages', ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', 'h1');
    $this->assertSession()->elementNotExists('css', '#app-shell');
    $this->assertSession()->elementNotExists('css', 'main#main');
    $this->assertEquals('Pages – Alpha <b>site</b>', $this->getSession()->getPage()->find('css', 'title')?->getText());
  }

  /**
   * The front page sends logged-in users to the project list only.
   */
  public function testFrontPageRedirect(): void {
    $this->drupalGet('<front>');
    $this->assertSession()->addressEquals('/');
    $this->drupalLogin($this->member);
    $this->drupalGet('<front>');
    $this->assertSession()->addressEquals('/projects');
  }

  /**
   * The sidebar_state cookie decides the initial state, per request.
   */
  public function testSidebarCookie(): void {
    $this->drupalLogin($this->member);
    $this->drupalGet('/projects');
    $this->assertSession()->elementAttributeContains('css', '#app-shell', 'data-sidebar-state', 'expanded');
    $this->getSession()->setCookie('sidebar_state', 'false');
    $this->drupalGet('/projects');
    $this->assertSession()->elementAttributeContains('css', '#app-shell', 'data-sidebar-state', 'collapsed');
  }

  /**
   * Installing the module turns the menu linkset endpoint on.
   */
  public function testLinksetFlagIsOn(): void {
    $this->assertTrue($this->config('system.feature_flags')->get('linkset_endpoint'));
  }

  /**
   * Admin routes render inside the shell, with the page title as <h1>.
   */
  public function testAdminRouteGetsShell(): void {
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'administer site configuration']));
    $this->drupalGet('/admin/config');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '#app-shell main#main .drupal-admin');
    $this->assertSession()->elementExists('css', 'main#main h1');
    // The app routes keep their own <h1>; the admin page title block stays.
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'h1'));
  }

  /**
   * The header slot of the admin menu exists on every shell page.
   *
   * Its content (the island with the server-fetched linkset) is not asserted:
   * without a built asset pipeline and the SSR sidecar a test site renders no
   * islands at all. Who gets the menu is the access of system.admin, covered
   * by the linkset test below and checked by hand against the real site.
   */
  public function testAdminMenuSlot(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'access sitehealth',
      'access administration pages',
      'administer site configuration',
    ]));
    foreach (['/projects', '/admin/config'] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementExists('css', '#app-shell header #admin-menu-slot');
    }
  }

  /**
   * The endpoint itself is access-filtered: nothing for an unprivileged user.
   */
  public function testLinksetIsAccessFiltered(): void {
    $this->drupalLogin($this->drupalCreateUser());
    $this->drupalGet('/system/menu/admin/linkset');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertStringContainsString('"linkset"', $this->getSession()->getPage()->getContent());
    $this->assertStringNotContainsString('"item"', $this->getSession()->getPage()->getContent());
  }

  /**
   * App pages are served from Dynamic Page Cache.
   *
   * The shell's user-specific parts (sidebar, user menu) are in placeholders.
   * The access result of a project varies by user for members (membership is
   * per user), and a response with the "user" context is never served from
   * Dynamic Page Cache (core's auto-placeholder conditions): member pages are
   * uncacheable there, only the placeholders (sidebar, user menu) are
   * render-cached. The administrator's verdict has no "user" context, so
   * administrators with the same permissions share an entry.
   */
  public function testDynamicPageCache(): void {
    $path = '/projects/' . $this->project->id() . '/dashboard';
    $first = $this->drupalCreateUser(['administer sitehealth projects']);
    $second = $this->drupalCreateUser(['administer sitehealth projects']);

    $this->drupalLogin($first);
    $this->drupalGet($path);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'MISS');
    $this->drupalGet($path);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
    // Replaced before the response is sent (no BigPipe).
    $this->assertSession()->responseNotContains('drupal-render-placeholder');

    // The page does not vary by user for administrators: with the same
    // permissions the second one shares the entry. What differs per user (name,
    // account menu) is in the placeholders, rendered per request.
    $this->drupalLogin($second);
    $this->drupalGet($path);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');

    // A member: the verdict varies by user, so the page is not cached.
    $this->drupalLogin($this->member);
    $this->drupalGet($path);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'UNCACHEABLE (poor cacheability)');
  }

  /**
   * The page works with the header that says the client has the admin menu.
   *
   * Without SSR sidecar the island itself renders nothing in a test site; the
   * guard (no linkset sub-request, no island) is covered by ShellBuilderTest.
   * Here: the header changes nothing about the page and does not break it.
   */
  public function testAdminMenuHeaderDoesNotBreakThePage(): void {
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'administer site configuration']));
    $this->getSession()->setRequestHeader('X-Sitehealth-Admin-Menu', '1');
    $this->drupalGet('/admin/config');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '#app-shell header #admin-menu-slot');
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Drupal\Tests\BrowserTestBase;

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
   * {@inheritdoc}
   *
   * The test base installs the default theme before the modules it depends on,
   * so sitehealth is installed here.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('theme_installer')->install(['sitehealth']);
    $this->config('system.theme')->set('default', 'sitehealth')->save();
  }

  /**
   * Every route: 403 for anonymous, 200 with title and shell when logged in.
   */
  public function testRoutes(): void {
    $pages = [
      '/projects' => 'Projects',
      '/projects/demo' => 'Dashboard',
      '/projects/demo/dashboard' => 'Dashboard',
      '/projects/demo/pages' => 'Pages',
      '/projects/demo/accessibility' => 'Accessibility',
      '/projects/demo/links' => 'Broken links',
      '/projects/demo/scans' => 'Scan history',
      '/projects/demo/settings' => 'Project settings',
    ];

    foreach (array_keys($pages) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($this->drupalCreateUser());
    foreach ($pages as $path => $title) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementTextEquals('css', 'main#main h1', $title);
      $this->assertSession()->elementExists('css', '#app-shell main#main');
      $this->assertSession()->titleEquals($title . ' | Drupal');
      // Exactly one <h1>: the page title block is removed on app routes.
      $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'h1'));
    }

    $this->drupalGet('/projects/unknown/dashboard');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * An htmx request gets the main content only, still with the heading.
   */
  public function testMainContentOnly(): void {
    $this->drupalLogin($this->drupalCreateUser());
    $this->drupalGet('/projects/demo/pages', ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', 'h1');
    $this->assertSession()->elementNotExists('css', '#app-shell');
    $this->assertSession()->elementNotExists('css', 'main#main');
    $this->assertSession()->titleEquals('Pages');
  }

  /**
   * The front page sends logged-in users to the project list only.
   */
  public function testFrontPageRedirect(): void {
    $this->drupalGet('<front>');
    $this->assertSession()->addressEquals('/');
    $this->drupalLogin($this->drupalCreateUser());
    $this->drupalGet('<front>');
    $this->assertSession()->addressEquals('/projects');
  }

  /**
   * The sidebar_state cookie decides the initial state, per request.
   */
  public function testSidebarCookie(): void {
    $this->drupalLogin($this->drupalCreateUser());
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
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'administer site configuration']));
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
   */
  public function testDynamicPageCache(): void {
    $first = $this->drupalCreateUser();
    $second = $this->drupalCreateUser();

    $this->drupalLogin($first);
    $this->drupalGet('/projects/demo/dashboard');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'MISS');
    $this->drupalGet('/projects/demo/dashboard');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
    // Replaced before the response is sent (no BigPipe).
    $this->assertSession()->responseNotContains('drupal-render-placeholder');

    // The page no longer varies by user: with the same permissions the second
    // user shares the entry. What differs per user (name, account menu) is in
    // the placeholders, rendered per request (and render-cached per user).
    $this->drupalLogin($second);
    $this->drupalGet('/projects/demo/dashboard');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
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

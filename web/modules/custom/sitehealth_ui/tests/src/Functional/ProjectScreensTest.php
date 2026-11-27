<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Symfony\Component\BrowserKit\Response;
use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;

/**
 * Tests the project list and the project forms in the app shell.
 *
 * The form submit through htmx is simulated with the request headers an htmx
 * request carries (HX-Request, and the main-content-only query parameter that
 * js/shell.ts adds); the browser side is checked by hand.
 *
 * @group sitehealth_ui
 */
class ProjectScreensTest extends BrowserTestBase {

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
   * An administrator (who may also pick users as members).
   */
  private UserInterface $admin;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('theme_installer')->install(['sitehealth']);
    $this->config('system.theme')->set('default', 'sitehealth')->save();
    $this->admin = $this->drupalCreateUser(['administer sitehealth projects', 'access user profiles']);
  }

  /**
   * Loads a project by name.
   */
  private function loadProject(string $name): ?Project {
    $projects = $this->container->get('entity_type.manager')->getStorage('sitehealth_project')
      ->loadByProperties(['name' => $name]);
    $project = reset($projects);
    return $project instanceof Project ? $project : NULL;
  }

  /**
   * Stops the driver from following redirects, to see the redirect itself.
   */
  private function stopFollowingRedirects(): void {
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $driver->getClient()->followRedirects(FALSE);
  }

  /**
   * Makes the following requests htmx requests that swap into #main.
   */
  private function actLikeHtmx(): void {
    $this->getSession()->setRequestHeader('HX-Request', 'true');
    $this->getSession()->setRequestHeader('HX-Target', 'main');
  }

  /**
   * Posts the form on the page the way htmx does, and returns the response.
   *
   * The request goes to the form's `hx-post` with the parameter js/shell.ts
   * adds (`_wrapper_format=drupal_htmx`) and the htmx request headers, and the
   * redirect is not followed (an XHR would follow it).
   *
   * @param array<string, string> $values
   *   The field values.
   */
  private function postLikeHtmx(array $values, string $button): Response {
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $client = $driver->getClient();
    // Request headers of the session apply to the driver's own requests only.
    $client->setServerParameter('HTTP_HX_REQUEST', 'true');
    $client->setServerParameter('HTTP_HX_TARGET', 'main');
    $crawler = $client->getCrawler();
    $path = $crawler->filter('form[hx-post]')->attr('hx-post');
    $this->assertIsString($path);
    $form = $crawler->selectButton($button)->form($values);
    $url = $this->getAbsoluteUrl($path) . (str_contains($path, '?') ? '&' : '?') . '_wrapper_format=drupal_htmx';
    $client->request('POST', $url, $form->getPhpValues());
    return $client->getInternalResponse();
  }

  /**
   * The list: rows with name, URL, member count, schedule; "Add project".
   */
  public function testProjectList(): void {
    $member = $this->drupalCreateUser(['access sitehealth']);
    $project = Project::create([
      'name' => 'Beta',
      'base_url' => 'https://beta.example.com',
      'members' => [$member->id(), $this->admin->id()],
      'schedule' => 'daily',
    ]);
    $project->save();

    $this->drupalLogin($this->admin);
    $this->drupalGet('/projects');
    $this->assertSession()->statusCodeEquals(200);
    $row = $this->assertSession()->elementExists('css', 'main#main table tbody tr');
    $this->assertSession()->elementTextEquals('css', 'main#main tbody th a', 'Beta');
    $this->assertSession()->linkByHrefExists('/projects/' . $project->id() . '/dashboard');
    $cells = array_map(static fn ($cell): string => trim($cell->getText()), $row->findAll('css', 'td'));
    $this->assertSame(['https://beta.example.com', '2', 'Daily', '—'], $cells);
    $this->assertSession()->linkExists('Add project');
    $this->assertSession()->linkByHrefExists('/projects/add');

    // A member sees the list without the call to action.
    $this->drupalLogin($member);
    $this->drupalGet('/projects');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Beta');
    $this->assertSession()->linkNotExists('Add project');
  }

  /**
   * No project: an empty state, with the call to action for administrators.
   */
  public function testEmptyList(): void {
    $this->drupalLogin($this->admin);
    $this->drupalGet('/projects');
    $this->assertSession()->elementNotExists('css', 'main#main table');
    $this->assertSession()->elementExists('css', 'main#main a[href="/projects/add"]');

    $this->drupalLogin($this->drupalCreateUser(['access sitehealth']));
    $this->drupalGet('/projects');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', 'main#main table');
    $this->assertSession()->elementNotExists('css', 'main#main a[href="/projects/add"]');
  }

  /**
   * The project forms are admin only: members get 403, so does the list link.
   */
  public function testFormsAreForAdministrators(): void {
    $member = $this->drupalCreateUser(['access sitehealth']);
    $project = Project::create([
      'name' => 'Alpha',
      'base_url' => 'https://www.example.com',
      'members' => [$member->id()],
    ]);
    $project->save();

    $this->drupalLogin($member);
    foreach (['/projects/add', '/projects/' . $project->id() . '/settings', '/projects/' . $project->id() . '/delete'] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }
    $this->drupalGet('/projects/' . $project->id() . '/dashboard');
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Create, edit and delete with a normal POST (no htmx): messages, redirects.
   */
  public function testFormsWithNormalPost(): void {
    $member = $this->drupalCreateUser(['access sitehealth']);
    $this->drupalLogin($this->admin);

    $this->drupalGet('/projects/add');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '#app-shell main#main form.drupal-admin');
    $this->assertSession()->elementTextEquals('css', 'main#main h1', 'Add project');
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'h1'));
    // Admin-style forms of /admin keep a normal POST: this one is opted in.
    $form = $this->assertSession()->elementExists('css', 'main#main form');
    $this->assertSame('#main', $form->getAttribute('hx-target'));
    $this->assertSame('innerHTML transition:true', $form->getAttribute('hx-swap'));
    $this->assertSame('/projects/add', $form->getAttribute('hx-post'));
    $this->assertSame('/projects/add', $form->getAttribute('action'));

    $this->submitForm([
      'name[0][value]' => 'Gamma',
      'base_url[0][value]' => 'https://gamma.example.com',
      'members[target_id]' => $member->getAccountName() . ' (' . $member->id() . ')',
    ], 'Save');
    $project = $this->loadProject('Gamma');
    $this->assertNotNull($project);
    $this->assertSame([(int) $member->id()], $project->getMemberIds());
    $this->assertSession()->addressEquals('/projects/' . $project->id() . '/dashboard');
    $this->assertSession()->pageTextContains('Created project Gamma.');

    $this->drupalGet('/projects/' . $project->id() . '/settings');
    $this->assertSession()->elementTextEquals('css', 'main#main h1', 'Edit Gamma');
    $crumbs = $this->getSession()->getPage()->findAll('css', 'main#main nav ol li');
    $this->assertSame(['Projects /', 'Gamma /', 'Edit Gamma'], array_map(static fn ($li): string => $li->getText(), $crumbs));
    $this->submitForm(['name[0][value]' => 'Gamma 2'], 'Save');
    $this->assertSession()->addressEquals('/projects/' . $project->id() . '/dashboard');
    $this->assertSession()->pageTextContains('Saved project Gamma 2.');

    $this->drupalGet('/projects/' . $project->id() . '/delete');
    $this->assertSession()->elementTextEquals('css', 'main#main h1', 'Delete Gamma 2');
    $this->submitForm([], 'Delete');
    $this->assertSession()->addressEquals('/projects');
    $this->assertSession()->pageTextContains('has been deleted');
    $this->assertNull($this->loadProject('Gamma 2'));
  }

  /**
   * Admin forms are not htmx forms.
   */
  public function testAdminFormsStayNormal(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer site configuration', 'access administration pages']));
    $this->drupalGet('/admin/config/system/site-information');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', 'main#main form');
    $this->assertSession()->elementNotExists('css', 'form[hx-post]');
  }

  /**
   * The htmx submit: errors, a second submit, success.
   *
   * Errors come back as the form in the fragment, a second submit works,
   * success is an HX-Location (200, no redirect).
   */
  public function testFormSubmitThroughHtmx(): void {
    $this->drupalLogin($this->admin);
    $this->actLikeHtmx();
    $this->stopFollowingRedirects();
    $query = ['query' => ['_wrapper_format' => 'drupal_htmx']];

    $this->drupalGet('/projects/add', $query);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', '#app-shell');
    $form = $this->assertSession()->elementExists('css', 'form[hx-post]');
    // The rendered action is a clean path: no wrapper parameter, no token.
    $this->assertSame('/projects/add', $form->getAttribute('hx-post'));
    // The new form_build_id must stay in the swapped form: no OOB swap.
    $this->assertSession()->elementExists('css', 'form input[name="form_build_id"]');
    $this->assertSession()->elementNotExists('css', '[hx-swap-oob], [data-hx-swap-oob]');

    // First submit: an invalid URL. The form comes back, in the fragment.
    $response = $this->postLikeHtmx(['name[0][value]' => 'Delta', 'base_url[0][value]' => 'ftp://nope'], 'Save');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNull($response->getHeader('HX-Location'));
    $this->assertNull($this->loadProject('Delta'));
    $this->assertSession()->elementNotExists('css', '#app-shell');
    $this->assertSession()->elementExists('css', 'form[hx-post] input[name="base_url[0][value]"].error[aria-invalid="true"]');
    $this->assertSession()->elementExists('css', '[role="alert"], .messages--error');
    // The re-rendered form is an htmx form again, with a fresh form_build_id.
    $this->assertSession()->elementExists('css', 'form[hx-post="/projects/add"]');
    $this->assertSession()->elementExists('css', 'form input[name="form_build_id"]');

    // Second submit of the re-rendered form: valid. A redirect would be
    // followed by the XHR without pushing the URL, so it is HX-Location.
    $response = $this->postLikeHtmx(['base_url[0][value]' => 'https://delta.example.com'], 'Save');
    $project = $this->loadProject('Delta');
    $this->assertNotNull($project);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNull($response->getHeader('Location'));
    $this->assertSame(
      [
        'path' => '/projects/' . $project->id() . '/dashboard',
        'target' => '#main',
        'swap' => 'innerHTML transition:true',
      ],
      json_decode($response->getHeader('HX-Location'), TRUE),
    );
    $this->assertSame('sitehealth:projects-changed', $response->getHeader('HX-Trigger'));

    // The message is in the session: the page htmx loads next shows it.
    $this->drupalGet('/projects/' . $project->id() . '/dashboard', $query);
    $this->assertSession()->pageTextContains('Created project Delta.');
    $this->assertSession()->elementExists('css', 'h1');
    $this->assertSession()->elementNotExists('css', '#app-shell');

    // Deleting redirects to the list.
    $this->drupalGet('/projects/' . $project->id() . '/delete', $query);
    $response = $this->postLikeHtmx([], 'Delete');
    $this->assertNull($this->loadProject('Delta'));
    $this->assertSame('/projects', json_decode($response->getHeader('HX-Location'), TRUE)['path']);
  }

  /**
   * Without the htmx header the same POST is a normal redirect.
   */
  public function testSamePostWithoutHtmxRedirects(): void {
    $this->drupalLogin($this->admin);
    $this->drupalGet('/projects/add');
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $form = $client->getCrawler()->selectButton('Save')->form([
      'name[0][value]' => 'Epsilon',
      'base_url[0][value]' => 'https://epsilon.example.com',
    ]);
    $client->request('POST', $form->getUri(), $form->getPhpValues());
    $response = $client->getInternalResponse();
    $project = $this->loadProject('Epsilon');
    $this->assertNotNull($project);
    $this->assertSame(303, $response->getStatusCode());
    $this->assertNull($response->getHeader('HX-Location'));
    $this->assertStringEndsWith('/projects/' . $project->id() . '/dashboard', $response->getHeader('Location'));
  }

}

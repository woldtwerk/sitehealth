<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Symfony\Component\BrowserKit\Response;
use Symfony\Component\DomCrawler\Crawler;
use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\Core\File\FileSystemInterface;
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
    $this->writeIslandManifest();
  }

  /**
   * Gives the test site an asset build that knows the form island.
   *
   * A test site has no build, so the island would have no module URL and
   * Canvas would render an error instead of the `canvas-island` element. The
   * module is a placeholder file: the browser side is checked by hand.
   */
  private function writeIslandManifest(): void {
    $entry = 'themes/custom/sitehealth/components/entity-form/entity-form.react.tsx';
    $file = 'entity-form.react-TESTTEST.js';
    $uri = ManifestStorage::storeUri($file);
    $directory = dirname($uri);
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($uri, 'export default function () {}');
    $this->container->get('asset_pipeline.manifest_storage')->save(new Manifest(
      str_repeat('a', 16),
      '',
      '',
      time(),
      [$entry => $file],
      [],
      [],
    ));
  }

  /**
   * Loads a project by name, as the site has stored it.
   */
  private function loadProject(string $name): ?Project {
    $storage = $this->container->get('entity_type.manager')->getStorage('sitehealth_project');
    // The requests change projects the test may have loaded before.
    $storage->resetCache();
    $projects = $storage->loadByProperties(['name' => $name]);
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
   * Reads the props of the form island from an HTML document.
   *
   * @return array<string, mixed>
   *   The decoded props of `sitehealth:entity-form`.
   */
  private function islandProps(string $html): array {
    $island = (new Crawler($html))->filter('canvas-island[data-component-id="sitehealth:entity-form"]');
    $this->assertCount(1, $island, 'The page has exactly one form island.');
    $encoded = json_decode((string) $island->attr('props'), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertIsArray($encoded);
    // Every prop is a JSON string inside the attribute (decodeSerializedProps).
    return array_map(static fn (mixed $value): mixed => is_string($value) ? json_decode($value, TRUE) ?? $value : $value, $encoded);
  }

  /**
   * Posts an add or edit form from its island props, as the browser does.
   *
   * The island submits the hidden inputs, the fields and the button of the
   * server-built form to its action; the request is the one a form with a
   * normal POST, or htmx (`$htmx`), would send. Unlisted fields keep the value
   * the island shows.
   *
   * @param array<string, mixed> $props
   *   The props of the island that was rendered.
   * @param array<string, string> $values
   *   Field values by field name, e.g. `name[0][value]`.
   * @param bool $htmx
   *   Whether to send the request headers of htmx.
   */
  private function postIslandForm(array $props, array $values, bool $htmx): Response {
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $client = $driver->getClient();
    $client->followRedirects(FALSE);
    $query = '';
    if ($htmx) {
      $client->setServerParameter('HTTP_HX_REQUEST', 'true');
      $client->setServerParameter('HTTP_HX_TARGET', 'main');
      $query = '?_wrapper_format=drupal_htmx';
    }
    $post = [];
    foreach ($props['hidden'] as $input) {
      $post[] = rawurlencode($input['name']) . '=' . rawurlencode($input['value']);
    }
    foreach ($props['fields'] as $field) {
      $value = $values[$field['name']] ?? $field['value'];
      // An unchecked checkbox is not submitted.
      if ($field['kind'] === 'checkbox') {
        $value = $value ? $field['returnValue'] : NULL;
      }
      if ($value !== NULL) {
        $post[] = rawurlencode($field['name']) . '=' . rawurlencode((string) $value);
      }
    }
    $post[] = rawurlencode($props['submit']['name']) . '=' . rawurlencode($props['submit']['value']);
    parse_str(implode('&', $post), $parameters);
    $client->request('POST', $this->getAbsoluteUrl($props['action']) . $query, $parameters);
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
    $this->assertSession()->elementExists('css', '#app-shell main#main canvas-island[data-component-id="sitehealth:entity-form"]');
    $this->assertSession()->elementTextEquals('css', 'main#main h1', 'Add project');
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'h1'));
    // The island carries the htmx target of the form; there is no form markup
    // of Form API any more.
    $props = $this->islandProps($this->getSession()->getPage()->getContent());
    $this->assertSame('/projects/add', $props['action']);
    $this->assertSame('#main', $props['target']);
    $this->assertSame('innerHTML transition:true', $props['swap']);

    $response = $this->postIslandForm($props, [
      'name[0][value]' => 'Gamma',
      'base_url[0][value]' => 'https://gamma.example.com',
      'members[target_id]' => $member->getAccountName() . ' (' . $member->id() . ')',
    ], FALSE);
    $this->assertSame(303, $response->getStatusCode());
    $this->getSession()->getDriver()->getClient()->followRedirects(TRUE);
    $this->drupalGet($response->getHeader('Location'));
    $project = $this->loadProject('Gamma');
    $this->assertNotNull($project);
    $this->assertSame([(int) $member->id()], $project->getMemberIds());
    $this->assertSession()->addressEquals('/projects/' . $project->id() . '/dashboard');
    $this->assertSession()->pageTextContains('Created project Gamma.');

    $this->drupalGet('/projects/' . $project->id() . '/settings');
    $this->assertSession()->elementTextEquals('css', 'main#main h1', 'Edit Gamma');
    $crumbs = $this->getSession()->getPage()->findAll('css', 'main#main nav ol li');
    $this->assertSame(['Projects /', 'Gamma /', 'Edit Gamma'], array_map(static fn ($li): string => $li->getText(), $crumbs));
    $props = $this->islandProps($this->getSession()->getPage()->getContent());
    $this->assertSame('/projects/' . $project->id() . '/settings', $props['action']);
    $this->assertSame('/projects/' . $project->id() . '/delete', $props['delete']['url']);
    $response = $this->postIslandForm($props, ['name[0][value]' => 'Gamma 2'], FALSE);
    $this->assertSame(303, $response->getStatusCode());
    $this->getSession()->getDriver()->getClient()->followRedirects(TRUE);
    $this->drupalGet($response->getHeader('Location'));
    $this->assertSession()->addressEquals('/projects/' . $project->id() . '/dashboard');
    $this->assertSession()->pageTextContains('Saved project Gamma 2.');
    $this->assertSame([(int) $member->id()], $this->loadProject('Gamma 2')?->getMemberIds());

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
    $props = $this->islandProps($this->getSession()->getPage()->getContent());
    $this->assertSame('/projects/add', $props['action']);
    $this->assertSame('#main', $props['target']);

    // First submit: an invalid URL. The form comes back, in the fragment.
    $response = $this->postIslandForm($props, ['name[0][value]' => 'Delta', 'base_url[0][value]' => 'ftp://nope'], TRUE);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNull($response->getHeader('HX-Location'));
    $this->assertNull($this->loadProject('Delta'));
    $html = $response->getContent();
    $this->assertStringNotContainsString('id="app-shell"', $html);
    // The island remounts with the server's error on the field, and the input.
    $props = $this->islandProps($html);
    $fields = array_column($props['fields'], NULL, 'name');
    $this->assertNotNull($fields['base_url[0][value]']['errors']);
    $this->assertSame('ftp://nope', $fields['base_url[0][value]']['value']);
    $this->assertNull($fields['name[0][value]']['errors']);
    $this->assertSame('/projects/add', $props['action']);
    // The fresh form_build_id is part of the props.
    $this->assertContains('form_build_id', array_column($props['hidden'], 'name'));

    // Second submit of the re-rendered form: valid. A redirect would be
    // followed by the XHR without pushing the URL, so it is HX-Location.
    $response = $this->postIslandForm($props, ['base_url[0][value]' => 'https://delta.example.com'], TRUE);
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
    $props = $this->islandProps($this->getSession()->getPage()->getContent());
    $response = $this->postIslandForm($props, [
      'name[0][value]' => 'Epsilon',
      'base_url[0][value]' => 'https://epsilon.example.com',
    ], FALSE);
    $project = $this->loadProject('Epsilon');
    $this->assertNotNull($project);
    $this->assertSame(303, $response->getStatusCode());
    $this->assertNull($response->getHeader('HX-Location'));
    $this->assertStringEndsWith('/projects/' . $project->id() . '/dashboard', $response->getHeader('Location'));
  }

  /**
   * A project created with members: the members are assigned.
   */
  public function testCreateWithMembers(): void {
    $first = $this->drupalCreateUser(['access sitehealth'], 'Alice');
    $second = $this->drupalCreateUser(['access sitehealth'], 'Doe, John');
    $this->drupalLogin($this->admin);
    $this->drupalGet('/projects/add');
    $props = $this->islandProps($this->getSession()->getPage()->getContent());
    // The tags string of the core widget: with a comma in the name, label and
    // ID are quoted together.
    $tags = $first->getAccountName() . ' (' . $first->id() . '), "' . $second->getAccountName() . ' (' . $second->id() . ')"';
    $response = $this->postIslandForm($props, [
      'name[0][value]' => 'Zeta',
      'base_url[0][value]' => 'https://zeta.example.com',
      'members[target_id]' => $tags,
    ], FALSE);
    $project = $this->loadProject('Zeta');
    $this->assertNotNull($project);
    $this->assertSame(303, $response->getStatusCode());
    $this->assertEqualsCanonicalizing([(int) $first->id(), (int) $second->id()], $project->getMemberIds());
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\ScanManager;
use Drupal\sitehealth_core\Scan\ScanRepository;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\BrowserKit\Response;
use Symfony\Component\DomCrawler\Crawler;
use Behat\Mink\Driver\BrowserKitDriver;

/**
 * Tests the dashboard's scan controls and the broken links page.
 *
 * The htmx submit is simulated with the request headers an htmx request
 * carries, the way ProjectScreensTest does for the entity forms.
 */
#[Group('sitehealth_ui')]
final class DashboardAndLinksTest extends BrowserTestBase {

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
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('theme_installer')->install(['sitehealth']);
    $this->config('system.theme')->set('default', 'sitehealth')->save();
    $this->member = $this->drupalCreateUser(['access sitehealth']);
    $this->project = Project::create([
      'name' => 'Alpha',
      'base_url' => 'https://www.example.com',
      'members' => [$this->member->id()],
    ]);
    $this->project->save();
  }

  /**
   * Makes the following requests htmx requests that swap into #main.
   */
  private function actLikeHtmx(): void {
    $this->getSession()->setRequestHeader('HX-Request', 'true');
    $this->getSession()->setRequestHeader('HX-Target', 'main');
  }

  /**
   * A dashboard refreshed through htmx keeps a clean start form action.
   */
  public function testStartFormActionIsClean(): void {
    $this->drupalLogin($this->member);
    $this->actLikeHtmx();
    $this->drupalGet('/projects/' . $this->project->id() . '/dashboard', [
      'query' => [
        '_wrapper_format' => 'drupal_htmx',
        'ajax_page_state' => ['libraries' => 'abc'],
      ],
    ]);
    $form = (new Crawler($this->getSession()->getPage()->getContent()))->filter('form[hx-post]');
    $this->assertCount(1, $form);
    foreach (['hx-post', 'action'] as $attribute) {
      $url = $form->attr($attribute);
      $this->assertIsString($url);
      $this->assertStringNotContainsString('_wrapper_format', $url);
      $this->assertStringNotContainsString('ajax_page_state', $url);
      $this->assertStringEndsWith('/projects/' . $this->project->id() . '/dashboard', $url);
    }

    // The shell may boost; no ancestor below it passes request attributes on.
    $page = new Crawler($this->getSession()->getPage()->getContent());
    $this->assertNoInheritedRequestAttributes($page->filter('form[hx-post]')->getNode(0));
    $links = $page->filter('main#main a');
    if ($links->count() > 0) {
      $this->assertNoInheritedRequestAttributes($links->getNode(0));
    }
  }

  /**
   * Asserts that no ancestor carries htmx's request attributes.
   */
  private function assertNoInheritedRequestAttributes(?\DOMNode $node): void {
    $this->assertNotNull($node);
    for ($ancestor = $node->parentNode; $ancestor instanceof \DOMElement; $ancestor = $ancestor->parentNode) {
      if ($ancestor->getAttribute('id') === 'app-shell') {
        continue;
      }
      foreach (['hx-target', 'hx-select', 'hx-swap', 'hx-sync'] as $attribute) {
        $this->assertFalse($ancestor->hasAttribute($attribute), $ancestor->nodeName . ' ' . $attribute);
      }
    }
  }

  /**
   * Posts a dashboard form the way htmx does.
   */
  private function submitDashboardForm(string $button = 'Start scan'): Response {
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $client = $driver->getClient();
    $client->followRedirects(FALSE);
    $client->setServerParameter('HTTP_HX_REQUEST', 'true');
    $client->setServerParameter('HTTP_HX_TARGET', 'main');
    $crawler = $client->getCrawler();
    $path = $crawler->filter('form[hx-post]')->attr('hx-post');
    $this->assertIsString($path);
    $form = $crawler->selectButton($button)->form();
    $url = $this->getAbsoluteUrl($path) . '?_wrapper_format=drupal_htmx';
    $client->request('POST', $url, $form->getPhpValues());
    return $client->getInternalResponse();
  }

  /**
   * Returns the saved runs of the project, reloaded from storage.
   *
   * @return array<int|string, \Drupal\sitehealth_core\Entity\ScanRun>
   *   The runs.
   */
  private function runs(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run');
    $storage->resetCache();
    return $storage->loadByProperties(['project' => $this->project->id()]);
  }

  /**
   * Creates a run with an explicit timestamp.
   */
  private function createRun(int $created, string $status = 'completed'): ScanRun {
    $run = ScanRun::create([
      'project' => $this->project->id(),
      'status' => $status,
      'created' => $created,
      'pages_total' => 1,
    ]);
    $run->save();
    return $run;
  }

  /**
   * Inserts a source page and returns its ID.
   */
  private function page(string $path = '/start'): int {
    $hash = hash('sha256', (int) $this->project->id() . $path);
    return (int) $this->container->get('database')->insert('sitehealth_page')->fields([
      'project_id' => $this->project->id(),
      'url' => 'https://www.example.com' . $path,
      'url_hash' => $hash,
      'path' => $path,
      'active' => 1,
      'first_seen' => 100,
      'last_seen' => 100,
    ])->execute();
  }

  /**
   * Inserts one broken link of a run.
   */
  private function insertLink(int $run_id, int $page_id, string $target, ?int $status, string $error = ''): void {
    $this->container->get('database')->insert('sitehealth_link')->fields([
      'project_id' => $this->project->id(),
      'scan_run_id' => $run_id,
      'source_page_id' => $page_id,
      'target_url' => $target,
      'target_url_hash' => hash('sha256', $target),
      'http_status' => $status,
      'error' => $error,
      'created' => 100,
    ])->execute();
  }

  /**
   * A member starts a scan: run, crawl job, triggerer and htmx navigation.
   */
  public function testMemberStartsScan(): void {
    $this->drupalLogin($this->member);
    $this->actLikeHtmx();
    $path = '/projects/' . $this->project->id() . '/dashboard';
    $this->drupalGet($path, ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', 'form[hx-post]');
    $this->assertSession()->buttonExists('Start scan');

    $response = $this->submitDashboardForm();
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNull($response->getHeader('Location'));
    $location = json_decode((string) $response->getHeader('HX-Location'), TRUE);
    $this->assertIsArray($location);
    $this->assertSame($path, $location['path']);

    $runs = $this->runs();
    $this->assertCount(1, $runs);
    $run = reset($runs);
    $this->assertSame('queued', $run->get('status')->getString());
    $this->assertSame('manual', $run->get('trigger')->getString());
    $this->assertSame((int) $this->member->id(), (int) $run->get('triggered_by')->getString());

    $job = $this->container->get('database')->select('sitehealth_job', 'j')
      ->fields('j')->execute()?->fetchAssoc();
    $this->assertIsArray($job);
    $this->assertSame((int) $run->id(), (int) $job['scan_run_id']);
    $this->assertSame('crawl', $job['type']);
    $this->assertSame('queued', $job['status']);

    // Status messages are in the session and show on the page htmx loads next.
    $this->drupalGet($path, ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->pageTextContains('Scan queued.');
  }

  /**
   * A form loaded before another scan was started leads to a message.
   */
  public function testStaleFormShowsError(): void {
    $this->drupalLogin($this->member);
    $this->actLikeHtmx();
    $path = '/projects/' . $this->project->id() . '/dashboard';
    $this->drupalGet($path, ['query' => ['_wrapper_format' => 'drupal_htmx']]);

    $this->container->get(ScanManager::class)->start($this->project, 'manual', $this->member);
    $response = $this->submitDashboardForm();
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNotNull($response->getHeader('HX-Location'));

    $this->assertCount(1, $this->runs());
    $this->drupalGet($path, ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->pageTextContains('A scan is already active for this project.');
  }

  /**
   * A member cancels an active scan: run cancelled, job gone, start again.
   */
  public function testMemberCancelsScan(): void {
    $this->drupalLogin($this->member);
    $this->actLikeHtmx();
    $path = '/projects/' . $this->project->id() . '/dashboard';

    $run = $this->container->get(ScanManager::class)->start($this->project, 'manual', $this->member);
    $this->assertSame('queued', $run->get('status')->getString());
    $this->assertCount(1, $this->container->get('database')->select('sitehealth_job', 'j')
      ->fields('j')->execute()?->fetchAll() ?? []);

    $this->drupalGet($path, ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->buttonExists('Cancel scan');
    $this->assertSession()->buttonNotExists('Start scan');

    $response = $this->submitDashboardForm('Cancel scan');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNotNull($response->getHeader('HX-Location'));

    $runs = $this->runs();
    $run = reset($runs);
    $this->assertInstanceOf(ScanRun::class, $run);
    $this->assertSame('cancelled', $run->get('status')->getString());
    $this->assertNotSame(0, (int) $run->get('finished')->getString());
    $this->assertSame([], $this->container->get('database')->select('sitehealth_job', 'j')
      ->fields('j')->execute()?->fetchAll() ?? []);

    // The message is in the session and shows on the page htmx loads next.
    $this->drupalGet($path, ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->pageTextContains('Scan cancelled.');
    $this->assertSession()->buttonExists('Start scan');
    $this->assertSession()->buttonNotExists('Cancel scan');

    // A cancel form loaded while the run was active must not overwrite a run
    // that finished meanwhile, and must say so instead of doing nothing.
    $this->container->get(ScanManager::class)->start($this->project, 'manual', $this->member);
    $this->drupalGet($path, ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->buttonExists('Cancel scan');
    $runs = $this->runs();
    $running = end($runs);
    $this->assertInstanceOf(ScanRun::class, $running);
    $running->set('status', 'completed')->set('finished', 300)->save();

    $response = $this->submitDashboardForm('Cancel scan');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNotNull($response->getHeader('HX-Location'));
    $runs = $this->runs();
    $run = end($runs);
    $this->assertInstanceOf(ScanRun::class, $run);
    $this->assertSame('completed', $run->get('status')->getString());
    $this->assertSame(300, (int) $run->get('finished')->getString());

    $this->drupalGet($path, ['query' => ['_wrapper_format' => 'drupal_htmx']]);
    $this->assertSession()->pageTextContains('The scan is no longer active.');
  }

  /**
   * An administrator sees a new status without a cache clear.
   */
  public function testDashboardStatusAndCache(): void {
    $admin = $this->drupalCreateUser(['administer sitehealth projects']);
    $this->drupalLogin($admin);
    $path = '/projects/' . $this->project->id() . '/dashboard';

    $this->drupalGet($path);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'MISS');
    $this->assertSession()->pageTextContains('No scan yet.');
    $this->assertSession()->elementExists('css', 'form[hx-post]');
    $this->drupalGet($path);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');

    $this->container->get(ScanManager::class)->start($this->project, 'manual', $admin);
    $this->drupalGet($path);
    $this->assertSession()->pageTextContains('Queued');
    // An active run swaps the start form for the cancel form.
    $this->assertSession()->buttonNotExists('Start scan');
    $this->assertSession()->buttonExists('Cancel scan');
    $this->assertSession()->pageTextContains('A scan is currently active.');
    $this->assertSession()->linkExists('Refresh status');

    // A completed run shows its page count, its aggregates and the broken
    // links of that run.
    $runs = $this->runs();
    $run = reset($runs);
    $this->assertInstanceOf(ScanRun::class, $run);
    $run->set('status', 'completed')->set('finished', 200)->set('pages_total', 7)
      ->set('score_performance', '87.50')->set('score_seo', NULL)
      ->set('pages_ok', 6)->set('pages_failed', 1)
      ->set('issues_open', 3)->set('issues_new', 2)->set('issues_fixed', 1)
      ->save();
    $page_id = $this->page();
    $this->insertLink((int) $run->id(), $page_id, 'https://www.example.com/broken', 404);
    $this->assertSame((int) $run->id(), (int) $this->container
      ->get(ScanRepository::class)->latestCrawledRun($this->project)?->id());
    $this->drupalGet($path);
    $this->assertSession()->pageTextContains('Completed');
    $this->assertSession()->pageTextContains('7');
    foreach (['Pages scanned successfully', 'Pages failed', 'Open issues', 'New issues', 'Fixed issues'] as $label) {
      $this->assertSession()->pageTextContains($label);
    }
    // The scores are props of the score cards and the trend chart, not server
    // text of this template: a test site renders no island.
    $this->assertSession()->pageTextContains('Broken links found: 1');
    $this->assertSession()->linkByHrefExists('/projects/' . $this->project->id() . '/links');

    // A failed run keeps showing its aggregates and its error.
    $run->set('status', 'failed')->set('error', 'No page could be audited.')->save();
    $this->drupalGet($path);
    $this->assertSession()->pageTextContains('Failed');
    $this->assertSession()->pageTextContains('No page could be audited.');
  }

  /**
   * The table shows the latest crawled run, with a pager.
   */
  public function testBrokenLinksPage(): void {
    $older = $this->createRun(100);
    $newer = $this->createRun(200);
    $page_id = $this->page();
    $this->insertLink((int) $older->id(), $page_id, 'https://www.example.com/old', 404);
    $this->insertLink((int) $newer->id(), $page_id, 'https://www.example.com/removed', 404);
    $this->insertLink((int) $newer->id(), $page_id, 'https://www.example.com/timeout', NULL, 'Timeout');

    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/links');
    $this->assertSession()->statusCodeEquals(200);
    $content = $this->getSession()->getPage()->getContent();
    $this->assertStringNotContainsString('https://www.example.com/old', $content);
    $this->assertSession()->pageTextContains('https://www.example.com/removed');
    $this->assertSession()->pageTextContains('Timeout');
    $this->assertSession()->pageTextContains(
      $this->container->get('date.formatter')->format(200, 'short'),
    );
    $rows = $this->getSession()->getPage()->findAll('css', 'main#main tbody tr');
    $this->assertCount(2, $rows);
    $this->assertSession()->elementTextEquals('css', 'main#main tbody tr:first-child td:last-child', 'Timeout');

    $anchors = (new Crawler($content))->filter('main#main tbody a');
    $this->assertCount(4, $anchors);
    foreach ($anchors as $anchor) {
      $this->assertSame('_blank', $anchor->getAttribute('target'));
      $this->assertSame('nofollow noopener noreferrer', $anchor->getAttribute('rel'));
    }

    // More than one page: the second one shows the remaining rows.
    for ($i = 0; $i < 55; $i++) {
      $this->insertLink((int) $newer->id(), $page_id, 'https://www.example.com/broken-' . $i, 404);
    }
    $this->drupalGet('/projects/' . $this->project->id() . '/links');
    $this->assertSession()->elementExists('css', 'main#main nav.pager');
    $this->assertCount(50, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    $this->drupalGet('/projects/' . $this->project->id() . '/links', ['query' => ['page' => '1']]);
    $this->assertCount(7, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));

    // Loaded through htmx, the pager must not carry the request's htmx
    // parameters: a reload or middle-click would get a bare fragment.
    $this->actLikeHtmx();
    $this->drupalGet('/projects/' . $this->project->id() . '/links', [
      'query' => [
        '_wrapper_format' => 'drupal_htmx',
        'ajax_page_state' => ['libraries' => 'abc'],
      ],
    ]);
    $hrefs = (new Crawler($this->getSession()->getPage()->getContent()))
      ->filter('nav.pager a[href]')
      ->extract(['href']);
    $this->assertNotEmpty($hrefs);
    foreach ($hrefs as $href) {
      $this->assertIsString($href);
      $this->assertStringNotContainsString('_wrapper_format', $href);
      $this->assertStringNotContainsString('ajax_page_state', $href);
    }
  }

  /**
   * Empty states: no crawled scan, or none with broken links.
   */
  public function testEmptyLinksStates(): void {
    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/links');
    $this->assertSession()->pageTextContains('No crawled scan yet.');
    $this->assertSession()->elementNotExists('css', 'main#main table');

    $this->createRun(100);
    $this->drupalGet('/projects/' . $this->project->id() . '/links');
    $this->assertSession()->pageTextContains('No broken links found.');
    $this->assertSession()->elementNotExists('css', 'main#main table');
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\LighthouseReport;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tests the pages list and the detail of one page.
 *
 * The report fixtures are written to the private directory of this test site,
 * which the test installs for itself; the private files of a real site are
 * never read.
 */
#[Group('sitehealth_ui')]
final class PagesScreensTest extends BrowserTestBase {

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
   * The completed run the list shows.
   */
  private ScanRun $run;

  /**
   * {@inheritdoc}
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
    $this->run = ScanRun::create([
      'project' => $this->project->id(),
      'status' => 'completed',
      'created' => 100,
      'pages_total' => 2,
    ]);
    $this->run->save();
  }

  /**
   * The list: the newest completed run, its scores, failures and sorting.
   */
  public function testPagesList(): void {
    $a = $this->page('/a', $this->run, ['score_performance' => '90.00', 'score_accessibility' => '80.00']);
    $this->page('/b', $this->run, ['score_performance' => '70.00', 'status' => 'failed', 'error_reason' => 'Timeout']);
    // A newer, still running run does not change the list.
    $running = ScanRun::create([
      'project' => $this->project->id(),
      'status' => 'running',
      'created' => 200,
      'pages_total' => 5,
    ]);
    $running->save();
    $this->page('/running', $running, ['score_performance' => '10.00']);

    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/pages');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('css', 'main#main h1', 'Pages');
    $this->assertSession()->pageTextContains($this->container->get('date.formatter')->format(100, 'short'));
    $this->assertSession()->pageTextNotContains('/running');

    // The failure reason is shown; a missing score is a dash, not a 0.
    $this->assertSession()->pageTextContains('Timeout');
    $table = $this->getSession()->getPage()->find('css', 'main#main table');
    $this->assertNotNull($table);
    $this->assertSession()->elementExists('css', 'main#main table caption');
    $this->assertCount(2, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:first-child td:nth-child(3)', '90.00');
    // The failed page has a performance score but no accessibility score.
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(2) td:nth-child(3)', '70.00');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(2) td:nth-child(4)', '—');
    $this->assertSession()->linkByHrefExists('/projects/' . $this->project->id() . '/pages/' . $a);

    // The sorted column carries aria-sort, the others say "none".
    $this->assertSession()->elementAttributeContains('css', 'main#main thead th:first-child', 'aria-sort', 'ascending');
    $this->assertSession()->elementAttributeContains('css', 'main#main thead th:nth-child(3)', 'aria-sort', 'none');

    // Sorting by a score: descending by link, missing scores last.
    $this->drupalGet('/projects/' . $this->project->id() . '/pages', [
      'query' => ['sort' => 'performance', 'order' => 'desc'],
    ]);
    $this->assertSession()->elementAttributeContains('css', 'main#main thead th:nth-child(3)', 'aria-sort', 'descending');
    $paths = (new Crawler($this->getSession()->getPage()->getContent()))
      ->filter('main#main tbody tr th a')
      ->extract(['href']);
    $this->assertSame([
      '/projects/' . $this->project->id() . '/pages/' . $a,
      '/projects/' . $this->project->id() . '/pages/' . $this->pageIdOf('/b'),
    ], $paths);

    // An unknown sort, an array value and an unknown order fall back to the
    // default without an error.
    foreach ([['sort' => 'notes'], ['sort' => ['path']], ['order' => 'sideways']] as $query) {
      $this->drupalGet('/projects/' . $this->project->id() . '/pages', ['query' => $query]);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementAttributeContains('css', 'main#main thead th:first-child', 'aria-sort', 'ascending');
    }

    // The default sort is left out of the URL, and the sort links carry no
    // pager page.
    $hrefs = (new Crawler($this->getSession()->getPage()->getContent()))
      ->filter('main#main thead th a')
      ->extract(['href']);
    $this->assertCount(5, $hrefs);
    foreach ($hrefs as $href) {
      $this->assertIsString($href);
      $this->assertStringNotContainsString('page=', $href);
    }
    $this->assertStringEndsWith('/pages?sort=performance', $hrefs[1]);
  }

  /**
   * Empty states: no run, no completed run and no page results.
   */
  public function testPagesEmptyStates(): void {
    $this->drupalLogin($this->member);
    $path = '/projects/' . $this->project->id() . '/pages';

    // A completed run without page results.
    $this->drupalGet($path);
    $this->assertSession()->pageTextContains('The scan found no page results.');
    $this->assertSession()->elementNotExists('css', 'main#main table');

    // Only a running run.
    $this->run->set('status', 'running')->save();
    $this->drupalGet($path);
    $this->assertSession()->pageTextContains('No completed scan yet.');

    // No run at all.
    $this->run->delete();
    $this->drupalGet($path);
    $this->assertSession()->pageTextContains('No scan yet.');
  }

  /**
   * The detail: scores, the run date, issues, audits and the 404.
   */
  public function testPageDetail(): void {
    $uri = $this->writeReport(1, 1, [
      'lighthouse' => [
        'audits' => [
          'render-blocking' => [
            'score' => 0.2,
            'title' => 'Eliminate render-blocking resources',
            'displayValue' => '1.5 s',
          ],
          'manual-check' => ['score' => 0, 'scoreDisplayMode' => 'manual', 'title' => 'Manual check'],
          'ok-audit' => ['score' => 1, 'title' => 'Passing'],
        ],
        'categories' => [
          'performance' => [
            'auditRefs' => [['id' => 'render-blocking'], ['id' => 'ok-audit'], ['id' => 'manual-check']],
          ],
          'seo' => ['auditRefs' => [['id' => 'ok-audit']]],
        ],
      ],
    ]);
    $page_id = $this->page('/a', $this->run, [
      'score_performance' => '90.00',
      'score_seo' => NULL,
      'report_uri' => $uri,
    ]);
    $this->issue($page_id, 'image-alt', 'critical', "Images need a text alternative.\nFix the alt attribute.");
    $this->issue($page_id, 'fixed-rule', 'minor', 'Already fixed', 'fixed');

    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/pages/' . $page_id);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('css', 'main#main h1', '/a');
    $crumbs = $this->getSession()->getPage()->findAll('css', 'main#main nav ol li');
    $this->assertSame(['Projects /', 'Alpha <b>site</b> /', 'Pages /', '/a'], array_map(
      static fn ($li): string => $li->getText(),
      $crumbs,
    ));
    $this->assertSession()->linkByHrefExists('/projects/' . $this->project->id() . '/pages');
    $this->assertSession()->linkByHrefExists('https://www.example.com/a');

    // Both the mobile score and its dash, with the run date and the failure.
    $this->assertSession()->pageTextContains('Mobile');
    $this->assertSession()->pageTextContains('90.00');
    $this->assertSession()->pageTextContains('—');
    $this->assertSession()->pageTextNotContains('Desktop');
    $this->assertSession()->pageTextContains($this->container->get('date.formatter')->format(100, 'short'));

    // The open issue, with its severity, help text, selector and details; the
    // fixed one is not part of the page.
    $this->assertSession()->pageTextContains('Critical');
    $this->assertSession()->pageTextContains('Images need a text alternative.');
    $this->assertSession()->pageTextContains('Fix the alt attribute.');
    $this->assertSession()->pageTextContains('img.image-alt');
    $this->assertSession()->pageTextNotContains('Already fixed');

    // The failed audits of the mobile report, grouped; manual audits are not
    // failures, and a category without one is not shown.
    $this->assertSession()->pageTextContains('Lighthouse audits');
    $this->assertSession()->pageTextContains('Eliminate render-blocking resources');
    $this->assertSession()->pageTextContains('1.5 s');
    $this->assertSession()->pageTextNotContains('Manual check');
    $this->assertSession()->pageTextNotContains('Passing');

    // A result without a report says so.
    $this->page('/b', $this->run, ['score_performance' => '50.00']);
    $this->drupalGet('/projects/' . $this->project->id() . '/pages/' . $this->pageIdOf('/b'));
    $this->assertSession()->pageTextContains('The Lighthouse report is not available.');
  }

  /**
   * Open issues stay on the detail after retention removed the last result.
   *
   * Without a result and without an issue the detail says "No result for this
   * page yet." and claims nothing more: "No open accessibility issues" needs a
   * result.
   */
  public function testPageDetailWithoutStoredResult(): void {
    $page_id = $this->page('/a', $this->run);
    $this->issue($page_id, 'image-alt', 'critical', "Images need a text alternative.\nFix the alt attribute.");
    $this->container->get('database')->delete('sitehealth_page_result')
      ->condition('page_id', $page_id)
      ->execute();

    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/pages/' . $page_id);
    $this->assertSession()->statusCodeEquals(200);
    // No scores, but the issues are still there.
    $this->assertSession()->pageTextContains('No result for this page yet.');
    $this->assertSession()->pageTextContains('Images need a text alternative.');
    $this->assertSession()->pageTextContains('img.image-alt');
    $this->assertSession()->elementExists('css', 'main#main table');
    $this->assertSession()->pageTextNotContains('The Lighthouse report is not available.');

    // The same retention without an issue.
    $empty = $this->page('/b', $this->run);
    $this->container->get('database')->delete('sitehealth_page_result')
      ->condition('page_id', $empty)
      ->execute();

    $this->drupalGet('/projects/' . $this->project->id() . '/pages/' . $empty);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('No result for this page yet.');
    // "No open accessibility issues" needs a result: it is not claimed here.
    $this->assertSession()->pageTextNotContains('No open accessibility issues.');
    $this->assertSession()->elementNotExists('css', 'main#main table');
  }

  /**
   * A page of another project is a 404, not a 403; non-members get 403.
   */
  public function testPageDetailAccess(): void {
    $page_id = $this->page('/a', $this->run);
    $other = Project::create(['name' => 'Other', 'base_url' => 'https://other.example.com']);
    $other->save();
    $other_run = ScanRun::create(['project' => $other->id(), 'status' => 'completed', 'created' => 100]);
    $other_run->save();
    $other_page = $this->page('/a', $other_run);

    $this->drupalLogin($this->drupalCreateUser(['access sitehealth']));
    $this->drupalGet('/projects/' . $this->project->id() . '/pages/' . $page_id);
    $this->assertSession()->statusCodeEquals(403);

    // A member of the project asking for another project's page.
    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/pages/' . $other_page);
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet('/projects/' . $this->project->id() . '/pages/9999');
    $this->assertSession()->statusCodeEquals(404);
    // The route only takes digits.
    $this->drupalGet('/projects/' . $this->project->id() . '/pages/abc');
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Untrusted text of a scanned page and an invalid sort are escaped.
   */
  public function testEscaping(): void {
    $path = '/"><script>alert(1)</script>';
    $page_id = $this->page($path, $this->run);
    $this->issue($page_id, 'xss-rule', 'serious', "<b>bold</b>\n<img src=x onerror=alert(1)>");

    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/pages');
    $content = $this->getSession()->getPage()->getContent();
    $this->assertStringNotContainsString('<script>alert(1)</script>', $content);
    $this->assertStringContainsString('&lt;script&gt;', $content);

    $this->drupalGet('/projects/' . $this->project->id() . '/pages/' . $page_id);
    $content = $this->getSession()->getPage()->getContent();
    $this->assertStringNotContainsString('<img src=x', $content);
    $this->assertStringNotContainsString('<b>bold</b>', $content);
    $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $content);
  }

  /**
   * Sort and pager links stay clean on an htmx request.
   */
  public function testCleanLinksOnHtmxRequest(): void {
    for ($i = 0; $i < 55; $i++) {
      $this->page('/page-' . $i, $this->run);
    }
    $this->drupalLogin($this->member);
    $this->getSession()->setRequestHeader('HX-Request', 'true');
    $this->getSession()->setRequestHeader('HX-Target', 'main');
    $this->drupalGet('/projects/' . $this->project->id() . '/pages', [
      'query' => [
        '_wrapper_format' => 'drupal_htmx',
        'ajax_page_state' => ['libraries' => 'abc'],
      ],
    ]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', '#app-shell');

    // A main-content-only response has no #main wrapper.
    $links = (new Crawler($this->getSession()->getPage()->getContent()))->filter('a[href]');
    $this->assertGreaterThan(1, $links->count());
    foreach ($links as $link) {
      $href = $link->getAttribute('href');
      $this->assertStringNotContainsString('_wrapper_format', $href);
      $this->assertStringNotContainsString('ajax_page_state', $href);
    }
  }

  /**
   * Reading a report stays inside the report directory.
   *
   * A unit test cannot show this: without a real private file system every URI
   * reads as NULL, with or without the ".." guard.
   */
  public function testReportReadingStaysInItsDirectory(): void {
    $report = [
      'lighthouse' => [
        'audits' => ['escaped' => ['score' => 0.5, 'title' => 'Escaped audit', 'displayValue' => '1.0 s']],
        'categories' => ['performance' => ['auditRefs' => [['id' => 'escaped']]]],
      ],
    ];
    $expected = [
      'performance' => [['title' => 'Escaped audit', 'value' => '1.0 s']],
      'accessibility' => [],
      'best-practices' => [],
      'seo' => [],
    ];
    $file_system = $this->container->get('file_system');
    $directory = 'private://sitehealth/reports';
    $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    // A valid report beside the report directory, so a ".." path finds a file.
    $escape = 'private://sitehealth/escape.json.gz';
    $file_system->saveData((string) gzencode((string) json_encode($report)), $escape, FileExists::Replace);
    $traversal = 'private://sitehealth/reports/../escape.json.gz';

    // The traversal target is a readable report: read directly, both URIs
    // yield the failing audit. The second read is the one fromUri() performs,
    // so without the ".." guard fromUri() would return it and fail below.
    $this->assertSame($expected, LighthouseReport::fromGzip((string) file_get_contents($escape)));
    $this->assertSame($expected, LighthouseReport::fromGzip(
      (string) file_get_contents($traversal, FALSE, NULL, 0, LighthouseReport::MAX_BYTES + 1),
    ));

    // Climbing out of the directory and a path outside it are both rejected.
    $this->assertNull(LighthouseReport::fromUri($traversal));
    $this->assertNull(LighthouseReport::fromUri($escape));

    // A report below the directory is read.
    $below = $this->writeReport(1, 1, $report);
    $this->assertSame($expected, LighthouseReport::fromUri($below));
  }

  /**
   * Creates a page result of a run and returns the page ID.
   *
   * @param array<string, mixed> $values
   *   Column values that replace the defaults.
   */
  private function page(string $path, ScanRun $run, array $values = []): int {
    $db = $this->container->get('database');
    $page_id = (int) $db->insert('sitehealth_page')->fields([
      'project_id' => (int) $run->get('project')->getString(),
      'url' => 'https://www.example.com' . $path,
      'url_hash' => hash('sha256', $path . $run->id()),
      'path' => $path,
      'active' => 1,
      'first_seen' => 100,
      'last_seen' => 100,
    ])->execute();
    $db->insert('sitehealth_page_result')->fields($values + [
      'page_id' => $page_id,
      'scan_run_id' => (int) $run->id(),
      'status' => 'ok',
      'form_factor' => 'mobile',
      'created' => 100,
    ])->execute();
    return $page_id;
  }

  /**
   * Returns the ID of the page with the given path.
   */
  private function pageIdOf(string $path): int {
    $id = $this->container->get('database')->select('sitehealth_page', 'p')
      ->fields('p', ['id'])
      ->condition('p.path', $path)
      ->execute()
      ?->fetchField();
    return is_numeric($id) ? (int) $id : 0;
  }

  /**
   * Inserts one issue of a page.
   */
  private function issue(int $page_id, string $rule, string $impact, string $summary, string $status = 'open'): void {
    $this->container->get('database')->insert('sitehealth_issue')->fields([
      'project_id' => $this->project->id(),
      'page_id' => $page_id,
      'hash' => hash('sha256', $rule . $page_id . $summary),
      'source' => 'axe',
      'rule_id' => $rule,
      'impact' => $impact,
      'selector' => 'img.' . $rule,
      'summary' => $summary,
      'help_url' => 'https://dequeuniversity.com/rules/axe/' . $rule,
      'status' => $status,
      'first_seen_scan' => (int) $this->run->id(),
      'last_seen_scan' => (int) $this->run->id(),
    ])->execute();
  }

  /**
   * Writes a report fixture to the private directory of this test site.
   *
   * @param array<string, mixed> $report
   *   The report, as the worker stores it.
   *
   * @return string
   *   The report URI.
   */
  private function writeReport(int $run_id, int $page_id, array $report): string {
    $directory = 'private://sitehealth/reports/' . $this->project->id() . '/' . $run_id;
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $uri = $directory . '/' . $page_id . '-mobile.json.gz';
    $this->container->get('file_system')->saveData((string) gzencode((string) json_encode($report)), $uri, FileExists::Replace);
    return $uri;
  }

}

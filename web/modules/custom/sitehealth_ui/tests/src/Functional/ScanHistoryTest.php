<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the scan history of a project.
 */
#[Group('sitehealth_ui')]
final class ScanHistoryTest extends BrowserTestBase {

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
   * The history: status, trigger, counts, scores and their deltas.
   */
  public function testHistory(): void {
    $this->createRun([
      'status' => 'completed',
      'created' => 100,
      'finished' => 150,
      'triggered_by' => $this->member->id(),
      'score_performance' => '80.00',
      'score_accessibility' => '90.00',
      'pages_ok' => 5,
      'pages_failed' => 1,
      'issues_open' => 3,
      'issues_new' => 2,
      'issues_fixed' => 1,
    ]);
    $this->createRun([
      'status' => 'completed',
      'created' => 200,
      'finished' => 250,
      'trigger' => 'schedule',
      'score_performance' => '85.00',
      'score_accessibility' => '90.00',
      'score_seo' => '70.00',
      'pages_ok' => 6,
      'pages_failed' => 0,
    ]);
    $this->createRun([
      'status' => 'failed',
      'created' => 300,
      'error' => 'No page could be audited.',
      'pages_ok' => 0,
      'pages_failed' => 6,
    ]);
    $this->createRun(['status' => 'running', 'created' => 400, 'pages_total' => 7]);

    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/scans');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('css', 'main#main h1', 'Scan history');
    $this->assertCount(4, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    $this->assertSession()->elementExists('css', 'main#main table caption');

    // The column titles: the field labels of a run, as on the dashboard.
    foreach ([
      'Created', 'Scan status', 'Scan trigger', 'Triggered by', 'Pages scanned successfully',
      'Pages failed', 'Performance', 'Accessibility', 'Best practices', 'SEO',
      'Open issues', 'New issues', 'Fixed issues',
    ] as $label) {
      $this->assertSession()->pageTextContains($label);
    }

    // Newest first: the running run, the failed one with its error, then the
    // two completed ones.
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(1)', 'Running');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(2)', 'Failed');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(2)', 'No page could be audited.');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(3)', 'Completed');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(3)', 'Scheduled');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(4)', 'Manual');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(4)', $this->member->getDisplayName());
    // Without an account, only the trigger is shown.
    $this->assertSession()->elementTextNotContains('css', 'main#main tbody tr:nth-child(3)', 'Triggered by');

    // A run without aggregates has no scores and no counts.
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(1) td:nth-child(6)', '—');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(2) td:nth-child(5)', '6');

    // The delta to the previous completed run, as text with a sign.
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(3) td:nth-child(6)', '+5');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(3) td:nth-child(7)', '±0');
    // The oldest completed run has no predecessor, and no score to compare.
    $this->assertSession()->elementTextNotContains('css', 'main#main tbody tr:nth-child(4) td:nth-child(6)', '+');

    // A drop is a minus sign, never only a colour.
    $run = ScanRun::create([
      'project' => $this->project->id(),
      'status' => 'completed',
      'created' => 500,
      'score_performance' => '82.50',
    ]);
    $run->save();
    $this->drupalGet('/projects/' . $this->project->id() . '/scans');
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(1) td:nth-child(6)', "\u{2212}2.5");
  }

  /**
   * An empty history, and the deltas across the pager.
   */
  public function testHistoryPaging(): void {
    $this->drupalLogin($this->member);
    $this->drupalGet('/projects/' . $this->project->id() . '/scans');
    $this->assertSession()->pageTextContains('No scan runs yet.');
    $this->assertSession()->elementNotExists('css', 'main#main table');

    // 26 completed runs: the oldest run of the first page compares with a run
    // on the second page.
    for ($i = 1; $i <= 26; $i++) {
      $run = ScanRun::create([
        'project' => $this->project->id(),
        'status' => 'completed',
        'created' => $i * 100,
        'score_performance' => sprintf('%d.00', $i),
      ]);
      $run->save();
    }
    $this->drupalGet('/projects/' . $this->project->id() . '/scans');
    $this->assertCount(25, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    $this->assertSession()->elementExists('css', 'main#main nav.pager');
    // The last row of the first page is run 2, its predecessor (run 1) is on
    // the next page.
    $this->assertSession()->elementTextContains('css', 'main#main tbody tr:nth-child(25) td:nth-child(6)', '+1');

    $this->drupalGet('/projects/' . $this->project->id() . '/scans', ['query' => ['page' => '1']]);
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    $this->assertSession()->elementTextNotContains('css', 'main#main tbody tr:nth-child(1) td:nth-child(6)', '+');

    // A page number past the end redirects to the last page: two pages here.
    $this->drupalGet('/projects/' . $this->project->id() . '/scans', ['query' => ['page' => '99']]);
    $this->assertStringContainsString('page=1', $this->getSession()->getCurrentUrl());
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    $this->assertSession()->elementExists('css', 'main#main nav.pager');
    $this->assertSession()->pageTextNotContains('No scan runs yet.');
  }

  /**
   * A page past the end of a single-page history redirects to the first one.
   */
  public function testHistoryOutOfRangeSinglePage(): void {
    for ($i = 1; $i <= 20; $i++) {
      $this->createRun(['status' => 'completed', 'created' => $i * 100]);
    }
    $this->drupalLogin($this->member);
    // Without the redirect the entity pager would return no rows and core
    // renders no pager for a single page: an empty screen with nothing.
    $this->drupalGet('/projects/' . $this->project->id() . '/scans', ['query' => ['page' => '1']]);
    $this->assertStringNotContainsString('page=', $this->getSession()->getCurrentUrl());
    $this->assertCount(20, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    $this->assertSession()->pageTextNotContains('No scan runs yet.');
  }

  /**
   * An invalid page number redirects to the history without a page number.
   */
  public function testHistoryInvalidPage(): void {
    for ($i = 1; $i <= 3; $i++) {
      $this->createRun(['status' => 'completed', 'created' => $i * 100]);
    }
    $this->drupalLogin($this->member);
    // A negative, a non-numeric and an array page number would offset the
    // pager's query by an invalid value, which the database rejects. A page
    // number of twenty digits overflows the offset the same way.
    foreach ([['page' => '-1'], ['page' => 'abc'], ['page' => ['-1']], ['page' => '99999999999999999999']] as $query) {
      $this->drupalGet('/projects/' . $this->project->id() . '/scans', ['query' => $query]);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertStringNotContainsString('page=', $this->getSession()->getCurrentUrl());
      $this->assertCount(3, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
      $this->assertSession()->pageTextNotContains('No scan runs yet.');
    }
  }

  /**
   * Saves a scan run.
   *
   * @param array<string, mixed> $values
   *   Field values that replace the defaults.
   */
  private function createRun(array $values = []): void {
    $run = ScanRun::create($values + ['project' => $this->project->id()]);
    $run->save();
  }

}

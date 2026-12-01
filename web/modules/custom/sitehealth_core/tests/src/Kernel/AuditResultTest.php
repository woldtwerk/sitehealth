<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Scan\ScanManager;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\AuditResultStore;
use Drupal\sitehealth_core\Scan\CrawlResultStore;
use Drupal\sitehealth_core\Scan\LeaseLostException;
use Drupal\sitehealth_core\Scan\ReportStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests audit jobs, their results, reports and run completion.
 */
#[Group('sitehealth_core')]
final class AuditResultTest extends SitehealthKernelTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // KernelTestBase has no private stream wrapper unless one is registered.
    $container->register('stream_wrapper.private', PrivateStream::class)
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    mkdir($this->siteDirectory . '/private', 0775);
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $this->setSetting('sitehealth_worker_token', 'secret');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * A claim carries the page and at most two audits of a run are leased.
   */
  public function testClaimPayloadAndLimit(): void {
    [$project, $run, $urls] = $this->prepare(3, TRUE);
    $storage = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run');
    $other = $this->createScanRun($project);
    $other->set('status', 'running')->save();
    $db = $this->container->get('database');
    $other_job = $db->insert('sitehealth_job')->fields([
      'scan_run_id' => (int) $other->id(),
      'page_id' => 1,
      'type' => 'audit',
      'status' => 'queued',
      'created' => 1,
      'changed' => 1,
    ])->execute();

    $first = $this->claim();
    $second = $this->claim();
    $this->assertSame('audit', $first['type']);
    $this->assertSame('audit', $second['type']);
    $this->assertContains($first['page']['url'], $urls);
    $this->assertContains($second['page']['url'], $urls);
    $this->assertTrue($first['page']['desktop']);
    $this->assertTrue($second['page']['desktop']);
    $this->assertSame('https://www.example.com', $first['project']['baseUrl']);

    // The third job of the run is skipped; the job of the other run is taken.
    $third = $this->claim();
    $this->assertSame((int) $other_job, (int) $third['id']);
    $this->assertSame(204, $this->api('/api/worker/claim')->getStatusCode());

    $fresh = $storage->loadUnchanged($run->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    $this->assertSame('running', $fresh->get('status')->getString());
  }

  /**
   * A result stores both form factors, issues, reports and the aggregates.
   */
  public function testAuditResultStoresEverything(): void {
    [$project, $run] = $this->prepare(1, TRUE);
    $job = $this->claim();
    $issue = $this->issue();
    $body = $this->auditBody([$issue], TRUE, TRUE);
    $response = $this->postResult($job, $body);
    $this->assertSame(204, $response->getStatusCode());

    $db = $this->container->get('database');
    $rows = $db->select('sitehealth_page_result', 'r')->fields('r')
      ->condition('scan_run_id', $run->id())->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(2, $rows);
    foreach ($rows as $row) {
      $this->assertSame('ok', $row['status']);
      $this->assertNotNull($row['report_uri']);
      $this->assertFileExists($this->privatePath((string) $row['report_uri']));
    }
    $mobile = $rows[0]['form_factor'] === 'mobile' ? $rows[0] : $rows[1];
    $desktop = $rows[0]['form_factor'] === 'desktop' ? $rows[0] : $rows[1];
    $this->assertSame('90.00', (string) $mobile['score_performance']);
    $this->assertSame('80.50', (string) $mobile['score_accessibility']);
    $this->assertSame('', (string) $mobile['score_seo']);
    $this->assertSame('1', (string) $mobile['axe_violations']);
    $this->assertSame('0', (string) $mobile['axe_incomplete']);
    $this->assertSame('0', (string) $desktop['axe_violations']);
    $this->assertSame('50.00', (string) $desktop['score_best_practices']);

    $stored = $db->select('sitehealth_issue', 'i')->fields('i')->execute()->fetchAssoc();
    $this->assertIsArray($stored);
    $this->assertSame(hash('sha256', implode("\n", [
      (int) $project->id(), (int) $job['page']['id'], 'image-alt', 'main > img',
    ])), $stored['hash']);
    $this->assertSame('open', $stored['status']);
    $this->assertSame((int) $run->id(), (int) $stored['first_seen_scan']);
    $this->assertNull($stored['fixed_scan']);
    $this->assertSame('critical', $stored['impact']);
    $this->assertSame('main > img', $stored['selector']);

    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    $this->assertSame('completed', $fresh->get('status')->getString());
    $this->assertGreaterThan(0, (int) $fresh->get('finished')->getString());
    $this->assertSame('90.00', $fresh->get('score_performance')->getString());
    $this->assertSame('80.50', $fresh->get('score_accessibility')->getString());
    $this->assertSame('', $fresh->get('score_seo')->getString());
    $this->assertSame(1, (int) $fresh->get('pages_ok')->getString());
    $this->assertSame(0, (int) $fresh->get('pages_failed')->getString());
    $this->assertSame(1, (int) $fresh->get('issues_open')->getString());
    $this->assertSame(1, (int) $fresh->get('issues_new')->getString());
    $this->assertSame(0, (int) $fresh->get('issues_fixed')->getString());
  }

  /**
   * Issues are de-duplicated, reopened, fixed and restored when gone.
   */
  public function testIssueLifecycle(): void {
    [$project, $first] = $this->prepare(1);
    $issue = $this->issue();
    $this->postResult($this->claim(), $this->auditBody([$issue, $issue]));
    $db = $this->container->get('database');
    $this->assertSame(1, $this->countRows('sitehealth_issue'));
    $this->assertSame((int) $first->id(), (int) $this->issueRow()['first_seen_scan']);

    $second = $this->startAndCrawl($project);
    $this->postResult($this->claim(), $this->auditBody([$issue]));
    $this->assertSame(1, $this->countRows('sitehealth_issue'));
    $this->assertSame((int) $first->id(), (int) $this->issueRow()['first_seen_scan']);
    // The store refreshes the description of an issue it sees again.
    $this->container->get('database')->update('sitehealth_issue')
      ->fields(['summary' => 'Changed upstream'])->execute();

    // A run that does not see the issue fixes it.
    $third = $this->startAndCrawl($project);
    $this->postResult($this->claim(), $this->auditBody([]));
    $this->assertSame('fixed', $this->issueRow()['status']);
    $this->assertSame((int) $third->id(), (int) $this->issueRow()['fixed_scan']);

    // Seeing it again reopens it and keeps the original first sighting.
    $fourth = $this->startAndCrawl($project);
    $this->postResult($this->claim(), $this->auditBody([$issue]));
    $this->assertSame('open', $this->issueRow()['status']);
    $this->assertNull($this->issueRow()['fixed_scan']);
    $this->assertSame((int) $first->id(), (int) $this->issueRow()['first_seen_scan']);
    $this->assertSame('Images must have alternative text', $this->issueRow()['summary']);
    $this->assertSame((int) $fourth->id(), (int) $this->issueRow()['last_seen_scan']);

    // A crawl that no longer finds the page marks the issue gone.
    $fifth = $this->startAndCrawl($project, ['https://www.example.com/other']);
    $this->assertSame('gone', $this->issueRow()['status']);
    // A later audit of a page that returns restores it. The crawl-only run is
    // still active, so cancel it before starting another one.
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')
      ->loadUnchanged($fifth->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    $this->manager()->cancel($fresh);
    $this->startAndCrawl($project);
    $this->postResult($this->claim(), $this->auditBody([$issue]));
    $this->assertSame('open', $this->issueRow()['status']);
    $this->assertNull($this->issueRow()['fixed_scan']);
    $this->assertGreaterThan(0, (int) $fifth->id());
  }

  /**
   * Every invalid result is refused with 422 and stores nothing.
   *
   * @param array<string, mixed> $overrides
   *   Fields of an otherwise valid result.
   */
  #[DataProvider('invalidAuditProvider')]
  public function testInvalidAudit(array $overrides): void {
    [, $run] = $this->prepare(1);
    $job = $this->claim();
    $body = array_replace($this->auditBody(), $overrides);
    $response = $this->postResult($job, $body);
    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $this->assertSame(0, $this->countRows('sitehealth_page_result'));
    $this->assertSame(0, $this->countRows('sitehealth_issue'));
    $row = $this->container->get('database')->select('sitehealth_job', 'j')->fields('j')
      ->condition('id', $job['id'])->execute()->fetchAssoc();
    $this->assertIsArray($row);
    $this->assertSame('leased', $row['status']);
    $this->assertSame($job['token'], $row['lease_token']);
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    $this->assertSame('running', $fresh->get('status')->getString());
  }

  /**
   * The result bodies that must be refused.
   *
   * @return array<string, array{array<string, mixed>}>
   *   The cases, keyed by name.
   */
  public static function invalidAuditProvider(): array {
    $audit = [
      'formFactor' => 'mobile',
      'scores' => ['performance' => 90, 'accessibility' => 80.5, 'bestPractices' => 100, 'seo' => NULL],
    ];
    $valid = [
      'status' => 'completed',
      'audits' => [$audit],
      'axe' => [
        'violations' => 0,
        'incomplete' => 0,
        'issues' => [],
      ],
    ];
    $issue = [
      'rule' => 'image-alt',
      'impact' => 'critical',
      'selector' => 'main > img',
      'summary' => 'Fix it',
      'helpUrl' => 'https://dequeuniversity.com/rules/image-alt',
    ];
    $not_base64 = str_repeat('not base64!', 10);
    return [
      'unknown status' => [['status' => 'weird']],
      'audits missing' => [['audits' => NULL]],
      'audits not a list' => [['audits' => ['formFactor' => 'mobile']]],
      'no audits' => [['audits' => []]],
      'too many audits' => [['audits' => [$audit, $audit, $audit]]],
      'two mobile audits' => [['audits' => [$audit, $audit]]],
      'unknown form factor' => [['audits' => [['formFactor' => 'tablet'] + $audit]]],
      'audit not an object' => [['audits' => [42]]],
      'scores missing' => [['audits' => [['scores' => NULL] + $audit]]],
      'score missing key' => [['audits' => [['scores' => ['performance' => 1]] + $audit]]],
      'score not a number' => [['audits' => [['scores' => ['performance' => '90'] + $audit['scores']] + $audit]]],
      'score below zero' => [['audits' => [['scores' => ['performance' => -1] + $audit['scores']] + $audit]]],
      'score above 100' => [['audits' => [['scores' => ['performance' => 101] + $audit['scores']] + $audit]]],
      'report not a string' => [['audits' => [['report' => 5] + $audit]]],
      'report not base64' => [['audits' => [['report' => $not_base64] + $audit]]],
      'report without gzip magic' => [['audits' => [['report' => base64_encode('plain json')] + $audit]]],
      'report too large' => [['audits' => [['report' => str_repeat('A', 5242881)] + $audit]]],
      'axe missing' => [['axe' => NULL]],
      'violations not an integer' => [['axe' => ['violations' => 1.5] + $valid['axe']]],
      'violations negative' => [['axe' => ['violations' => -1] + $valid['axe']]],
      'violations too large' => [['axe' => ['violations' => 1000001] + $valid['axe']]],
      'incomplete invalid' => [['axe' => ['incomplete' => '1'] + $valid['axe']]],
      'issues not a list' => [['axe' => ['issues' => $issue] + $valid['axe']]],
      'too many issues' => [['axe' => ['issues' => array_fill(0, 5001, $issue)] + $valid['axe']]],
      'issue not an object' => [['axe' => ['issues' => [1]] + $valid['axe']]],
      'rule too long' => [['axe' => ['issues' => [['rule' => str_repeat('a', 129)] + $issue]] + $valid['axe']]],
      'rule empty' => [['axe' => ['issues' => [['rule' => ''] + $issue]] + $valid['axe']]],
      'impact invalid' => [['axe' => ['issues' => [['impact' => 'urgent'] + $issue]] + $valid['axe']]],
      'selector too long' => [['axe' => ['issues' => [['selector' => str_repeat('a', 2001)] + $issue]] + $valid['axe']]],
      'summary not a string' => [['axe' => ['issues' => [['summary' => 5] + $issue]] + $valid['axe']]],
      'help URL invalid' => [['axe' => ['issues' => [['helpUrl' => 'ftp://example.com'] + $issue]] + $valid['axe']]],
      'help URL too long' => [
        ['axe' => ['issues' => [['helpUrl' => 'https://example.com/' . str_repeat('a', 600)] + $issue]] + $valid['axe']],
      ],
    ];
  }

  /**
   * A stale token, a cancelled run and a wrong job type stay conflicts.
   */
  public function testConflicts(): void {
    [, $run] = $this->prepare(2);
    $job = $this->claim();
    $path = '/api/worker/jobs/' . $job['id'] . '/result';
    $body = $this->auditBody();
    $this->assertSame(409, $this->api($path, ['leaseToken' => 'stale'] + $body)->getStatusCode());
    $this->assertSame(204, $this->postResult($job, $body)->getStatusCode());
    $this->assertSame(409, $this->postResult($job, $body)->getStatusCode());

    $other = $this->claim();
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    // Cancelled out of band: the job is leased, but the run is not active.
    $fresh->set('status', 'cancelled')->save();
    $this->assertSame(409, $this->postResult($other, $body)->getStatusCode());

    // A missing job is a conflict, whatever the body looks like.
    $this->assertSame(409, $this->api('/api/worker/jobs/999999/result', [
      'leaseToken' => 'anything',
    ] + $body)->getStatusCode());

    // Each store rejects a job of the other type.
    $project = $this->createProject();
    $crawl_run = $this->manager()->start($project);
    $crawl_job = $this->claim();
    try {
      $this->container->get(AuditResultStore::class)->store(
        (int) $crawl_job['id'], $crawl_job['token'], (object) $body,
      );
      $this->fail('An audit store must reject a crawl job.');
    }
    catch (LeaseLostException) {
      // Expected.
    }
    try {
      $this->container->get(CrawlResultStore::class)->store(
        (int) $other['id'], $other['token'], (object) [
          'status' => 'completed',
          'pages' => ['https://www.example.com/'],
          'brokenLinks' => [],
        ],
      );
      $this->fail('A crawl store must reject an audit job.');
    }
    catch (LeaseLostException) {
      // Expected.
    }
    $this->manager()->cancel($crawl_run);
  }

  /**
   * Aggregates average the ok mobile rows and exclude failed pages.
   */
  public function testAggregates(): void {
    [$project] = $this->prepare(2);
    $first = $this->claim();
    $this->postResult($first, $this->auditBody());
    for ($attempt = 1; $attempt <= 3; $attempt++) {
      $second = $this->claim();
      $response = $this->postResult($second, [
        'leaseToken' => $second['token'],
        'status' => 'failed',
        'error' => 'Browser crashed',
      ]);
      $this->assertSame(204, $response->getStatusCode());
    }
    $runs = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')
      ->loadByProperties(['project' => $project->id()]);
    $run = reset($runs);
    $this->assertInstanceOf(ScanRun::class, $run);
    $this->assertSame('completed', $run->get('status')->getString());
    $this->assertSame(1, (int) $run->get('pages_ok')->getString());
    $this->assertSame(1, (int) $run->get('pages_failed')->getString());
    $this->assertSame('90.00', $run->get('score_performance')->getString());

    $failed = $this->container->get('database')->select('sitehealth_page_result', 'r')
      ->fields('r')->condition('status', 'failed')->execute()->fetchAssoc();
    $this->assertIsArray($failed);
    $this->assertSame('mobile', $failed['form_factor']);
    $this->assertSame('Browser crashed', $failed['error_reason']);
    $this->assertNull($failed['report_uri']);
  }

  /**
   * An audit that failed for good via expiry records one failed page.
   */
  public function testFinalFailureViaExpiry(): void {
    [, $run] = $this->prepare(1);
    $job = $this->claim();
    $db = $this->container->get('database');
    $db->update('sitehealth_job')->fields([
      'attempts' => 3,
      'status' => 'leased',
      'lease_expires' => 0,
      'lease_token' => $job['token'],
    ])->condition('id', $job['id'])->execute();
    // Claiming releases expired leases first.
    $this->assertSame(204, $this->api('/api/worker/claim')->getStatusCode());

    $row = $db->select('sitehealth_page_result', 'r')->fields('r')->execute()->fetchAssoc();
    $this->assertIsArray($row);
    $this->assertSame('failed', $row['status']);
    $this->assertSame('The job lease expired.', $row['error_reason']);
    $this->assertSame('mobile', $row['form_factor']);
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    $this->assertSame('failed', $fresh->get('status')->getString());
    $this->assertSame('No page could be audited.', $fresh->get('error')->getString());
    $this->assertSame(1, (int) $fresh->get('pages_failed')->getString());
    $this->assertSame(0, (int) $fresh->get('pages_ok')->getString());
  }

  /**
   * Reports are pruned to five runs per page and removed on delete.
   */
  public function testReportPruningAndCleanup(): void {
    [$project, $run] = $this->prepare(1);
    $report_store = $this->container->get(ReportStore::class);
    $db = $this->container->get('database');
    $page_id = (int) $db->select('sitehealth_page', 'p')->fields('p', ['id'])
      ->condition('project_id', $project->id())->execute()->fetchField();
    $body = base64_encode(gzencode('{"lighthouse":{}}'));

    $runs = [$run];
    for ($i = 0; $i < 6; $i++) {
      $runs[] = $this->createScanRun($project);
    }
    foreach ($runs as $index => $one_run) {
      $uri = $report_store->store((int) $project->id(), (int) $one_run->id(), $page_id, 'mobile', $body);
      $this->assertNotNull($uri);
      $db->insert('sitehealth_page_result')->fields([
        'page_id' => $page_id,
        'scan_run_id' => $one_run->id(),
        'status' => 'ok',
        'form_factor' => 'mobile',
        'report_uri' => $uri,
        'created' => 1,
      ])->execute();
      $this->assertFileExists($this->privatePath($uri));
    }
    $report_store->prunePage($page_id);

    $rows = $db->select('sitehealth_page_result', 'r')->fields('r', ['scan_run_id', 'report_uri'])
      ->condition('page_id', $page_id)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $by_run = [];
    foreach ($rows as $row) {
      $by_run[(int) $row['scan_run_id']] = $row['report_uri'];
    }
    $this->assertCount(7, $by_run);
    $this->assertCount(5, array_filter($by_run));
    $this->assertNotNull($by_run[(int) end($runs)->id()]);
    $oldest = $runs[0];
    $this->assertNull($by_run[(int) $oldest->id()]);

    // Deleting a run removes its directory, deleting a project the rest.
    $oldest->delete();
    $this->assertDirectoryDoesNotExist(
      $this->privatePath(sprintf('private://sitehealth/reports/%d/%d', $project->id(), $oldest->id())),
    );
    $project->delete();
    $this->assertDirectoryDoesNotExist(
      $this->privatePath(sprintf('private://sitehealth/reports/%d', $project->id())),
    );
  }

  /**
   * Without a private file system the result is stored with no report.
   */
  public function testReportWithoutPrivateFileSystem(): void {
    [, $run] = $this->prepare(1);
    $this->setSetting('file_private_path', NULL);
    $job = $this->claim();
    $this->assertSame(204, $this->postResult($job, $this->auditBody([], FALSE, TRUE))->getStatusCode());
    $row = $this->container->get('database')->select('sitehealth_page_result', 'r')
      ->fields('r')->condition('scan_run_id', $run->id())->execute()->fetchAssoc();
    $this->assertIsArray($row);
    $this->assertNull($row['report_uri']);
  }

  /**
   * A repeated upload is a conflict and leaves the stored report alone.
   */
  public function testRepeatedResultKeepsReport(): void {
    [, $run] = $this->prepare(2);
    $job = $this->claim();
    $body = $this->auditBody([], FALSE, TRUE);
    $this->assertSame(204, $this->postResult($job, $body)->getStatusCode());
    $query = $this->container->get('database')->select('sitehealth_page_result', 'r')
      ->fields('r', ['report_uri'])->condition('scan_run_id', $run->id());
    $uri = (string) $query->execute()->fetchField();
    $this->assertFileExists($this->privatePath($uri));

    $this->assertSame(409, $this->postResult($job, $body)->getStatusCode());
    $this->assertFileExists($this->privatePath($uri));
    // The rejected upload's own file is gone again.
    $this->assertSame(
      [basename($uri)],
      array_values(array_diff((array) scandir(dirname($this->privatePath($uri))), ['.', '..'])),
    );
  }

  /**
   * Creates a project with a crawl run whose audit jobs are queued.
   *
   * @return array{0: \Drupal\sitehealth_core\Entity\Project, 1: \Drupal\sitehealth_core\Entity\ScanRun, 2: list<string>}
   *   The project, the run and the page URLs.
   */
  private function prepare(int $count = 1, bool $desktop = FALSE): array {
    $project = $this->createProject();
    $project->set('audit_desktop', $desktop)->save();
    $run = $this->manager()->start($project);
    $urls = [];
    for ($i = 0; $i < $count; $i++) {
      $urls[] = 'https://www.example.com/page-' . $i;
    }
    $crawl = $this->claim();
    $this->assertSame('crawl', $crawl['type']);
    $response = $this->postResult($crawl, [
      'leaseToken' => $crawl['token'],
      'status' => 'completed',
      'pages' => $urls,
      'brokenLinks' => [],
    ]);
    $this->assertSame(204, $response->getStatusCode());
    return [$project, $run, $urls];
  }

  /**
   * Starts a new run and stores a crawl result with the given pages.
   */
  private function startAndCrawl(Project $project, ?array $urls = NULL): ScanRun {
    $run = $this->manager()->start($project);
    $crawl = $this->claim();
    $response = $this->postResult($crawl, [
      'leaseToken' => $crawl['token'],
      'status' => 'completed',
      'pages' => $urls ?? ['https://www.example.com/page-0'],
      'brokenLinks' => [],
    ]);
    $this->assertSame(204, $response->getStatusCode());
    return $run;
  }

  /**
   * The issue row of the test project.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function issueRow(): array {
    $row = $this->container->get('database')->select('sitehealth_issue', 'i')
      ->fields('i')->execute()->fetchAssoc();
    $this->assertIsArray($row);
    return $row;
  }

  /**
   * Builds one axe violation.
   *
   * @return array<string, mixed>
   *   The issue.
   */
  private function issue(): array {
    return [
      'rule' => 'image-alt',
      'impact' => 'critical',
      'selector' => 'main > img',
      'summary' => 'Images must have alternative text',
      'helpUrl' => 'https://dequeuniversity.com/rules/axe/4.14/image-alt',
    ];
  }

  /**
   * Builds a valid audit result body.
   *
   * @param list<array<string, mixed>> $issues
   *   The axe violations.
   * @param bool $desktop
   *   Whether to include a desktop audit.
   * @param bool $reports
   *   Whether to include gzip reports.
   *
   * @return array<string, mixed>
   *   The body.
   */
  private function auditBody(array $issues = [], bool $desktop = FALSE, bool $reports = FALSE): array {
    $audits = [
      [
        'formFactor' => 'mobile',
        'scores' => ['performance' => 90, 'accessibility' => 80.5, 'bestPractices' => 100, 'seo' => NULL],
      ],
    ];
    if ($desktop) {
      $audits[] = [
        'formFactor' => 'desktop',
        'scores' => ['performance' => 70, 'accessibility' => 60, 'bestPractices' => 50, 'seo' => 40],
      ];
    }
    if ($reports) {
      $encoded = base64_encode(gzencode('{"lighthouse":{},"axe":{}}'));
      foreach ($audits as &$audit) {
        $audit['report'] = $encoded;
      }
    }
    return [
      'status' => 'completed',
      'audits' => $audits,
      'axe' => ['violations' => count($issues), 'incomplete' => 0, 'issues' => $issues],
    ];
  }

  /**
   * Claims the next job and returns its payload.
   *
   * @return array<string, mixed>
   *   The job.
   */
  private function claim(): array {
    $response = $this->api('/api/worker/claim');
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($data);
    $job = $data['job'] ?? NULL;
    $this->assertIsArray($job);
    $db = $this->container->get('database');
    $page_id = $db->select('sitehealth_job', 'j')->fields('j', ['page_id'])
      ->condition('id', $job['id'])->execute()->fetchField();
    $job['page']['id'] = (int) $page_id;
    $job['token'] = $job['leaseToken'];
    return $job;
  }

  /**
   * Posts a result body.
   */
  private function postResult(array $job, array $body): Response {
    $body['leaseToken'] = $job['token'];
    return $this->api('/api/worker/jobs/' . $job['id'] . '/result', $body);
  }

  /**
   * Sends an API request through the HTTP kernel.
   *
   * @param array<string, mixed>|null $body
   *   The JSON body.
   * @param string|null $token
   *   The bearer token.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   */
  private function api(string $path, ?array $body = NULL, ?string $token = 'secret'): Response {
    $content = $body === NULL ? '{}' : json_encode($body, JSON_THROW_ON_ERROR);
    $request = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);
    if ($token !== NULL) {
      $request->headers->set('Authorization', 'Bearer ' . $token);
    }
    $this->container->get('router')->getContext()->setMethod('POST');
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Resolves a report URI to a real path in the test filesystem.
   */
  private function privatePath(string $uri): string {
    return str_replace('private://', $this->siteDirectory . '/private/', $uri);
  }

  /**
   * The scan manager service.
   */
  private function manager(): ScanManager {
    return $this->container->get(ScanManager::class);
  }

}

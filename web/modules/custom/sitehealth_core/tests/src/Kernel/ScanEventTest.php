<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\AuditResultStore;
use Drupal\sitehealth_core\Scan\CrawlResultStore;
use Drupal\sitehealth_core\Scan\JobQueue;
use Drupal\sitehealth_core\Scan\MercurePublisher;
use Drupal\sitehealth_core\Scan\RunCompletion;
use Drupal\sitehealth_core\Scan\ScanEventPublisherInterface;
use Drupal\sitehealth_core\Scan\ScanEvents;
use Drupal\sitehealth_core\Scan\ScanManager;
use Drupal\sitehealth_core\Scan\ScanRepository;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the live events of a scan run.
 */
#[Group('sitehealth_core')]
final class ScanEventTest extends SitehealthKernelTestBase {

  /**
   * The recording publisher.
   */
  private RecordingPublisher $publisher;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->publisher = new RecordingPublisher();
    // The alias and the concrete service: the compiled container may resolve
    // either of them for ScanEvents.
    $this->container->set(ScanEventPublisherInterface::class, $this->publisher);
    $this->container->set(MercurePublisher::class, $this->publisher);
  }

  /**
   * Start, claim, crawl, audit progress and completion, in order.
   */
  public function testScanLifecycle(): void {
    $project = $this->createProject();
    $run = $this->container->get(ScanManager::class)->start($project);
    $project_id = (int) $project->id();
    $topic = '/projects/' . $project_id . '/scan';

    $this->assertSame([
      ['topic' => $topic, 'type' => ScanEvents::TYPE_PROGRESS, 'payload' => ['done' => 0, 'total' => 0]],
    ], $this->publisher->events);

    $crawl = $this->container->get(JobQueue::class)->claim();
    $this->assertIsArray($crawl);
    $this->assertSame(ScanEvents::TYPE_PROGRESS, $this->publisher->events[1]['type']);

    $pages = ['https://www.example.com/', 'https://www.example.com/about'];
    $this->container->get(CrawlResultStore::class)->store((int) $crawl['id'], (string) $crawl['leaseToken'], (object) [
      'status' => 'completed',
      'pages' => $pages,
      'brokenLinks' => [],
    ]);
    $this->assertSame(['done' => 0, 'total' => 2], $this->publisher->events[2]['payload']);

    $queue = $this->container->get(JobQueue::class);
    $audits = $this->container->get(AuditResultStore::class);
    $first = $queue->claim();
    $this->assertIsArray($first);
    $this->assertSame('audit', $first['type']);
    $audits->store((int) $first['id'], (string) $first['leaseToken'], $this->auditResult());

    // One audit is still open: progress, not completion.
    $this->assertSame(ScanEvents::TYPE_PROGRESS, $this->publisher->events[3]['type']);
    $this->assertSame(['done' => 1, 'total' => 2], $this->publisher->events[3]['payload']);

    $second = $queue->claim();
    $this->assertIsArray($second);
    $audits->store((int) $second['id'], (string) $second['leaseToken'], $this->auditResult());

    $this->assertCount(5, $this->publisher->events);
    $this->assertSame(ScanEvents::TYPE_COMPLETED, $this->publisher->events[4]['type']);
    $this->assertSame(['done' => 2, 'total' => 2], $this->publisher->events[4]['payload']);

    $fresh = $this->container->get('entity_type.manager')
      ->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    $this->assertSame('completed', $fresh->get('status')->getString());
  }

  /**
   * A run that fails for good and a cancelled run both complete.
   */
  public function testFailureAndCancel(): void {
    $manager = $this->container->get(ScanManager::class);
    $queue = $this->container->get(JobQueue::class);

    $project = $this->createProject();
    $run = $manager->start($project);
    $job = $queue->claim();
    $this->assertIsArray($job);
    $this->container->get('database')->update('sitehealth_job')
      ->fields(['attempts' => 3])
      ->condition('id', (int) $job['id'])
      ->execute();
    $this->assertTrue($queue->reportFailure((int) $job['id'], (string) $job['leaseToken'], 'Crawl failed'));
    $last = end($this->publisher->events);
    $this->assertIsArray($last);
    $this->assertSame(ScanEvents::TYPE_COMPLETED, $last['type']);

    $this->publisher->events = [];
    $other = $manager->start($this->createProject('Other'));
    $this->publisher->events = [];
    $manager->cancel($other);
    $this->assertCount(1, $this->publisher->events);
    $this->assertSame(ScanEvents::TYPE_COMPLETED, $this->publisher->events[0]['type']);
    $this->assertSame('/projects/' . (int) $other->get('project')->getString() . '/scan', $this->publisher->events[0]['topic']);

    // The run of the failed job is gone from the list of active ones.
    $fresh = $this->container->get('entity_type.manager')
      ->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    $this->assertSame('failed', $fresh->get('status')->getString());
  }

  /**
   * A rolled back transaction publishes nothing.
   */
  public function testRollbackPublishesNothing(): void {
    $project = $this->createProject();
    $database = $this->container->get('database');
    $transaction = $database->startTransaction();
    ScanRun::create(['project' => $project->id()])->save();
    $this->assertSame([], $this->publisher->events);
    $transaction->rollBack();
    $this->assertSame([], $this->publisher->events);
  }

  /**
   * Inside a transaction the event waits for the commit.
   */
  public function testPublishesAfterCommit(): void {
    $project = $this->createProject();
    $database = $this->container->get('database');
    $transaction = $database->startTransaction();
    $run = ScanRun::create(['project' => $project->id(), 'status' => 'running']);
    $run->save();
    $this->assertSame([], $this->publisher->events);
    unset($transaction);
    $this->assertCount(1, $this->publisher->events);
    $this->assertSame(ScanEvents::TYPE_PROGRESS, $this->publisher->events[0]['type']);
  }

  /**
   * A throwing publisher does not fail the save.
   */
  public function testThrowingPublisher(): void {
    $this->publisher->fail = TRUE;
    $project = $this->createProject();
    $run = ScanRun::create(['project' => $project->id()]);
    $run->save();
    $this->assertSame('queued', $run->get('status')->getString());
    $this->assertSame([], $this->publisher->events);
  }

  /**
   * Progress invalidates the run's cache tag before it publishes.
   */
  public function testProgressInvalidatesTheRunTag(): void {
    $project = $this->createProject();
    $run = $this->createRun($project, 'running', 3);
    $this->createJob((int) $run->id());
    $this->publisher->events = [];

    $cache = $this->container->get('cache.render');
    $id = 'sitehealth_scan_event_test';
    $cache->set($id, 'value', Cache::PERMANENT, $run->getCacheTags());
    $this->assertNotFalse($cache->get($id));

    $database = $this->container->get('database');
    $transaction = $database->startTransaction();
    $completion = $this->container->get(RunCompletion::class);
    $completion->lock((int) $run->id());
    $completion->completeIfDone((int) $run->id(), 100);
    unset($transaction);

    $this->assertFalse($cache->get($id));
    $this->assertCount(1, $this->publisher->events);
    $this->assertSame(['done' => 2, 'total' => 3], $this->publisher->events[0]['payload']);
  }

  /**
   * Open jobs are the queued and leased ones of one run.
   */
  public function testCountOpenJobs(): void {
    $project = $this->createProject();
    $run = $this->createRun($project, 'running');
    $other = $this->createRun($project, 'running');
    $this->createJob((int) $run->id(), 'queued');
    $this->createJob((int) $run->id(), 'leased', 1, 'token', 1000);
    $this->createJob((int) $run->id(), 'done');
    $this->createJob((int) $run->id(), 'failed');
    $this->createJob((int) $other->id(), 'queued');

    $repository = $this->container->get(ScanRepository::class);
    $this->assertSame(2, $repository->countOpenJobs($run));
    $this->assertSame(1, $repository->countOpenJobs($other));
    $this->assertSame(0, $repository->countOpenJobs($this->createRun($project, 'queued')));
  }

  /**
   * Creates a run with an explicit status.
   */
  private function createRun(Project $project, string $status, int $pages = 0): ScanRun {
    $run = ScanRun::create([
      'project' => $project->id(),
      'status' => $status,
      'pages_total' => $pages,
    ]);
    $run->save();
    return $run;
  }

  /**
   * A valid audit result with no report and no issues.
   */
  private function auditResult(): \stdClass {
    return (object) [
      'status' => 'completed',
      'audits' => [
        (object) [
          'formFactor' => 'mobile',
          'scores' => (object) [
            'performance' => 90,
            'accessibility' => 90,
            'bestPractices' => 90,
            'seo' => 90,
          ],
        ],
      ],
      'axe' => (object) ['violations' => 0, 'incomplete' => 0, 'issues' => []],
    ];
  }

}

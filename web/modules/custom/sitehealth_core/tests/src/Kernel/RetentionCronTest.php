<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StreamWrapper\PrivateStream;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the daily cron that expires old page results.
 */
#[Group('sitehealth_core')]
final class RetentionCronTest extends SitehealthKernelTestBase {

  /**
   * The state key of the last complete retention run.
   */
  private const LAST_RUN_STATE = 'sitehealth_core.retention_last_run';

  /**
   * The clock the hook and the test share.
   */
  private TestClock $clock;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(TestClock::class)->setPublic(TRUE);
    $container->setAlias(TimeInterface::class, TestClock::class)->setPublic(TRUE);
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
    $clock = $this->container->get(TestClock::class);
    $this->assertInstanceOf(TestClock::class, $clock);
    $this->clock = $clock;
    $this->clock->timestamp = 1_000_000_000;
  }

  /**
   * Only results older than the cut-off are deleted, with their reports.
   *
   * The scan run list tag is only invalidated when results were deleted.
   */
  public function testExpiresOldResults(): void {
    $project = $this->createProject();
    $this->createScanRun($project);
    $page = $this->insertRows((int) $project->id(), NULL, '/a');
    $cache = $this->container->get('cache.render');
    $id = 'sitehealth_retention_test';
    $cache->set($id, 'value', Cache::PERMANENT, ['sitehealth_scan_run_list']);
    $this->assertNotFalse($cache->get($id));

    // A run without deletions still completes and keeps the list tag.
    $this->cron();
    $this->assertNotFalse($cache->get($id));
    $this->assertSame($this->clock->timestamp, $this->lastRun());

    $this->clock->timestamp += 86400;
    $cutoff = $this->cutoff();

    $old_uri = $this->report('1/old-mobile');
    $boundary_uri = $this->report('2/boundary-mobile');
    $this->insertResult($page, 1, $cutoff - 1, $old_uri);
    // An expired result without a report is deleted just the same.
    $this->insertResult($page, 2, $cutoff - 1);
    // Exactly at the cut-off and younger results stay.
    $boundary = $this->insertResult($page, 3, $cutoff, $boundary_uri);
    $young = $this->insertResult($page, 4, $cutoff + 1);

    $this->cron();

    $this->assertFalse($cache->get($id));
    $this->assertSame([$boundary, $young], $this->resultIds());
    $this->assertFileDoesNotExist($this->privatePath($old_uri));
    $this->assertFileExists($this->privatePath($boundary_uri));
    // Scan runs, pages and issues are kept.
    $this->assertSame(1, $this->countRows('sitehealth_scan_run'));
    $this->assertSame(1, $this->countRows('sitehealth_page'));
    $this->assertSame(1, $this->countRows('sitehealth_issue'));
    $this->assertSame($this->clock->timestamp, $this->lastRun());
  }

  /**
   * A second run within 24 hours does nothing, a later one expires again.
   */
  public function testRunsAtMostOncePerDay(): void {
    $project = $this->createProject();
    $this->createScanRun($project);
    $page = $this->insertRows((int) $project->id(), NULL, '/a');
    $cutoff = $this->cutoff();

    $this->insertResult($page, 1, $cutoff - 1);
    $this->cron();
    $this->assertSame([], $this->resultIds());
    $this->assertSame($this->clock->timestamp, $this->lastRun());

    $stale = $this->insertResult($page, 2, $cutoff - 1);
    $this->cron();
    $this->assertSame([$stale], $this->resultIds());

    $this->clock->timestamp += 86400;
    $this->cron();
    $this->assertSame([], $this->resultIds());
    $this->assertSame($this->clock->timestamp, $this->lastRun());
  }

  /**
   * A used-up batch budget continues on the next cron run.
   */
  public function testBatchBudgetContinues(): void {
    $project = $this->createProject();
    $this->createScanRun($project);
    $page = $this->insertRows((int) $project->id(), NULL, '/bulk');
    // One more expired result than twenty batches of 500 can delete.
    $this->insertManyResults($page, 20 * 500 + 1, $this->cutoff() - 1);

    $this->cron();
    $this->assertSame(1, $this->countRows('sitehealth_page_result'));
    // The budget was used up, so the run does not count as complete.
    $this->assertNull($this->lastRun());

    // Same request time, but the unfinished run is continued right away.
    $this->cron();
    $this->assertSame(0, $this->countRows('sitehealth_page_result'));
    $this->assertSame($this->clock->timestamp, $this->lastRun());
  }

  /**
   * Invokes the cron hook of the module.
   */
  private function cron(): void {
    $this->container->get('module_handler')->invoke('sitehealth_core', 'cron');
  }

  /**
   * The cut-off the hook uses, twelve months before the request time.
   */
  private function cutoff(): int {
    $cutoff = strtotime('-12 months', $this->clock->timestamp);
    $this->assertIsInt($cutoff);
    return $cutoff;
  }

  /**
   * The time of the last complete retention run.
   */
  private function lastRun(): ?int {
    $value = $this->container->get('state')->get(self::LAST_RUN_STATE);
    return is_numeric($value) ? (int) $value : NULL;
  }

  /**
   * Inserts one page result and returns its ID.
   */
  private function insertResult(int $page_id, int $run_id, int $created, ?string $report_uri = NULL): int {
    return (int) $this->container->get('database')->insert('sitehealth_page_result')->fields([
      'page_id' => $page_id,
      'scan_run_id' => $run_id,
      'status' => 'ok',
      'form_factor' => 'mobile',
      'report_uri' => $report_uri,
      'created' => $created,
    ])->execute();
  }

  /**
   * Inserts many page results of one page in chunks.
   */
  private function insertManyResults(int $page_id, int $count, int $created): void {
    $run_id = 0;
    foreach (array_chunk(range(1, $count), 500) as $chunk) {
      $insert = $this->container->get('database')->insert('sitehealth_page_result')->fields([
        'page_id', 'scan_run_id', 'status', 'form_factor', 'created',
      ]);
      foreach ($chunk as $ignored) {
        $insert->values([
          'page_id' => $page_id,
          'scan_run_id' => ++$run_id,
          'status' => 'ok',
          'form_factor' => 'mobile',
          'created' => $created,
        ]);
      }
      $insert->execute();
    }
  }

  /**
   * The IDs of the stored page results, in ID order.
   *
   * @return list<int>
   *   The result IDs.
   */
  private function resultIds(): array {
    $ids = $this->container->get('database')->select('sitehealth_page_result', 'r')
      ->fields('r', ['id'])
      ->orderBy('id')
      ->execute()?->fetchCol() ?? [];
    return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids));
  }

  /**
   * Writes one report file and returns its URI.
   */
  private function report(string $name): string {
    $uri = 'private://sitehealth/reports/' . $name . '.json.gz';
    $path = $this->privatePath($uri);
    if (!is_dir(dirname($path))) {
      mkdir(dirname($path), 0775, TRUE);
    }
    file_put_contents($path, 'report');
    return $uri;
  }

  /**
   * Resolves a report URI to a real path in the test filesystem.
   */
  private function privatePath(string $uri): string {
    return str_replace('private://', $this->siteDirectory . '/private/', $uri);
  }

}

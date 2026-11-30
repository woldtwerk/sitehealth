<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\sitehealth_core\Scan\JobQueue;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that lease changes cannot overwrite a newer lease or a cancel.
 */
#[Group('sitehealth_core')]
final class JobQueueLeaseTest extends SitehealthKernelTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(TestClock::class)->setPublic(TRUE);
    $container->setAlias(TimeInterface::class, TestClock::class)->setPublic(TRUE);
  }

  /**
   * An expired lease is not requeued when its token changed after the SELECT.
   */
  public function testExpiryUsesSelectedToken(): void {
    $project = $this->createProject();
    $run = $this->createScanRun($project);
    $job_id = $this->createJob((int) $run->id(), 'leased', 1, 'old-token', 500);
    $db = $this->container->get('database');
    $calls = 0;
    $this->clock()->onRequestTime = static function () use (&$calls, $db, $job_id): void {
      if (++$calls === 2) {
        // A heartbeat/re-claim between the SELECT and the UPDATE.
        $db->update('sitehealth_job')
          ->fields(['lease_token' => 'new-token', 'lease_expires' => 2000])
          ->condition('id', $job_id)
          ->execute();
      }
    };

    $this->assertNull($this->queue()->claim());
    $job = $this->job($job_id);
    $this->assertSame('leased', $job['status']);
    $this->assertSame('new-token', $job['lease_token']);
    $this->assertSame(1, (int) $job['attempts']);
  }

  /**
   * An expired lease is not requeued when a heartbeat renewed it meanwhile.
   */
  public function testExpiryChecksLeaseIsStillExpired(): void {
    $project = $this->createProject();
    $run = $this->createScanRun($project);
    $job_id = $this->createJob((int) $run->id(), 'leased', 1, 'token', 500);
    $db = $this->container->get('database');
    $calls = 0;
    $this->clock()->onRequestTime = static function () use (&$calls, $db, $job_id): void {
      if (++$calls === 2) {
        $db->update('sitehealth_job')
          ->fields(['lease_expires' => 2000])
          ->condition('id', $job_id)
          ->execute();
      }
    };

    $this->assertNull($this->queue()->claim());
    $job = $this->job($job_id);
    $this->assertSame('leased', $job['status']);
    $this->assertSame('token', $job['lease_token']);
    $this->assertSame(2000, (int) $job['lease_expires']);
  }

  /**
   * A failure while claiming rolls the lease back.
   */
  public function testClaimRollsBack(): void {
    $project = $this->createProject();
    $run = $this->createScanRun($project);
    $job_id = $this->createJob((int) $run->id());
    $this->container->get('database')->schema()->dropTable('sitehealth_scan_run');

    try {
      $this->queue()->claim();
      $this->fail('Claiming a job whose run cannot be loaded must fail.');
    }
    catch (\Throwable) {
      // The missing table makes the run load fail after the job was leased.
    }
    $job = $this->job($job_id);
    $this->assertSame('queued', $job['status']);
    $this->assertSame('', $job['lease_token']);
    $this->assertSame(0, (int) $job['attempts']);
  }

  /**
   * Failing the job and failing its run are one transaction.
   */
  public function testFailRunRollsBackWithJob(): void {
    $project = $this->createProject();
    $run = $this->createScanRun($project);
    $run->set('status', 'running')->save();
    $job_id = $this->createJob((int) $run->id(), 'leased', 3, 'token', 500);
    $this->container->get('database')->schema()->dropTable('sitehealth_scan_run');

    try {
      $this->queue()->claim();
      $this->fail('Failing a job whose run cannot be loaded must fail.');
    }
    catch (\Throwable) {
      // The missing table makes failRun() fail after the job was marked failed.
    }
    $job = $this->job($job_id);
    $this->assertSame('leased', $job['status']);
    $this->assertSame('token', $job['lease_token']);
    $this->assertSame(3, (int) $job['attempts']);
  }

  /**
   * The test clock.
   */
  private function clock(): TestClock {
    return $this->container->get(TestClock::class);
  }

  /**
   * The job queue.
   */
  private function queue(): JobQueue {
    return $this->container->get(JobQueue::class);
  }

  /**
   * Reads one job row.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function job(int $job_id): array {
    $statement = $this->container->get('database')->select('sitehealth_job', 'j')
      ->fields('j')
      ->condition('id', $job_id)
      ->execute();
    $job = $statement?->fetchAssoc();
    $this->assertIsArray($job);
    return $job;
  }

}

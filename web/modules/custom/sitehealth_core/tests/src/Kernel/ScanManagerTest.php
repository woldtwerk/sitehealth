<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Scan\ActiveScanException;
use Drupal\sitehealth_core\Scan\ScanManager;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests starting and cancelling scans.
 */
#[Group('sitehealth_core')]
final class ScanManagerTest extends SitehealthKernelTestBase {

  /**
   * A project has at most one active run; the job is created with it.
   */
  public function testStart(): void {
    $project = $this->createProject();
    $manager = $this->container->get(ScanManager::class);
    $run = $manager->start($project);

    $this->assertSame('queued', $run->get('status')->getString());
    $this->assertSame('manual', $run->get('trigger')->getString());
    $this->assertSame(1, $this->countRows('sitehealth_job'));
    $job = $this->container->get('database')->select('sitehealth_job', 'j')->fields('j')->execute()->fetchAssoc();
    $this->assertIsArray($job);
    $this->assertSame((int) $run->id(), (int) $job['scan_run_id']);
    $this->assertSame('crawl', $job['type']);
    $this->assertSame('queued', $job['status']);
    $this->assertSame(0, (int) $job['attempts']);

    try {
      $manager->start($project);
      $this->fail('A second scan of the same project must be refused.');
    }
    catch (ActiveScanException) {
      $this->assertSame(1, $this->countRows('sitehealth_job'));
    }

    // Another project is independent; a schedule is a valid trigger.
    $other = $manager->start($this->createProject('Other'), 'schedule');
    $this->assertSame('schedule', $other->get('trigger')->getString());
    $this->assertSame(2, $this->countRows('sitehealth_job'));
  }

  /**
   * Cancelling drops the jobs and marks a still active run cancelled.
   */
  public function testCancel(): void {
    $project = $this->createProject();
    $manager = $this->container->get(ScanManager::class);
    $run = $manager->start($project);

    $manager->cancel($run);

    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertNotNull($fresh);
    $this->assertSame('cancelled', $fresh->get('status')->getString());
    $this->assertGreaterThan(0, (int) $fresh->get('finished')->getString());
    $this->assertSame(0, $this->countRows('sitehealth_job'));

    // A cancelled run does not block the next scan, but a completed one is
    // never changed by cancel().
    $next = $manager->start($project);
    $next->set('status', 'completed')->save();
    $manager->cancel($next);
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($next->id());
    $this->assertNotNull($fresh);
    $this->assertSame('completed', $fresh->get('status')->getString());
  }

}

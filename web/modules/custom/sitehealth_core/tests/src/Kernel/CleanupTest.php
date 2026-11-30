<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Drupal\sitehealth_core\Entity\ScanRun;

/**
 * Tests what is deleted with a project or a scan run.
 */
#[Group('sitehealth_core')]
final class CleanupTest extends SitehealthKernelTestBase {

  /**
   * Tests that deleting a project removes its runs and rows, and only those.
   */
  public function testProjectDelete(): void {
    $keep = $this->createProject('Keep');
    $keep_run = $this->createScanRun($keep);
    $this->createJob((int) $keep_run->id());
    $keep_page = $this->insertRows((int) $keep->id(), (int) $keep_run->id(), '/keep');

    $project = $this->createProject('Delete');
    $project_id = (int) $project->id();
    // More runs than one cleanup chunk.
    $runs = [];
    for ($i = 0; $i < 53; $i++) {
      $runs[] = $this->createScanRun($project);
    }
    $this->createJob((int) $runs[0]->id());
    $this->insertRows($project_id, (int) $runs[0]->id(), '/a');
    $this->insertRows($project_id, (int) $runs[1]->id(), '/b');
    // A page without any run (its runs are gone) and a leftover result.
    $orphan = $this->insertRows($project_id, NULL, '/c');
    $this->container->get('database')->insert('sitehealth_page_result')->fields([
      'page_id' => $orphan,
      'scan_run_id' => 9999,
      'status' => 'ok',
      'form_factor' => 'mobile',
      'created' => 1,
    ])->execute();

    $project->delete();

    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')
      ->getQuery()->accessCheck(FALSE)->condition('project', $project_id)->execute());
    $this->assertSame(0, $this->countRows('sitehealth_job', 'scan_run_id', (int) $runs[0]->id()));
    foreach (['sitehealth_page', 'sitehealth_issue', 'sitehealth_link'] as $table) {
      $this->assertSame(0, $this->countRows($table, 'project_id', $project_id), $table);
    }
    $this->assertSame(0, $this->countRows('sitehealth_page_result', 'page_id', $orphan));

    $this->assertNotNull(ScanRun::load($keep_run->id()));
    $this->assertSame(1, $this->countRows('sitehealth_job', 'scan_run_id', (int) $keep_run->id()));
    foreach (['sitehealth_page', 'sitehealth_issue', 'sitehealth_link'] as $table) {
      $this->assertSame(1, $this->countRows($table, 'project_id', (int) $keep->id()), $table);
    }
    $this->assertSame(1, $this->countRows('sitehealth_page_result', 'page_id', $keep_page));
  }

  /**
   * Tests that deleting a scan run removes its page results and links only.
   */
  public function testScanRunDelete(): void {
    $project = $this->createProject();
    $run = $this->createScanRun($project);
    $other = $this->createScanRun($project);
    $this->createJob((int) $run->id());
    $this->createJob((int) $other->id());
    $this->insertRows((int) $project->id(), (int) $run->id(), '/a');
    $this->insertRows((int) $project->id(), (int) $other->id(), '/b');

    $run->delete();

    $this->assertSame(0, $this->countRows('sitehealth_job', 'scan_run_id', (int) $run->id()));
    $this->assertSame(1, $this->countRows('sitehealth_job', 'scan_run_id', (int) $other->id()));
    $this->assertSame(0, $this->countRows('sitehealth_page_result', 'scan_run_id', (int) $run->id()));
    $this->assertSame(0, $this->countRows('sitehealth_link', 'scan_run_id', (int) $run->id()));
    $this->assertSame(1, $this->countRows('sitehealth_page_result', 'scan_run_id', (int) $other->id()));
    $this->assertSame(1, $this->countRows('sitehealth_link', 'scan_run_id', (int) $other->id()));
    // Pages and issues belong to the project, not to the run.
    $this->assertSame(2, $this->countRows('sitehealth_page'));
    $this->assertSame(2, $this->countRows('sitehealth_issue'));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Tests the custom tables.
 */
#[Group('sitehealth_core')]
final class SchemaTest extends SitehealthKernelTestBase {

  /**
   * Tests that the tables and their unique keys exist.
   */
  public function testTablesAndIndexes(): void {
    $schema = $this->container->get('database')->schema();
    foreach (self::TABLES as $table) {
      $this->assertTrue($schema->tableExists($table), $table);
    }
    $this->assertTrue($schema->indexExists('sitehealth_page', 'project_url'));
    $this->assertTrue($schema->indexExists('sitehealth_page_result', 'page_scan_form_factor'));
    $this->assertTrue($schema->indexExists('sitehealth_issue', 'hash'));
    $this->assertTrue($schema->indexExists('sitehealth_issue', 'project_status'));
    $this->assertTrue($schema->indexExists('sitehealth_link', 'scan_run_status'));
    $this->assertTrue($schema->indexExists('sitehealth_job', 'status_lease_expires'));
    $this->assertTrue($schema->indexExists('sitehealth_job', 'scan_run_status'));
    $this->assertFalse($schema->indexExists('sitehealth_job', 'scan_run_id'));
    $this->assertTrue($schema->fieldExists('sitehealth_job', 'page_id'));
    $this->assertTrue($schema->indexExists('sitehealth_scan_run', 'sitehealth_scan_run__project_status_created'));
    $this->assertTrue($schema->indexExists('sitehealth_project__members', 'members_target_id'));
  }

  /**
   * Tests that the unique keys refuse duplicates.
   */
  public function testUniqueKeys(): void {
    $this->insertRows(1, 1);
    // The same project and URL hash.
    $this->expectException(IntegrityConstraintViolationException::class);
    $this->insertRows(1, 1);
  }

  /**
   * Tests that a page result is unique per page, scan run and form factor.
   */
  public function testPageResultUnique(): void {
    $page_id = $this->insertRows(1, 1);
    $db = $this->container->get('database');
    // Another form factor of the same page and run is fine.
    $db->insert('sitehealth_page_result')->fields([
      'page_id' => $page_id,
      'scan_run_id' => 1,
      'status' => 'ok',
      'form_factor' => 'desktop',
      'created' => 1,
    ])->execute();
    $this->expectException(IntegrityConstraintViolationException::class);
    $db->insert('sitehealth_page_result')->fields([
      'page_id' => $page_id,
      'scan_run_id' => 1,
      'status' => 'failed',
      'form_factor' => 'desktop',
      'created' => 2,
    ])->execute();
  }

}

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
    $this->assertTrue($schema->indexExists('sitehealth_issue', 'project_rule_status_impact_page'));
    // Its columns prefix the new index, so it was dropped.
    $this->assertFalse($schema->indexExists('sitehealth_issue', 'project_rule'));
    $this->assertTrue($schema->indexExists('sitehealth_link', 'scan_run_status'));
    $this->assertTrue($schema->indexExists('sitehealth_job', 'status_lease_expires'));
    $this->assertTrue($schema->indexExists('sitehealth_job', 'scan_run_status'));
    $this->assertFalse($schema->indexExists('sitehealth_job', 'scan_run_id'));
    $this->assertTrue($schema->fieldExists('sitehealth_job', 'page_id'));
    $this->assertTrue($schema->indexExists('sitehealth_scan_run', 'sitehealth_scan_run__project_status_created'));
    $this->assertTrue($schema->indexExists('sitehealth_project__members', 'members_target_id'));
  }

  /**
   * Tests that update 11004 replaces the rule index, and may run twice.
   */
  public function testRulesIndexUpdate(): void {
    $schema = $this->container->get('database')->schema();
    // The state of an existing site from before the update: the old rule index
    // is there, the new one is not.
    $schema->dropIndex('sitehealth_issue', 'project_rule_status_impact_page');
    // MySQL needs the field definitions to normalize the index.
    $schema->addIndex('sitehealth_issue', 'project_rule', ['project_id', 'rule_id'], [
      'fields' => [
        'project_id' => [
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
          'description' => 'The sitehealth_project ID.',
        ],
        'rule_id' => [
          'type' => 'varchar',
          'length' => 128,
          'not null' => TRUE,
          'description' => 'The rule or audit ID.',
        ],
      ],
    ]);
    $this->assertTrue($schema->indexExists('sitehealth_issue', 'project_rule'));
    $this->assertFalse($schema->indexExists('sitehealth_issue', 'project_rule_status_impact_page'));

    $this->container->get('module_handler')->loadInclude('sitehealth_core', 'install');
    sitehealth_core_update_11004();
    $this->assertTrue($schema->indexExists('sitehealth_issue', 'project_rule_status_impact_page'));
    $this->assertFalse($schema->indexExists('sitehealth_issue', 'project_rule'));
    // The other indexes of the table are untouched.
    $this->assertTrue($schema->indexExists('sitehealth_issue', 'project_status'));
    $this->assertTrue($schema->indexExists('sitehealth_issue', 'page_id'));

    // A site that already ran the update stays green.
    sitehealth_core_update_11004();
    $this->assertTrue($schema->indexExists('sitehealth_issue', 'project_rule_status_impact_page'));
    $this->assertFalse($schema->indexExists('sitehealth_issue', 'project_rule'));
  }

  /**
   * Tests that the unique keys refuse duplicates.
   */
  public function testUniqueKeys(): void {
    $page_id = $this->insertRows(1, 1);
    $db = $this->container->get('database');

    // The same project and URL hash.
    try {
      $this->insertRows(1, 1);
      $this->fail('A second page of the same project and URL hash must fail.');
    }
    catch (IntegrityConstraintViolationException) {
      // The unique key of sitehealth_page refused the duplicate.
    }

    // Another form factor of the same page and run is fine.
    $db->insert('sitehealth_page_result')->fields([
      'page_id' => $page_id,
      'scan_run_id' => 1,
      'status' => 'ok',
      'form_factor' => 'desktop',
      'created' => 1,
    ])->execute();
    // A page result is unique per page, scan run and form factor.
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

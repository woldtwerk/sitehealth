<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Shared set-up of the sitehealth_core kernel tests.
 */
abstract class SitehealthKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options', 'sitehealth_core'];

  /**
   * The five custom tables.
   */
  protected const TABLES = [
    'sitehealth_page', 'sitehealth_page_result', 'sitehealth_issue', 'sitehealth_link', 'sitehealth_job',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('sitehealth_project');
    $this->installEntitySchema('sitehealth_scan_run');
    $this->installSchema('sitehealth_core', self::TABLES);
    // Takes uid 1, which bypasses every access check.
    User::create(['name' => 'root', 'status' => 1])->save();
  }

  /**
   * Creates a user with a role that has the permissions.
   *
   * @param list<string> $permissions
   *   The permissions.
   */
  protected function createUser(string $name, array $permissions = []): UserInterface {
    $roles = [];
    if ($permissions !== []) {
      $role = Role::create(['id' => 'role_' . $name, 'label' => $name]);
      foreach ($permissions as $permission) {
        $role->grantPermission($permission);
      }
      $role->save();
      $roles[] = $role->id();
    }
    $user = User::create(['name' => $name, 'status' => 1, 'roles' => $roles]);
    $user->save();
    return $user;
  }

  /**
   * Creates and saves a project.
   *
   * @param list<int|string> $members
   *   The member user IDs.
   */
  protected function createProject(string $name = 'Example', array $members = []): Project {
    $project = Project::create([
      'name' => $name,
      'base_url' => 'https://www.example.com',
      'members' => $members,
    ]);
    $project->save();
    return $project;
  }

  /**
   * Creates and saves a scan run of a project.
   */
  protected function createScanRun(Project $project): ScanRun {
    $run = ScanRun::create(['project' => $project->id()]);
    $run->save();
    return $run;
  }

  /**
   * Creates a job of a scan run.
   *
   * @return int
   *   The job ID.
   */
  protected function createJob(
    int $scan_run_id,
    string $status = 'queued',
    int $attempts = 0,
    string $token = '',
    int $expires = 0,
    string $type = 'crawl',
    int $page_id = 0,
  ): int {
    return (int) $this->container->get('database')->insert('sitehealth_job')->fields([
      'scan_run_id' => $scan_run_id,
      'page_id' => $page_id,
      'type' => $type,
      'status' => $status,
      'attempts' => $attempts,
      'lease_token' => $token,
      'lease_expires' => $expires,
      'created' => 1,
      'changed' => 1,
    ])->execute();
  }

  /**
   * Inserts one row into each custom table for the page, run and project.
   *
   * @return int
   *   The ID of the page.
   */
  protected function insertRows(int $project_id, ?int $scan_run_id, string $path = '/'): int {
    $db = $this->container->get('database');
    $hash = hash('sha256', $project_id . $path);
    $page_id = (int) $db->insert('sitehealth_page')->fields([
      'project_id' => $project_id,
      'url' => 'https://www.example.com' . $path,
      'url_hash' => $hash,
      'path' => $path,
      'active' => 1,
      'first_seen' => 1,
      'last_seen' => 1,
    ])->execute();
    $db->insert('sitehealth_issue')->fields([
      'project_id' => $project_id,
      'page_id' => $page_id,
      'hash' => $hash,
      'source' => 'axe',
      'rule_id' => 'image-alt',
      'status' => 'open',
      'first_seen_scan' => (int) $scan_run_id,
      'last_seen_scan' => (int) $scan_run_id,
    ])->execute();
    if ($scan_run_id !== NULL) {
      $db->insert('sitehealth_page_result')->fields([
        'page_id' => $page_id,
        'scan_run_id' => $scan_run_id,
        'status' => 'ok',
        'form_factor' => 'mobile',
        'created' => 1,
      ])->execute();
      $db->insert('sitehealth_link')->fields([
        'project_id' => $project_id,
        'scan_run_id' => $scan_run_id,
        'source_page_id' => $page_id,
        'target_url' => 'https://www.example.com/broken',
        'target_url_hash' => $hash,
        'http_status' => 404,
        'created' => 1,
      ])->execute();
    }
    return $page_id;
  }

  /**
   * Counts the rows of a custom table, optionally by one column value.
   */
  protected function countRows(string $table, ?string $column = NULL, int $value = 0): int {
    $query = $this->container->get('database')->select($table, 't');
    if ($column !== NULL) {
      $query->condition($column, $value);
    }
    $count = $query->countQuery()->execute()?->fetchField();
    return is_numeric($count) ? (int) $count : 0;
  }

}

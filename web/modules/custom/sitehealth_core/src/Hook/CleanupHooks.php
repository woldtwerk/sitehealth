<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Favicon\FaviconStore;
use Drupal\sitehealth_core\Scan\ReportStore;

/**
 * Removes what hangs off a project or a scan run when it is deleted.
 *
 * The custom tables have no foreign keys (Drupal's Schema API has none), so
 * the rows are deleted here.
 */
final class CleanupHooks {

  /**
   * The scan runs one project delete loads and deletes at a time.
   */
  private const CHUNK_SIZE = 50;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FaviconStore $faviconStore,
    private readonly ReportStore $reportStore,
  ) {}

  /**
   * Deletes the scan runs and every custom table row of a project.
   *
   * The scan runs go through the entity storage in chunks, so their own
   * delete hook removes their page results and links; the other rows go in
   * one DELETE per table by project ID. The favicon file is removed too.
   */
  #[Hook('sitehealth_project_delete')]
  public function projectDelete(EntityInterface $project): void {
    $project_id = (int) $project->id();
    if ($project instanceof Project) {
      $this->faviconStore->delete($project);
    }
    $storage = $this->entityTypeManager->getStorage('sitehealth_scan_run');
    do {
      // Internal cleanup of an already deleted project: no user is involved,
      // so there is no access to check.
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('project', $project_id)
        ->sort('id')
        ->range(0, self::CHUNK_SIZE)
        ->execute();
      if ($ids !== []) {
        $storage->delete($storage->loadMultiple($ids));
      }
    } while ($ids !== []);

    // Results of runs that are gone already, found through the page.
    $pages = $this->database->select('sitehealth_page', 'p')
      ->fields('p', ['id'])
      ->condition('p.project_id', $project_id);
    $this->database->delete('sitehealth_page_result')
      ->condition('page_id', $pages, 'IN')
      ->execute();
    foreach (['sitehealth_link', 'sitehealth_issue', 'sitehealth_page'] as $table) {
      $this->database->delete($table)
        ->condition('project_id', $project_id)
        ->execute();
    }
    $this->reportStore->deleteProject($project_id);
  }

  /**
   * Deletes the jobs, page results, links and reports of a scan run.
   */
  #[Hook('sitehealth_scan_run_delete')]
  public function scanRunDelete(EntityInterface $scan_run): void {
    $run_id = (int) $scan_run->id();
    foreach (['sitehealth_job', 'sitehealth_page_result', 'sitehealth_link'] as $table) {
      $this->database->delete($table)
        ->condition('scan_run_id', $run_id)
        ->execute();
    }
    if ($scan_run instanceof ScanRun) {
      $this->reportStore->deleteRun((int) $scan_run->get('project')->getString(), $run_id);
    }
  }

}

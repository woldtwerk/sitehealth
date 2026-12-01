<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;

/**
 * Reads scan runs and broken links for the UI.
 *
 * This is the one place custom tables are read for the screens; the UI asks
 * here instead of building queries of its own. Writes, including the cache tag
 * invalidation, happen through the entity storage and CrawlResultStore.
 */
final class ScanRepository {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The newest run of a project, whatever its status.
   */
  public function latestRun(Project $project): ?ScanRun {
    return $this->newestRun($project);
  }

  /**
   * The newest run of a project whose crawl stored pages, in any status.
   *
   * A crawl stores all its links in one transaction, so those links are
   * complete even while the audits are still running or have all failed.
   */
  public function latestCrawledRun(Project $project): ?ScanRun {
    return $this->newestRun($project, NULL, TRUE);
  }

  /**
   * Counts the broken links of one run, without a join.
   */
  public function countBrokenLinks(ScanRun $run): int {
    $count = $this->countQuery($run)->execute()?->fetchField();
    return is_numeric($count) ? (int) $count : 0;
  }

  /**
   * Counts the open jobs of a scan run.
   *
   * One COUNT on the `scan_run_status` index. Queued and leased jobs are open.
   */
  public function countOpenJobs(ScanRun $run): int {
    $count = $this->database->select('sitehealth_job', 'j')
      ->condition('scan_run_id', $run->id())
      ->condition('status', ['queued', 'leased'], 'IN')
      ->countQuery()
      ->execute()
      ?->fetchField();
    return is_numeric($count) ? (int) $count : 0;
  }

  /**
   * Returns one page of the broken links of a run.
   *
   * One query with a pager extender, joined to the page table for the source
   * URL and path. The pager's count query is the plain COUNT of the links, so
   * it does not join either. http_status is NULL when there was no response.
   *
   * @return list<array{source_url: string, source_path: string, target_url: string, http_status: int|null, error: string}>
   *   The rows, ordered by status and ID.
   */
  public function brokenLinks(ScanRun $run, int $limit): array {
    $query = $this->database->select('sitehealth_link', 'l')
      ->fields('l', ['target_url', 'http_status', 'error']);
    $query->innerJoin('sitehealth_page', 'p', 'p.id = l.source_page_id');
    $query->fields('p', ['url', 'path']);
    $query->condition('l.scan_run_id', $run->id())
      ->orderBy('l.http_status')
      ->orderBy('l.id');
    $pager = new PagerSelectExtender($query, $this->database);
    $pager->limit($limit);
    $pager->setCountQuery($this->countQuery($run));

    $rows = [];
    foreach ($pager->execute()?->fetchAll(FetchAs::Associative) ?? [] as $row) {
      if (!is_array($row)) {
        continue;
      }
      $rows[] = [
        'source_url' => self::text($row['url'] ?? NULL),
        'source_path' => self::text($row['path'] ?? NULL),
        'target_url' => self::text($row['target_url'] ?? NULL),
        'http_status' => is_numeric($row['http_status'] ?? NULL) ? (int) $row['http_status'] : NULL,
        'error' => self::text($row['error'] ?? NULL),
      ];
    }
    return $rows;
  }

  /**
   * Loads the newest run of a project, optionally limited by status or crawl.
   */
  private function newestRun(Project $project, ?string $status = NULL, bool $crawled = FALSE): ?ScanRun {
    $query = $this->entityTypeManager->getStorage('sitehealth_scan_run')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('project', $project->id())
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1);
    if ($status !== NULL) {
      $query->condition('status', $status);
    }
    if ($crawled) {
      $query->condition('pages_total', 0, '>');
    }
    $ids = $query->execute();
    $id = reset($ids);
    if (!is_numeric($id)) {
      return NULL;
    }
    $run = $this->entityTypeManager->getStorage('sitehealth_scan_run')->load((int) $id);
    return $run instanceof ScanRun ? $run : NULL;
  }

  /**
   * Builds the COUNT used on its own and as the pager's count query.
   */
  private function countQuery(ScanRun $run): SelectInterface {
    return $this->database->select('sitehealth_link', 'l')
      ->condition('scan_run_id', $run->id())
      ->countQuery();
  }

  /**
   * Reads a text column of a fetched row.
   */
  private static function text(mixed $value): string {
    return is_string($value) ? $value : '';
  }

}

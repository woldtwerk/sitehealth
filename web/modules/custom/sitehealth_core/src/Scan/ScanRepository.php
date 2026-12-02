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
 * Reads scan runs, page results, links and the run history for the UI.
 *
 * The UI asks the repositories instead of building queries of its own. Writes,
 * including the cache tag invalidation, happen through the entity storage and
 * CrawlResultStore.
 */
final class ScanRepository {

  /**
   * The four score columns; the same names in the run and the result table.
   */
  public const SCORE_COLUMNS = [
    'score_performance',
    'score_accessibility',
    'score_best_practices',
    'score_seo',
  ];

  /**
   * The sortable columns of the page list and their SQL fields.
   */
  private const PAGE_SORT_FIELDS = [
    'performance' => 'r.score_performance',
    'accessibility' => 'r.score_accessibility',
    'best_practices' => 'r.score_best_practices',
    'seo' => 'r.score_seo',
  ];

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
   * The newest completed run of a project.
   *
   * The page list shows it: while a new scan runs, its results and the date
   * above the table stay stable.
   */
  public function latestCompletedRun(Project $project): ?ScanRun {
    return $this->newestRun($project, 'completed');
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
   * Returns one page of the mobile results of a run, sorted.
   *
   * The four scores of a page are nullable: a missing score is not a low one,
   * so it sorts last in both directions, and the ties are broken by path and
   * page ID. The pager's count query is the same join without the ordering,
   * because the score columns decide the order only.
   *
   * @param \Drupal\sitehealth_core\Entity\ScanRun $run
   *   The run.
   * @param string $sort
   *   `path` or one of the keys of PAGE_SORT_FIELDS.
   * @param string $order
   *   `asc` or `desc`.
   * @param int $limit
   *   The pager's page size.
   *
   * @return list<array{
   *   page_id: int,
   *   url: string,
   *   path: string,
   *   status: string,
   *   error: string,
   *   scores: array<string, string|null>
   * }>
   *   The rows, with the four scores keyed without their `score_` prefix.
   */
  public function pageResults(ScanRun $run, string $sort, string $order, int $limit): array {
    $query = $this->resultQuery($run);
    $field = self::PAGE_SORT_FIELDS[$sort] ?? NULL;
    $direction = strtolower($order) === 'desc' ? 'DESC' : 'ASC';
    if ($field !== NULL) {
      $query->addExpression('CASE WHEN ' . $field . ' IS NULL THEN 1 ELSE 0 END', 'score_missing');
      $query->orderBy('score_missing');
      $query->orderBy($field, $direction);
    }
    $query->orderBy('p.path', $field === NULL ? $direction : 'ASC');
    $query->orderBy('p.id');
    $pager = new PagerSelectExtender($query, $this->database);
    $pager->limit($limit);
    $pager->setCountQuery($this->resultQuery($run)->countQuery());

    $rows = [];
    foreach ($pager->execute()?->fetchAll(FetchAs::Associative) ?? [] as $row) {
      if (!is_array($row)) {
        continue;
      }
      $scores = [];
      foreach (self::SCORE_COLUMNS as $column) {
        $scores[self::scoreKey($column)] = self::score($row[$column] ?? NULL);
      }
      $rows[] = [
        'page_id' => is_numeric($row['id'] ?? NULL) ? (int) $row['id'] : 0,
        'url' => self::text($row['url'] ?? NULL),
        'path' => self::text($row['path'] ?? NULL),
        'status' => self::text($row['status'] ?? NULL),
        'error' => self::text($row['error_reason'] ?? NULL),
        'scores' => $scores,
      ];
    }
    return $rows;
  }

  /**
   * Loads one page of a project, or NULL when it is not that project's page.
   *
   * @return array{id: int, url: string, path: string, active: bool}|null
   *   The page.
   */
  public function page(Project $project, int $page_id): ?array {
    $row = $this->database->select('sitehealth_page', 'p')
      ->fields('p', ['id', 'url', 'path', 'active'])
      ->condition('p.id', $page_id)
      ->condition('p.project_id', $project->id())
      ->execute()
      ?->fetchAssoc();
    if (!is_array($row) || !is_numeric($row['id'] ?? NULL)) {
      return NULL;
    }
    return [
      'id' => (int) $row['id'],
      'url' => self::text($row['url'] ?? NULL),
      'path' => self::text($row['path'] ?? NULL),
      'active' => (bool) ($row['active'] ?? FALSE),
    ];
  }

  /**
   * The results of the newest run that audited one page.
   *
   * Two small queries: the newest run ID of the page, then its rows. The run
   * is the newest one (by creation, then ID) among those that stored a result
   * for this page, so a run whose audit failed for good still shows its reason.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project; every query is conditioned on it.
   * @param int $page_id
   *   The page ID.
   *
   * @return list<array{
   *   form_factor: string,
   *   status: string,
   *   error: string,
   *   report_uri: string|null,
   *   run_created: int,
   *   scores: array<string, string|null>
   * }>
   *   The results, mobile first, with the report URI of the raw report.
   */
  public function latestPageResults(Project $project, int $page_id): array {
    $newest = $this->database->select('sitehealth_page_result', 'r');
    $newest->innerJoin('sitehealth_scan_run', 's', 's.id = r.scan_run_id');
    $run_id = $newest
      ->fields('s', ['id'])
      ->condition('r.page_id', $page_id)
      ->condition('s.project', $project->id())
      ->orderBy('s.created', 'DESC')
      ->orderBy('s.id', 'DESC')
      ->range(0, 1)
      ->execute()
      ?->fetchField();
    if (!is_numeric($run_id)) {
      return [];
    }

    $query = $this->database->select('sitehealth_page_result', 'r');
    $query->innerJoin('sitehealth_scan_run', 's', 's.id = r.scan_run_id');
    $query->fields('r', ['form_factor', 'status', 'error_reason', 'report_uri', ...self::SCORE_COLUMNS]);
    $query->fields('s', ['created']);
    $query->condition('r.page_id', $page_id);
    $query->condition('r.scan_run_id', (int) $run_id);
    $query->condition('s.project', $project->id());
    // Mobile before desktop, whatever the database collation says.
    $query->addExpression("CASE WHEN r.form_factor = 'mobile' THEN 0 ELSE 1 END", 'form_factor_order');
    $query->orderBy('form_factor_order');

    $rows = [];
    foreach ($query->execute()?->fetchAll(FetchAs::Associative) ?? [] as $row) {
      if (!is_array($row)) {
        continue;
      }
      $scores = [];
      foreach (self::SCORE_COLUMNS as $column) {
        $scores[self::scoreKey($column)] = self::score($row[$column] ?? NULL);
      }
      $uri = $row['report_uri'] ?? NULL;
      $rows[] = [
        'form_factor' => self::text($row['form_factor'] ?? NULL),
        'status' => self::text($row['status'] ?? NULL),
        'error' => self::text($row['error_reason'] ?? NULL),
        'report_uri' => is_string($uri) && $uri !== '' ? $uri : NULL,
        'run_created' => is_numeric($row['created'] ?? NULL) ? (int) $row['created'] : 0,
        'scores' => $scores,
      ];
    }
    return $rows;
  }

  /**
   * Returns one page of the runs of a project, newest first.
   *
   * Each completed run carries the four scores of the completed run before it,
   * which decides its delta. That run is often on the same page; only the
   * first completed run of the page needs a lookup (one extra query), and it
   * finds a run on an earlier pager page as well.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project.
   * @param int $limit
   *   The pager's page size.
   *
   * @return list<array{run: \Drupal\sitehealth_core\Entity\ScanRun, previous: array<string, string|null>|null}>
   *   The runs with their predecessor's scores, or NULL for a run without one.
   */
  public function runHistory(Project $project, int $limit): array {
    $storage = $this->entityTypeManager->getStorage('sitehealth_scan_run');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('project', $project->id())
      ->sort('id', 'DESC')
      ->pager($limit)
      ->execute();
    $loaded = $storage->loadMultiple($ids);
    $runs = [];
    foreach ($ids as $id) {
      $run = $loaded[$id] ?? NULL;
      if ($run instanceof ScanRun) {
        $runs[] = $run;
      }
    }

    // Walk up from the oldest run of the page: its predecessor is the only one
    // that may sit behind the pager.
    $previous = [];
    $last = NULL;
    $first = TRUE;
    foreach (array_reverse($runs) as $run) {
      if ($run->get('status')->getString() !== 'completed') {
        continue;
      }
      if ($first) {
        $last = $this->previousScores($project, (int) $run->id());
        $first = FALSE;
      }
      $previous[(int) $run->id()] = $last;
      $last = self::runScores($run);
    }

    $history = [];
    foreach ($runs as $run) {
      $history[] = ['run' => $run, 'previous' => $previous[(int) $run->id()] ?? NULL];
    }
    return $history;
  }

  /**
   * Counts the runs of a project.
   *
   * An empty page of the history is not an empty history: the count tells the
   * two apart, so the history can redirect to its last page instead of
   * claiming an empty history.
   */
  public function runCount(Project $project): int {
    return (int) $this->entityTypeManager->getStorage('sitehealth_scan_run')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('project', $project->id())
      ->count()
      ->execute();
  }

  /**
   * The newest completed runs of a project, oldest first, with their scores.
   *
   * The dashboard charts and the comparison cards read this: the line of a
   * score over the last runs, and the change the cards show. Only completed
   * runs are in it, so a running or failed run never breaks the line. One
   * entity query for the IDs, one loadMultiple() for the runs. Saving a run
   * invalidates the list tag `sitehealth_scan_run_list`.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project.
   * @param int $limit
   *   How many of the newest completed runs to return.
   *
   * @return list<array{created: int, scores: array<string, string|null>}>
   *   The runs oldest first, with the four scores keyed without their
   *   `score_` prefix.
   */
  public function scoreHistory(Project $project, int $limit = 12): array {
    $storage = $this->entityTypeManager->getStorage('sitehealth_scan_run');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('project', $project->id())
      ->condition('status', 'completed')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, $limit)
      ->execute();
    $loaded = $storage->loadMultiple($ids);

    // The query returns the newest first; the chart reads left to right.
    $history = [];
    foreach (array_reverse($ids) as $id) {
      $run = $loaded[$id] ?? NULL;
      if ($run instanceof ScanRun) {
        $history[] = [
          'created' => (int) $run->get('created')->getString(),
          'scores' => self::runScores($run),
        ];
      }
    }
    return $history;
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
   * Builds the page results of a run with their page; no ordering or paging.
   */
  private function resultQuery(ScanRun $run): SelectInterface {
    $query = $this->database->select('sitehealth_page_result', 'r');
    $query->innerJoin('sitehealth_page', 'p', 'p.id = r.page_id');
    $query->fields('p', ['id', 'url', 'path']);
    $query->fields('r', ['status', 'error_reason', ...self::SCORE_COLUMNS]);
    $query->condition('r.scan_run_id', $run->id());
    $query->condition('r.form_factor', 'mobile');
    return $query;
  }

  /**
   * The scores of the completed run before the given one, or NULL.
   *
   * @return array<string, string|null>|null
   *   The four scores, or NULL when no completed run is older.
   */
  private function previousScores(Project $project, int $before_id): ?array {
    $row = $this->database->select('sitehealth_scan_run', 's')
      ->fields('s', self::SCORE_COLUMNS)
      ->condition('s.project', $project->id())
      ->condition('s.status', 'completed')
      ->condition('s.id', $before_id, '<')
      ->orderBy('s.id', 'DESC')
      ->range(0, 1)
      ->execute()
      ?->fetchAssoc();
    return is_array($row) ? self::scoreRow($row) : NULL;
  }

  /**
   * The four scores of a run, as stored.
   *
   * @return array<string, string|null>
   *   The scores, keyed without the `score_` prefix.
   */
  private static function runScores(ScanRun $run): array {
    $scores = [];
    foreach (self::SCORE_COLUMNS as $column) {
      $scores[self::scoreKey($column)] = self::score($run->get($column)->getString());
    }
    return $scores;
  }

  /**
   * The four scores of a fetched row.
   *
   * @param array<array-key, mixed> $row
   *   The row.
   *
   * @return array<string, string|null>
   *   The scores, keyed without the `score_` prefix.
   */
  private static function scoreRow(array $row): array {
    $scores = [];
    foreach (self::SCORE_COLUMNS as $column) {
      $scores[self::scoreKey($column)] = self::score($row[$column] ?? NULL);
    }
    return $scores;
  }

  /**
   * The key of a score column: `score_best_practices` is `best_practices`.
   */
  private static function scoreKey(string $column): string {
    return str_starts_with($column, 'score_') ? substr($column, 6) : $column;
  }

  /**
   * Reads a nullable score; a missing one is NULL, not 0.
   */
  private static function score(mixed $value): ?string {
    return is_numeric($value) ? (string) $value : NULL;
  }

  /**
   * Reads a text column of a fetched row.
   */
  private static function text(mixed $value): string {
    return is_string($value) ? $value : '';
  }

}

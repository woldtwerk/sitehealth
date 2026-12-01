<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\sitehealth_core\Entity\ScanRun;

/**
 * Completes a scan run when its last job has been resolved.
 *
 * Callers must hold a transaction, lock the run with lock() directly after
 * the conditional job update, and only then read the run or call
 * completeIfDone(). Locking in that order means a concurrent result cannot
 * miss the last open job, or complete the same run twice.
 */
final class RunCompletion {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ScanEvents $scanEvents,
  ) {}

  /**
   * Takes the run's row lock; call inside the caller's transaction.
   */
  public function lock(int $run_id): void {
    $query = $this->database->select('sitehealth_scan_run', 'r')
      ->fields('r', ['id'])
      ->condition('id', $run_id);
    // Drupal's return annotation for forUpdate() is wrong; it returns $this.
    $query->forUpdate();
    $statement = $query->execute();
    $statement?->fetchField();
  }

  /**
   * Aggregates and finishes a run that has no open jobs left.
   */
  public function completeIfDone(int $run_id, int $now): void {
    $run = $this->storage()->loadUnchanged($run_id);
    if (!$run instanceof ScanRun || $run->get('status')->getString() !== 'running') {
      return;
    }
    $open = $this->database->select('sitehealth_job', 'j')
      ->condition('scan_run_id', $run_id)
      ->condition('status', ['queued', 'leased'], 'IN')
      ->countQuery()
      ->execute()
      ?->fetchField();
    $open = is_numeric($open) ? (int) $open : 0;
    if ($open > 0) {
      // The run is not saved here, so ScanEvents invalidates its cache tag
      // before it publishes the progress.
      $total = (int) $run->get('pages_total')->getString();
      $this->scanEvents->changed($run, max(0, $total - $open));
      return;
    }

    $query = $this->database->select('sitehealth_page_result', 'r')
      ->condition('scan_run_id', $run_id)
      ->condition('form_factor', 'mobile');
    $query->addExpression('AVG(r.score_performance)', 'performance');
    $query->addExpression('AVG(r.score_accessibility)', 'accessibility');
    $query->addExpression('AVG(r.score_best_practices)', 'best_practices');
    $query->addExpression('AVG(r.score_seo)', 'seo');
    $query->addExpression("SUM(CASE WHEN r.status = 'ok' THEN 1 ELSE 0 END)", 'ok');
    $query->addExpression("SUM(CASE WHEN r.status = 'failed' THEN 1 ELSE 0 END)", 'failed');
    $row = $query->execute()?->fetchAssoc();
    $row = is_array($row) ? $row : [];

    $project_id = (int) $run->get('project')->getString();
    $issues = $this->database->select('sitehealth_issue', 'i')
      ->condition('project_id', $project_id);
    $issues->addExpression("SUM(CASE WHEN i.status = 'open' THEN 1 ELSE 0 END)", 'open');
    $issues->addExpression('SUM(CASE WHEN i.first_seen_scan = :run_id THEN 1 ELSE 0 END)', 'new', [':run_id' => $run_id]);
    $issues->addExpression('SUM(CASE WHEN i.fixed_scan = :run_id THEN 1 ELSE 0 END)', 'fixed', [':run_id' => $run_id]);
    $counts = $issues->execute()?->fetchAssoc();
    $counts = is_array($counts) ? $counts : [];

    $pages_ok = self::count($row['ok'] ?? NULL);
    $run->set('score_performance', self::score($row['performance'] ?? NULL))
      ->set('score_accessibility', self::score($row['accessibility'] ?? NULL))
      ->set('score_best_practices', self::score($row['best_practices'] ?? NULL))
      ->set('score_seo', self::score($row['seo'] ?? NULL))
      ->set('pages_ok', $pages_ok)
      ->set('pages_failed', self::count($row['failed'] ?? NULL))
      ->set('issues_open', self::count($counts['open'] ?? NULL))
      ->set('issues_new', self::count($counts['new'] ?? NULL))
      ->set('issues_fixed', self::count($counts['fixed'] ?? NULL))
      ->set('finished', $now);
    if ($pages_ok === 0) {
      $run->set('status', 'failed')->set('error', 'No page could be audited.');
    }
    else {
      $run->set('status', 'completed');
    }
    $run->save();
  }

  /**
   * Formats a mean score, or NULL when there was no value.
   */
  private static function score(mixed $value): ?string {
    return is_numeric($value) ? number_format((float) $value, 2, '.', '') : NULL;
  }

  /**
   * Reads a COUNT or SUM of an empty set as zero.
   */
  private static function count(mixed $value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * The scan run storage.
   */
  private function storage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('sitehealth_scan_run');
  }

}

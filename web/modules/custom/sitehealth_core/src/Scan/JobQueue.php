<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;

/**
 * Hands out crawl jobs to workers and keeps their leases.
 */
final class JobQueue {

  /**
   * How long a lease is valid, in seconds.
   */
  public const LEASE_SECONDS = 120;

  /**
   * How often a job may be leased before it fails for good.
   */
  private const MAX_ATTEMPTS = 3;

  /**
   * How many expired leases one claim releases.
   */
  private const RELEASE_LIMIT = 50;

  /**
   * How many queued job ids a claim tries before it gives up.
   */
  private const CLAIM_TRIES = 50;

  /**
   * The error stored when a lease runs out.
   */
  private const EXPIRED_ERROR = 'The job lease expired.';

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly RunCompletion $runCompletion,
  ) {}

  /**
   * Claims the oldest queued job, or NULL when there is none.
   *
   * The lease is taken with a conditional update: a worker that loses the
   * race simply tries the next queued job. A job without a usable run is
   * deleted, since nothing could ever complete it. The lease and the run
   * change of one attempt share a transaction: a concurrent cancel waits for
   * the job's row lock and cannot be overwritten by the run save.
   *
   * @return array<string, mixed>|null
   *   The job in the shape of the worker API, or NULL.
   */
  public function claim(): ?array {
    $this->releaseExpiredLeases();
    for ($try = 0; $try < self::CLAIM_TRIES; $try++) {
      $now = $this->time->getRequestTime();
      $transaction = $this->database->startTransaction();
      try {
        $query = $this->database->select('sitehealth_job', 'j')
          ->fields('j', ['id', 'scan_run_id', 'type', 'page_id'])
          ->condition('status', 'queued')
          // Queued jobs always have an expiry of 0; this lets the
          // status_lease_expires index give the id order without a sort.
          ->condition('lease_expires', 0)
          ->orderBy('id')
          ->range(0, 1);
        $busy = $this->busyAuditRuns();
        if ($busy !== []) {
          // Crawl jobs are unaffected; at most two audits of one run may be
          // leased at a time. A small overshoot under concurrent claims is
          // acceptable.
          $query->condition($this->database->condition('OR')
            ->condition('type', 'crawl')
            ->condition('scan_run_id', $busy, 'NOT IN'));
        }
        $statement = $query->execute();
        $job = $statement?->fetchAssoc();
        if (!is_array($job)) {
          unset($transaction);
          return NULL;
        }

        $token = bin2hex(random_bytes(32));
        $leased = $this->database->update('sitehealth_job')
          ->fields([
            'status' => 'leased',
            'lease_token' => $token,
            'lease_expires' => $now + self::LEASE_SECONDS,
            'changed' => $now,
          ])
          ->expression('attempts', 'attempts + 1')
          ->condition('id', self::asInt($job['id']))
          ->condition('status', 'queued')
          ->execute();
        if ($leased !== 1) {
          unset($transaction);
          continue;
        }

        $run = $this->storage()->loadUnchanged(self::asInt($job['scan_run_id']));
        $project = $run instanceof ScanRun ? $run->get('project')->entity : NULL;
        if (!$run instanceof ScanRun || !$project instanceof Project
          || !in_array($run->get('status')->getString(), ['queued', 'running'], TRUE)) {
          $this->database->delete('sitehealth_job')
            ->condition('id', self::asInt($job['id']))
            ->execute();
          unset($transaction);
          continue;
        }
        $type = is_string($job['type'] ?? NULL) ? $job['type'] : '';
        $page_url = NULL;
        if ($type === 'audit') {
          $statement = $this->database->select('sitehealth_page', 'p')
            ->fields('p', ['url'])
            ->condition('id', self::asInt($job['page_id'] ?? 0))
            ->condition('project_id', (int) $project->id())
            ->execute();
          $page_url = $statement?->fetchField();
          if (!is_string($page_url) || $page_url === '') {
            // No page, so no worker could ever complete this job. Its row lock
            // is released before the run is checked for completion.
            $this->database->delete('sitehealth_job')
              ->condition('id', self::asInt($job['id']))
              ->execute();
            unset($transaction);
            $this->completeAfterOrphan(self::asInt($job['scan_run_id']), $now);
            continue;
          }
        }
        if ($run->get('status')->getString() === 'queued') {
          $run->set('status', 'running')->set('started', $now)->save();
        }

        $result = [
          'id' => self::asInt($job['id']),
          'type' => $type,
          'leaseToken' => $token,
          'leaseSeconds' => self::LEASE_SECONDS,
          'project' => [
            'baseUrl' => $project->get('base_url')->getString(),
            'pageLimit' => (int) $project->get('page_limit')->getString(),
            'includePatterns' => $this->patterns($project->get('include_patterns')->getString()),
            'excludePatterns' => $this->patterns($project->get('exclude_patterns')->getString()),
          ],
        ];
        if ($type === 'audit') {
          $result['page'] = [
            'url' => $page_url,
            'desktop' => (bool) $project->get('audit_desktop')->getString(),
          ];
        }
        unset($transaction);
        return $result;
      }
      catch (\Throwable $exception) {
        if (isset($transaction)) {
          $transaction->rollBack();
        }
        throw $exception;
      }
    }
    return NULL;
  }

  /**
   * The type of a job, or NULL when there is no such job.
   */
  public function type(int $job_id): ?string {
    $type = $this->database->select('sitehealth_job', 'j')
      ->fields('j', ['type'])
      ->condition('id', $job_id)
      ->execute()
      ?->fetchField();
    return is_string($type) ? $type : NULL;
  }

  /**
   * Extends a lease, if the worker still owns the job.
   */
  public function heartbeat(int $job_id, string $token): bool {
    $now = $this->time->getRequestTime();
    $updated = $this->database->update('sitehealth_job')
      ->fields(['lease_expires' => $now + self::LEASE_SECONDS, 'changed' => $now])
      ->condition('id', $job_id)
      ->condition('lease_token', $token)
      ->condition('status', 'leased')
      ->execute();
    return $updated > 0;
  }

  /**
   * Treats a reported failure like an expired lease: retry, then fail.
   *
   * @return bool
   *   FALSE when the worker has lost the lease.
   */
  public function reportFailure(int $job_id, string $token, string $error): bool {
    $statement = $this->database->select('sitehealth_job', 'j')
      ->fields('j', ['id', 'scan_run_id', 'attempts', 'lease_token', 'type', 'page_id'])
      ->condition('id', $job_id)
      ->condition('lease_token', $token)
      ->condition('status', 'leased')
      ->execute();
    $job = $statement?->fetchAssoc();
    if (!is_array($job)) {
      return FALSE;
    }
    $this->resolveLease($job, $error);
    return TRUE;
  }

  /**
   * Releases up to 50 leases whose time has run out.
   */
  private function releaseExpiredLeases(): void {
    $statement = $this->database->select('sitehealth_job', 'j')
      ->fields('j', ['id', 'scan_run_id', 'attempts', 'lease_token', 'type', 'page_id'])
      ->condition('status', 'leased')
      ->condition('lease_expires', $this->time->getRequestTime(), '<')
      ->range(0, self::RELEASE_LIMIT)
      ->execute();
    foreach ($statement?->fetchAll(FetchAs::Associative) ?? [] as $job) {
      if (is_array($job)) {
        $this->resolveLease($job, self::EXPIRED_ERROR, TRUE);
      }
    }
  }

  /**
   * Requeues a job that has attempts left, or fails it and its run.
   *
   * The selected lease token is part of the condition: a heartbeat or a
   * re-claim between the SELECT and the UPDATE must not be overwritten. The
   * expiry path also requires the lease to still be expired. Failing the run
   * is part of the same transaction as failing the job.
   *
   * @param array<mixed> $job
   *   The id, scan_run_id, attempts, lease_token, type and page_id of a
   *   leased job.
   * @param bool $expired
   *   Whether the lease was selected because it ran out.
   */
  private function resolveLease(array $job, string $error, bool $expired = FALSE): void {
    $now = $this->time->getRequestTime();
    $fields = ['lease_token' => '', 'lease_expires' => 0, 'error' => $error, 'changed' => $now];
    if (self::asInt($job['attempts']) < self::MAX_ATTEMPTS) {
      // Release the lease before another claim can see the job.
      $fields['status'] = 'queued';
    }
    else {
      $fields['status'] = 'failed';
    }
    $token = is_string($job['lease_token'] ?? NULL) ? $job['lease_token'] : '';
    $transaction = $this->database->startTransaction();
    try {
      $update = $this->database->update('sitehealth_job')
        ->fields($fields)
        ->condition('id', self::asInt($job['id']))
        ->condition('lease_token', $token)
        ->condition('status', 'leased');
      if ($expired) {
        $update->condition('lease_expires', $now, '<');
      }
      $updated = $update->execute();
      if ($updated === 1 && $fields['status'] === 'failed') {
        $run_id = self::asInt($job['scan_run_id']);
        if (($job['type'] ?? NULL) === 'audit') {
          // An audit that fails for good is one failed page, not a failed run.
          $this->failAuditPage($run_id, self::asInt($job['page_id'] ?? 0), $error, $now);
        }
        else {
          $this->failRun($run_id, $error, $now);
        }
      }
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Fails a run whose job failed for good.
   */
  private function failRun(int $run_id, string $error, int $now): void {
    $run = $this->storage()->loadUnchanged($run_id);
    if ($run instanceof ScanRun && in_array($run->get('status')->getString(), ['queued', 'running'], TRUE)) {
      $run->set('status', 'failed')
        ->set('error', $error)
        ->set('finished', $now)
        ->save();
    }
  }

  /**
   * The runs that already have the maximum number of leased audit jobs.
   *
   * @return list<int>
   *   The run IDs.
   */
  private function busyAuditRuns(): array {
    $query = $this->database->select('sitehealth_job', 'j')
      ->fields('j', ['scan_run_id'])
      ->condition('type', 'audit')
      ->condition('status', 'leased')
      ->groupBy('j.scan_run_id');
    $query->having('COUNT(*) >= 2');
    $ids = [];
    foreach ($query->execute()?->fetchCol() ?? [] as $id) {
      $ids[] = self::asInt($id);
    }
    return $ids;
  }

  /**
   * Completes a run after an orphaned audit job was deleted.
   */
  private function completeAfterOrphan(int $run_id, int $now): void {
    if ($run_id === 0) {
      return;
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->runCompletion->lock($run_id);
      $this->runCompletion->completeIfDone($run_id, $now);
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Records a failed page for an audit job that failed for good.
   */
  private function failAuditPage(int $run_id, int $page_id, string $error, int $now): void {
    if ($run_id === 0 || $page_id === 0) {
      return;
    }
    $this->runCompletion->lock($run_id);
    $run = $this->storage()->loadUnchanged($run_id);
    if (!$run instanceof ScanRun || $run->get('status')->getString() !== 'running') {
      return;
    }
    $this->database->insert('sitehealth_page_result')
      ->fields([
        'page_id', 'scan_run_id', 'status', 'error_reason', 'form_factor', 'created',
      ])
      ->values([
        'page_id' => $page_id,
        'scan_run_id' => $run_id,
        'status' => 'failed',
        'error_reason' => mb_substr($error, 0, 255),
        'form_factor' => 'mobile',
        'created' => $now,
      ])
      ->execute();
    $this->runCompletion->completeIfDone($run_id, $now);
  }

  /**
   * Returns the pattern lines of a project field that can be used.
   *
   * @return list<string>
   *   The trimmed lines starting with a slash.
   */
  private function patterns(string $value): array {
    $patterns = [];
    foreach (explode("\n", $value) as $line) {
      $line = trim($line);
      if ($line !== '' && str_starts_with($line, '/')) {
        $patterns[] = $line;
      }
    }
    return $patterns;
  }

  /**
   * Reads a numeric column of a fetched row.
   */
  private static function asInt(mixed $value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * The scan run storage.
   */
  private function storage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('sitehealth_scan_run');
  }

}

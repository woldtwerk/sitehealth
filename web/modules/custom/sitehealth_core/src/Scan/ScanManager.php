<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;

/**
 * Starts and cancels the scans of a project.
 *
 * Access ("scan" on the project) is the caller's job: scans are also started
 * from Drush and, later, from a scheduler.
 */
final class ScanManager {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Starts a scan run and its crawl job.
   *
   * The lock serialises the check for an active run and the insert, so two
   * simultaneous starts of one project cannot both succeed.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project to scan.
   * @param string $trigger
   *   manual or schedule.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Who started the scan, when there is a user.
   *
   * @return \Drupal\sitehealth_core\Entity\ScanRun
   *   The new run.
   *
   * @throws \Drupal\sitehealth_core\Scan\ActiveScanException
   *   When the project already has a queued or running run, or one is being
   *   started.
   */
  public function start(Project $project, string $trigger = 'manual', ?AccountInterface $account = NULL): ScanRun {
    $lock_id = 'sitehealth_scan:' . $project->id();
    if (!$this->lock->acquire($lock_id)) {
      throw new ActiveScanException('A scan of this project is already being started.');
    }
    try {
      $active = $this->entityTypeManager->getStorage('sitehealth_scan_run')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('project', $project->id())
        ->condition('status', ['queued', 'running'], 'IN')
        ->range(0, 1)
        ->execute();
      if ($active !== []) {
        throw new ActiveScanException('This project already has an active scan.');
      }

      $now = $this->time->getRequestTime();
      $transaction = $this->database->startTransaction();
      try {
        $run = ScanRun::create([
          'project' => $project->id(),
          'status' => 'queued',
          'trigger' => $trigger,
          'triggered_by' => $account?->id(),
        ]);
        $run->save();
        $this->database->insert('sitehealth_job')->fields([
          'scan_run_id' => (int) $run->id(),
          'type' => 'crawl',
          'status' => 'queued',
          'created' => $now,
          'changed' => $now,
        ])->execute();
        unset($transaction);
      }
      catch (\Throwable $exception) {
        $transaction->rollBack();
        throw $exception;
      }
      return $run;
    }
    finally {
      $this->lock->release($lock_id);
    }
  }

  /**
   * Cancels a run: its jobs go first, so a worker cannot store a result after.
   */
  public function cancel(ScanRun $run): void {
    $transaction = $this->database->startTransaction();
    try {
      $this->database->delete('sitehealth_job')
        ->condition('scan_run_id', $run->id())
        ->execute();
      $fresh = $this->entityTypeManager->getStorage('sitehealth_scan_run')->loadUnchanged(intval($run->id()));
      if ($fresh instanceof ScanRun && in_array($fresh->get('status')->getString(), ['queued', 'running'], TRUE)) {
        $fresh->set('status', 'cancelled')
          ->set('finished', $this->time->getRequestTime())
          ->save();
      }
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

}

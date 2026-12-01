<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\ScanEvents;

/**
 * Publishes the insert and every change of a scan run.
 *
 * This covers the start (queued), the claim (running), the crawl's page count,
 * the aggregate when the run completes and a run that fails or is cancelled.
 * RunCompletion publishes the progress between two audits itself; it does not
 * save the run.
 */
final class ScanEventHooks {

  /**
   * The run states that end a scan.
   */
  private const FINISHED = ['completed', 'failed', 'cancelled'];

  public function __construct(
    private readonly ScanEvents $scanEvents,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_insert() for scan runs.
   */
  #[Hook('sitehealth_scan_run_insert')]
  public function insert(EntityInterface $run): void {
    if ($run instanceof ScanRun) {
      $this->scanEvents->changed($run, self::done($run));
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for scan runs.
   */
  #[Hook('sitehealth_scan_run_update')]
  public function update(EntityInterface $run): void {
    if ($run instanceof ScanRun) {
      $this->scanEvents->changed($run, self::done($run));
    }
  }

  /**
   * The done count of a finished run; a running one reports it per event.
   */
  private static function done(ScanRun $run): int {
    if (!in_array($run->get('status')->getString(), self::FINISHED, TRUE)) {
      return 0;
    }
    return (int) $run->get('pages_ok')->getString() + (int) $run->get('pages_failed')->getString();
  }

}

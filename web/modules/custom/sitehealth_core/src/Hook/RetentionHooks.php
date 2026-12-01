<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\sitehealth_core\Scan\ReportStore;

/**
 * Expires page results that are older than the retention period.
 *
 * Scan runs, pages, issues and links are kept for good; only the per-page
 * results of audits expire. The report files of an expired result go with it.
 * The reports of the five newest runs of a page are pruned after every audit
 * already (ReportStore::prunePage()).
 */
final class RetentionHooks {

  /**
   * The state key of the last complete retention run.
   */
  private const LAST_RUN_STATE = 'sitehealth_core.retention_last_run';

  /**
   * How many months a page result is kept.
   */
  private const MONTHS = 12;

  /**
   * How many results one batch selects, deletes and discards.
   */
  private const BATCH_SIZE = 500;

  /**
   * How many batches one cron run deletes.
   *
   * A large backlog is spread over several cron runs, so no single request
   * holds the table for long. When the budget is used up, the run is not
   * recorded and the next cron run continues.
   */
  private const MAX_BATCHES = 20;

  /**
   * The minimum distance between two retention runs, in seconds.
   */
  private const INTERVAL = 86400;

  public function __construct(
    private readonly Connection $database,
    private readonly ReportStore $reportStore,
    private readonly StateInterface $state,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly TimeInterface $time,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $now = $this->time->getRequestTime();
    $last = $this->state->get(self::LAST_RUN_STATE);
    if (is_numeric($last) && $now - (int) $last < self::INTERVAL) {
      return;
    }
    $cutoff = strtotime('-' . self::MONTHS . ' months', $now);
    if (!is_int($cutoff)) {
      return;
    }

    // The created index serves this query, and batches keep the deletions
    // small: the rows of a batch are selected by ID, then deleted, then their
    // files are removed.
    $deleted = 0;
    $batches = 0;
    do {
      $rows = $this->database->select('sitehealth_page_result', 'r')
        ->fields('r', ['id', 'report_uri'])
        ->condition('created', $cutoff, '<')
        ->orderBy('created')
        ->range(0, self::BATCH_SIZE)
        ->execute()?->fetchAll(FetchAs::Associative) ?? [];
      $ids = [];
      $uris = [];
      foreach ($rows as $row) {
        if (!is_array($row) || !is_numeric($row['id'] ?? NULL)) {
          continue;
        }
        $ids[] = (int) $row['id'];
        $uri = $row['report_uri'] ?? NULL;
        if (is_string($uri)) {
          $uris[] = $uri;
        }
      }
      if ($ids === []) {
        break;
      }
      $this->database->delete('sitehealth_page_result')
        ->condition('id', $ids, 'IN')
        ->execute();
      foreach ($uris as $uri) {
        $this->reportStore->discard($uri);
      }
      $deleted += count($ids);
      $batches++;
    } while ($batches < self::MAX_BATCHES);

    if ($deleted > 0) {
      // Screens that show page results cache with this tag.
      $this->cacheTagsInvalidator->invalidateTags(['sitehealth_scan_run_list']);
      $this->loggerFactory->get('sitehealth')->info('Sitehealth retention deleted @count page results older than @date.', [
        '@count' => $deleted,
        '@date' => date('Y-m-d', $cutoff),
      ]);
    }

    // When the budget is used up and rows may remain, the next cron run
    // continues instead of waiting a day.
    if ($batches < self::MAX_BATCHES || !$this->hasExpired($cutoff)) {
      $this->state->set(self::LAST_RUN_STATE, $now);
    }
  }

  /**
   * Whether a page result older than the cut-off is left.
   */
  private function hasExpired(int $cutoff): bool {
    return $this->database->select('sitehealth_page_result', 'r')
      ->fields('r', ['id'])
      ->condition('created', $cutoff, '<')
      ->range(0, 1)
      ->execute()?->fetchField() !== FALSE;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\sitehealth_core\Entity\ScanRun;
use Psr\Log\LoggerInterface;

/**
 * Publishes the progress and the end of a scan run.
 *
 * The event is published only after the outermost transaction committed: a
 * subscriber must never see a status that a rollback takes back. Inside a
 * transaction the callback runs when the root transaction ends, and not at all
 * when it was rolled back. The run's cache tag is invalidated first, so a
 * subscriber's refetch is not served stale from a cache.
 */
final class ScanEvents {

  /**
   * A run that is queued or running.
   */
  public const TYPE_PROGRESS = 'scan-progress';

  /**
   * A run that completed, failed or was cancelled.
   */
  public const TYPE_COMPLETED = 'scan-completed';

  /**
   * The run states that end a scan.
   */
  private const FINISHED = ['completed', 'failed', 'cancelled'];

  public function __construct(
    private readonly Connection $database,
    private readonly ScanEventPublisherInterface $publisher,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * The Mercure topic of a project's scans.
   */
  public function topic(int $project_id): string {
    return '/projects/' . $project_id . '/scan';
  }

  /**
   * Announces the state of a run, after the current transaction committed.
   *
   * @param \Drupal\sitehealth_core\Entity\ScanRun $run
   *   The run.
   * @param int $done
   *   How many pages are done; the run's page count when it has finished.
   */
  public function changed(ScanRun $run, int $done): void {
    $topic = $this->topic((int) $run->get('project')->getString());
    $type = in_array($run->get('status')->getString(), self::FINISHED, TRUE)
      ? self::TYPE_COMPLETED
      : self::TYPE_PROGRESS;
    $payload = [
      'done' => $done,
      'total' => (int) $run->get('pages_total')->getString(),
    ];
    $tags = $run->getCacheTags();

    $publish = function (bool $success) use ($tags, $topic, $type, $payload): void {
      if (!$success) {
        return;
      }
      // The data is committed: nothing here may fail the request any more.
      try {
        $this->cacheTagsInvalidator->invalidateTags($tags);
        $this->publisher->publish($topic, $type, $payload);
      }
      catch (\Throwable $exception) {
        $this->logger->error('A Sitehealth scan event could not be published: @message', [
          '@message' => $exception->getMessage(),
        ]);
      }
    };

    if ($this->database->inTransaction()) {
      $this->database->transactionManager()->addPostTransactionCallback($publish);
    }
    else {
      $publish(TRUE);
    }
  }

}

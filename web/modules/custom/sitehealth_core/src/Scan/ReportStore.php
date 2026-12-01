<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Site\Settings;
use Psr\Log\LoggerInterface;

/**
 * Stores the gzipped raw reports and prunes the files of a page.
 *
 * Report paths are built from integers and the two known form factors only;
 * nothing from the worker ever becomes a path segment. A report is optional:
 * when the private file system is missing or a write fails, the result is
 * stored without a report URI and the problem is logged.
 */
final class ReportStore {

  /**
   * The base directory of the reports.
   */
  private const DIRECTORY = 'private://sitehealth/reports';

  /**
   * How many scan runs of a page keep their reports.
   */
  private const KEEP_RUNS = 5;

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    private readonly Connection $database,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Writes one report, returning its URI or NULL when it was not stored.
   */
  public function store(
    int $project_id,
    int $run_id,
    int $page_id,
    string $form_factor,
    string $base64,
  ): ?string {
    if (!in_array($form_factor, ['mobile', 'desktop'], TRUE)) {
      return NULL;
    }
    $private_path = Settings::get('file_private_path');
    if (!is_string($private_path) || $private_path === '') {
      $this->logger->warning('The private file system is not configured, so the Sitehealth report was not stored.');
      return NULL;
    }
    $bytes = base64_decode($base64, TRUE);
    if ($bytes === FALSE || $bytes === '') {
      $this->logger->warning('A Sitehealth report could not be decoded.');
      return NULL;
    }
    try {
      $directory = sprintf('%s/%d/%d', self::DIRECTORY, $project_id, $run_id);
      $flags = FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS;
      if (!$this->fileSystem->prepareDirectory($directory, $flags)) {
        $this->logger->warning('The Sitehealth report directory could not be created.');
        return NULL;
      }
      // Never overwrite: a repeated or late upload writes its own file, so
      // discarding it cannot remove a report that was already stored.
      $uri = sprintf('%s/%d-%s.json.gz', $directory, $page_id, $form_factor);
      return $this->fileSystem->saveData($bytes, $uri, FileExists::Rename);
    }
    catch (\Throwable) {
      $this->logger->warning('A Sitehealth report could not be written.');
      return NULL;
    }
  }

  /**
   * Removes a report that was written for a result that was not stored.
   */
  public function discard(?string $uri): void {
    if ($uri !== NULL && str_starts_with($uri, self::DIRECTORY . '/')) {
      try {
        $this->fileSystem->delete($uri);
      }
      catch (\Throwable) {
        // Nothing to clean up that a later prune would not remove.
      }
    }
  }

  /**
   * Keeps the reports of the five newest runs of a page.
   *
   * Runs are ordered by their ID, which follows their creation. Both form
   * factors of a kept run stay; the report URIs of the older rows are cleared
   * before their files are removed.
   */
  public function prunePage(int $page_id): void {
    $keep = [];
    foreach ($this->database->select('sitehealth_page_result', 'r')
      ->fields('r', ['scan_run_id'])
      ->distinct()
      ->condition('page_id', $page_id)
      ->condition('report_uri', NULL, 'IS NOT NULL')
      ->orderBy('scan_run_id', 'DESC')
      ->range(0, self::KEEP_RUNS)
      ->execute()?->fetchCol() ?? [] as $run_id) {
      $keep[] = self::asInt($run_id);
    }

    $query = $this->database->select('sitehealth_page_result', 'r')
      ->fields('r', ['id', 'report_uri'])
      ->condition('page_id', $page_id)
      ->condition('report_uri', NULL, 'IS NOT NULL');
    if ($keep !== []) {
      $query->condition('scan_run_id', $keep, 'NOT IN');
    }
    $rows = $query->execute()?->fetchAll(FetchAs::Associative) ?? [];
    $ids = [];
    $uris = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $id = self::asInt($row['id'] ?? NULL);
      $uri = $row['report_uri'] ?? NULL;
      if ($id === 0 || !is_string($uri)) {
        continue;
      }
      $ids[] = $id;
      $uris[] = $uri;
    }
    if ($ids === []) {
      return;
    }
    $this->database->update('sitehealth_page_result')
      ->fields(['report_uri' => NULL])
      ->condition('id', $ids, 'IN')
      ->execute();
    foreach ($uris as $uri) {
      $this->discard($uri);
    }
  }

  /**
   * Reads a numeric column of a fetched row.
   */
  private static function asInt(mixed $value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

  /**
   * Removes the directory of one scan run.
   */
  public function deleteRun(int $project_id, int $run_id): void {
    $this->deleteDirectory(sprintf('%s/%d/%d', self::DIRECTORY, $project_id, $run_id));
  }

  /**
   * Removes the directory of one project.
   */
  public function deleteProject(int $project_id): void {
    $this->deleteDirectory(sprintf('%s/%d', self::DIRECTORY, $project_id));
  }

  /**
   * Removes a directory and everything below it.
   */
  private function deleteDirectory(string $uri): void {
    $private_path = Settings::get('file_private_path');
    if (!is_string($private_path) || $private_path === '') {
      return;
    }
    try {
      $this->fileSystem->deleteRecursive($uri);
    }
    catch (\Throwable) {
      // A missing or unreadable directory needs no further cleanup here.
    }
  }

}

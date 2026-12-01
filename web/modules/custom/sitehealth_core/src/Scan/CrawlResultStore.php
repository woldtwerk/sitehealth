<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Plugin\Validation\Constraint\HttpUrlConstraintValidator;

/**
 * Validates a crawl result and stores the pages and broken links.
 */
final class CrawlResultStore {

  /**
   * How many URLs are handled per SELECT or INSERT.
   */
  private const CHUNK_SIZE = 500;

  /**
   * The most broken links one result may contain.
   */
  private const MAX_LINKS = 20000;

  /**
   * The most characters of a URL or a stored error.
   */
  private const MAX_LENGTH = 2048;

  private const MAX_ERROR_LENGTH = 255;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly JobQueue $jobQueue,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Stores the result of a completed crawl, or requeues/fails a failed one.
   *
   * Everything that can be rejected is checked before the transaction starts,
   * so an invalid result leaves no rows behind.
   *
   * @param int $job_id
   *   The job from the route.
   * @param string $token
   *   The lease token from the body.
   * @param \stdClass $data
   *   The decoded JSON object.
   *
   * @throws \Drupal\sitehealth_core\Scan\LeaseLostException
   *   When the job, its run or the lease is gone.
   * @throws \Drupal\sitehealth_core\Scan\InvalidResultException
   *   When the content is invalid; nothing is stored.
   */
  public function store(int $job_id, string $token, \stdClass $data): void {
    $statement = $this->database->select('sitehealth_job', 'j')
      ->fields('j', ['id', 'scan_run_id', 'type'])
      ->condition('id', $job_id)
      ->execute();
    $job = $statement?->fetchAssoc();
    if (!is_array($job) || ($job['type'] ?? NULL) !== 'crawl') {
      throw new LeaseLostException();
    }
    $run = $this->entityTypeManager->getStorage('sitehealth_scan_run')->loadUnchanged(self::asInt($job['scan_run_id']));
    $project = $run instanceof ScanRun ? $run->get('project')->entity : NULL;
    if (!$run instanceof ScanRun || !$project instanceof Project) {
      throw new LeaseLostException();
    }

    $status = $data->status ?? NULL;
    if (!is_string($status) || !in_array($status, ['completed', 'failed'], TRUE)) {
      throw new InvalidResultException('Unknown result status.');
    }
    $error = $this->error($data);
    if ($status === 'failed') {
      if (!$this->jobQueue->reportFailure($job_id, $token, $error)) {
        throw new LeaseLostException();
      }
      return;
    }

    $pages = $this->pages($data, $project);
    $links = $this->links($data, $pages);

    $now = $this->time->getRequestTime();
    $transaction = $this->database->startTransaction();
    try {
      $updated = $this->database->update('sitehealth_job')
        ->fields([
          'status' => 'done',
          'lease_token' => '',
          'lease_expires' => 0,
          'changed' => $now,
        ])
        ->condition('id', $job_id)
        ->condition('lease_token', $token)
        ->condition('status', 'leased')
        ->condition('type', 'crawl')
        ->execute();
      if ($updated !== 1) {
        throw new LeaseLostException();
      }
      // The run may have been cancelled while the worker was crawling.
      $run = $this->entityTypeManager->getStorage('sitehealth_scan_run')->loadUnchanged((int) $run->id());
      if (!$run instanceof ScanRun || $run->get('status')->getString() !== 'running') {
        throw new LeaseLostException();
      }

      $project_id = (int) $project->id();
      $this->database->update('sitehealth_page')
        ->fields(['active' => 0])
        ->condition('project_id', $project_id)
        ->execute();

      foreach (array_chunk($pages, self::CHUNK_SIZE) as $chunk) {
        $this->storePages($project_id, $chunk, $now);
      }
      $this->markGoneIssues($project_id);
      foreach (array_chunk($links, self::CHUNK_SIZE) as $chunk) {
        $this->storeLinks($project_id, (int) $run->id(), $chunk, $now);
      }
      $this->queueAuditJobs($project_id, (int) $run->id(), $now);

      // The audits complete the run; a crawl alone leaves it running.
      $run->set('pages_total', count($pages))->save();
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Updates the pages of one chunk that already exist and inserts the rest.
   *
   * @param list<string> $urls
   *   The page URLs of this chunk.
   */
  private function storePages(int $project_id, array $urls, int $now): void {
    $hashes = [];
    foreach ($urls as $url) {
      $hashes[hash('sha256', $url)] = $url;
    }
    $statement = $this->database->select('sitehealth_page', 'p')
      ->fields('p', ['url_hash', 'id'])
      ->condition('project_id', $project_id)
      ->condition('url_hash', array_keys($hashes), 'IN')
      ->execute();
    $existing = $statement?->fetchAllKeyed() ?? [];
    if ($existing !== []) {
      $this->database->update('sitehealth_page')
        ->fields(['active' => 1, 'last_seen' => $now])
        ->condition('project_id', $project_id)
        ->condition('url_hash', array_keys($existing), 'IN')
        ->execute();
    }

    $new = array_diff_key($hashes, $existing);
    if ($new === []) {
      return;
    }
    $insert = $this->database->insert('sitehealth_page')->fields([
      'project_id', 'url', 'url_hash', 'path', 'active', 'first_seen', 'last_seen',
    ]);
    foreach ($new as $hash => $url) {
      $parts = parse_url($url) ?: [];
      $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
      $insert->values([
        'project_id' => $project_id,
        'url' => $url,
        'url_hash' => (string) $hash,
        'path' => $path,
        'active' => 1,
        'first_seen' => $now,
        'last_seen' => $now,
      ]);
    }
    $insert->execute();
  }

  /**
   * Closes open issues whose page was not found by this scan.
   */
  private function markGoneIssues(int $project_id): void {
    $inactive_pages = $this->database->select('sitehealth_page', 'p')
      ->fields('p', ['id'])
      ->condition('project_id', $project_id)
      ->condition('active', 0);
    $this->database->update('sitehealth_issue')
      ->fields(['status' => 'gone'])
      ->condition('project_id', $project_id)
      ->condition('status', 'open')
      ->condition('page_id', $inactive_pages, 'IN')
      ->execute();
  }

  /**
   * Inserts the broken links of one chunk with their source page IDs.
   *
   * @param list<array{source: string, target: string, http_status: int|null, error: string}> $links
   *   The links of this chunk.
   */
  private function storeLinks(int $project_id, int $run_id, array $links, int $now): void {
    $source_hashes = [];
    foreach ($links as $link) {
      $source_hashes[hash('sha256', $link['source'])] = TRUE;
    }
    $statement = $this->database->select('sitehealth_page', 'p')
      ->fields('p', ['url_hash', 'id'])
      ->condition('project_id', $project_id)
      ->condition('url_hash', array_keys($source_hashes), 'IN')
      ->execute();
    $source_ids = $statement?->fetchAllKeyed() ?? [];

    $insert = $this->database->insert('sitehealth_link')->fields([
      'project_id', 'scan_run_id', 'source_page_id', 'target_url', 'target_url_hash',
      'http_status', 'error', 'created',
    ]);
    $count = 0;
    foreach ($links as $link) {
      $page_id = self::asInt($source_ids[hash('sha256', $link['source'])] ?? 0);
      if ($page_id === 0) {
        continue;
      }
      $insert->values([
        'project_id' => $project_id,
        'scan_run_id' => $run_id,
        'source_page_id' => $page_id,
        'target_url' => $link['target'],
        'target_url_hash' => hash('sha256', $link['target']),
        'http_status' => $link['http_status'],
        'error' => $link['error'],
        'created' => $now,
      ]);
      $count++;
    }
    if ($count > 0) {
      $insert->execute();
    }
  }

  /**
   * Queues one audit job per active page, in a single INSERT … SELECT.
   */
  private function queueAuditJobs(int $project_id, int $run_id, int $now): void {
    $select = $this->database->select('sitehealth_page', 'p');
    $select->addField('p', 'id', 'page_id');
    $select->addExpression(':run_id', 'scan_run_id', [':run_id' => $run_id]);
    $select->addExpression("'audit'", 'type');
    $select->addExpression("'queued'", 'status');
    $select->addExpression(':now', 'created', [':now' => $now]);
    $select->addExpression(':now', 'changed', [':now' => $now]);
    $select->condition('p.project_id', $project_id)
      ->condition('p.active', 1);
    $this->database->insert('sitehealth_job')
      ->fields(['page_id', 'scan_run_id', 'type', 'status', 'created', 'changed'])
      ->from($select)
      ->execute();
  }

  /**
   * Reads and truncates an error string.
   */
  private function error(\stdClass $data): string {
    $error = $data->error ?? '';
    if (!is_string($error)) {
      throw new InvalidResultException('Error must be a string.');
    }
    return mb_substr($error, 0, self::MAX_ERROR_LENGTH);
  }

  /**
   * Validates and de-duplicates the crawled pages.
   *
   * @return list<string>
   *   The page URLs.
   */
  private function pages(\stdClass $data, Project $project): array {
    $pages = $data->pages ?? NULL;
    if (!is_array($pages) || !array_is_list($pages)) {
      throw new InvalidResultException('Pages must be a list.');
    }
    $base_url = $project->get('base_url')->getString();
    foreach ($pages as $url) {
      if (!is_string($url) || strlen($url) > self::MAX_LENGTH
        || !HttpUrlConstraintValidator::isHttpUrl($url) || !$this->sameSite($url, $base_url)) {
        throw new InvalidResultException('Invalid page URL.');
      }
    }
    $pages = array_values(array_unique($pages));
    $limit = (int) $project->get('page_limit')->getString();
    if ($pages === [] || count($pages) > $limit) {
      throw new InvalidResultException('Wrong number of pages.');
    }
    return $pages;
  }

  /**
   * Validates the broken links against the reported pages.
   *
   * @param list<string> $pages
   *   The validated page URLs.
   *
   * @return list<array{source: string, target: string, http_status: int|null, error: string}>
   *   The links, with errors truncated.
   */
  private function links(\stdClass $data, array $pages): array {
    $links = $data->brokenLinks ?? [];
    if (!is_array($links) || !array_is_list($links) || count($links) > self::MAX_LINKS) {
      throw new InvalidResultException('Broken links must be a list of at most 20000 entries.');
    }
    $page_set = array_fill_keys($pages, TRUE);
    $out = [];
    foreach ($links as $link) {
      if (!$link instanceof \stdClass) {
        throw new InvalidResultException('A broken link must be an object.');
      }
      $source = $link->source ?? NULL;
      $target = $link->target ?? NULL;
      $status = $link->httpStatus ?? NULL;
      if (!is_string($source) || !isset($page_set[$source])
        || !is_string($target) || strlen($target) > self::MAX_LENGTH || !$this->isTargetUrl($target)
        || ($status !== NULL && (!is_int($status) || $status < 100 || $status > 999))) {
        throw new InvalidResultException('Invalid broken link.');
      }
      $link_error = $link->error ?? '';
      if (!is_string($link_error)) {
        throw new InvalidResultException('Link error must be a string.');
      }
      $out[] = [
        'source' => $source,
        'target' => $target,
        'http_status' => $status,
        'error' => mb_substr($link_error, 0, self::MAX_ERROR_LENGTH),
      ];
    }
    return $out;
  }

  /**
   * Tells whether a URL is on the host and port of the project's base URL.
   *
   * The default ports of http and https count as equal.
   */
  private function sameSite(string $url, string $base_url): bool {
    $parts = parse_url($url);
    $base = parse_url($base_url);
    if (!is_array($parts) || !is_array($base)) {
      return FALSE;
    }
    if (strtolower($parts['host'] ?? '') !== strtolower($base['host'] ?? '')) {
      return FALSE;
    }
    return $this->explicitPort($parts) === $this->explicitPort($base);
  }

  /**
   * Returns the port of parsed URL parts, NULL for the scheme's default.
   *
   * @param array<string, int|string> $parts
   *   The result of parse_url().
   */
  private function explicitPort(array $parts): ?int {
    $default = strtolower((string) ($parts['scheme'] ?? '')) === 'https' ? 443 : 80;
    $port = (int) ($parts['port'] ?? $default);
    return $port === $default ? NULL : $port;
  }

  /**
   * A link target is an http(s) URL; fragments and user info are allowed.
   */
  private function isTargetUrl(string $url): bool {
    if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
      return FALSE;
    }
    $parts = parse_url($url);
    return is_array($parts) && ($parts['host'] ?? '') !== ''
      && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE);
  }

  /**
   * Reads a numeric column of a fetched row.
   */
  private static function asInt(mixed $value): int {
    return is_numeric($value) ? (int) $value : 0;
  }

}

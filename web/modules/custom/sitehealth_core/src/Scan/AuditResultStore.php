<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;

/**
 * Validates an audit result and stores its page results and issues.
 *
 * Everything that can be rejected is checked before anything is written. The
 * job row is conditionally updated first, so a stale token cannot store a
 * result; the run is locked directly afterwards, before it is read again.
 */
final class AuditResultStore {

  /**
   * How many issues are stored per upsert.
   */
  private const CHUNK_SIZE = 500;

  /**
   * The contract limits.
   */
  private const MAX_REPORT_LENGTH = 5242880;
  private const MAX_ISSUES = 5000;
  private const MAX_RULE_LENGTH = 128;
  private const MAX_SELECTOR_LENGTH = 2000;
  private const MAX_SUMMARY_LENGTH = 2000;
  private const MAX_HELP_URL_LENGTH = 512;
  private const MAX_ERROR_LENGTH = 255;
  private const MAX_COUNT = 1000000;

  /**
   * The gzip magic bytes a report must start with.
   */
  private const GZIP_MAGIC = "\x1f\x8b";

  /**
   * The allowed form factors and issue impacts.
   */
  private const FORM_FACTORS = ['mobile', 'desktop'];
  private const IMPACTS = ['minor', 'moderate', 'serious', 'critical'];
  private const SCORE_KEYS = ['performance', 'accessibility', 'bestPractices', 'seo'];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly JobQueue $jobQueue,
    private readonly RunCompletion $runCompletion,
    private readonly ReportStore $reportStore,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Stores the result of an audit job, or requeues/fails a reported failure.
   *
   * @throws \Drupal\sitehealth_core\Scan\LeaseLostException
   *   When the job, its run or the lease is gone, or the job is not an audit.
   * @throws \Drupal\sitehealth_core\Scan\InvalidResultException
   *   When the content is invalid; nothing is stored.
   */
  public function store(int $job_id, string $token, \stdClass $data): void {
    $statement = $this->database->select('sitehealth_job', 'j')
      ->fields('j', ['id', 'scan_run_id', 'type', 'page_id'])
      ->condition('id', $job_id)
      ->execute();
    $job = $statement?->fetchAssoc();
    if (!is_array($job) || ($job['type'] ?? NULL) !== 'audit') {
      throw new LeaseLostException();
    }
    $run = $this->storage()->loadUnchanged(self::asInt($job['scan_run_id']));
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

    $audits = $this->audits($data);
    $axe = $this->axe($data);
    $now = $this->time->getRequestTime();
    $project_id = (int) $project->id();
    $run_id = (int) $run->id();
    $page_id = self::asInt($job['page_id'] ?? 0);

    // Files are written before the transaction; a failed transaction removes
    // them again, so an uncommitted result leaves no report behind.
    $written = [];
    foreach ($audits as &$audit) {
      $audit['report_uri'] = NULL;
      if ($audit['report'] !== NULL) {
        $uri = $this->reportStore->store($project_id, $run_id, $page_id, $audit['formFactor'], $audit['report']);
        if ($uri !== NULL) {
          $written[] = $uri;
          $audit['report_uri'] = $uri;
        }
      }
    }
    unset($audit);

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
        ->condition('type', 'audit')
        ->execute();
      if ($updated !== 1) {
        throw new LeaseLostException();
      }
      $this->runCompletion->lock($run_id);
      $fresh = $this->storage()->loadUnchanged($run_id);
      if (!$fresh instanceof ScanRun || $fresh->get('status')->getString() !== 'running') {
        throw new LeaseLostException();
      }
      $this->storePageResults($run_id, $page_id, $audits, $axe, $now);
      $this->storeIssues($project_id, $page_id, $run_id, $axe['issues']);
      $this->runCompletion->completeIfDone($run_id, $now);
      unset($transaction);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      foreach ($written as $uri) {
        $this->reportStore->discard($uri);
      }
      throw $exception;
    }
    $this->reportStore->prunePage($page_id);
  }

  /**
   * Inserts the result rows of the requested form factors.
   *
   * @param list<array{formFactor: string, scores: array<string, int|float|null>,
   *   report: string|null, report_uri: string|null}> $audits
   *   The validated audits.
   * @param array{violations: int, incomplete: int, issues: list<array<string, mixed>>} $axe
   *   The validated axe result.
   */
  private function storePageResults(int $run_id, int $page_id, array $audits, array $axe, int $now): void {
    $insert = $this->database->insert('sitehealth_page_result')->fields([
      'page_id', 'scan_run_id', 'status', 'score_performance', 'score_accessibility',
      'score_best_practices', 'score_seo', 'form_factor', 'axe_violations',
      'axe_incomplete', 'report_uri', 'created',
    ]);
    foreach ($audits as $audit) {
      $scores = $audit['scores'];
      $mobile = $audit['formFactor'] === 'mobile';
      $insert->values([
        'page_id' => $page_id,
        'scan_run_id' => $run_id,
        'status' => 'ok',
        'score_performance' => self::score($scores['performance']),
        'score_accessibility' => self::score($scores['accessibility']),
        'score_best_practices' => self::score($scores['bestPractices']),
        'score_seo' => self::score($scores['seo']),
        'form_factor' => $audit['formFactor'],
        'axe_violations' => $mobile ? $axe['violations'] : 0,
        'axe_incomplete' => $mobile ? $axe['incomplete'] : 0,
        'report_uri' => $audit['report_uri'],
        'created' => $now,
      ]);
    }
    $insert->execute();
  }

  /**
   * Upserts the issues of a page and fixes those that were not seen again.
   *
   * @param list<array{rule: string, impact: string|null, selector: string, summary: string, help_url: string|null}> $issues
   *   The validated axe violations.
   */
  private function storeIssues(int $project_id, int $page_id, int $run_id, array $issues): void {
    $by_hash = [];
    foreach ($issues as $issue) {
      $hash = hash('sha256', implode("\n", [
        $project_id, $page_id, $issue['rule'], $issue['selector'],
      ]));
      $by_hash[$hash] = $issue;
    }
    if ($by_hash !== []) {
      // One query for the first sightings of this page's existing issues.
      $statement = $this->database->select('sitehealth_issue', 'i')
        ->fields('i', ['hash', 'first_seen_scan'])
        ->condition('page_id', $page_id)
        ->execute();
      $existing = $statement?->fetchAllKeyed() ?? [];

      foreach (array_chunk($by_hash, self::CHUNK_SIZE, TRUE) as $chunk) {
        $upsert = $this->database->upsert('sitehealth_issue')
          ->key('hash')
          ->fields([
            'project_id', 'page_id', 'hash', 'source', 'rule_id', 'impact',
            'selector', 'summary', 'help_url', 'status', 'first_seen_scan',
            'last_seen_scan', 'fixed_scan',
          ]);
        foreach ($chunk as $hash => $issue) {
          $upsert->values([
            'project_id' => $project_id,
            'page_id' => $page_id,
            'hash' => (string) $hash,
            'source' => 'axe',
            'rule_id' => $issue['rule'],
            'impact' => $issue['impact'],
            'selector' => $issue['selector'],
            'summary' => $issue['summary'],
            'help_url' => $issue['help_url'],
            'status' => 'open',
            'first_seen_scan' => isset($existing[$hash]) ? self::asInt($existing[$hash]) : $run_id,
            'last_seen_scan' => $run_id,
            'fixed_scan' => NULL,
          ]);
        }
        $upsert->execute();
      }
    }

    // Also runs when this page had no violations at all.
    $this->database->update('sitehealth_issue')
      ->fields(['status' => 'fixed', 'fixed_scan' => $run_id])
      ->condition('page_id', $page_id)
      ->condition('status', ['open', 'gone'], 'IN')
      ->condition('last_seen_scan', $run_id, '!=')
      ->execute();
  }

  /**
   * Reads and truncates a failure reason.
   */
  private function error(\stdClass $data): string {
    $error = $data->error ?? '';
    if (!is_string($error)) {
      throw new InvalidResultException('Error must be a string.');
    }
    return mb_substr($error, 0, self::MAX_ERROR_LENGTH);
  }

  /**
   * Validates the audits and their reports.
   *
   * @return list<array{formFactor: string, scores: array<string, int|float|null>, report: string|null, report_uri: string|null}>
   *   The audits, with an empty report URI to be filled by the caller.
   */
  private function audits(\stdClass $data): array {
    $audits = $data->audits ?? NULL;
    if (!is_array($audits) || !array_is_list($audits) || count($audits) < 1 || count($audits) > 2) {
      throw new InvalidResultException('Audits must be a list of one or two entries.');
    }
    $factors = ['mobile' => 0, 'desktop' => 0];
    $out = [];
    foreach ($audits as $audit) {
      if (!$audit instanceof \stdClass) {
        throw new InvalidResultException('An audit must be an object.');
      }
      $factor = $audit->formFactor ?? NULL;
      if (!is_string($factor) || !in_array($factor, self::FORM_FACTORS, TRUE) || ++$factors[$factor] > 1) {
        throw new InvalidResultException('Invalid form factor.');
      }
      $values = $this->scores($audit->scores ?? NULL);
      $report = $audit->report ?? NULL;
      if ($report !== NULL) {
        if (!is_string($report) || strlen($report) > self::MAX_REPORT_LENGTH) {
          throw new InvalidResultException('Invalid audit report.');
        }
        $decoded = base64_decode($report, TRUE);
        if ($decoded === FALSE || !str_starts_with($decoded, self::GZIP_MAGIC)) {
          throw new InvalidResultException('Invalid audit report.');
        }
      }
      $out[] = [
        'formFactor' => $factor,
        'scores' => $values,
        'report' => $report,
        'report_uri' => NULL,
      ];
    }
    if ($factors['mobile'] !== 1) {
      throw new InvalidResultException('Exactly one mobile audit is required.');
    }
    return $out;
  }

  /**
   * Validates the four scores of one audit.
   *
   * @return array<string, int|float|null>
   *   The scores, keyed by their contract names.
   */
  private function scores(mixed $scores): array {
    if (!$scores instanceof \stdClass) {
      throw new InvalidResultException('Scores must be an object.');
    }
    $values = [];
    foreach (self::SCORE_KEYS as $key) {
      if (!property_exists($scores, $key)) {
        throw new InvalidResultException('A score is missing.');
      }
      $value = $scores->{$key};
      if ($value !== NULL && (!is_int($value) && !is_float($value))) {
        throw new InvalidResultException('Invalid score.');
      }
      if (is_int($value) || is_float($value)) {
        if (!is_finite((float) $value) || $value < 0 || $value > 100) {
          throw new InvalidResultException('Invalid score.');
        }
      }
      $values[$key] = $value;
    }
    return $values;
  }

  /**
   * Validates the axe counts and violations.
   *
   * @return array{violations: int, incomplete: int, issues: list<array{
   *   rule: string, impact: string|null, selector: string, summary: string,
   *   help_url: string|null}>}
   *   The counts and the normalized issues.
   */
  private function axe(\stdClass $data): array {
    $axe = $data->axe ?? NULL;
    if (!$axe instanceof \stdClass) {
      throw new InvalidResultException('Axe results must be an object.');
    }
    $violations = $axe->violations ?? NULL;
    $incomplete = $axe->incomplete ?? NULL;
    if (!is_int($violations) || $violations < 0 || $violations > self::MAX_COUNT
      || !is_int($incomplete) || $incomplete < 0 || $incomplete > self::MAX_COUNT) {
      throw new InvalidResultException('Invalid axe counts.');
    }
    $issues = $axe->issues ?? NULL;
    if (!is_array($issues) || !array_is_list($issues) || count($issues) > self::MAX_ISSUES) {
      throw new InvalidResultException('Axe issues must be a list of at most 5000 entries.');
    }
    $out = [];
    foreach ($issues as $issue) {
      if (!$issue instanceof \stdClass) {
        throw new InvalidResultException('An axe issue must be an object.');
      }
      $rule = $issue->rule ?? NULL;
      $selector = $issue->selector ?? NULL;
      $summary = $issue->summary ?? NULL;
      $impact = $issue->impact ?? NULL;
      $help_url = $issue->helpUrl ?? NULL;
      $bad_help_url = $help_url !== NULL
        && (!is_string($help_url) || mb_strlen($help_url) > self::MAX_HELP_URL_LENGTH || !self::isHelpUrl($help_url));
      if (!is_string($rule) || mb_strlen($rule) < 1 || mb_strlen($rule) > self::MAX_RULE_LENGTH
        || ($impact !== NULL && !in_array($impact, self::IMPACTS, TRUE))
        || !is_string($selector) || mb_strlen($selector) > self::MAX_SELECTOR_LENGTH
        || !is_string($summary) || $bad_help_url) {
        throw new InvalidResultException('Invalid axe issue.');
      }
      $out[] = [
        'rule' => $rule,
        'impact' => $impact,
        'selector' => $selector,
        'summary' => mb_substr($summary, 0, self::MAX_SUMMARY_LENGTH),
        'help_url' => $help_url,
      ];
    }
    return ['violations' => $violations, 'incomplete' => $incomplete, 'issues' => $out];
  }

  /**
   * Tells whether a help URL is a short http(s) URL.
   */
  private static function isHelpUrl(string $url): bool {
    if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
      return FALSE;
    }
    $parts = parse_url($url);
    return is_array($parts) && ($parts['host'] ?? '') !== ''
      && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE);
  }

  /**
   * Formats a score for the numeric column.
   */
  private static function score(int|float|null $value): ?string {
    return $value === NULL ? NULL : number_format($value, 2, '.', '');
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

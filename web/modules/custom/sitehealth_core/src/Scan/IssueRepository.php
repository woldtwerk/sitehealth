<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\sitehealth_core\Entity\Project;

/**
 * Reads accessibility issues for the UI.
 *
 * The issue rows are written by AuditResultStore and by the crawl that marks
 * them gone; this is the one place the screens read them. Every query is
 * conditioned on the project. The status and impact arguments are optional:
 * NULL means no condition (the "all" filter).
 */
final class IssueRepository {

  /**
   * The issue statuses, as stored.
   */
  public const STATUSES = ['open', 'fixed', 'gone'];

  /**
   * The axe impacts, most severe first.
   */
  public const IMPACTS = ['critical', 'serious', 'moderate', 'minor'];

  /**
   * The severity order of an impact; 0 for a missing impact.
   *
   * A string sort would order the impacts alphabetically. This SQL expression
   * is grouped over with MAX() to get the highest impact of the filtered rows.
   */
  private const SEVERITY_RANK = "CASE impact WHEN 'critical' THEN 4 WHEN 'serious' THEN 3"
    . " WHEN 'moderate' THEN 2 WHEN 'minor' THEN 1 ELSE 0 END";

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Returns one row per rule with its highest severity and its counts.
   *
   * The grouped query cannot aggregate the text columns: a second query loads
   * the summary and documentation of one sample issue per rule (the lowest
   * ID). The help text of a rule is the first line of that summary, the same
   * for every issue of the rule.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project.
   * @param string|null $status
   *   Only issues of this status, or NULL for all.
   * @param string|null $impact
   *   Only issues of this impact, or NULL for all (including "unknown").
   *
   * @return list<array{rule_id: string, impact: string|null, pages: int, elements: int, help: string, help_url: string}>
   *   One row per rule, ordered by severity, affected pages, rule ID.
   */
  public function rules(Project $project, ?string $status = NULL, ?string $impact = NULL): array {
    $query = $this->database->select('sitehealth_issue', 'i');
    $query->addField('i', 'rule_id');
    $query->addExpression('MAX(' . self::SEVERITY_RANK . ')', 'severity');
    $query->addExpression('COUNT(DISTINCT i.page_id)', 'pages');
    $query->addExpression('COUNT(*)', 'elements');
    $query->addExpression('MIN(i.id)', 'sample');
    $query->condition('i.project_id', $project->id());
    if ($status !== NULL) {
      $query->condition('i.status', $status);
    }
    if ($impact !== NULL) {
      $query->condition('i.impact', $impact);
    }
    $query->groupBy('i.rule_id');
    $query->orderBy('severity', 'DESC');
    $query->orderBy('pages', 'DESC');
    $query->orderBy('i.rule_id');

    $rows = [];
    foreach ($query->execute()?->fetchAll(FetchAs::Associative) ?? [] as $row) {
      if (is_array($row)) {
        $rows[] = $row;
      }
    }
    $samples = [];
    foreach ($rows as $row) {
      $sample = $row['sample'] ?? NULL;
      if (is_numeric($sample)) {
        $samples[] = (int) $sample;
      }
    }
    $texts = $this->texts($samples);

    $rules = [];
    foreach ($rows as $row) {
      $rule_id = self::text($row['rule_id'] ?? NULL);
      $sample = $row['sample'] ?? NULL;
      $severity = $row['severity'] ?? NULL;
      $pages = $row['pages'] ?? NULL;
      $elements = $row['elements'] ?? NULL;
      $text = is_numeric($sample) ? ($texts[(int) $sample] ?? []) : [];
      $help = self::firstLine(self::text($text['summary'] ?? NULL));
      $rules[] = [
        'rule_id' => $rule_id,
        // "unknown" is the rows without an impact (rank 0).
        'impact' => is_numeric($severity) ? (self::impacts()[(int) $severity] ?? NULL) : NULL,
        'pages' => is_numeric($pages) ? (int) $pages : 0,
        'elements' => is_numeric($elements) ? (int) $elements : 0,
        // A rule without any text is shown by its ID.
        'help' => $help === '' ? $rule_id : $help,
        'help_url' => self::text($text['help_url'] ?? NULL),
      ];
    }
    return $rules;
  }

  /**
   * Returns one page of the elements of one rule.
   *
   * The rows are joined to the page for the URL and path; the pager's count
   * query is the plain COUNT of the issues, so it does not join either. The
   * heading of the rule view uses the help text and documentation of the first
   * row: the first line of the summary is the same for every row of a rule.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project.
   * @param string $rule
   *   The rule ID.
   * @param string|null $status
   *   Only issues of this status, or NULL for all.
   * @param string|null $impact
   *   Only issues of this impact, or NULL for all.
   * @param int $limit
   *   The pager's page size.
   *
   * @return list<array{
   *   page_url: string, page_path: string, selector: string, help: string,
   *   problem: string, help_url: string, impact: string|null, status: string,
   * }>
   *   The rows, ordered by page path, then issue ID.
   */
  public function occurrences(Project $project, string $rule, ?string $status, ?string $impact, int $limit): array {
    $query = $this->database->select('sitehealth_issue', 'i');
    $query->fields('i', ['selector', 'summary', 'help_url', 'impact', 'status']);
    $query->innerJoin('sitehealth_page', 'p', 'p.id = i.page_id');
    $query->fields('p', ['url', 'path']);
    $query->condition('i.project_id', $project->id());
    $query->condition('i.rule_id', $rule);
    if ($status !== NULL) {
      $query->condition('i.status', $status);
    }
    if ($impact !== NULL) {
      $query->condition('i.impact', $impact);
    }
    $query->orderBy('p.path');
    $query->orderBy('i.id');
    $pager = new PagerSelectExtender($query, $this->database);
    $pager->limit($limit);
    $pager->setCountQuery($this->countQuery($project, $rule, $status, $impact));

    $rows = [];
    foreach ($pager->execute()?->fetchAll(FetchAs::Associative) ?? [] as $row) {
      if (!is_array($row)) {
        continue;
      }
      $summary = self::text($row['summary'] ?? NULL);
      $impact = $row['impact'] ?? NULL;
      $rows[] = [
        'page_url' => self::text($row['url'] ?? NULL),
        'page_path' => self::text($row['path'] ?? NULL),
        'selector' => self::text($row['selector'] ?? NULL),
        'help' => self::firstLine($summary),
        'problem' => self::problem($summary),
        'help_url' => self::text($row['help_url'] ?? NULL),
        'impact' => is_string($impact) && $impact !== '' ? $impact : NULL,
        'status' => self::text($row['status'] ?? NULL),
      ];
    }
    return $rows;
  }

  /**
   * Returns one page of the open axe issues of a page, most severe first.
   *
   * The help text is the first line of the summary, the problem the rest.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project; every query is conditioned on it.
   * @param int $page_id
   *   The page ID.
   * @param int $limit
   *   The pager's page size.
   *
   * @return list<array{rule_id: string, impact: string|null, help: string, problem: string, selector: string, help_url: string}>
   *   The rows, ordered by severity (missing last), then rule, then ID.
   */
  public function pageOccurrences(Project $project, int $page_id, int $limit): array {
    $query = $this->database->select('sitehealth_issue', 'i');
    $query->fields('i', ['rule_id', 'impact', 'selector', 'summary', 'help_url']);
    $query->condition('i.project_id', $project->id());
    $query->condition('i.page_id', $page_id);
    $query->condition('i.status', 'open');
    $query->addExpression(self::SEVERITY_RANK, 'severity');
    $query->orderBy('severity', 'DESC');
    $query->orderBy('i.rule_id');
    $query->orderBy('i.id');
    $pager = new PagerSelectExtender($query, $this->database);
    $pager->limit($limit);
    $pager->setCountQuery($this->pageCountQuery($project, $page_id));

    $rows = [];
    foreach ($pager->execute()?->fetchAll(FetchAs::Associative) ?? [] as $row) {
      if (!is_array($row)) {
        continue;
      }
      $summary = self::text($row['summary'] ?? NULL);
      $impact = $row['impact'] ?? NULL;
      $rows[] = [
        'rule_id' => self::text($row['rule_id'] ?? NULL),
        'impact' => is_string($impact) && $impact !== '' ? $impact : NULL,
        'help' => self::firstLine($summary),
        'problem' => self::problem($summary),
        'selector' => self::text($row['selector'] ?? NULL),
        'help_url' => self::text($row['help_url'] ?? NULL),
      ];
    }
    return $rows;
  }

  /**
   * Loads the summary and documentation of the sample issues.
   *
   * @param list<int> $ids
   *   The issue IDs.
   *
   * @return array<int, array{summary: mixed, help_url: mixed}>
   *   The text columns, keyed by issue ID.
   */
  private function texts(array $ids): array {
    if ($ids === []) {
      return [];
    }
    $texts = [];
    $result = $this->database->select('sitehealth_issue', 'i')
      ->fields('i', ['id', 'summary', 'help_url'])
      ->condition('i.id', $ids, 'IN')
      ->execute()
      ?->fetchAll(FetchAs::Associative) ?? [];
    foreach ($result as $row) {
      if (is_array($row) && is_numeric($row['id'] ?? NULL)) {
        $texts[(int) $row['id']] = [
          'summary' => $row['summary'] ?? NULL,
          'help_url' => $row['help_url'] ?? NULL,
        ];
      }
    }
    return $texts;
  }

  /**
   * Builds the COUNT used on its own and as the pager's count query.
   */
  private function countQuery(Project $project, string $rule, ?string $status, ?string $impact): SelectInterface {
    $query = $this->database->select('sitehealth_issue', 'i')
      ->condition('i.project_id', $project->id())
      ->condition('i.rule_id', $rule);
    if ($status !== NULL) {
      $query->condition('i.status', $status);
    }
    if ($impact !== NULL) {
      $query->condition('i.impact', $impact);
    }
    return $query->countQuery();
  }

  /**
   * Builds the COUNT of the open issues of one page.
   */
  private function pageCountQuery(Project $project, int $page_id): SelectInterface {
    return $this->database->select('sitehealth_issue', 'i')
      ->condition('i.project_id', $project->id())
      ->condition('i.page_id', $page_id)
      ->condition('i.status', 'open')
      ->countQuery();
  }

  /**
   * The impact names by severity rank.
   *
   * @return array<int, string>
   *   The impact of a rank; rank 0 has none.
   */
  private static function impacts(): array {
    return [4 => 'critical', 3 => 'serious', 2 => 'moderate', 1 => 'minor'];
  }

  /**
   * The first line of a summary: the rule's help text.
   */
  private static function firstLine(string $text): string {
    $position = strpos($text, "\n");
    return $position === FALSE ? $text : substr($text, 0, $position);
  }

  /**
   * The rest of a summary, or the whole line when it has only one.
   */
  private static function problem(string $text): string {
    $position = strpos($text, "\n");
    return $position === FALSE ? $text : substr($text, $position + 1);
  }

  /**
   * Reads a text column of a fetched row.
   */
  private static function text(mixed $value): string {
    return is_string($value) ? $value : '';
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\IssueRepository;
use Drupal\sitehealth_core\Scan\LighthouseReport;
use Drupal\sitehealth_core\Scan\ScanRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The pages of a project and the detail of one page.
 *
 * Both are server-rendered tables; sorting and paging are links that carry
 * their state in the URL query, so a screen can be linked and reloaded. The
 * page title is the route's title (AppPageController::title()), so the
 * controllers set no #title: a render array's #title would override it.
 */
final class PagesController extends ControllerBase {

  use AutowireTrait;
  use ImpactLabelTrait;
  use PageHeaderTrait;

  /**
   * The sortable columns of the list, in display order.
   */
  private const SORTS = ['path', 'performance', 'accessibility', 'best_practices', 'seo'];

  /**
   * The rows of one list page.
   */
  private const PAGE_SIZE = 50;

  public function __construct(
    private readonly ScanRepository $scanRepository,
    private readonly IssueRepository $issueRepository,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * The pages of the newest completed scan run.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project (upcast from the route).
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, for the sort and order of the table.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function pages(Project $project, Request $request): array {
    $sort = $this->queryChoice($request, 'sort', self::SORTS, 'path');
    $order = $this->queryChoice($request, 'order', ['asc', 'desc'], 'asc');

    // Saving a run invalidates the list tag, so a new completed run appears
    // without a cache clear. The shown run is a dependency of its own.
    $cacheability = CacheableMetadata::createFromObject($project)
      ->addCacheTags(['sitehealth_scan_run_list'])
      ->addCacheContexts([
        'languages:language_interface',
        'timezone',
        'route',
        'url.query_args:sort',
        'url.query_args:order',
        'url.query_args.pagers:0',
      ]);

    $run = $this->scanRepository->latestCompletedRun($project);
    $scan_date = NULL;
    $rows = [];
    $pager = NULL;
    $empty = NULL;
    if ($run === NULL) {
      // A project without any run reads differently from one whose scans have
      // not completed yet.
      $empty = (string) ($this->scanRepository->latestRun($project) === NULL
        ? $this->t('No scan yet.')
        : $this->t('No completed scan yet.'));
    }
    else {
      $cacheability->addCacheableDependency($run);
      $scan_date = $this->date($run, 'created');
      foreach ($this->scanRepository->pageResults($run, $sort, $order, self::PAGE_SIZE) as $result) {
        $scores = [];
        foreach ($result['scores'] as $key => $score) {
          $scores[$key] = $score ?? '—';
        }
        $rows[] = [
          'url' => Url::fromRoute('sitehealth_ui.page', [
            'project' => $project->id(),
            'page_id' => $result['page_id'],
          ])->toString(),
          'path' => $result['path'],
          'failed' => $result['status'] === 'failed',
          'error' => $result['error'],
          'scores' => $scores,
        ];
      }
      if ($rows === []) {
        $empty = (string) $this->t('The scan found no page results.');
      }
      else {
        $pager = ['#type' => 'pager'];
      }
    }

    $build = [
      '#theme' => 'sitehealth_pages',
      '#header' => $this->header($this->t('Pages'), $project),
      '#scan_date' => $scan_date,
      '#headers' => $this->sortHeaders($project, $sort, $order),
      '#rows' => $rows,
      '#pager' => $pager,
      '#empty' => $empty,
      '#labels' => [
        'caption' => (string) $this->t('Pages'),
        'scan_date' => (string) $this->t('Scan date'),
        'failed' => (string) $this->t('Failed', [], ['context' => 'Sitehealth screens']),
        'none' => '—',
      ],
    ];
    $build['#cache'] = [
      'contexts' => $cacheability->getCacheContexts(),
      'tags' => $cacheability->getCacheTags(),
      'max-age' => $cacheability->getCacheMaxAge(),
    ];
    return $build;
  }

  /**
   * One page of a project: its scores, its open issues and its audits.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project (upcast from the route).
   * @param int $page_id
   *   The page ID.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function page(Project $project, int $page_id): array {
    // A page of another project is a 404, not a 403: it does not exist for
    // this project, and every query below is conditioned on the project.
    $page = $this->scanRepository->page($project, $page_id);
    if ($page === NULL) {
      throw new NotFoundHttpException();
    }

    $cacheability = CacheableMetadata::createFromObject($project)
      ->addCacheTags(['sitehealth_scan_run_list'])
      ->addCacheContexts([
        'languages:language_interface',
        'timezone',
        'route',
        'url.query_args.pagers:0',
      ]);
    // Saving a run invalidates the list tag. Storing a result while a scan is
    // running only invalidates that run's tag, so the newest run is a
    // dependency as well.
    $latest = $this->scanRepository->latestRun($project);
    if ($latest instanceof ScanRun) {
      $cacheability->addCacheableDependency($latest);
    }

    $results = [];
    $mobile_report = NULL;
    foreach ($this->scanRepository->latestPageResults($project, $page_id) as $result) {
      $failed = $result['status'] === 'failed';
      $scores = [];
      foreach ($result['scores'] as $key => $score) {
        $scores[$key] = $score ?? '—';
      }
      if ($result['form_factor'] === 'mobile') {
        $mobile_report = $result['report_uri'];
      }
      $results[] = [
        'label' => $result['form_factor'] === 'desktop'
          ? (string) $this->t('Desktop', [], ['context' => 'Sitehealth screens'])
          : (string) $this->t('Mobile', [], ['context' => 'Sitehealth screens']),
        'date' => $result['run_created'] === 0 ? NULL : $this->dateFormatter->format($result['run_created'], 'short'),
        'failed' => $failed,
        'error' => $result['error'],
        'scores' => $scores,
      ];
    }

    $issues = $this->issueRepository->pageOccurrences($project, $page_id, self::PAGE_SIZE);
    $issue_rows = [];
    foreach ($issues as $issue) {
      $issue_rows[] = [
        'impact' => $this->impactLabel($issue['impact']),
        'help' => $issue['help'],
        'selector' => $issue['selector'],
        'problem' => $issue['problem'],
      ];
    }

    // The audits come from the mobile report of that result: the worker writes
    // the axe violations there as well, the desktop report has Lighthouse only.
    $audits = [];
    $report_missing = NULL;
    if ($results !== []) {
      $groups = LighthouseReport::fromUri($mobile_report);
      if ($groups === NULL) {
        $report_missing = (string) $this->t('The Lighthouse report is not available.');
      }
      else {
        foreach ($groups as $category => $items) {
          if ($items === []) {
            continue;
          }
          $audits[] = [
            'label' => $this->metricLabel(str_replace('-', '_', $category)),
            'items' => $items,
          ];
        }
      }
    }

    $build = [
      '#theme' => 'sitehealth_page',
      '#header' => $this->header($page['path'], $project, [
        [
          'label' => (string) $this->t('Pages'),
          'url' => Url::fromRoute('sitehealth_ui.pages', ['project' => $project->id()])->toString(),
        ],
      ]),
      '#page' => $page,
      '#results' => $results,
      '#issues' => $issue_rows,
      '#issues_pager' => $issue_rows === [] ? NULL : ['#type' => 'pager'],
      '#issues_empty' => $results !== [] && $issue_rows === []
        ? (string) $this->t('No open accessibility issues.')
        : NULL,
      '#audits' => $audits,
      '#report_missing' => $report_missing,
      '#labels' => [
        'scan_date' => (string) $this->t('Scan date'),
        'failed' => (string) $this->t('Failed', [], ['context' => 'Sitehealth screens']),
        'scores' => (string) $this->t('Scores', [], ['context' => 'Sitehealth screens']),
        'metrics' => $this->metricLabels(),
        'issues' => (string) $this->t('Accessibility issues'),
        'severity' => (string) $this->t('Severity', [], ['context' => 'Accessibility issues']),
        'problem' => (string) $this->t('Problem', [], ['context' => 'Accessibility issues']),
        'element' => (string) $this->t('Element', [], ['context' => 'Accessibility issues']),
        'details' => (string) $this->t('Details', [], ['context' => 'Sitehealth screens']),
        'audits' => (string) $this->t('Lighthouse audits'),
        'no_failed_audits' => (string) $this->t('All Lighthouse audits passed.'),
        'no_result' => (string) $this->t('No result for this page yet.'),
      ],
    ];
    $build['#cache'] = [
      'contexts' => $cacheability->getCacheContexts(),
      'tags' => $cacheability->getCacheTags(),
      'max-age' => $cacheability->getCacheMaxAge(),
    ];
    return $build;
  }

  /**
   * Builds the header cells of the list: one sort link per sortable column.
   *
   * The defaults are left out of the URL, and a click on the sorted column
   * turns the order around; the other columns keep the current order.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project.
   * @param string $sort
   *   The current sort column.
   * @param string $order
   *   The current order.
   *
   * @return list<array{key: string, label: string, url: string|null, active: bool, order: string}>
   *   The header cells; the status column has no URL and is not sorted.
   */
  private function sortHeaders(Project $project, string $sort, string $order): array {
    $headers = [];
    foreach ([
      'path' => $this->t('Path', [], ['context' => 'Sitehealth screens']),
      // The status column is not sortable: it has no link.
      'status' => $this->t('Status', [], ['context' => 'Sitehealth screens']),
      'performance' => $this->metricLabel('performance'),
      'accessibility' => $this->metricLabel('accessibility'),
      'best_practices' => $this->metricLabel('best_practices'),
      'seo' => $this->metricLabel('seo'),
    ] as $key => $label) {
      if (!in_array($key, self::SORTS, TRUE)) {
        $headers[] = ['key' => $key, 'label' => (string) $label, 'url' => NULL, 'active' => FALSE, 'order' => $order];
        continue;
      }
      $column_order = $key === $sort ? ($order === 'asc' ? 'desc' : 'asc') : $order;
      $query = [];
      if ($key !== 'path') {
        $query['sort'] = $key;
      }
      if ($column_order !== 'asc') {
        $query['order'] = $column_order;
      }
      $headers[] = [
        'key' => $key,
        'label' => (string) $label,
        'url' => Url::fromRoute('sitehealth_ui.pages', ['project' => $project->id()], ['query' => $query])->toString(),
        'active' => $key === $sort,
        'order' => $order,
      ];
    }
    return $headers;
  }

  /**
   * Reads one sort value from the query, falling back to the default.
   *
   * An array value (`sort[]=path`) and a value outside the list are ignored:
   * the default is used, without an error.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string $name
   *   The query parameter.
   * @param list<string> $values
   *   The allowed values.
   * @param string $default
   *   The value when the parameter is missing or invalid.
   */
  private function queryChoice(Request $request, string $name, array $values, string $default): string {
    $value = $request->query->all()[$name] ?? NULL;
    return is_string($value) && in_array($value, $values, TRUE) ? $value : $default;
  }

  /**
   * A short date, only when the timestamp is set.
   */
  private function date(ScanRun $run, string $field): ?string {
    $timestamp = (int) $run->get($field)->getString();
    return $timestamp === 0 ? NULL : $this->dateFormatter->format($timestamp, 'short');
  }

  /**
   * The translated label of a score, by its key.
   */
  private function metricLabel(string $key): string {
    return (string) match ($key) {
      'accessibility' => $this->t('Accessibility'),
      'best_practices' => $this->t('Best practices', [], ['context' => 'Sitehealth screens']),
      'seo' => $this->t('SEO', [], ['context' => 'Sitehealth screens']),
      default => $this->t('Performance', [], ['context' => 'Sitehealth screens']),
    };
  }

  /**
   * The labels of the four scores, keyed like the scores themselves.
   *
   * @return array<string, string>
   *   The labels.
   */
  private function metricLabels(): array {
    $labels = [];
    foreach (['performance', 'accessibility', 'best_practices', 'seo'] as $key) {
      $labels[$key] = $this->metricLabel($key);
    }
    return $labels;
  }

  /**
   * The translated page title of a page, for the route title callback.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project (upcast from the route).
   * @param int $page_id
   *   The page ID.
   */
  public function title(Project $project, int $page_id): TranslatableMarkup {
    $page = $this->scanRepository->page($project, $page_id);
    return $this->t('@path – @project', [
      '@path' => $page === NULL ? (string) $page_id : $page['path'],
      '@project' => (string) $project->label(),
    ]);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Controller;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\IssueRepository;
use Drupal\sitehealth_core\Scan\ScanEvents;
use Drupal\sitehealth_core\Scan\ScanRepository;
use Drupal\sitehealth_core\Scan\ScoreDelta;
use Drupal\sitehealth_ui\Form\CancelScanForm;
use Drupal\sitehealth_ui\Form\StartScanForm;
use Drupal\sitehealth_ui\Live\SubscriberToken;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The project list, the dashboard, the accessibility issues and the links.
 *
 * Every page is a heading (SDC `sitehealth:page-header`, which renders the
 * <h1> that gets focus after an htmx navigation) plus its content. The pages,
 * page detail and scan history screens are in controllers of their own.
 *
 * The page title is the route's title (title() below, "Pages – Project"), so
 * the controllers set no #title: a render array's #title would override it.
 * The <h1> is the section name only.
 */
final class AppPageController extends ControllerBase {

  use AutowireTrait;
  use ImpactLabelTrait;
  use MetricLabelTrait;
  use PageHeaderTrait;

  public function __construct(
    private readonly ProjectProviderInterface $projects,
    private readonly ScanRepository $scanRepository,
    private readonly IssueRepository $issueRepository,
    private readonly FormBuilderInterface $formBuilderService,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly ScanEvents $scanEvents,
    private readonly SubscriberToken $subscriberToken,
  ) {}

  /**
   * The project list: the projects the user may view.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function projects(): array {
    $cacheability = CacheableMetadata::createFromObject($this->projects->getCacheability())
      ->addCacheContexts(['languages:language_interface']);

    $createAccess = $this->entityTypeManager()->getAccessControlHandler('sitehealth_project')
      ->createAccess(NULL, NULL, [], TRUE);
    assert($createAccess instanceof AccessResultInterface);
    $cacheability->addCacheableDependency($createAccess);

    $rows = [];
    foreach ($this->projects->getProjects() as $project) {
      $schedule = $project->get('schedule')->getString();
      $allowed = $project->getFieldDefinition('schedule')?->getFieldStorageDefinition()->getSetting('allowed_values');
      $label = is_array($allowed) ? ($allowed[$schedule] ?? NULL) : NULL;
      $rows[] = [
        'name' => (string) $project->label(),
        'url' => Url::fromRoute('sitehealth_ui.dashboard', ['project' => $project->id()])->toString(),
        'base_url' => $project->get('base_url')->getString(),
        'members' => count($project->getMemberIds()),
        'schedule' => $label instanceof \Stringable || is_string($label) ? (string) $label : $schedule,
        // No scan results yet.
        'last_scan' => '—',
      ];
    }

    $build = [
      '#theme' => 'sitehealth_project_list',
      '#header' => $this->header($this->t('Projects')),
      '#projects' => $rows,
      '#add_url' => $createAccess->isAllowed() ? Url::fromRoute('entity.sitehealth_project.add_form')->toString() : NULL,
      '#empty' => [
        '#type' => 'component',
        '#component' => 'sitehealth:empty-state',
        '#props' => [
          'title' => (string) $this->t('No projects yet'),
          'description' => (string) ($createAccess->isAllowed()
            ? $this->t('Add a project to start scanning a website.')
            : $this->t('You are not a member of any project yet. Ask an administrator to add you.')),
        ],
      ],
      '#labels' => [
        'add' => (string) $this->t('Add project'),
        'caption' => (string) $this->t('Projects'),
        'name' => (string) $this->t('Project name'),
        'base_url' => (string) $this->t('Base URL'),
        'members' => (string) $this->t('Members'),
        'schedule' => (string) $this->t('Schedule'),
        'last_scan' => (string) $this->t('Last scan'),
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
   * The project dashboard; also the target of /projects/{project}.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function dashboard(Project $project): array {
    $latest = $this->scanRepository->latestRun($project);
    $crawled = $this->scanRepository->latestCrawledRun($project);

    // Saving a run invalidates the entity list tag, so the dashboard never
    // needs a cache clear to show a new status.
    $cacheability = CacheableMetadata::createFromObject($project)
      ->addCacheTags(['sitehealth_scan_run_list'])
      ->addCacheContexts(['languages:language_interface', 'timezone', 'route']);
    $access = $project->access('scan', NULL, TRUE);
    assert($access instanceof AccessResultInterface);
    $cacheability->addCacheableDependency($access);
    foreach ([$latest, $crawled] as $run) {
      if ($run instanceof ScanRun) {
        $cacheability->addCacheableDependency($run);
      }
    }

    $latest_info = NULL;
    $labels = [];
    $active = FALSE;
    if ($latest !== NULL) {
      $active = in_array($latest->get('status')->getString(), ['queued', 'running'], TRUE);
      $latest_info = [
        'status' => $this->fieldLabel($latest, 'status'),
        'trigger' => $this->fieldLabel($latest, 'trigger'),
        'triggered_by' => $this->triggeredBy($latest, $cacheability),
        'created' => $this->date($latest, 'created'),
        'started' => $this->date($latest, 'started'),
        'finished' => $this->date($latest, 'finished'),
        'pages_total' => (string) (int) $latest->get('pages_total')->getString(),
        'error' => $latest->get('status')->getString() === 'failed' ? $latest->get('error')->getString() : '',
      ];
      // A completed run, or a failed one whose audits observed pages, has
      // aggregates worth showing in the latest-run box.
      $aggregates = $latest->get('status')->getString() === 'completed'
        || ($latest->get('status')->getString() === 'failed'
          && (int) $latest->get('pages_ok')->getString() + (int) $latest->get('pages_failed')->getString() > 0);
      $latest_info['aggregates'] = $aggregates;
      if ($aggregates) {
        foreach (['pages_ok', 'pages_failed', 'issues_open', 'issues_new', 'issues_fixed'] as $field) {
          $latest_info[$field] = (string) (int) $latest->get($field)->getString();
          $labels[$field] = $this->fieldTitle($latest, $field);
        }
      }
    }
    $crawled_info = NULL;
    if ($crawled !== NULL) {
      $crawled_info = [
        'date' => $this->date($crawled, 'created'),
        'broken_links' => (string) $this->scanRepository->countBrokenLinks($crawled),
        'url' => Url::fromRoute('sitehealth_ui.links', ['project' => $project->id()])->toString(),
      ];
    }
    // The score cards and the trend come from the completed runs: the newest
    // entry is the latest completed run, the one before it gives the deltas.
    // The series is covered by the run list tag added above.
    $history = $this->scanRepository->scoreHistory($project);
    $score_cards = NULL;
    $trend_chart = NULL;
    if ($history !== []) {
      $newest = $history[count($history) - 1];
      $previous = count($history) > 1 ? $history[count($history) - 2] : NULL;
      // The same labels as the scan history, so the metric names agree.
      $metrics = $this->metricLabels();
      $cards = [];
      $metric_props = [];
      $scores_summary = [];
      foreach ($metrics as $key => $label) {
        $score = $newest['scores'][$key] ?? NULL;
        $cards[] = [
          'key' => $key,
          'label' => $label,
          'score' => $score ?? '—',
          'delta' => ScoreDelta::format($score, $previous['scores'][$key] ?? NULL),
        ];
        $metric_props[] = ['key' => $key, 'label' => $label];
        $scores_summary[] = $label . ': ' . ($score ?? '—');
      }
      $series = [];
      foreach ($history as $entry) {
        $point = ['label' => $this->dateFormatter->format($entry['created'], 'short')];
        foreach (array_keys($metrics) as $key) {
          $value = $entry['scores'][$key] ?? NULL;
          $point[$key] = is_numeric($value) ? (float) $value : NULL;
        }
        $series[] = $point;
      }
      $score_cards = [
        '#type' => 'component',
        '#component' => 'sitehealth:score-cards',
        '#props' => [
          'title' => (string) $this->t('Latest scores'),
          'cards' => $cards,
        ],
      ];
      $trend_chart = [
        '#type' => 'component',
        '#component' => 'sitehealth:trend-chart',
        '#props' => [
          'title' => (string) $this->t('Score trend'),
          'summary' => (string) $this->t('Latest completed run: @scores.', [
            '@scores' => implode(', ', $scores_summary),
          ]),
          'metrics' => $metric_props,
          'series' => $series,
        ],
      ];
    }
    // Build the form even while a run is active: a POST of a form that was
    // loaded earlier still has to reach FormBuilder, which then reports the
    // active scan instead of starting a second one.
    $start_form = NULL;
    if ($access->isAllowed()) {
      $start_form = $this->formBuilderService->getForm(StartScanForm::class, $project);
    }
    // Build the form whenever there is a run, like the start form: a POST of a
    // cancel form that was loaded while the run was still active still has to
    // reach FormBuilder, which then reports that the scan is no longer active.
    $cancel_form = NULL;
    if ($access->isAllowed() && $latest !== NULL) {
      $cancel_form = $this->formBuilderService->getForm(CancelScanForm::class, $project, (int) $latest->id());
    }

    $live_url = $this->subscriberToken->isConfigured()
      ? '/.well-known/mercure?match=' . rawurlencode($this->scanEvents->topic((int) $project->id()))
      : NULL;
    $audited = NULL;
    if ($live_url !== NULL && $active && $latest !== NULL
      && (int) $latest->get('pages_total')->getString() > 0) {
      // pages_ok and pages_failed are only set when the run completes, so the
      // progress is the page count minus the jobs that are still open.
      $total = (int) $latest->get('pages_total')->getString();
      $done = max(0, $total - $this->scanRepository->countOpenJobs($latest));
      $audited = (string) $this->t('Audited pages: @done of @total', [
        '@done' => $done,
        '@total' => $total,
      ]);
    }

    $build = [
      '#theme' => 'sitehealth_dashboard',
      '#header' => $this->header($this->t('Dashboard'), $project),
      '#no_scan' => $latest === NULL,
      '#score_cards' => $score_cards,
      '#trend_chart' => $trend_chart,
      '#latest' => $latest_info,
      '#crawled' => $crawled_info,
      '#issues_url' => Url::fromRoute('sitehealth_ui.accessibility', ['project' => $project->id()])->toString(),
      '#active' => $active,
      '#live_url' => $live_url,
      '#live_active' => $active,
      '#audited' => $audited,
      '#refresh_url' => Url::fromRoute('sitehealth_ui.dashboard', ['project' => $project->id()])->toString(),
      '#start_form' => $active ? NULL : $start_form,
      '#cancel_form' => $active ? $cancel_form : NULL,
      '#labels' => [
        'last_scan' => (string) $this->t('Last scan'),
        'status' => (string) $this->t('Scan status'),
        'trigger' => (string) $this->t('Scan trigger'),
        'triggered_by' => (string) $this->t('Triggered by'),
        'created' => (string) $this->t('Created'),
        'started' => (string) $this->t('Started'),
        'finished' => (string) $this->t('Finished'),
        'pages_total' => (string) $this->t('Pages total'),
        'error' => (string) $this->t('Error message'),
        'no_scan' => (string) $this->t('No scan yet.'),
        'last_crawled' => (string) $this->t('Last crawled scan'),
        'broken_links' => (string) $this->t('Broken links found'),
        'active' => (string) ($live_url === NULL
          ? $this->t('A scan is currently active. This page does not update by itself.')
          : $this->t('A scan is currently active.')),
        'refresh' => (string) $this->t('Refresh status'),
        'disconnected' => (string) $this->t('Live updates disconnected.'),
        'reload' => (string) $this->t('Reload status'),
      ] + $labels,
    ];
    if ($live_url !== NULL) {
      $build['#attached'] = ['library' => ['sitehealth_ui/live']];
    }
    $build['#cache'] = [
      'contexts' => $cacheability->getCacheContexts(),
      'tags' => $cacheability->getCacheTags(),
      'max-age' => $cacheability->getCacheMaxAge(),
    ];
    return $build;
  }

  /**
   * The accessibility issues: one row per rule, or the elements of one rule.
   *
   * The filter state lives in the query string (`status`, `severity`, `rule`),
   * so a screen can be linked and reloaded. A value outside its list falls back
   * to the default; an array value (`status[]=fixed`) is ignored without an
   * error. The defaults are left out of the URL, and no filter link carries
   * `page`.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function accessibility(Project $project, Request $request): array {
    $status = $this->queryChoice($request, 'status', ['all', ...IssueRepository::STATUSES], 'open');
    $severity = $this->queryChoice($request, 'severity', ['all', ...IssueRepository::IMPACTS], 'all');
    $rule = $this->queryRule($request);

    // Saving a run invalidates the list tag. Storing issues during a running
    // scan only invalidates the run's own tag (progress is not a save of the
    // run), so the latest run is a dependency as well.
    $cacheability = CacheableMetadata::createFromObject($project)
      ->addCacheTags(['sitehealth_scan_run_list'])
      ->addCacheContexts([
        'languages:language_interface',
        'route',
        'url.query_args:status',
        'url.query_args:severity',
        'url.query_args:rule',
        'url.query_args.pagers:0',
      ]);
    $latest = $this->scanRepository->latestRun($project);
    if ($latest instanceof ScanRun) {
      $cacheability->addCacheableDependency($latest);
    }

    // The non-default filters, the query of every link of this view.
    $filters = [];
    if ($status !== 'open') {
      $filters['status'] = $status;
    }
    if ($severity !== 'all') {
      $filters['severity'] = $severity;
    }
    $status_filter = $status === 'all' ? NULL : $status;
    $impact_filter = $severity === 'all' ? NULL : $severity;

    $rows = [];
    $pager = NULL;
    $empty = NULL;
    $help = NULL;
    $help_url = NULL;
    $all_rules_url = NULL;
    $groups = [];
    if ($latest === NULL) {
      $empty = (string) $this->t('No scan yet.');
    }
    else {
      $groups = [
        [
          'label' => (string) $this->t('Status', [], ['context' => 'Accessibility issues']),
          'items' => $this->filterLinks(
            $project, 'status', ['open', 'fixed', 'gone', 'all'], $status, 'open', $filters, $rule,
          ),
        ],
        [
          'label' => (string) $this->t('Severity', [], ['context' => 'Accessibility issues']),
          'items' => $this->filterLinks(
            $project, 'severity', ['all', ...IssueRepository::IMPACTS], $severity, 'all', $filters, $rule,
          ),
        ],
      ];

      if ($rule === NULL) {
        foreach ($this->issueRepository->rules($project, $status_filter, $impact_filter) as $item) {
          $rows[] = [
            'url' => $this->accessibilityUrl($project, $filters + ['rule' => $item['rule_id']]),
            'help' => $item['help'],
            'impact' => (string) $this->impactLabel($item['impact']),
            'pages' => (string) $item['pages'],
            'elements' => (string) $item['elements'],
            'help_url' => $item['help_url'],
          ];
        }
      }
      else {
        $all_rules_url = $this->accessibilityUrl($project, $filters);
        $occurrences = $this->issueRepository->occurrences($project, $rule, $status_filter, $impact_filter, 50);
        foreach ($occurrences as $occurrence) {
          $rows[] = [
            'page_url' => $occurrence['page_url'],
            'page_path' => $occurrence['page_path'],
            'selector' => $occurrence['selector'],
            'problem' => $occurrence['problem'],
            'impact' => (string) $this->impactLabel($occurrence['impact']),
            'status' => (string) $this->statusLabel($occurrence['status']),
          ];
        }
        if ($occurrences === []) {
          $empty = (string) $this->t('No issues match these filters.');
        }
        else {
          // The first line of a summary is the rule's help text, the same for
          // every issue of the rule: no extra query for the heading.
          $help = $occurrences[0]['help'] === '' ? $rule : $occurrences[0]['help'];
          $help_url = $occurrences[0]['help_url'];
          $pager = ['#type' => 'pager'];
        }
      }
      if ($rows === [] && $empty === NULL) {
        $empty = (string) $this->t('No issues match these filters.');
      }
    }

    $build = [
      '#theme' => 'sitehealth_accessibility',
      '#header' => $this->header($this->t('Accessibility'), $project),
      '#view' => $rule === NULL ? 'rules' : 'elements',
      '#rows' => $rows,
      '#pager' => $pager,
      '#empty' => $empty,
      '#filters' => $groups,
      '#help' => $help,
      '#help_url' => $help_url,
      '#all_rules_url' => $all_rules_url,
      '#labels' => [
        'filters' => (string) $this->t('Filters', [], ['context' => 'Accessibility issues']),
        'caption' => (string) $this->t('Accessibility issues'),
        'rule' => (string) $this->t('Rule', [], ['context' => 'Accessibility issues']),
        'severity' => (string) $this->t('Severity', [], ['context' => 'Accessibility issues']),
        'pages' => (string) $this->t('Pages', [], ['context' => 'Accessibility issues']),
        'elements' => (string) $this->t('Elements', [], ['context' => 'Accessibility issues']),
        'documentation' => (string) $this->t('Documentation', [], ['context' => 'Accessibility issues']),
        'page' => (string) $this->t('Page', [], ['context' => 'Accessibility issues']),
        'element' => (string) $this->t('Element', [], ['context' => 'Accessibility issues']),
        'problem' => (string) $this->t('Problem', [], ['context' => 'Accessibility issues']),
        'status' => (string) $this->t('Status', [], ['context' => 'Accessibility issues']),
        'all_rules' => (string) $this->t('All rules'),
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
   * Reads one filter value from the query, falling back to the default.
   *
   * An array value and a value outside the list are ignored: the default is
   * used. `$request->query->get()` cannot be used here, it rejects arrays.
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
   * Reads the rule of the element view, or NULL.
   *
   * A rule is a lowercase slug of at most 128 characters. Arrays and anything
   * else are ignored without an error.
   */
  private function queryRule(Request $request): ?string {
    $rule = $request->query->all()['rule'] ?? NULL;
    return is_string($rule) && preg_match('/^[a-z0-9][a-z0-9-]{0,127}\z/', $rule) === 1 ? $rule : NULL;
  }

  /**
   * Builds one group of filter links.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project.
   * @param string $group
   *   The query parameter the group sets.
   * @param list<string> $values
   *   The allowed values, in display order.
   * @param string $active
   *   The current value.
   * @param string $default
   *   The value that is left out of the URL.
   * @param array<string, string> $filters
   *   The non-default filters of the current view, without the rule.
   * @param string|null $rule
   *   The rule of the element view, kept in the links, or NULL.
   *
   * @return list<array{label: string, url: string, active: bool}>
   *   The links.
   */
  private function filterLinks(
    Project $project,
    string $group,
    array $values,
    string $active,
    string $default,
    array $filters,
    ?string $rule,
  ): array {
    $items = [];
    foreach ($values as $value) {
      $query = $filters;
      if ($value === $default) {
        unset($query[$group]);
      }
      else {
        $query[$group] = $value;
      }
      if ($rule !== NULL) {
        $query['rule'] = $rule;
      }
      $items[] = [
        'label' => (string) ($group === 'status' ? $this->statusLabel($value) : $this->severityLabel($value)),
        'url' => $this->accessibilityUrl($project, $query),
        'active' => $value === $active,
      ];
    }
    return $items;
  }

  /**
   * The URL of the accessibility screen with a query.
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project.
   * @param array<string, string> $query
   *   The query parameters.
   */
  private function accessibilityUrl(Project $project, array $query): string {
    return Url::fromRoute('sitehealth_ui.accessibility', ['project' => $project->id()], ['query' => $query])->toString();
  }

  /**
   * The translated label of an issue status.
   */
  private function statusLabel(string $status): TranslatableMarkup {
    return match ($status) {
      'open' => $this->t('Open', [], ['context' => 'Accessibility issues']),
      'fixed' => $this->t('Fixed', [], ['context' => 'Accessibility issues']),
      'gone' => $this->t('Gone', [], ['context' => 'Accessibility issues']),
      default => $this->t('All', [], ['context' => 'Accessibility issues']),
    };
  }

  /**
   * The translated label of a severity filter.
   */
  private function severityLabel(string $severity): TranslatableMarkup {
    return match ($severity) {
      'critical' => $this->t('Critical', [], ['context' => 'Accessibility issues']),
      'serious' => $this->t('Serious', [], ['context' => 'Accessibility issues']),
      'moderate' => $this->t('Moderate', [], ['context' => 'Accessibility issues']),
      'minor' => $this->t('Minor', [], ['context' => 'Accessibility issues']),
      default => $this->t('All', [], ['context' => 'Accessibility issues']),
    };
  }

  /**
   * The broken links.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function links(Project $project): array {
    // Links are stored atomically with the crawl result: the newest crawled
    // run has them, even while its audits are still running or all failed.
    $run = $this->scanRepository->latestCrawledRun($project);
    $cacheability = CacheableMetadata::createFromObject($project)
      ->addCacheTags(['sitehealth_scan_run_list'])
      ->addCacheContexts([
        'languages:language_interface', 'timezone', 'route', 'url.query_args.pagers:0',
      ]);

    $scan_date = NULL;
    $rows = [];
    $pager = NULL;
    $empty = NULL;
    if ($run === NULL) {
      $empty = (string) $this->t('No crawled scan yet.');
    }
    else {
      $cacheability->addCacheableDependency($run);
      $scan_date = $this->date($run, 'created');
      // The pager clamps the page number: no rows means no links at all.
      $rows = $this->scanRepository->brokenLinks($run, 50);
      if ($rows === []) {
        $empty = (string) $this->t('No broken links found.');
      }
      else {
        $pager = ['#type' => 'pager'];
      }
    }

    $build = [
      '#theme' => 'sitehealth_links',
      '#header' => $this->header($this->t('Broken links'), $project),
      '#scan_date' => $scan_date,
      '#rows' => $rows,
      '#pager' => $pager,
      '#empty' => $empty,
      '#labels' => [
        'caption' => (string) $this->t('Broken links found'),
        'scan_date' => (string) $this->t('Scan date'),
        'source' => (string) $this->t('Source page'),
        'target' => (string) $this->t('Target URL'),
        'status' => (string) $this->t('HTTP status'),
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
   * Title callback of the project sections: "Pages – Project name".
   *
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project (upcast from the route).
   * @param string $section
   *   The `section` default of the route.
   */
  public function title(Project $project, string $section): TranslatableMarkup {
    return $this->t('@section – @project', [
      '@section' => $this->sectionLabel($section),
      '@project' => (string) $project->label(),
    ]);
  }

  /**
   * The name of a project section.
   */
  private function sectionLabel(string $section): TranslatableMarkup {
    return match ($section) {
      'pages' => $this->t('Pages'),
      'accessibility' => $this->t('Accessibility'),
      'links' => $this->t('Broken links'),
      'scans' => $this->t('Scan history'),
      default => $this->t('Dashboard'),
    };
  }

  /**
   * The translated label of a run's list field.
   */
  private function fieldLabel(ScanRun $run, string $field): string {
    $allowed = $run->getFieldDefinition($field)?->getSetting('allowed_values');
    $value = $run->get($field)->getString();
    $label = is_array($allowed) ? ($allowed[$value] ?? NULL) : NULL;
    return is_string($label) || $label instanceof \Stringable ? (string) $label : $value;
  }

  /**
   * The translated label of a run field.
   */
  private function fieldTitle(ScanRun $run, string $field): string {
    $label = $run->getFieldDefinition($field)?->getLabel();
    return is_string($label) || $label instanceof \Stringable ? (string) $label : $field;
  }

  /**
   * A short date, only when the timestamp is set.
   */
  private function date(ScanRun $run, string $field): ?string {
    $timestamp = (int) $run->get($field)->getString();
    return $timestamp === 0 ? NULL : $this->dateFormatter->format($timestamp, 'short');
  }

  /**
   * The account that started a run, if it is still known.
   */
  private function triggeredBy(ScanRun $run, CacheableMetadata $cacheability): ?string {
    $account = $run->get('triggered_by')->entity;
    if (!$account instanceof UserInterface) {
      return NULL;
    }
    $cacheability->addCacheableDependency($account);
    return (string) $account->getDisplayName();
  }

}

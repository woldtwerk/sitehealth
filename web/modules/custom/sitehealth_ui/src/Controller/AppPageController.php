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
use Drupal\sitehealth_core\Scan\ScanEvents;
use Drupal\sitehealth_core\Scan\ScanRepository;
use Drupal\sitehealth_ui\Form\StartScanForm;
use Drupal\sitehealth_ui\Live\SubscriberToken;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Drupal\user\UserInterface;

/**
 * The pages of the app shell.
 *
 * Every page is a heading (SDC `sitehealth:page-header`, which renders the
 * <h1> that gets focus after an htmx navigation) plus its content. The project
 * list is real, the sections of a project are placeholders (an empty-state
 * card) until their screens exist. The routes are the ones the real screens
 * will take over.
 *
 * The page title is the route's title (title() below, "Pages – Project"), so
 * the controllers set no #title: a render array's #title would override it.
 * The <h1> is the section name only.
 */
final class AppPageController extends ControllerBase {

  use AutowireTrait;

  public function __construct(
    private readonly ProjectProviderInterface $projects,
    private readonly ScanRepository $scanRepository,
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
        foreach (['score_performance', 'score_accessibility', 'score_best_practices', 'score_seo'] as $field) {
          $value = $latest->get($field)->getString();
          $latest_info[$field] = $value === '' ? '—' : $value;
        }
        foreach (['pages_ok', 'pages_failed', 'issues_open', 'issues_new', 'issues_fixed'] as $field) {
          $latest_info[$field] = (string) (int) $latest->get($field)->getString();
          $labels[$field] = $this->fieldTitle($latest, $field);
        }
        $labels['scores'] = [
          'performance' => $this->fieldTitle($latest, 'score_performance'),
          'accessibility' => $this->fieldTitle($latest, 'score_accessibility'),
          'best_practices' => $this->fieldTitle($latest, 'score_best_practices'),
          'seo' => $this->fieldTitle($latest, 'score_seo'),
        ];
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
    // Build the form even while a run is active: a POST of a form that was
    // loaded earlier still has to reach FormBuilder, which then reports the
    // active scan instead of starting a second one.
    $start_form = NULL;
    if ($access->isAllowed()) {
      $start_form = $this->formBuilderService->getForm(StartScanForm::class, $project);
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
      '#latest' => $latest_info,
      '#crawled' => $crawled_info,
      '#active' => $active,
      '#live_url' => $live_url,
      '#live_active' => $active,
      '#audited' => $audited,
      '#refresh_url' => Url::fromRoute('sitehealth_ui.dashboard', ['project' => $project->id()])->toString(),
      '#start_form' => $active ? NULL : $start_form,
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
   * The scanned pages with their scores.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function pages(Project $project): array {
    return $this->page(
      $this->t('Pages'),
      $this->t('Every scanned page with its Lighthouse scores will appear here.'),
      $project,
    );
  }

  /**
   * The accessibility issues.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function accessibility(Project $project): array {
    return $this->page(
      $this->t('Accessibility'),
      $this->t('Accessibility issues, filterable by rule, severity and status, will appear here.'),
      $project,
    );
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
   * The scan history.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function scans(Project $project): array {
    return $this->page(
      $this->t('Scan history'),
      $this->t('All scan runs of this project will appear here.'),
      $project,
    );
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

  /**
   * Builds the page header component.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The <h1>.
   * @param \Drupal\sitehealth_core\Entity\Project|null $project
   *   The project the page belongs to: adds "Projects / name" to the
   *   breadcrumb.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function header(TranslatableMarkup $title, ?Project $project = NULL): array {
    $breadcrumbs = [];
    if ($project !== NULL) {
      $breadcrumbs = [
        [
          'label' => (string) $this->t('Projects'),
          'url' => Url::fromRoute('entity.sitehealth_project.collection')->toString(),
        ],
        [
          'label' => (string) $project->label(),
          'url' => Url::fromRoute('sitehealth_ui.dashboard', ['project' => $project->id()])->toString(),
        ],
        ['label' => (string) $title],
      ];
    }
    return [
      '#type' => 'component',
      '#component' => 'sitehealth:page-header',
      '#props' => [
        'title' => (string) $title,
        'breadcrumbs' => $breadcrumbs,
        'breadcrumb_label' => (string) $this->t('Breadcrumb'),
      ],
    ];
  }

  /**
   * Builds a placeholder page of a project.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The <h1>.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $description
   *   What the page will show.
   * @param \Drupal\sitehealth_core\Entity\Project $project
   *   The project.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  private function page(TranslatableMarkup $title, TranslatableMarkup $description, Project $project): array {
    $build = [
      'header' => $this->header($title, $project),
      'empty' => [
        '#type' => 'component',
        '#component' => 'sitehealth:empty-state',
        '#props' => [
          'title' => (string) $this->t('Coming soon'),
          'description' => (string) $description,
        ],
      ],
    ];
    // The breadcrumb and the page title show the project's name: a rename
    // must invalidate this page (access results of administrators do not carry
    // the project's tags).
    $cacheability = CacheableMetadata::createFromObject($project)
      ->addCacheContexts(['languages:language_interface', 'route']);
    $build['#cache'] = [
      'contexts' => $cacheability->getCacheContexts(),
      'tags' => $cacheability->getCacheTags(),
      'max-age' => $cacheability->getCacheMaxAge(),
    ];
    return $build;
  }

}

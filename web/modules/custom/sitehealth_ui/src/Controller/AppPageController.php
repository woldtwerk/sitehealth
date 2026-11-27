<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Controller;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;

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
    return $this->page(
      $this->t('Dashboard'),
      $this->t('Score cards, the trend chart and the scan status will appear here.'),
      $project,
    );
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
    return $this->page(
      $this->t('Broken links'),
      $this->t('Broken links with their source page and HTTP status will appear here.'),
      $project,
    );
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

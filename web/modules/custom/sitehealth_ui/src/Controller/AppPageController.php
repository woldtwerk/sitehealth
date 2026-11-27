<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Placeholder pages of the app shell.
 *
 * Every page is a heading (SDC `sitehealth:page-header`, which renders the
 * <h1> that gets focus after an htmx navigation) plus an empty-state card
 * (SDC `sitehealth:empty-state`). The title is also the page title (#title).
 * The routes are the ones the real screens will take over.
 */
final class AppPageController extends ControllerBase {

  use AutowireTrait;

  public function __construct(
    private readonly ProjectProviderInterface $projects,
  ) {}

  /**
   * The project list.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function projects(): array {
    return $this->page(
      $this->t('Projects'),
      $this->t('All projects you can access, with their latest scores, will be listed here.'),
    );
  }

  /**
   * The project dashboard; also the target of /projects/{project}.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function dashboard(string $project): array {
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
  public function pages(string $project): array {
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
  public function accessibility(string $project): array {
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
  public function links(string $project): array {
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
  public function scans(string $project): array {
    return $this->page(
      $this->t('Scan history'),
      $this->t('All scan runs of this project will appear here.'),
      $project,
    );
  }

  /**
   * The project settings.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function settings(string $project): array {
    return $this->page(
      $this->t('Project settings'),
      $this->t('Base URL, page limit, URL patterns and schedule will be configured here.'),
      $project,
    );
  }

  /**
   * Builds a placeholder page.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title: page title and <h1>.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $description
   *   What the page will show.
   * @param string|null $slug
   *   The project slug; NULL for pages outside a project.
   *
   * @return array<string, mixed>
   *   A render array.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   If the project does not exist.
   */
  private function page(TranslatableMarkup $title, TranslatableMarkup $description, ?string $slug = NULL): array {
    $breadcrumbs = [];
    if ($slug !== NULL) {
      $project = $this->projects->getProject($slug);
      if ($project === NULL) {
        throw new NotFoundHttpException();
      }
      $breadcrumbs = [
        [
          'label' => (string) $this->t('Projects'),
          'url' => Url::fromRoute('sitehealth_ui.projects')->toString(),
        ],
        [
          'label' => $project->name,
          'url' => Url::fromRoute('sitehealth_ui.dashboard', ['project' => $project->slug])->toString(),
        ],
        ['label' => (string) $title],
      ];
    }

    $build = [
      '#title' => $title,
      'header' => [
        '#type' => 'component',
        '#component' => 'sitehealth:page-header',
        '#props' => [
          'title' => (string) $title,
          'breadcrumbs' => $breadcrumbs,
          'breadcrumb_label' => (string) $this->t('Breadcrumb'),
        ],
      ],
      'empty' => [
        '#type' => 'component',
        '#component' => 'sitehealth:empty-state',
        '#props' => [
          'title' => (string) $this->t('Coming soon'),
          'description' => (string) $description,
        ],
      ],
    ];

    $cacheability = CacheableMetadata::createFromObject($this->projects->getCacheability());
    $cacheability->addCacheContexts(['languages:language_interface', 'route']);
    $build['#cache'] = [
      'contexts' => $cacheability->getCacheContexts(),
      'tags' => $cacheability->getCacheTags(),
      'max-age' => $cacheability->getCacheMaxAge(),
    ];
    return $build;
  }

}

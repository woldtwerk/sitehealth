<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Controller;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\sitehealth_core\Entity\Project;

/**
 * Builds the heading of an app screen: the <h1> and its breadcrumb.
 *
 * Shared by the controllers of the app screens; the extra argument adds the
 * crumbs of a detail page ("Pages" between the project and the page path).
 */
trait PageHeaderTrait {

  use StringTranslationTrait;

  /**
   * Builds the page header component.
   *
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The <h1>; also the last breadcrumb entry. A page path is no
   *   translatable string, so a plain string is allowed as well.
   * @param \Drupal\sitehealth_core\Entity\Project|null $project
   *   The project the page belongs to: adds "Projects / name" to the
   *   breadcrumb.
   * @param list<array{label: string, url: string}> $trail
   *   Further crumbs between the project and the title.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function header(string|TranslatableMarkup $title, ?Project $project = NULL, array $trail = []): array {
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
      ];
      foreach ($trail as $crumb) {
        $breadcrumbs[] = $crumb;
      }
      $breadcrumbs[] = ['label' => (string) $title];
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

}

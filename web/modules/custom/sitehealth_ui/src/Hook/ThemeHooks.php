<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Theme hooks of the app pages.
 */
final class ThemeHooks {

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   The theme hook definitions.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'sitehealth_project_list' => [
        'variables' => [
          'header' => NULL,
          'projects' => [],
          'add_url' => NULL,
          'empty' => NULL,
          'labels' => [],
        ],
        'template' => 'sitehealth-project-list',
      ],
    ];
  }

}

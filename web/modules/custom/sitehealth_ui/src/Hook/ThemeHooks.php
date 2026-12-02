<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Hook;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\EventSubscriber\MainContentViewSubscriber;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;

/**
 * Theme hooks of the app pages.
 */
final class ThemeHooks {

  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
  ) {}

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
      'sitehealth_dashboard' => [
        'variables' => [
          'header' => NULL,
          'no_scan' => FALSE,
          'score_cards' => NULL,
          'trend_chart' => NULL,
          'latest' => NULL,
          'crawled' => NULL,
          'issues_url' => NULL,
          'active' => FALSE,
          'live_url' => NULL,
          'live_active' => FALSE,
          'audited' => NULL,
          'refresh_url' => NULL,
          'start_form' => NULL,
          'cancel_form' => NULL,
          'labels' => [],
        ],
        'template' => 'sitehealth-dashboard',
      ],
      'sitehealth_accessibility' => [
        'variables' => [
          'header' => NULL,
          'view' => 'rules',
          'rows' => [],
          'pager' => NULL,
          'empty' => NULL,
          'filters' => [],
          'help' => NULL,
          'help_url' => NULL,
          'all_rules_url' => NULL,
          'labels' => [],
        ],
        'template' => 'sitehealth-accessibility',
      ],
      'sitehealth_links' => [
        'variables' => [
          'header' => NULL,
          'scan_date' => NULL,
          'rows' => [],
          'pager' => NULL,
          'empty' => NULL,
          'labels' => [],
        ],
        'template' => 'sitehealth-links',
      ],
      'sitehealth_pages' => [
        'variables' => [
          'header' => NULL,
          'scan_date' => NULL,
          'headers' => [],
          'rows' => [],
          'pager' => NULL,
          'empty' => NULL,
          'labels' => [],
        ],
        'template' => 'sitehealth-pages',
      ],
      'sitehealth_page' => [
        'variables' => [
          'header' => NULL,
          'page' => NULL,
          'results' => [],
          'issues' => [],
          'issues_pager' => NULL,
          'issues_empty' => NULL,
          'audits' => [],
          'report_missing' => NULL,
          'labels' => [],
        ],
        'template' => 'sitehealth-page',
      ],
      'sitehealth_scan_history' => [
        'variables' => [
          'header' => NULL,
          'rows' => [],
          'pager' => NULL,
          'empty' => NULL,
          'labels' => [],
        ],
        'template' => 'sitehealth-scan-history',
      ],
    ];
  }

  /**
   * Implements hook_preprocess_HOOK() for pagers.
   *
   * Core's pager links repeat the request's query. On an app page loaded
   * through htmx that holds htmx's own parameters, and a reload or middle-click
   * of such a link would show the bare main content.
   *
   * @param array<mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_pager')]
  public function preprocessPager(array &$variables): void {
    if (!$this->routeMatch->getRouteObject()?->getOption('_sitehealth_ui_app')) {
      return;
    }
    $items = $variables['items'] ?? NULL;
    if (!is_array($items)) {
      return;
    }
    foreach ($items as $key => $item) {
      if ($key === 'pages' && is_array($item)) {
        $items[$key] = array_map($this->cleanPagerItem(...), $item);
      }
      else {
        $items[$key] = $this->cleanPagerItem($item);
      }
    }
    $variables['items'] = $items;
  }

  /**
   * Removes htmx's request parameters from the link of one pager item.
   */
  private function cleanPagerItem(mixed $item): mixed {
    if (!is_array($item) || !is_string($item['href'] ?? NULL)) {
      return $item;
    }
    $parsed = UrlHelper::parse($item['href']);
    $path = $parsed['path'] ?? NULL;
    $query = $parsed['query'] ?? NULL;
    if (!is_string($path) || !is_array($query)) {
      return $item;
    }
    unset($query[MainContentViewSubscriber::WRAPPER_FORMAT], $query['ajax_page_state']);
    $item['href'] = $path . ($query === [] ? '' : '?' . UrlHelper::buildQuery($query));
    return $item;
  }

}

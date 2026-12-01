<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Navigation;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Menu\MenuLinkInterface;
use Drupal\Core\Menu\MenuLinkTreeInterface;
use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\Url;
use Drupal\sitehealth_ui\Plugin\Menu\ProjectMenuLink;

/**
 * Turns a menu into the plain item arrays the sidebar island takes as props.
 *
 * The menu is loaded with menu.link_tree and filtered by its access
 * manipulator, so a link the user may not follow is not in the result. The
 * hrefs of project links carry ProjectMenuLink::PLACEHOLDER instead of the
 * project ID: the sidebar island is outside #main, it survives htmx
 * navigation and swaps the slug on the client when the project changes.
 * Active state is computed there as well, for the same reason (core's active
 * trail does not match these links either: their stored route parameters are
 * empty).
 *
 * @phpstan-type Item array{
 *   id: string,
 *   label: string,
 *   icon: string,
 *   href: string,
 *   aliases: list<string>,
 *   prefix: bool,
 *   boost: bool
 * }
 */
class MenuBuilder {

  /**
   * Icons of links that carry none in their metadata (core's account menu).
   */
  private const ICONS = [
    'user.page' => 'user',
    'user.logout' => 'log-out',
    'system.admin' => 'wrench',
  ];

  public function __construct(
    private readonly MenuLinkTreeInterface $linkTree,
    private readonly RouteProviderInterface $routeProvider,
    private readonly AdminContext $adminContext,
  ) {}

  /**
   * Builds the top-level items of a menu the current user may follow.
   *
   * @param string $menu
   *   The menu machine name.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects everything the result depends on.
   *
   * @return list<Item>
   *   The items in menu order.
   */
  public function items(string $menu, CacheableMetadata $cacheability): array {
    $cacheability->addCacheTags(['config:system.menu.' . $menu])
      ->addCacheContexts(['route', 'languages:language_interface']);

    $parameters = (new MenuTreeParameters())->setMaxDepth(1)->onlyEnabledLinks();
    $tree = $this->linkTree->transform($this->linkTree->load($menu, $parameters), [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
    ]);

    $items = [];
    foreach ($tree as $element) {
      if ($element->access !== NULL) {
        $cacheability->addCacheableDependency($element->access);
      }
      if ($element->link instanceof CacheableDependencyInterface) {
        $cacheability->addCacheableDependency($element->link);
      }
      if ($element->access?->isAllowed() && $element->link->getUrlObject()->isRouted()) {
        $items[] = $this->item($element->link);
      }
    }
    return $items;
  }

  /**
   * Converts one link.
   *
   * @return Item
   *   The item.
   */
  private function item(MenuLinkInterface $link): array {
    $routeName = $link->getRouteName();
    $parameters = $link->getRouteParameters();
    if ($link instanceof ProjectMenuLink) {
      $parameters[$link->getProjectParameter()] = ProjectMenuLink::PLACEHOLDER;
    }
    $route = $this->routeProvider->getRouteByName($routeName);
    // A route with a CSRF token (log out) cannot go into a markup that is
    // cached beyond the session: the token would go stale. Its confirm form
    // route has no token.
    $confirmRoute = $route->getOption('_csrf_confirm_form_route');
    $href = Url::fromRoute(is_string($confirmRoute) ? $confirmRoute : $routeName, $parameters)->toString();

    $metadata = $link->getMetaData();
    $icon = $metadata['icon'] ?? NULL;
    $aliases = is_array($metadata['aliases'] ?? NULL) ? array_values(array_filter($metadata['aliases'], is_string(...))) : [];
    return [
      'id' => $link->getPluginId(),
      'label' => (string) $link->getTitle(),
      'icon' => is_string($icon) ? $icon : self::ICONS[$routeName] ?? 'circle',
      'href' => $href,
      'aliases' => array_map(
        static fn (string $alias): string => Url::fromRoute($alias, $parameters)->toString(),
        $aliases,
      ),
      'prefix' => (bool) ($metadata['prefix'] ?? FALSE),
      // Only shell pages are swapped into #main; everything else (the account
      // form, log out) needs a normal page load.
      'boost' => (bool) $route->getOption('_sitehealth_ui_app') || $this->adminContext->isAdminRoute($route),
    ];
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Plugin\Menu;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Menu\MenuLinkDefault;
use Drupal\Core\Menu\StaticMenuLinkOverridesInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A menu link to a project section: {project} comes from the current route.
 *
 * Outside a project the parameter is ::PLACEHOLDER, so the link always has a
 * URL and an access check. The menu tree does not know the current project, so
 * the parameter cannot be stored with the link.
 */
final class ProjectMenuLink extends MenuLinkDefault implements CacheableDependencyInterface {

  /**
   * Stands in for the project slug where the current route has none.
   *
   * The sidebar island replaces it on the client, so one render serves every
   * project.
   */
  public const PLACEHOLDER = '__project__';

  /**
   * Constructs the link.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    StaticMenuLinkOverridesInterface $static_override,
    protected RouteMatchInterface $routeMatch,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $static_override);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('menu_link.static.overrides'),
      $container->get('current_route_match'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @return array<mixed>
   *   The route parameters, with {project}.
   */
  public function getRouteParameters(): array {
    $slug = $this->routeMatch->getRouteObject()?->getOption('_sitehealth_ui_app')
      ? $this->routeMatch->getRawParameter('project')
      : NULL;
    return ['project' => $slug ?? self::PLACEHOLDER] + parent::getRouteParameters();
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return ['route'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return Cache::PERMANENT;
  }

}

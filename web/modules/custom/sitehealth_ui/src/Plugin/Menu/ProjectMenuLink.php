<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Plugin\Menu;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Menu\MenuLinkDefault;
use Drupal\Core\Menu\StaticMenuLinkOverridesInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A menu link to a project section: the project comes from the current route.
 *
 * The project is the route parameter `project`, or `sitehealth_project` for
 * the routes of the entity's link templates (the link says which with
 * `metadata.project_parameter`). The menu tree does not know the current
 * project, so the parameter cannot be stored with the link.
 *
 * Outside a project the link uses the first project the user may view: the
 * parameter is upcast to the entity for the access check of the menu tree
 * (`_entity_access`), which a made-up value would fail, so a link without a
 * project would be dropped. The sidebar replaces the ID with ::PLACEHOLDER in
 * the hrefs it sends (MenuBuilder), so which project it was is not visible.
 * Without any project the link keeps ::PLACEHOLDER and is not accessible: no
 * project, no project navigation.
 */
final class ProjectMenuLink extends MenuLinkDefault implements CacheableDependencyInterface {

  /**
   * Stands in for the project ID in the hrefs of the sidebar.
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
    protected ProjectProviderInterface $projects,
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
      $container->get(ProjectProviderInterface::class),
    );
  }

  /**
   * Returns the name of the route parameter that holds the project.
   */
  public function getProjectParameter(): string {
    $name = $this->getMetaData()['project_parameter'] ?? NULL;
    return is_string($name) ? $name : 'project';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<mixed>
   *   The route parameters, with the project.
   */
  public function getRouteParameters(): array {
    $id = NULL;
    if ($this->routeMatch->getRouteObject()?->getOption('_sitehealth_ui_app')) {
      // The ID is the raw value; the parameter itself is the entity.
      $id = $this->routeMatch->getRawParameter('project') ?? $this->routeMatch->getRawParameter('sitehealth_project');
    }
    if ($id === NULL) {
      $first = $this->projects->getProjects()[0] ?? NULL;
      $id = $first === NULL ? self::PLACEHOLDER : (string) $first->id();
    }
    return [$this->getProjectParameter() => $id] + parent::getRouteParameters();
  }

  /**
   * {@inheritdoc}
   *
   * The fallback depends on who asks and on the list of projects.
   */
  public function getCacheContexts(): array {
    return ['route', 'user', 'user.permissions'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return ['sitehealth_project_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return Cache::PERMANENT;
  }

}

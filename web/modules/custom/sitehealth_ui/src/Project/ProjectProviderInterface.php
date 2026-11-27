<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Project;

use Drupal\Core\Cache\CacheableDependencyInterface;

/**
 * The projects the current user can switch between.
 *
 * The single place the shell gets its projects from: swap the implementation
 * for one backed by Project entities. Callers must merge the cacheability of
 * ::getCacheability() into whatever they render from the result.
 */
interface ProjectProviderInterface {

  /**
   * Returns the projects visible to the current user, in display order.
   *
   * @return list<\Drupal\sitehealth_ui\Project\Project>
   *   The projects.
   */
  public function getProjects(): array;

  /**
   * Returns one project, or NULL if it does not exist or is not visible.
   */
  public function getProject(string $slug): ?Project;

  /**
   * Returns what the result of ::getProjects() depends on.
   */
  public function getCacheability(): CacheableDependencyInterface;

}

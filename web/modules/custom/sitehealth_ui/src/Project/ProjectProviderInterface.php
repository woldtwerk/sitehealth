<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Project;

use Drupal\Core\Cache\CacheableDependencyInterface;

/**
 * The projects the current user can switch between.
 *
 * The single place the shell gets its projects from. Callers must merge the
 * cacheability of ::getCacheability() into whatever they render from the
 * result.
 */
interface ProjectProviderInterface {

  /**
   * Returns the projects the current user may view, sorted by label.
   *
   * @return list<\Drupal\sitehealth_core\Entity\Project>
   *   The projects.
   */
  public function getProjects(): array;

  /**
   * Returns what the result of ::getProjects() depends on.
   */
  public function getCacheability(): CacheableDependencyInterface;

}

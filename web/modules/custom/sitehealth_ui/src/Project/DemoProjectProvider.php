<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Project;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;

/**
 * Placeholder projects until Project entities exist.
 */
final class DemoProjectProvider implements ProjectProviderInterface {

  /**
   * {@inheritdoc}
   */
  public function getProjects(): array {
    return [
      new Project('demo', 'Demo project'),
      new Project('example-shop', 'Example shop'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getProject(string $slug): ?Project {
    foreach ($this->getProjects() as $project) {
      if ($project->slug === $slug) {
        return $project;
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheability(): CacheableDependencyInterface {
    // Static data: never changes.
    return (new CacheableMetadata())->setCacheMaxAge(Cache::PERMANENT);
  }

}

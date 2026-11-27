<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Project;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\ProjectAccess;

/**
 * Projects from the Project entities, filtered by ProjectAccess.
 *
 * One entity query for the IDs (ProjectAccess), one multiple load, sorted by
 * label in PHP. The list is kept for the rest of the request: the sidebar,
 * the project list page and the {project} link parameters all ask for it.
 */
final class EntityProjectProvider implements ProjectProviderInterface {

  /**
   * The projects of this request, NULL until first asked.
   *
   * @var list<\Drupal\sitehealth_core\Entity\Project>|null
   */
  private ?array $projects = NULL;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ProjectAccess $projectAccess,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getProjects(): array {
    if ($this->projects === NULL) {
      $ids = $this->projectAccess->accessibleProjectIds($this->currentUser);
      $projects = array_values(array_filter(
        $ids === [] ? [] : $this->entityTypeManager->getStorage('sitehealth_project')->loadMultiple($ids),
        static fn (mixed $project): bool => $project instanceof Project,
      ));
      usort($projects, static fn (Project $a, Project $b): int => strnatcasecmp((string) $a->label(), (string) $b->label()));
      $this->projects = $projects;
    }
    return $this->projects;
  }

  /**
   * {@inheritdoc}
   *
   * The list varies by user and permissions (the verdict of ProjectAccess), is
   * invalidated by every project change (a project can appear, disappear or be
   * renamed) and carries the tags of each project it shows.
   */
  public function getCacheability(): CacheableDependencyInterface {
    $cacheability = (new CacheableMetadata())
      ->addCacheContexts(['user', 'user.permissions'])
      ->addCacheTags(['sitehealth_project_list']);
    foreach ($this->getProjects() as $project) {
      $cacheability->addCacheableDependency($project);
    }
    return $cacheability;
  }

}

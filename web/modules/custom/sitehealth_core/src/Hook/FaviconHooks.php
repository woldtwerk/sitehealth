<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\sitehealth_core\Entity\Project;

/**
 * Queues the favicon fetch of a project when it is created or moves.
 *
 * The fetch runs in cron (FaviconQueueWorker), so saving a project never
 * waits on a remote site.
 */
final class FaviconHooks {

  public function __construct(
    private readonly QueueFactory $queueFactory,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_insert() for projects.
   */
  #[Hook('sitehealth_project_insert')]
  public function insert(EntityInterface $project): void {
    $this->enqueue($project);
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for projects.
   */
  #[Hook('sitehealth_project_update')]
  public function update(EntityInterface $project): void {
    $original = $project->getOriginal();
    if ($original instanceof Project && $project instanceof Project
      && $original->get('base_url')->value !== $project->get('base_url')->value) {
      $this->enqueue($project, TRUE);
    }
  }

  /**
   * Adds the project to the queue.
   *
   * @param \Drupal\Core\Entity\EntityInterface $project
   *   The project.
   * @param bool $reset
   *   Whether a failed fetch drops the current icon (the site moved).
   */
  private function enqueue(EntityInterface $project, bool $reset = FALSE): void {
    $item = ['id' => (int) $project->id()];
    if ($reset) {
      $item['reset'] = TRUE;
    }
    $this->queueFactory->get('sitehealth_favicon')->createItem($item);
  }

}

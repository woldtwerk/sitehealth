<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tells the response that the project list changed.
 *
 * The sidebar island is outside #main and is not re-rendered by htmx
 * navigation, so its project switcher is stale after a project was created,
 * renamed or deleted. HtmxRedirectSubscriber turns this request attribute into
 * the `HX-Trigger` event that makes shell.ts refresh the sidebar.
 */
final class ProjectHooks {

  /**
   * The request attribute set when a project was saved or deleted.
   */
  public const CHANGED_ATTRIBUTE = '_sitehealth_ui_projects_changed';

  public function __construct(
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_insert() for projects.
   */
  #[Hook('sitehealth_project_insert')]
  public function insert(EntityInterface $project): void {
    $this->markChanged();
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for projects.
   */
  #[Hook('sitehealth_project_update')]
  public function update(EntityInterface $project): void {
    $this->markChanged();
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for projects.
   */
  #[Hook('sitehealth_project_delete')]
  public function delete(EntityInterface $project): void {
    $this->markChanged();
  }

  /**
   * Flags the current request.
   */
  private function markChanged(): void {
    $this->requestStack->getCurrentRequest()?->attributes->set(self::CHANGED_ATTRIBUTE, TRUE);
  }

}

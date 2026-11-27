<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\sitehealth_core\Entity\Project;

/**
 * Access for scan runs.
 *
 * Viewing and the "scan" operation follow the project. Everything else is for
 * administrators. Nobody creates a scan run through the access API: code does,
 * after checking "scan" on the project.
 */
final class ScanRunAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    if (!in_array($operation, ProjectAccessControlHandler::MEMBER_OPERATIONS, TRUE)) {
      return AccessResult::allowedIfHasPermission($account, ProjectAccessControlHandler::ADMIN_PERMISSION);
    }
    $project = $entity instanceof ContentEntityInterface ? $entity->get('project')->entity : NULL;
    if (!$project instanceof Project) {
      // A run without its project (being deleted) is not reachable.
      return AccessResult::neutral('The scan run has no project.')->addCacheableDependency($entity);
    }
    // Neutral, so the project's verdict stays; adds the run's cacheability.
    return $project->access($operation, $account, TRUE)
      ->orIf(AccessResult::neutral()->addCacheableDependency($entity));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $context
   *   The creation context.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::forbidden('Scan runs are created by code only.');
  }

}

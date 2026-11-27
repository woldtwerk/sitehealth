<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\sitehealth_core\Entity\Project;

/**
 * Access for projects.
 *
 * Administrators may do everything. Members with "access sitehealth" may view
 * the project and start or cancel its scans ("scan" operation).
 */
final class ProjectAccessControlHandler extends EntityAccessControlHandler {

  public const ADMIN_PERMISSION = 'administer sitehealth projects';

  public const ACCESS_PERMISSION = 'access sitehealth';

  /**
   * The operations members may use.
   */
  public const MEMBER_OPERATIONS = ['view', 'scan'];

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $admin = AccessResult::allowedIfHasPermission($account, self::ADMIN_PERMISSION);
    if (!in_array($operation, self::MEMBER_OPERATIONS, TRUE)) {
      return $admin;
    }
    // An administrator's verdict must not carry the member check's "user"
    // context: a response that varies by "user" is never served from Dynamic
    // Page Cache (core's auto-placeholder conditions), so every project page
    // of an administrator would be uncacheable.
    if ($admin->isAllowed()) {
      return $admin;
    }
    // Membership is per user and changes with the project.
    $member = AccessResult::allowedIf($entity instanceof Project && $entity->isMember($account))
      ->cachePerUser()
      ->addCacheableDependency($entity);
    return $admin->orIf($member->andIf(AccessResult::allowedIfHasPermission($account, self::ACCESS_PERMISSION)));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $context
   *   The creation context.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, self::ADMIN_PERMISSION);
  }

}

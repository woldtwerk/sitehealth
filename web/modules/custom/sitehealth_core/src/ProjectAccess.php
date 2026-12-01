<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Tells which projects an account may view.
 *
 * Listings use this instead of loading every project and asking the access
 * handler per entity. It applies the same rule as ProjectAccessControlHandler
 * for the "view" operation.
 */
final class ProjectAccess {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns the IDs of the projects the account may view.
   *
   * Administrators get all projects, members with "access sitehealth" theirs,
   * everyone else none. One indexed query: the members field table is keyed
   * by its target ID. Callers that cache a result must vary it by the "user"
   * cache context (and, via the "user.permissions" context, by the
   * permissions) and tag it with "sitehealth_project_list".
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param int|null $limit
   *   The most IDs to return, or NULL for all of them.
   *
   * @return list<int>
   *   The project IDs.
   */
  public function accessibleProjectIds(AccountInterface $account, ?int $limit = NULL): array {
    $admin = $account->hasPermission(ProjectAccessControlHandler::ADMIN_PERMISSION);
    if (!$admin && (!$account->isAuthenticated() || !$account->hasPermission(ProjectAccessControlHandler::ACCESS_PERMISSION))) {
      return [];
    }
    // This query is where access is decided, so it must not filter by access
    // itself (that would call the handler, which is the rule applied here).
    $query = $this->entityTypeManager->getStorage('sitehealth_project')
      ->getQuery()
      ->accessCheck(FALSE)
      ->sort('id');
    if (!$admin) {
      $query->condition('members', (int) $account->id());
    }
    if ($limit !== NULL) {
      $query->range(0, $limit);
    }
    return array_values(array_map(intval(...), $query->execute()));
  }

}

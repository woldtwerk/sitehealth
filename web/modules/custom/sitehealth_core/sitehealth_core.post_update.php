<?php

/**
 * @file
 * Post update functions of the sitehealth_core module.
 */

declare(strict_types=1);

/**
 * Queues the favicon fetch of every existing project.
 */
function sitehealth_core_post_update_enqueue_favicons(): void {
  $queue = \Drupal::queue('sitehealth_favicon');
  $ids = \Drupal::entityTypeManager()->getStorage('sitehealth_project')->getQuery()
    // Internal maintenance, no user is involved.
    ->accessCheck(FALSE)
    ->execute();
  foreach ($ids as $id) {
    $queue->createItem(['id' => (int) $id]);
  }
}

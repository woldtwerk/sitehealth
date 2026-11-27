<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Makes the Project entity's own routes app pages.
 *
 * The link templates of the Project entity produce the add, edit and delete
 * routes
 * (core's DefaultHtmlRouteProvider). They render in the shell like every
 * other app route, and the edit/delete routes take any ID: core would add
 * `\d+`, which URL generation then refuses for the sidebar's placeholder
 * (ProjectMenuLink::PLACEHOLDER) in the Settings link.
 */
final class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    foreach (['add_form', 'edit_form', 'delete_form'] as $operation) {
      $route = $collection->get('entity.sitehealth_project.' . $operation);
      if ($route === NULL) {
        continue;
      }
      $route->setOption('_sitehealth_ui_app', TRUE);
      $requirements = $route->getRequirements();
      unset($requirements['sitehealth_project']);
      $route->setRequirements($requirements);
    }
  }

}

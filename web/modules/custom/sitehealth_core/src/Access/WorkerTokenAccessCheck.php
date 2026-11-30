<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks the bearer token of the worker routes.
 *
 * The token is never logged. An unset, empty or non-string setting forbids
 * every request, including one without a token.
 */
final class WorkerTokenAccessCheck implements AccessInterface {

  /**
   * Checks the request's Authorization header against the configured token.
   *
   * An unset, empty or non-string setting forbids every request. The token is
   * never logged or returned: the worker sends its lease token in the body.
   */
  public function access(Request $request): AccessResultInterface {
    $configured = Settings::get('sitehealth_worker_token');
    $header = $request->headers->get('Authorization');
    $valid = is_string($configured) && $configured !== ''
      && is_string($header) && str_starts_with($header, 'Bearer ')
      && hash_equals($configured, substr($header, 7));
    $result = $valid ? AccessResult::allowed() : AccessResult::forbidden();
    return $result->setCacheMaxAge(0);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

/**
 * Thrown when a worker result is not valid; nothing is stored.
 */
final class InvalidResultException extends \InvalidArgumentException {
}

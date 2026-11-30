<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

/**
 * Thrown when a project already has an active scan.
 */
final class ActiveScanException extends \RuntimeException {
}

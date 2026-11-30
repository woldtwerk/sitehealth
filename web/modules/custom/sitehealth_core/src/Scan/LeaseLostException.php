<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

/**
 * Thrown when a worker no longer owns the job it reports about.
 */
final class LeaseLostException extends \RuntimeException {
}

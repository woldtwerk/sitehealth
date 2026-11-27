<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Minifier;

/**
 * A minifier could not minify a file; the message says why.
 */
final class MinifierException extends \RuntimeException {}

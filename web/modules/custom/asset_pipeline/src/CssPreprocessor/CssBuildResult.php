<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\CssPreprocessor;

/**
 * The output of BuildAwareInterface::build().
 */
final readonly class CssBuildResult {

  /**
   * Constructs the result.
   *
   * @param array<string, string|null> $css
   *   The compiled CSS of each source, NULL when compiling it failed (the
   *   plugin logs why). Keyed by source path relative to the Drupal root.
   * @param list<string> $inputs
   *   Every file and directory the compiler read, relative to the Drupal root.
   *   Dev mode rebuilds when one of them changes; a directory changes when a
   *   file is added to or removed from it.
   */
  public function __construct(
    public array $css,
    public array $inputs,
  ) {}

}

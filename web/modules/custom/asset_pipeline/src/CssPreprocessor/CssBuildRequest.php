<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\CssPreprocessor;

/**
 * The input of BuildAwareInterface::build().
 */
final readonly class CssBuildRequest {

  /**
   * Constructs the request.
   *
   * @param list<string> $sources
   *   The stylesheets to compile, relative to the Drupal root.
   * @param string $rootDirectory
   *   The Drupal root.
   * @param float $timeout
   *   Seconds one compile may take.
   */
  public function __construct(
    public array $sources,
    public string $rootDirectory,
    public float $timeout,
  ) {}

}

<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Transpiler;

/**
 * The input of one bundle run: entries and the options shared by all of them.
 *
 * The Builder groups entries by their effective tsconfig options and sends one
 * request per group into the same output directory.
 */
final readonly class BuildRequest {

  /**
   * Constructs a build request.
   *
   * @param list<string> $entries
   *   Entry files, relative to $rootDirectory.
   * @param string $rootDirectory
   *   The Drupal root: the working directory of the bundler and the base of
   *   the entry paths.
   * @param string $outputDirectory
   *   The absolute directory to write the bundle into. It exists and is empty.
   * @param string $target
   *   The language target, e.g. es2022.
   * @param bool $minify
   *   Whether to minify. Without minification an inline source map is added.
   * @param string $jsxImportSource
   *   The automatic JSX runtime's import source.
   * @param string $tsconfigRaw
   *   The compiler options as tsconfig JSON. It replaces the tsconfig.json
   *   files on disk: their "paths" map packages to type declarations for the
   *   editor and must not redirect bundled imports.
   * @param float $timeout
   *   Seconds a build process may take.
   */
  public function __construct(
    public array $entries,
    public string $rootDirectory,
    public string $outputDirectory,
    public string $target,
    public bool $minify,
    public string $jsxImportSource,
    public string $tsconfigRaw,
    public float $timeout,
  ) {}

}

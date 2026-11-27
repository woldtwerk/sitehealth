<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Transpiler;

/**
 * Options for one transform, shared by all transpilers.
 *
 * The options are esbuild's vocabulary because esbuild defined the transform
 * interface. A transpiler reads the subset it can honour and documents what it
 * ignores (for instance, a tool without per-transform source maps).
 */
final readonly class TransformOptions {

  /**
   * Constructs the options.
   *
   * @param string $loader
   *   The loader: ts, tsx, jsx, js or css.
   * @param string $target
   *   The language target: es2015 … es2024 or esnext.
   * @param \Drupal\asset_pipeline\Transpiler\Format $format
   *   The output format.
   * @param bool $minify
   *   Whether to minify whitespace, identifiers and syntax.
   * @param bool $sourcemap
   *   Whether to append an inline source map.
   * @param string $sourcefile
   *   The file name used in messages and source maps.
   * @param string|null $jsxImportSource
   *   The automatic JSX runtime's import source; NULL sets no JSX options.
   * @param string $tsconfigRaw
   *   The tsconfig.json content as a JSON string.
   */
  public function __construct(
    public string $loader,
    public string $target,
    public Format $format,
    public bool $minify,
    public bool $sourcemap,
    public string $sourcefile = '',
    public ?string $jsxImportSource = NULL,
    public string $tsconfigRaw = '{}',
  ) {}

  /**
   * The options as JSON-ready values, the shape the transpilers read.
   *
   * Implementations that pass the options on as JSON send exactly this array.
   *
   * @return array<string, string|bool|null>
   *   The options keyed by name.
   */
  public function toArray(): array {
    return [
      'loader' => $this->loader,
      'target' => $this->target,
      'format' => $this->format->value,
      'minify' => $this->minify,
      'sourcemap' => $this->sourcemap,
      'sourcefile' => $this->sourcefile,
      'jsxImportSource' => $this->jsxImportSource,
      'tsconfigRaw' => $this->tsconfigRaw,
    ];
  }

}

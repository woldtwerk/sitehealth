<?php

/**
 * @file
 * IDE stub for the sdc_islands_esbuild FrankenPHP extension.
 *
 * The extension is implemented in frankenphp/sdc_islands_esbuild.go.
 *
 * @generate-class-entries
 */

// The stub only throws: coder does not count a throw as a return.
// phpcs:disable Drupal.Commenting.FunctionComment.InvalidNoReturn

/**
 * Transforms one TS/TSX/JSX/JS/CSS source file with esbuild.
 *
 * Only available when PHP runs inside a FrankenPHP built with this
 * extension; \Drupal\asset_pipeline_frankenphp\Esbuild\InProcessEsbuild
 * falls back to the esbuild binary otherwise.
 *
 * @param string $source
 *   The source code.
 * @param string $options
 *   JSON (see \Drupal\asset_pipeline\Transpiler\TransformOptions::toArray()):
 *   loader (ts|tsx|jsx|js|css), target (e.g. es2022), format (esm|preserve),
 *   jsxImportSource (empty: no JSX options), sourcefile, tsconfigRaw (JSON
 *   string), minify (bool), sourcemap (bool, inline).
 *
 * @return string
 *   JSON: {"code": string} or {"errors": [{"text", "file", "line", "column"}]}.
 */
function sdc_islands_esbuild_transform(string $source, string $options): string {
  throw new \LogicException('Provided by the sdc_islands_esbuild FrankenPHP extension.');
}

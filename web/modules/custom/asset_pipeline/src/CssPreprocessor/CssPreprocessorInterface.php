<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\CssPreprocessor;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A CssPreprocessor plugin: turns a stylesheet into plain CSS.
 *
 * Two kinds:
 * - Aggregation-time preprocessors implement only this interface. process()
 *   runs in the CSS optimizer on aggregated stylesheets, after core has
 *   inlined local @import rules, rewritten url() paths and minified, and
 *   before the CSS minifier. cacheKey() becomes part of the aggregate URL.
 *   Without CSS aggregation they do not run.
 * - Build-time preprocessors also implement BuildAwareInterface. They compile
 *   their sources in "drush asset-pipeline:build" into plain CSS files, which
 *   replace the sources on every page, aggregated or not. A preprocessor
 *   that needs the raw source must be one: core's @import inlining drops
 *   imports it cannot resolve, such as @import "tailwindcss".
 */
interface CssPreprocessorInterface extends PluginInspectionInterface {

  /**
   * The name shown in the UI.
   */
  public function label(): TranslatableMarkup|string;

  /**
   * Whether the preprocessor can run in this environment.
   */
  public function isAvailable(): bool;

  /**
   * Status report lines of this preprocessor, keyed by requirement ID.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements in the format of hook_runtime_requirements().
   */
  public function getRequirements(): array;

  /**
   * Whether this preprocessor handles a CSS asset.
   *
   * @param array<string, mixed> $css_asset
   *   The CSS asset, as in hook_css_alter(); 'data' is relative to the Drupal
   *   root for file assets.
   */
  public function applies(array $css_asset): bool;

  /**
   * Processes the CSS of an aggregated asset this preprocessor applies to.
   *
   * @param string $css
   *   The CSS after core's processing (see the interface documentation).
   * @param array<string, mixed> $css_asset
   *   The CSS asset.
   *
   * @return string
   *   The processed CSS.
   *
   * @throws \RuntimeException
   *   When processing fails; the optimizer then keeps the unprocessed CSS.
   */
  public function process(string $css, array $css_asset): string;

  /**
   * A key that changes whenever process() would return something else.
   *
   * Added to the asset in hook_css_alter(), whose result Drupal caches until
   * the library_info cache tag is invalidated, so it becomes part of the
   * aggregate URL.
   *
   * @param array<string, mixed> $css_asset
   *   The CSS asset.
   *
   * @return string|null
   *   The key, NULL when the output depends on the file contents only (core
   *   hashes those itself).
   */
  public function cacheKey(array $css_asset): ?string;

}

<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Hook;

use Drupal\asset_pipeline\Build\Builder;
use Drupal\asset_pipeline\Build\EntryCollector;
use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorPluginManager;
use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\asset_pipeline\SourceCompiler\SourceCompilerPluginManager;
use Drupal\asset_pipeline\Stylesheet\StylesheetSwapper;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Asset hooks: module assets, minifier markers, page cacheability, clean-up.
 *
 * Also swaps compiled stylesheets in (StylesheetSwapper) and registers the
 * libraries of the entries' CSS bundles.
 */
final class AssetHooks {

  /**
   * The asset key of the aggregation-time CSS preprocessors' cache keys.
   */
  public const PREPROCESSOR_KEY = 'asset_pipeline_css_preprocessors';

  public function __construct(
    private readonly Builder $builder,
    private readonly StylesheetSwapper $stylesheetSwapper,
    private readonly MinifierPluginManager $minifiers,
    private readonly CssPreprocessorPluginManager $cssPreprocessors,
    private readonly SourceCompilerPluginManager $sourceCompilers,
    private readonly ManifestStorage $manifestStorage,
  ) {}

  /**
   * One library per entry with CSS: asset_pipeline/styles.<hash of entry>.
   *
   * Named by Manifest::styleLibrary(). Attach the library
   * AssetUrlResolver::lookup() reports. Reads the stored manifest only:
   * library discovery runs inside a build (EntryCollector), so it must never
   * start one. No library version: the file name is content-hashed and the
   * stylesheet URL changes with its content, so CSS aggregates stay the same
   * across builds that do not change a stylesheet.
   *
   * @return array<string, array<string, mixed>>
   *   The libraries.
   */
  #[Hook('library_info_build')]
  public function libraryInfoBuild(): array {
    $manifest = $this->manifestStorage->load();
    if ($manifest === NULL) {
      return [];
    }
    $libraries = [];
    foreach ($manifest->styles as $entry => $file) {
      $libraries[Manifest::styleLibrary($entry)] = [
        'css' => ['component' => [ManifestStorage::storeUri($file) => []]],
      ];
    }
    return $libraries;
  }

  /**
   * Keeps TS/TSX/JSX sources out of aggregation and marks them as modules.
   *
   * The URL swap happens at render time in JsCollectionRenderer: the asset
   * resolver caches the result of this hook, a manifest lookup would go
   * stale in it.
   *
   * @param array<string, array<string, mixed>> $javascript
   *   The JS assets.
   */
  #[Hook('js_alter')]
  public function jsAlter(array &$javascript): void {
    // Core's aggregate file name hashes each asset's keys, not the minifier,
    // and deleteAll() only removes files older than aggregate_gc_threshold.
    // The marker gives each minifier's aggregates their own URLs, so a file
    // minified by Peast is never served for esbuild or vice versa.
    $marker = $this->minifiers->marker('js');
    $suffixes = $this->sourceCompilers->suffixes();
    foreach ($javascript as $key => $asset) {
      if (($asset['type'] ?? NULL) !== 'file' || !\is_string($asset['data'] ?? NULL)) {
        continue;
      }
      if (EntryCollector::applies($asset['data'], $suffixes)) {
        $attributes = \is_array($asset['attributes'] ?? NULL) ? $asset['attributes'] : [];
        $attributes['type'] = 'module';
        $javascript[$key]['preprocess'] = FALSE;
        $javascript[$key]['attributes'] = $attributes;
      }
      elseif ($marker !== NULL && !empty($asset['preprocess'])) {
        $javascript[$key][MinifierPluginManager::MARKER] = $marker;
      }
    }
  }

  /**
   * Swaps compiled stylesheets in and marks stylesheets for the minifier.
   *
   * The asset resolver caches the result under library_info: the Builder
   * invalidates it when a compiled stylesheet changes, SettingsSubscriber
   * when the minifier selection changes. A changed minifier option outside
   * config (a .browserslistrc file) needs "drush cr".
   *
   * @param array<string, array<string, mixed>> $css
   *   The CSS assets.
   */
  #[Hook('css_alter')]
  public function cssAlter(array &$css): void {
    $this->stylesheetSwapper->swap($css);
    $marker = $this->minifiers->marker('css');
    $preprocessors = $this->cssPreprocessors->getAggregationPreprocessors();
    if ($marker === NULL && $preprocessors === []) {
      return;
    }
    foreach ($css as $key => $asset) {
      if (($asset['type'] ?? NULL) !== 'file' || empty($asset['preprocess'])) {
        continue;
      }
      if ($marker !== NULL) {
        $css[$key][MinifierPluginManager::MARKER] = $marker;
      }
      $keys = [];
      foreach ($preprocessors as $preprocessor) {
        if ($preprocessor->applies($asset) && ($cache_key = $preprocessor->cacheKey($asset)) !== NULL) {
          $keys[] = $preprocessor->getPluginId() . ':' . $cache_key;
        }
      }
      if ($keys !== []) {
        $css[$key][self::PREPROCESSOR_KEY] = implode(',', $keys);
      }
    }
  }

  /**
   * Ties every page to the build whose URLs it prints.
   *
   * Compiled script URLs are rendered from the attached assets, outside of
   * any render array, so the tag goes on the page.
   *
   * @param array<mixed> $attachments
   *   The page attachments.
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    CacheableMetadata::createFromRenderArray($attachments)
      ->addCacheTags([ManifestStorage::CACHE_TAG])
      ->applyTo($attachments);
  }

  /**
   * Keeps the current build's files from core's clean-up that follows.
   *
   * Core's deleteAll() runs right after this hook and removes compiled files
   * older than aggregate_gc_threshold; see Builder::cleanup().
   */
  #[Hook('cache_flush')]
  public function cacheFlush(): void {
    $this->builder->cleanup();
  }

  /**
   * Rebuilds when a theme uninstall deleted compiled CSS of the current build.
   *
   * ThemeInstaller::uninstall() runs core's CSS deleteAll() before any hook,
   * so the refresh of hook_cache_flush() cannot protect the entry CSS bundles
   * and stylesheets in the CSS directory: those older than
   * aggregate_gc_threshold are gone. A build publishes them again under the
   * same names. Checks the CSS files only (scripts are not deleted there) and
   * reads the stored manifest, so nothing happens when all are present.
   */
  #[Hook('themes_uninstalled')]
  public function themesUninstalled(): void {
    $manifest = $this->manifestStorage->load();
    if ($manifest === NULL) {
      return;
    }
    foreach ([...array_values($manifest->styles), ...array_values($manifest->stylesheets)] as $file) {
      if ($file !== '' && !is_file(ManifestStorage::storeUri($file))) {
        $this->builder->buildUnderLock('a theme uninstall removed compiled CSS');
        return;
      }
    }
  }

}

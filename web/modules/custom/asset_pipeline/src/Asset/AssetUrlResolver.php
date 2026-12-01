<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Asset;

use Drupal\asset_pipeline\Build\CurrentBuild;
use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Psr\Log\LoggerInterface;

/**
 * Looks up the compiled URL of a source file in the current build.
 *
 * Render time never compiles: this is a manifest lookup in the current build
 * (CurrentBuild builds on demand when there is no usable build, and in dev
 * mode when it is stale).
 *
 * Everything that prints a URL from here must add getCacheableMetadata().
 *
 * Compiled stylesheets are swapped in by StylesheetSwapper instead.
 */
final class AssetUrlResolver {

  public function __construct(
    private readonly CurrentBuild $currentBuild,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly LoggerInterface $logger,
    private readonly string $appRoot,
  ) {}

  /**
   * The cacheability of every compiled URL.
   */
  public function getCacheableMetadata(): CacheableMetadata {
    return (new CacheableMetadata())->addCacheTags([ManifestStorage::CACHE_TAG]);
  }

  /**
   * The root-relative URL of a source's compiled module, or NULL.
   *
   * @param string $path
   *   The source: absolute, or relative to the Drupal root.
   */
  public function url(string $path): ?string {
    return $this->lookup($path)['url'] ?? NULL;
  }

  /**
   * The root-relative URL of the module SSR imports for a source, or NULL.
   *
   * The server output of a SourceCompiler; the browser module for every
   * other source.
   *
   * @param string $path
   *   The source: absolute, or relative to the Drupal root.
   */
  public function serverUrl(string $path): ?string {
    $entry = Manifest::entryKey($path, $this->appRoot);
    $manifest = $this->currentBuild->manifest($entry);
    $file = $manifest?->serverFile($entry);
    if ($manifest === NULL || $file === NULL) {
      return $this->url($path);
    }
    return $this->fileUrlGenerator->generateString(ManifestStorage::storeUri($file));
  }

  /**
   * The source files a source's compiled module runs.
   *
   * The source itself and every source its module imports statically; see
   * Manifest::sources(). Changes with every build: add
   * getCacheableMetadata().
   *
   * @param string $path
   *   The source: absolute, or relative to the Drupal root.
   *
   * @return list<string>
   *   Source paths relative to the Drupal root; empty when the source is not
   *   part of the build.
   */
  public function sources(string $path): array {
    $entry = Manifest::entryKey($path, $this->appRoot);
    return $this->currentBuild->manifest($entry)?->sources($entry) ?? [];
  }

  /**
   * The compiled URL of a source, its static imports and its styles.
   *
   * @param string $path
   *   The source: absolute, or relative to the Drupal root.
   *
   * @return array{url: string, preloads: list<string>, styles: list<string>, library: string|null}|null
   *   The module URL, the URLs to preload, the URLs of its CSS and the
   *   library to attach for that CSS (NULL without CSS). NULL when the source
   *   is not part of the build (logged).
   */
  public function lookup(string $path): ?array {
    $entry = Manifest::entryKey($path, $this->appRoot);
    $manifest = $this->currentBuild->manifest($entry);
    $file = $manifest?->file($entry);
    if ($manifest === NULL || $file === NULL) {
      $this->logger->error(
        '@entry is not part of the asset build; it is left out of the page. Add it to a library or '
        . 'through hook_asset_pipeline_entries_alter(), then run "drush asset-pipeline:build".',
        ['@entry' => $entry]
      );
      return NULL;
    }
    $style = $manifest->style($entry);
    return [
      'url' => $this->fileUrlGenerator->generateString(ManifestStorage::storeUri($file)),
      'preloads' => array_map(
        fn(string $import): string => $this->fileUrlGenerator->generateString(ManifestStorage::storeUri($import)),
        $manifest->preloads($entry)
      ),
      'styles' => $style === NULL ? [] : [$this->fileUrlGenerator->generateString(ManifestStorage::storeUri($style))],
      'library' => $style === NULL ? NULL : 'asset_pipeline/' . Manifest::styleLibrary($entry),
    ];
  }

}

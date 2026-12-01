<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Manifest;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\File\FileSystemInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads and atomically replaces assets://asset-pipeline/manifest.json.
 *
 * The manifest is the pointer to the current build: switching builds is one
 * rename() in the same directory, so a request sees either the old or the
 * new manifest, never a partial one. Reads go through the asset cache chain
 * (memory, then cache.data), like core's asset resolver, under the
 * asset_pipeline:manifest tag.
 */
final class ManifestStorage {

  /**
   * Core's stream wrapper for optimized assets.
   *
   * Everything the pipeline writes lives below it, so the location follows
   * file_assets_path.
   */
  public const ROOT = 'assets://';

  /**
   * The directory of the manifest and vendored packages.
   */
  public const DIRECTORY = self::ROOT . 'asset-pipeline';

  /**
   * The directory of compiled scripts: browser modules, chunks, SSR modules.
   *
   * Core's JS aggregate directory, flat: core's deleteAll() removes files
   * older than aggregate_gc_threshold there on every cache flush, so the
   * pipeline has no garbage collection of its own. It must stay below the
   * Drupal root: the SSR runtime of sdc_islands loads modules from files
   * there.
   */
  public const JS_DIRECTORY = self::ROOT . 'js';

  /**
   * The directory of compiled CSS: entry CSS bundles and stylesheets.
   *
   * Core's CSS aggregate directory, flat, cleaned up like JS_DIRECTORY. The
   * asset lists of hook_css_alter(), which name compiled stylesheets, are
   * cached until the library_info tag is invalidated; a build invalidates it
   * only when a stylesheet changed.
   */
  public const CSS_DIRECTORY = self::ROOT . 'css';

  /**
   * The cache tag of everything that prints a compiled URL.
   */
  public const CACHE_TAG = 'asset_pipeline:manifest';

  /**
   * The cache ID of the parsed manifest.
   */
  private const CID = 'asset_pipeline:manifest';

  public function __construct(
    private readonly CacheBackendInterface $cache,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly FileSystemInterface $fileSystem,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * The current manifest, or NULL when there is none (or it is unreadable).
   *
   * A missing manifest is not cached: the next request looks again.
   */
  public function load(): ?Manifest {
    $cached = $this->cache->get(self::CID);
    // Cached as an array: a serialized object would break when the class
    // changes between deployments.
    if ($cached !== FALSE && ($manifest = Manifest::fromArray($cached->data)) !== NULL) {
      return $manifest;
    }
    $uri = self::DIRECTORY . '/manifest.json';
    if (!is_file($uri)) {
      return NULL;
    }
    $manifest = Manifest::fromArray(json_decode((string) file_get_contents($uri), TRUE));
    if ($manifest === NULL) {
      $this->logger->error('@uri is not a valid build manifest.', ['@uri' => $uri]);
      return NULL;
    }
    $this->cache->set(self::CID, $manifest->toArray(), CacheBackendInterface::CACHE_PERMANENT, [self::CACHE_TAG]);
    return $manifest;
  }

  /**
   * Makes a manifest the current one.
   *
   * Then invalidates everything that printed a URL of the previous build.
   *
   * @throws \RuntimeException
   *   When the manifest cannot be written.
   */
  public function save(Manifest $manifest): void {
    // prepareDirectory() takes its argument by reference.
    $directory = self::DIRECTORY;
    $this->fileSystem->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS
    );
    $json = json_encode($manifest->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $this->replace(self::DIRECTORY . '/manifest.json', $json);
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
  }

  /**
   * The URI of a compiled file.
   *
   * CSS goes to CSS_DIRECTORY, everything else to JS_DIRECTORY.
   *
   * @param string $file
   *   The file name, as the manifest lists it.
   * @param string $root
   *   (optional) The root the directories are in, for tests.
   */
  public static function storeUri(string $file, string $root = self::ROOT): string {
    return $root . (str_ends_with($file, '.css') ? 'css' : 'js') . '/' . $file;
  }

  /**
   * Writes a file by renaming a temporary sibling over it.
   *
   * @throws \RuntimeException
   *   When the file cannot be written.
   */
  private function replace(string $uri, string $contents): void {
    // Same directory as the target, so rename() is atomic.
    $temporary = \dirname($uri) . '/.' . basename($uri) . '-' . bin2hex(random_bytes(4));
    if (file_put_contents($temporary, $contents) === FALSE) {
      throw new \RuntimeException("Writing $temporary failed.");
    }
    if (!rename($temporary, $uri)) {
      @unlink($temporary);
      throw new \RuntimeException("Replacing $uri failed.");
    }
  }

}

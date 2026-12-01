<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Build;

use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\Core\File\FileSystemInterface;

/**
 * The compiled files of all builds, flat in core's aggregate directories.
 *
 * A build writes into a temporary directory (createTemporaryDirectory()) and
 * hands it to publish(): every file moves under its content-hashed name into
 * ManifestStorage::JS_DIRECTORY or ::CSS_DIRECTORY, so a file a build did not
 * change keeps its URL.
 *
 * A URL must never change its content: the SSR sidecar caches modules by URL,
 * so publishing different bytes for a file that already exists fails.
 *
 * Core removes the files: on every cache flush its collection optimizers'
 * deleteAll() deletes files older than aggregate_gc_threshold from both
 * directories. publish() refreshes the modification time of files a build
 * reuses, and keepAlive() that of every file of the current build right
 * before core's clean-up, so only files no build used for that long go.
 */
final class OutputStore {

  /**
   * The name prefix of the temporary build directories, below the root.
   */
  private const TEMPORARY_PREFIX = '.asset-pipeline-';

  /**
   * The directories of legacy layouts, below ManifestStorage::DIRECTORY.
   */
  private const LEGACY_DIRECTORIES = ['build', 'css', 'manifests'];

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    private readonly string $root = ManifestStorage::ROOT,
  ) {}

  /**
   * Creates the temporary directory a build writes into.
   *
   * Directly below the root, at the same depth as the JS and CSS
   * directories: inline source maps name their sources relative to the
   * output, so the depth must match where the files end up, and must not
   * change between builds (the hashes cover the source maps).
   *
   * @return string
   *   The real path of the directory.
   *
   * @throws \RuntimeException
   *   When the directory cannot be created.
   */
  public function createTemporaryDirectory(): string {
    $directory = $this->root . self::TEMPORARY_PREFIX . bin2hex(random_bytes(6));
    $real = $this->fileSystem->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS
    )
      ? $this->fileSystem->realpath($directory)
      : FALSE;
    if ($real === FALSE) {
      throw new \RuntimeException("Creating $directory failed.");
    }
    return $real;
  }

  /**
   * Moves the files of a finished build into the JS and CSS directories.
   *
   * Dotfiles (transient bundler state) are left in the temporary directory.
   * A file that already exists with the same bytes is replaced by the new
   * copy, which refreshes its modification time in one atomic step: a cache
   * flush running alongside never finds it missing or stale. One with
   * different bytes fails the build.
   *
   * @param string $temporary
   *   The real path of the build's temporary directory.
   *
   * @return list<string>
   *   The published file names, sorted.
   *
   * @throws \RuntimeException
   *   When a file cannot be published, the build wrote a subdirectory, or an
   *   existing file would change its content.
   */
  public function publish(string $temporary): array {
    foreach (['js', 'css'] as $name) {
      // prepareDirectory() takes its argument by reference.
      $directory = $this->root . $name;
      if (!$this->fileSystem->prepareDirectory(
        $directory,
        FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS
      )) {
        throw new \RuntimeException("The directory $directory is not writable.");
      }
    }
    // rename() cannot move a file across stream wrappers.
    $root = $this->fileSystem->realpath($this->root);
    if ($root === FALSE) {
      throw new \RuntimeException("The directory $this->root is not usable.");
    }
    $root = rtrim($root, '/') . '/';
    $files = [];
    foreach (new \FilesystemIterator($temporary) as $file) {
      if (!$file instanceof \SplFileInfo || str_starts_with($file->getFilename(), '.')) {
        continue;
      }
      $name = $file->getFilename();
      if (!$file->isFile()) {
        throw new \RuntimeException("The build wrote the directory $name; compiled files must be flat.");
      }
      $source = $file->getPathname();
      $target = ManifestStorage::storeUri($name, $root);
      if (is_file($target) && !$this->sameContent($source, $target)) {
        throw new \RuntimeException(
          "Refusing to publish $name: the build produced different bytes "
          . 'for a file that is already served under that name.'
        );
      }
      if (!rename($source, $target)) {
        throw new \RuntimeException("Moving $source to $target failed.");
      }
      $files[] = $name;
    }
    sort($files);
    return $files;
  }

  /**
   * Refreshes the modification time of every file of a build.
   *
   * Called on a cache flush right before core's deleteAll(), so files the
   * current build serves are never older than aggregate_gc_threshold. Never
   * creates a file: a missing one makes CurrentBuild rebuild.
   *
   * @param \Drupal\asset_pipeline\Manifest\Manifest $manifest
   *   The build.
   */
  public function keepAlive(Manifest $manifest): void {
    $stylesheets = array_filter($manifest->stylesheets, static fn(string $file): bool => $file !== '');
    foreach ([...$manifest->files, ...array_values($stylesheets)] as $file) {
      $uri = ManifestStorage::storeUri($file, $this->root);
      if (is_file($uri)) {
        @touch($uri);
      }
    }
  }

  /**
   * Removes what the legacy layouts and dead builds left behind.
   *
   * The directories of earlier layouts below ManifestStorage::DIRECTORY (the
   * shared store "build/", "css/", the manifest archive "manifests/" and one
   * directory per build) lose their files once those are older than the
   * threshold, like core's aggregates, and then the empty directories.
   * Temporary directories of builds that died more than an hour ago go
   * entirely.
   *
   * @param int $threshold
   *   Seconds a legacy file stays after its last modification:
   *   aggregate_gc_threshold, as pages cached before the switch may still
   *   reference it.
   */
  public function removeLegacy(int $threshold): void {
    $root = $this->fileSystem->realpath($this->root);
    if ($root === FALSE || !is_dir($root)) {
      return;
    }
    $root = rtrim($root, '/');
    $now = time();
    $base = $root . '/' . basename(ManifestStorage::DIRECTORY);
    foreach (is_dir($base) ? scandir($base) ?: [] : [] as $name) {
      $path = $base . '/' . $name;
      if (!is_dir($path) || $name === '.' || $name === '..') {
        continue;
      }
      if (\in_array($name, self::LEGACY_DIRECTORIES, TRUE) || preg_match(Manifest::BUILD_ID_PATTERN, $name)) {
        $this->deleteOlderThan($path, $now - $threshold);
      }
      elseif (str_starts_with($name, '.tmp-') && filemtime($path) < $now - 3600) {
        $this->fileSystem->deleteRecursive($path);
      }
    }
    foreach (scandir($root) ?: [] as $name) {
      $path = $root . '/' . $name;
      if (str_starts_with($name, self::TEMPORARY_PREFIX) && is_dir($path) && filemtime($path) < $now - 3600) {
        $this->fileSystem->deleteRecursive($path);
      }
    }
  }

  /**
   * Whether two files have the same bytes.
   */
  private function sameContent(string $first, string $second): bool {
    return filesize($first) === filesize($second) && file_get_contents($first) === file_get_contents($second);
  }

  /**
   * Deletes the files below a directory last modified before a time.
   *
   * Then removes the directories that are empty afterwards, the given one
   * included.
   *
   * @param string $directory
   *   The real path of the directory.
   * @param int $deadline
   *   The Unix time; files modified at or after it stay.
   */
  private function deleteOlderThan(string $directory, int $deadline): void {
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
      if (!$file instanceof \SplFileInfo) {
        continue;
      }
      if ($file->isDir()) {
        @rmdir($file->getPathname());
      }
      elseif ($file->getMTime() < $deadline) {
        @unlink($file->getPathname());
      }
    }
    @rmdir($directory);
  }

}

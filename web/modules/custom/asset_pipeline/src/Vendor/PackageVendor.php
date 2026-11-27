<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Vendor;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Psr\Log\LoggerInterface;

/**
 * Vendors npm packages of extensions into public files for the import map.
 *
 * A package installed in an extension's node_modules is copied once to
 * ManifestStorage::DIRECTORY/vendor/NAME@VERSION/ (scripts, source maps,
 * JSON, CSS and license files), so browsers can load it. node_modules itself
 * is not web-accessible: pnpm links packages from outside the docroot.
 *
 * Normally this happens while the import map is built, which
 * `drush asset-pipeline:build` triggers. A request that finds a package
 * missing copies it on demand, under a lock per package version.
 *
 * @see \Drupal\asset_pipeline\Hook\PackageVendorHooks::importmapAlter()
 */
final class PackageVendor {

  public function __construct(
    private readonly string $appRoot,
    private readonly FileSystemInterface $fileSystem,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly LoggerInterface $logger,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Copies an npm package into public files once; returns its base URL.
   *
   * @param string $extension_path
   *   The extension's path relative to the Drupal root, whose node_modules
   *   holds the package.
   * @param string $package
   *   The package name, e.g. "lit" or "@lit/reactive-element".
   *
   * @return string|null
   *   The root-relative URL of the vendored package directory, without a
   *   trailing slash, or NULL when the package is not installed.
   */
  public function vendor(string $extension_path, string $package): ?string {
    $source = realpath($this->appRoot . '/' . $extension_path . '/node_modules/' . $package);
    $manifest = $source ? json_decode((string) file_get_contents($source . '/package.json'), TRUE) : NULL;
    $version = \is_array($manifest) && \is_string($manifest['version'] ?? NULL) ? $manifest['version'] : NULL;
    if (!$source || $version === NULL) {
      $this->logger->error('npm package @package is not installed in @path; run pnpm install.', [
        '@package' => $package,
        '@path' => $extension_path,
      ]);
      return NULL;
    }
    $target = ManifestStorage::DIRECTORY . '/vendor/' . $package . '@' . $version;
    if (!is_dir($target) && !$this->copyPackageLocked($source, $target)) {
      return NULL;
    }
    return $this->fileUrlGenerator->generateString($target);
  }

  /**
   * Copies a package once, while other processes wait for that copy.
   */
  private function copyPackageLocked(string $source, string $target): bool {
    $lock = 'asset_pipeline_vendor:' . hash('xxh64', $target);
    if (!$this->lock->acquire($lock, 60)) {
      $this->lock->wait($lock, 60);
      return is_dir($target);
    }
    try {
      return is_dir($target) || $this->copyPackage($source, $target);
    }
    finally {
      $this->lock->release($lock);
    }
  }

  /**
   * Copies into a temporary sibling, then renames: never a partial package.
   */
  private function copyPackage(string $source, string $target): bool {
    $temporary = $target . '.tmp-' . bin2hex(random_bytes(4));
    try {
      $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
        static fn(\SplFileInfo $file) => $file->getFilename() !== 'node_modules' && ($file->isDir() || preg_match('/\.(m?js|map|json|css)$|^(LICENSE|COPYING|NOTICE)/i', $file->getFilename())),
      ));
      foreach ($files as $file) {
        if (!$file instanceof \SplFileInfo) {
          continue;
        }
        $destination = $temporary . substr($file->getPathname(), strlen($source));
        $directory = \dirname($destination);
        $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
        if (!copy($file->getPathname(), $destination)) {
          throw new \RuntimeException("Copying {$file->getPathname()} failed.");
        }
      }
      // Losing a race against a concurrent copy is fine: same version.
      if (!@rename($temporary, $target) && !is_dir($target)) {
        throw new \RuntimeException("Moving $temporary to $target failed.");
      }
      return TRUE;
    }
    catch (\Throwable $e) {
      $this->logger->error('Vendoring @target failed: @message', ['@target' => $target, '@message' => $e->getMessage()]);
      return FALSE;
    }
    finally {
      if (is_dir($temporary)) {
        $this->fileSystem->deleteRecursive($temporary);
      }
    }
  }

}

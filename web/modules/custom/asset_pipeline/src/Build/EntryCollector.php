<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Build;

use Drupal\asset_pipeline\SourceCompiler\SourceCompilerPluginManager;
use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Collects the entry points of a build.
 *
 * The .ts/.tsx/.jsx/.mts JS assets (and the sources of SourceCompiler
 * plugins, e.g. .vue) of the libraries of core, the installed modules and the
 * installed themes, plus whatever hook_asset_pipeline_entries_alter() adds.
 */
final class EntryCollector {

  public function __construct(
    private readonly LibraryDiscoveryInterface $libraryDiscovery,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ThemeHandlerInterface $themeHandler,
    private readonly LoggerInterface $logger,
    private readonly string $appRoot,
    private readonly SourceCompilerPluginManager $sourceCompilers,
  ) {}

  /**
   * Whether a path is a source the pipeline compiles (not a declaration).
   *
   * @param string $path
   *   A file path.
   * @param list<string> $suffixes
   *   (optional) The suffixes of the SourceCompiler plugins, see
   *   SourceCompilerPluginManager::suffixes().
   */
  public static function applies(string $path, array $suffixes = []): bool {
    foreach ($suffixes as $suffix) {
      if (str_ends_with($path, $suffix)) {
        return TRUE;
      }
    }
    return (bool) preg_match('/\.(tsx?|jsx|mts)$/', $path) && !preg_match('/\.d\.m?ts$/', $path);
  }

  /**
   * All entries, relative to the Drupal root, sorted and unique.
   *
   * @return list<string>
   *   The entry paths.
   */
  public function collect(): array {
    $suffixes = $this->sourceCompilers->suffixes();
    $entries = [];
    foreach ($this->libraries() as $library) {
      foreach (\is_array($library['js'] ?? NULL) ? $library['js'] : [] as $asset) {
        if (\is_array($asset)
          && ($asset['type'] ?? 'file') === 'file'
          && \is_string($asset['data'] ?? NULL)
          && self::applies($asset['data'], $suffixes)
        ) {
          $entries[] = $asset['data'];
        }
      }
    }
    $this->moduleHandler->alter('asset_pipeline_entries', $entries);

    $normalized = [];
    // An implementation may have broken the list; skip what is not a path.
    foreach (\is_array($entries) ? $entries : [] as $entry) {
      $path = \is_string($entry) ? $this->relative($entry) : NULL;
      if ($path === NULL || !self::applies($path, $suffixes)) {
        $this->logger->warning(
          'Skipping the build entry @entry: not a TS/TSX/JSX file or a source of a source compiler below the Drupal root.',
          ['@entry' => \is_string($entry) ? $entry : get_debug_type($entry)]
        );
        continue;
      }
      $normalized[$path] = $path;
    }
    sort($normalized);
    return $normalized;
  }

  /**
   * Every local stylesheet of the libraries, relative to the Drupal root.
   *
   * The candidates for build-time CSS preprocessors, which pick their sources
   * among them.
   *
   * @return list<string>
   *   The stylesheet paths, sorted and unique.
   */
  public function stylesheets(): array {
    $stylesheets = [];
    foreach ($this->libraries() as $library) {
      foreach (\is_array($library['css'] ?? NULL) ? $library['css'] : [] as $asset) {
        if (\is_array($asset)
          && ($asset['type'] ?? 'file') === 'file'
          && \is_string($asset['data'] ?? NULL)
          && ($path = $this->relative($asset['data'])) !== NULL
        ) {
          $stylesheets[$path] = $path;
        }
      }
    }
    sort($stylesheets);
    return $stylesheets;
  }

  /**
   * The absolute path of an entry.
   *
   * @param string $entry
   *   An entry path relative to the Drupal root.
   */
  public function absolute(string $entry): string {
    return $this->appRoot . '/' . $entry;
  }

  /**
   * The libraries of core, the installed modules and the installed themes.
   *
   * @return \Generator<array<mixed>>
   *   The library definitions.
   */
  private function libraries(): \Generator {
    $extensions = array_merge(
      ['core'],
      array_keys($this->moduleHandler->getModuleList()),
      array_keys($this->themeHandler->listInfo())
    );
    foreach ($extensions as $extension) {
      foreach ($this->libraryDiscovery->getLibrariesByExtension($extension) as $library) {
        if (\is_array($library)) {
          yield $library;
        }
      }
    }
  }

  /**
   * A path relative to the Drupal root, NULL for a missing file or outside.
   *
   * @param string $path
   *   An absolute path or a path relative to the Drupal root.
   */
  public function relative(string $path): ?string {
    $real = realpath(str_starts_with($path, $this->appRoot . '/') ? $path : $this->appRoot . '/' . ltrim($path, '/'));
    if ($real === FALSE || !is_file($real) || !str_starts_with($real, $this->appRoot . '/')) {
      return NULL;
    }
    return substr($real, \strlen($this->appRoot) + 1);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\importmap_polyfill;

use Drupal\Core\Asset\LibrariesDirectoryFileFinder;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;

/**
 * Validates and resolves the 'importmap' key of a library definition.
 *
 * Copy of \Drupal\Core\Asset\LibraryImportMapProcessor from core MR !16912
 * (GPL-2.0-or-later, like Drupal core). Core calls it from
 * LibraryDiscoveryParser::buildByExtension(); the polyfill calls it from
 * ImportMapBuilder, because core 11.x keeps the key raw.
 *
 * @see https://html.spec.whatwg.org/multipage/webappapis.html#import-map
 *
 * @phpstan-import-type ImportMapEntry from ImportMapBuilder
 * @phpstan-import-type ImportMapSections from ImportMapBuilder
 */
final class LibraryImportMapProcessor {

  public function __construct(
    private readonly LibrariesDirectoryFileFinder $librariesDirectoryFileFinder,
    private readonly StreamWrapperManagerInterface $streamWrapperManager,
  ) {}

  /**
   * Processes the importmap key of a library definition.
   *
   * @param array $importmap
   *   The importmap definition with the keys 'imports', 'scopes' and
   *   'integrity'. An 'imports' or scope entry is either the module source, or
   *   a mapping with the keys 'path' and 'cache'.
   * @param string $id
   *   The name of the library.
   * @param string $extension
   *   The name of the extension providing the library.
   * @param string $path
   *   The relative path to the extension providing the library.
   * @param int|string $version
   *   The library version, or -1 if it has none.
   *
   * @return array
   *   The keys 'imports', 'scopes' and 'integrity'. Entries resolve to arrays
   *   with the keys 'data', 'external', 'version' and 'cache'; integrity
   *   entries additionally have 'integrity'.
   *
   * @throws \UnexpectedValueException
   *   Thrown when the definition is invalid.
   *
   * @phpstan-param array<array-key, mixed> $importmap
   * @phpstan-return ImportMapSections
   */
  public function processImportMapDefinition(
    array $importmap,
    string $id,
    string $extension,
    string $path,
    int|string $version,
  ): array {
    foreach (array_keys($importmap) as $key) {
      if (!\in_array($key, ['imports', 'scopes', 'integrity'], TRUE)) {
        throw new \UnexpectedValueException(sprintf(
          "Unknown key '%s' in the importmap definition of the library %s/%s. "
          . "Only the keys 'imports', 'scopes' and 'integrity' are allowed.",
          $key,
          $extension,
          $id
        ));
      }
      if (!\is_array($importmap[$key])) {
        throw new \UnexpectedValueException(sprintf(
          "The '%s' key of the importmap definition of the library %s/%s must be an array.",
          $key,
          $extension,
          $id
        ));
      }
    }
    /** @var array{imports?: array<array-key, mixed>, scopes?: array<array-key, mixed>, integrity?: array<array-key, mixed>} $importmap */
    $processed = ['imports' => [], 'scopes' => [], 'integrity' => []];
    if (isset($importmap['imports'])) {
      $processed['imports'] = $this->processEntries($importmap['imports'], $id, $extension, $path, $version);
    }
    foreach ($importmap['scopes'] ?? [] as $scope => $entries) {
      $scope = (string) $scope;
      if ($scope === '') {
        throw new \UnexpectedValueException(sprintf(
          'The importmap definition of the library %s/%s contains an empty scope.',
          $extension,
          $id
        ));
      }
      if (!\is_array($entries)) {
        throw new \UnexpectedValueException(sprintf(
          "The entries of scope '%s' in the importmap definition of the library %s/%s must be an array.",
          $scope,
          $extension,
          $id
        ));
      }
      // A scope resolves like an entry: relative to the extension, or an
      // absolute path or URL.
      [$resolved_scope] = $this->resolveSource($scope, $path);
      $processed['scopes'][$resolved_scope] = $this->processEntries($entries, $id, $extension, $path, $version);
    }
    foreach ($importmap['integrity'] ?? [] as $url => $integrity) {
      if (!\is_string($integrity) || $integrity === '') {
        throw new \UnexpectedValueException(sprintf(
          "The integrity metadata for '%s' in the importmap definition of the library %s/%s must be a non-empty string.",
          (string) $url,
          $extension,
          $id
        ));
      }
      [$data, $external] = $this->resolveSource((string) $url, $path);
      $processed['integrity'][$data] = [
        'data' => $data,
        'external' => $external,
        'version' => $version,
        'cache' => TRUE,
        'integrity' => $integrity,
      ];
    }
    return $processed;
  }

  /**
   * Processes the module specifier entries of 'imports' or one scope.
   *
   * @param array<array-key, mixed> $entries
   *   The entries as declared, keyed by module specifier.
   * @param string $id
   *   The name of the library.
   * @param string $extension
   *   The name of the extension providing the library.
   * @param string $path
   *   The relative path to the extension providing the library.
   * @param int|string $version
   *   The library version, or -1 if it has none.
   *
   * @return array<string, array{data: string, external: bool, version: int|string, cache: bool}>
   *   The processed entries, keyed by module specifier.
   */
  private function processEntries(array $entries, string $id, string $extension, string $path, int|string $version): array {
    $processed = [];
    foreach ($entries as $specifier => $entry) {
      $specifier = (string) $specifier;
      if ($specifier === '') {
        throw new \UnexpectedValueException(sprintf(
          'The importmap definition of the library %s/%s contains an empty module specifier.',
          $extension,
          $id
        ));
      }
      // Defaults to TRUE, like the 'cache' option of a JavaScript asset.
      $cache = TRUE;
      $source = $entry;
      if (\is_array($entry)) {
        if (!isset($entry['path'])) {
          throw new \UnexpectedValueException(sprintf(
            "The value of the module specifier '%s' in the importmap definition of the library "
            . "%s/%s must be a non-empty string, or a mapping with a 'path' key.",
            $specifier,
            $extension,
            $id
          ));
        }
        $extra_keys = array_diff(array_keys($entry), ['path', 'cache']);
        if ($extra_keys) {
          throw new \UnexpectedValueException(sprintf(
            "The value of the module specifier '%s' in the importmap definition of the library "
            . "%s/%s has unknown keys (%s). Only the keys 'path' and 'cache' are allowed.",
            $specifier,
            $extension,
            $id,
            implode(', ', $extra_keys)
          ));
        }
        if (\array_key_exists('cache', $entry) && !\is_bool($entry['cache'])) {
          throw new \UnexpectedValueException(sprintf(
            "The 'cache' key of the module specifier '%s' in the importmap definition of the library %s/%s must be a boolean.",
            $specifier,
            $extension,
            $id
          ));
        }
        $cache = $entry['cache'] ?? TRUE;
        $source = $entry['path'];
      }
      if (!\is_string($source) || $source === '') {
        throw new \UnexpectedValueException(sprintf(
          "The value of the module specifier '%s' in the importmap definition of the library %s/%s must be a non-empty string.",
          $specifier,
          $extension,
          $id
        ));
      }
      if (str_ends_with($specifier, '/') && !str_ends_with($source, '/')) {
        throw new \UnexpectedValueException(sprintf(
          "The module specifier '%s' in the importmap definition of the library %s/%s "
          . 'ends with a slash, so its value must also end with a slash.',
          $specifier,
          $extension,
          $id
        ));
      }
      [$data, $external] = $this->resolveSource($source, $path);
      $processed[$specifier] = [
        'data' => $data,
        'external' => $external,
        'version' => $version,
        'cache' => $cache,
      ];
    }
    return $processed;
  }

  /**
   * Resolves a source like core resolves js and css asset sources.
   *
   * @return array{0: string, 1: bool}
   *   The resolved path or URL, and whether it is an external URL.
   */
  private function resolveSource(string $source, string $path): array {
    if ($source[0] === '/') {
      // A protocol-relative URL (//cdn.example.com/example.mjs) is external.
      if (($source[1] ?? '') === '/') {
        return [$source, TRUE];
      }
      // An absolute path is relative to the Drupal root.
      $source = substr($source, 1);
      if (str_starts_with($source, 'libraries/')) {
        $path_to_source = $this->librariesDirectoryFileFinder->find(substr($source, 10));
        if ($path_to_source) {
          return [$path_to_source, FALSE];
        }
      }
      return [$source, FALSE];
    }
    if ($this->streamWrapperManager->isValidUri($source)) {
      return [$source, FALSE];
    }
    // Same check as LibraryDiscoveryParser::isValidUri().
    if (\count(explode('://', $source)) === 2) {
      return [$source, TRUE];
    }
    return [$path . '/' . $source, FALSE];
  }

}

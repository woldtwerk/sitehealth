<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\ImportMap;

use Drupal\Core\Cache\CacheBackendInterface;

/**
 * The static module graph of the modules a page starts, for modulepreloads.
 *
 * Follows static imports (import … from, import "x", export … from) through
 * the page's import map, like the browser resolves them: relative and
 * root-relative specifiers against the importing module's URL, bare ones
 * through the scopes that cover the importing module, then the top-level
 * imports. Dynamic import() is not followed: it loads on demand.
 *
 * Only module files below the Drupal root are read. Any other URL reached
 * (another origin, a missing file) is part of the result but not followed.
 *
 * The scan is a regular expression over bundler output, not a parser: a match
 * inside a string or comment costs at most one unneeded preload.
 *
 * The result is cached permanently per entries and map: the map's URLs change
 * with every build and Canvas version, and a cache rebuild clears the rest.
 * One cache get per HTML response; no memory between calls, which would
 * outlive requests and cache rebuilds in a long-running worker.
 */
final class ModuleGraph {

  /**
   * A static import or re-export; group 2 is the specifier.
   *
   * Not preceded by "." or an identifier character (obj.import, reimport),
   * not followed by one (importScripts), so import( and import.meta never
   * match.
   */
  private const IMPORT_PATTERN = '/(?<![\w$.])(?:import|export)(?![\w$])\s*(?:[\w$\s{},*]+?from\s*)?(["\'`])([^"\'`\r\n]+)\1/';

  /**
   * The real path of the Drupal root with a trailing separator, once known.
   */
  private ?string $root = NULL;

  public function __construct(
    private readonly CacheBackendInterface $cache,
    private readonly string $appRoot,
  ) {}

  /**
   * The modules the entries import statically, directly or indirectly.
   *
   * @param list<string> $entries
   *   The URLs of the modules the page starts (root-relative, may carry a
   *   query string).
   * @param array{imports?: array<string, string>, scopes?: array<string, array<string, string>>} $map
   *   The page's import map, as the browser gets it.
   *
   * @return list<string>
   *   The URLs of the imported modules, without the entries, in the order they
   *   were found (breadth first).
   */
  public function preloads(array $entries, array $map): array {
    $entries = array_values(array_unique($entries));
    if ($entries === []) {
      return [];
    }
    $sorted = $entries;
    sort($sorted);
    $cid = 'sdc_islands:module_graph:' . hash('xxh128', json_encode([$sorted, $map], JSON_THROW_ON_ERROR));
    $cached = $this->cache->get($cid);
    if ($cached !== FALSE && \is_array($cached->data)) {
      /** @var list<string> $urls */
      $urls = $cached->data;
      return $urls;
    }
    $urls = $this->walk($entries, $map);
    $this->cache->set($cid, $urls);
    return $urls;
  }

  /**
   * Walks the static imports breadth first.
   *
   * @param list<string> $entries
   *   The entry module URLs, unique.
   * @param array{imports?: array<string, string>, scopes?: array<string, array<string, string>>} $map
   *   The import map.
   *
   * @return list<string>
   *   The reached URLs, without the entries.
   */
  private function walk(array $entries, array $map): array {
    $imports = $map['imports'] ?? [];
    // Longest scope first: the most specific one wins.
    $scopes = $map['scopes'] ?? [];
    uksort($scopes, static fn (int|string $a, int|string $b): int => \strlen((string) $b) <=> \strlen((string) $a));
    $base_path = base_path();
    $base_path = \is_string($base_path) ? $base_path : '/';

    $seen = array_fill_keys($entries, TRUE);
    $queue = $entries;
    $found = [];
    for ($i = 0; $i < \count($queue); $i++) {
      $url = $queue[$i];
      $code = $this->read($url, $base_path);
      if ($code === NULL || !preg_match_all(self::IMPORT_PATTERN, $code, $matches)) {
        continue;
      }
      foreach (array_unique($matches[2]) as $specifier) {
        $resolved = self::resolve($specifier, $url, $imports, $scopes);
        if ($resolved !== NULL && !isset($seen[$resolved])) {
          $seen[$resolved] = TRUE;
          $queue[] = $resolved;
          $found[] = $resolved;
        }
      }
    }
    return $found;
  }

  /**
   * Resolves a specifier like the browser does, NULL when it cannot.
   *
   * @param string $specifier
   *   The specifier as written in the importing module.
   * @param string $referrer
   *   The URL of the importing module.
   * @param array<string, string> $imports
   *   The map's top-level imports.
   * @param array<string, array<string, string>> $scopes
   *   The map's scopes, longest prefix first.
   */
  private static function resolve(string $specifier, string $referrer, array $imports, array $scopes): ?string {
    if (str_contains($specifier, '${')) {
      return NULL;
    }
    if (str_starts_with($specifier, '/') || str_starts_with($specifier, './') || str_starts_with($specifier, '../')) {
      return self::resolveUrl($specifier, $referrer);
    }
    // An absolute URL (https:, data:) stays as it is.
    if (preg_match('/^[a-z][a-z\d+.-]*:/i', $specifier)) {
      return $specifier;
    }
    foreach ($scopes as $prefix => $scope_imports) {
      $prefix = (string) $prefix;
      if ($prefix === $referrer || (str_ends_with($prefix, '/') && str_starts_with($referrer, $prefix))) {
        $url = self::match($specifier, $scope_imports);
        if ($url !== NULL) {
          return $url;
        }
      }
    }
    return self::match($specifier, $imports);
  }

  /**
   * Looks a bare specifier up in one imports list of the map.
   *
   * @param string $specifier
   *   The bare specifier.
   * @param array<string, string> $imports
   *   Specifiers mapped to URLs; keys ending in "/" map a prefix.
   *
   * @return string|null
   *   The URL: of the exact key, else of the longest matching prefix key.
   */
  private static function match(string $specifier, array $imports): ?string {
    if (isset($imports[$specifier])) {
      return $imports[$specifier];
    }
    $best = '';
    foreach ($imports as $key => $url) {
      $key = (string) $key;
      if (\strlen($key) > \strlen($best)
        && str_ends_with($key, '/')
        && str_ends_with($url, '/')
        && str_starts_with($specifier, $key)
      ) {
        $best = $key;
      }
    }
    return $best !== '' ? $imports[$best] . substr($specifier, \strlen($best)) : NULL;
  }

  /**
   * Resolves a relative or root-relative specifier against the referrer.
   *
   * @param string $specifier
   *   Starts with "/", "./" or "../".
   * @param string $referrer
   *   The URL of the importing module; its query string does not apply.
   *
   * @return string
   *   The URL with "." and ".." segments removed, with the specifier's own
   *   query string.
   */
  private static function resolveUrl(string $specifier, string $referrer): string {
    $cut = strcspn($specifier, '?#');
    $suffix = substr($specifier, $cut);
    $path = substr($specifier, 0, $cut);
    if (!str_starts_with($path, '/')) {
      $referrer_path = substr($referrer, 0, strcspn($referrer, '?#'));
      $path = substr($referrer_path, 0, (int) strrpos($referrer_path, '/') + 1) . $path;
    }
    $segments = [];
    foreach (explode('/', $path) as $segment) {
      if ($segment === '..') {
        // Never above the root (the leading empty segment).
        if (\count($segments) > 1) {
          array_pop($segments);
        }
      }
      elseif ($segment !== '.') {
        $segments[] = $segment;
      }
    }
    return implode('/', $segments) . $suffix;
  }

  /**
   * The source of a module file below the Drupal root, NULL for anything else.
   *
   * @param string $url
   *   The module URL.
   * @param string $base_path
   *   The base path of the site, with a trailing slash.
   */
  private function read(string $url, string $base_path): ?string {
    if (!str_starts_with($url, $base_path) || str_starts_with($url, '//')) {
      return NULL;
    }
    $path = rawurldecode(substr($url, \strlen($base_path), strcspn($url, '?#') - \strlen($base_path)));
    if (str_contains($path, "\0") || !preg_match('/\.m?js$/', $path)) {
      return NULL;
    }
    $this->root ??= realpath($this->appRoot) . \DIRECTORY_SEPARATOR;
    $real = realpath($this->appRoot . '/' . $path);
    if ($real === FALSE || !str_starts_with($real, $this->root) || !is_file($real)) {
      return NULL;
    }
    $code = file_get_contents($real);
    return $code === FALSE ? NULL : $code;
  }

}

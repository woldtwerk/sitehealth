<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\asset_pipeline\Vendor\PackageVendor;

/**
 * Maps import map entries that point into node_modules to vendored copies.
 */
final class PackageVendorHooks {

  /**
   * Matches EXTENSION_PATH/node_modules/PACKAGE/REST of a resolved entry.
   */
  private const NODE_MODULES = '#^(.+?)/node_modules/((?:@[^/]+/)?[^/]+)/(.*)$#';

  public function __construct(
    private readonly PackageVendor $packageVendor,
  ) {}

  /**
   * Rewrites node_modules entries to their vendored, versioned URL.
   *
   * A library declares an entry in the core format (e.g. "lit:
   * node_modules/lit/index.js"); this hook only changes the entry, so the
   * library still provides it and attaching the library still preloads it.
   *
   * The entry becomes 'external' so that it is used without a query string.
   * The vendored path already contains the package version, and a query
   * string would break module identity: lit-html's own files import
   * "./lit-html.js", while the bare "lit-html" would resolve to
   * "lit-html.js?v=…", a second instance of the same module.
   *
   * The result is cached with the import map under 'library_info'. A package
   * that is missing is dropped from the map and logged until the next cache
   * rebuild.
   *
   * @param array{imports: array<string, array{data: string, external: bool}>, scopes: array<string, array<string, array{data: string, external: bool}>>} $import_map
   *   The aggregated import map, by reference.
   */
  #[Hook('importmap_alter')]
  public function importmapAlter(array &$import_map): void {
    // Vendored base URLs by "path|package", so each package is checked once.
    $bases = [];
    $this->vendorEntries($import_map['imports'], $bases);
    foreach ($import_map['scopes'] as &$entries) {
      $this->vendorEntries($entries, $bases);
    }
  }

  /**
   * Rewrites the node_modules entries of one specifier map.
   *
   * @param array<string, array{data: string, external: bool}> $entries
   *   Import map entries keyed by specifier, by reference.
   * @param array<string, string|null> $bases
   *   Vendored base URLs by "path|package", by reference.
   */
  private function vendorEntries(array &$entries, array &$bases): void {
    foreach ($entries as $specifier => $entry) {
      if ($entry['external'] || !preg_match(self::NODE_MODULES, $entry['data'], $matches)) {
        continue;
      }
      $key = $matches[1] . '|' . $matches[2];
      $base = \array_key_exists($key, $bases)
        ? $bases[$key]
        : ($bases[$key] = $this->packageVendor->vendor($matches[1], $matches[2]));
      if ($base === NULL) {
        unset($entries[$specifier]);
        continue;
      }
      $entries[$specifier]['data'] = $base . '/' . $matches[3];
      $entries[$specifier]['external'] = TRUE;
    }
  }

}

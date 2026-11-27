<?php

declare(strict_types=1);

namespace Drupal\importmap_polyfill;

use Drupal\Core\Asset\AssetResolverInterface;
use Drupal\Core\Asset\AttachedAssetsInterface;
use Drupal\Core\Asset\LibraryDependencyResolverInterface;

/**
 * The import map methods that core MR !16912 adds to the asset resolver.
 *
 * The methods getImportMap() and getModulePreloads() mirror AssetResolver of
 * the MR; call sites move to \Drupal::service('asset.resolver') once core
 * ships it. When
 * core already provides the API, getImportMap() reads core's map, so callers
 * keep working until they are migrated.
 *
 * @phpstan-import-type ImportMapEntry from ImportMapBuilder
 * @phpstan-import-type ImportMapSections from ImportMapBuilder
 * @phpstan-import-type BrowserImportMap from ImportMapRenderer
 */
final class ImportMapResolver {

  public function __construct(
    private readonly ImportMapBuilder $builder,
    private readonly LibraryDependencyResolverInterface $libraryDependencyResolver,
    private readonly ImportMapRenderer $renderer,
    private readonly AssetResolverInterface $assetResolver,
  ) {}

  /**
   * Whether core provides the import map API (#3398525), so the polyfill idles.
   */
  public static function coreProvidesImportMap(): bool {
    return method_exists(AssetResolverInterface::class, 'getImportMap');
  }

  /**
   * Returns the import map of the page.
   *
   * @return array
   *   The keys 'imports', 'scopes' and 'integrity', see
   *   hook_importmap_alter().
   *
   * @phpstan-return ImportMapSections
   */
  public function getImportMap(): array {
    if (self::coreProvidesImportMap()) {
      // Unmatched once core ships the method: then delete this module.
      // @phpstan-ignore method.notFound
      $map = $this->assetResolver->getImportMap();
      /** @phpstan-var ImportMapSections $map */
      return $map;
    }
    return $this->builder->getImportMap();
  }

  /**
   * Returns the import map as the browser receives it, with URLs.
   *
   * Polyfill-only API, see ImportMapRenderer::toArray().
   *
   * @return array
   *   The rendered map.
   *
   * @phpstan-return BrowserImportMap
   */
  public function getBrowserImportMap(): array {
    return $this->renderer->toArray($this->getImportMap());
  }

  /**
   * Returns the map entries to preload for the attached libraries.
   *
   * Only entries that the attached libraries (and their dependencies) provide
   * and that survived conflicts and hook_importmap_alter(). Prefix entries map
   * a class of URLs and are never preloaded.
   *
   * @param \Drupal\Core\Asset\AttachedAssetsInterface $assets
   *   The assets attached to the response.
   *
   * @return array
   *   Import map entries with the keys 'data', 'external', 'version' and
   *   'cache'.
   *
   * @phpstan-return list<ImportMapEntry>
   */
  public function getModulePreloads(AttachedAssetsInterface $assets): array {
    if (!$assets->getLibraries()) {
      return [];
    }
    $loaded = array_flip(array_diff(
      $this->libraryDependencyResolver->getLibrariesWithDependencies($assets->getLibraries()),
      $this->libraryDependencyResolver->getLibrariesWithDependencies($assets->getAlreadyLoadedLibraries()),
    ));
    if (!$loaded) {
      return [];
    }
    $map = $this->builder->getImportMap();
    $provenance = $this->builder->getProvenance();
    $preloads = [];
    foreach ($provenance['imports'] as $specifier => $library) {
      if (isset($loaded[$library], $map['imports'][$specifier])) {
        $this->addPreload($preloads, $map['imports'][$specifier]);
      }
    }
    foreach ($provenance['scopes'] as $scope => $entries) {
      foreach ($entries as $specifier => $library) {
        if (isset($loaded[$library], $map['scopes'][$scope][$specifier])) {
          $this->addPreload($preloads, $map['scopes'][$scope][$specifier]);
        }
      }
    }
    return array_values($preloads);
  }

  /**
   * Adds an entry once per path; skips prefix entries.
   *
   * @phpstan-param array<string, ImportMapEntry> $preloads
   * @phpstan-param ImportMapEntry $entry
   */
  private function addPreload(array &$preloads, array $entry): void {
    if (!str_ends_with($entry['data'], '/')) {
      $preloads[$entry['data']] = $entry;
    }
  }

}

<?php

declare(strict_types=1);

namespace Drupal\importmap_polyfill;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Asset\AssetQueryStringInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;

/**
 * Renders the import map and the module preloads.
 *
 * Mirrors ImportMapRenderer, ModulePreloadRenderer and ImportMapUrlTrait of
 * core MR !16912 in one class. The URL of a mapped file gets the same query
 * string as an unaggregated JavaScript asset (the library version, else the
 * asset query string, or the request time for 'cache: false'), so a file that
 * is both a script and a map entry has one URL and is instantiated once.
 *
 * Deviation from the MR: a prefix entry (specifier ending in "/") gets no
 * query string. The MR renders "js/prefix/?v=1.0", but the HTML spec's "sort
 * and normalize a specifier map" sets a prefix entry to null when its address
 * does not end in "/", so the browser would drop it.
 *
 * toArray() is polyfill-only API: the map as the browser receives it, for
 * consumers such as an SSR runtime that must resolve exactly the same URLs.
 *
 * @phpstan-import-type ImportMapEntry from ImportMapBuilder
 * @phpstan-import-type ImportMapSections from ImportMapBuilder
 * @phpstan-type BrowserImportMap array{imports?: array<string, string>, scopes?: array<string, array<string, string>>, integrity?: array<string, string>}
 */
final class ImportMapRenderer {

  public function __construct(
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly AssetQueryStringInterface $assetQueryString,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Renders the import map as the head element keyed 'importmap'.
   *
   * @param array $import_map
   *   The aggregated import map, see ImportMapBuilder::getImportMap().
   *
   * @return array
   *   ['importmap' => html_tag element], or an empty array for an empty map.
   *
   * @phpstan-param ImportMapSections $import_map
   * @phpstan-return array<string, array<string, mixed>>
   */
  public function render(array $import_map): array {
    $map = $this->toArray($import_map);
    if ($map === []) {
      return [];
    }
    return [
      'importmap' => [
        '#type' => 'html_tag',
        '#tag' => 'script',
        // Json::encode() escapes <, >, ' and " as \uXXXX, so the JSON cannot
        // leave the script element, and XSS filtering cannot change it.
        '#value' => Json::encode($map),
        '#attributes' => ['type' => 'importmap'],
      ],
    ];
  }

  /**
   * Renders the import map as the JSON structure the browser receives.
   *
   * @param array $import_map
   *   The aggregated import map, see ImportMapBuilder::getImportMap().
   *
   * @return array
   *   The map with URLs; empty sections are omitted.
   *
   * @phpstan-param ImportMapSections $import_map
   * @phpstan-return BrowserImportMap
   */
  public function toArray(array $import_map): array {
    $map = [];
    foreach ($import_map['imports'] as $specifier => $entry) {
      $map['imports'][$specifier] = $this->entryUrl($entry, $specifier);
    }
    foreach ($import_map['scopes'] as $scope => $entries) {
      $scope_url = $this->scopeUrl($scope);
      foreach ($entries as $specifier => $entry) {
        $map['scopes'][$scope_url][$specifier] = $this->entryUrl($entry, $specifier);
      }
    }
    foreach ($import_map['integrity'] as $entry) {
      $map['integrity'][$this->entryUrl($entry, '')] = $entry['integrity'] ?? '';
    }
    return $map;
  }

  /**
   * Renders module preloads as head elements.
   *
   * @param array $preloads
   *   Import map entries, see ImportMapResolver::getModulePreloads().
   *
   * @return array
   *   html_tag link elements keyed 'modulepreload:PATH'.
   *
   * @phpstan-param list<ImportMapEntry> $preloads
   * @phpstan-return array<string, array<string, mixed>>
   */
  public function renderModulePreloads(array $preloads): array {
    $elements = [];
    foreach ($preloads as $entry) {
      $attributes = ['rel' => 'modulepreload', 'href' => $this->entryUrl($entry, '')];
      // A cross-origin module fetch is a CORS request; the preload must be one
      // too, to share the cache entry.
      if ($entry['external']) {
        $attributes['crossorigin'] = 'anonymous';
      }
      $elements['modulepreload:' . $entry['data']] = [
        '#type' => 'html_tag',
        '#tag' => 'link',
        '#attributes' => $attributes,
      ];
    }
    return $elements;
  }

  /**
   * Returns the URL of a map entry, see JsCollectionRenderer::render().
   *
   * @phpstan-param ImportMapEntry $entry
   */
  private function entryUrl(array $entry, string $specifier): string {
    if ($entry['external']) {
      return $entry['data'];
    }
    $url = $this->fileUrlGenerator->generate($entry['data'])->toString();
    if (str_ends_with($specifier, '/')) {
      return $url;
    }
    $query = $entry['version'] === -1 ? $this->assetQueryString->get() : 'v=' . $entry['version'];
    return $url
      . (str_contains($entry['data'], '?') ? '&' : '?')
      . ($entry['cache'] ? $query : (string) $this->time->getRequestTime());
  }

  /**
   * Returns the URL of a scope; a query string would never prefix-match.
   */
  private function scopeUrl(string $scope): string {
    if (str_starts_with($scope, 'http://') || str_starts_with($scope, 'https://')) {
      return $scope;
    }
    return $this->fileUrlGenerator->generate($scope)->toString();
  }

}

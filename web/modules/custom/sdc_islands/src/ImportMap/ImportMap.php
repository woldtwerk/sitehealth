<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\ImportMap;

use Drupal\asset_pipeline\Asset\AssetUrlResolver;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\importmap_polyfill\ImportMapResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The import map that islands need: the page map plus renderer entries.
 *
 * Library entries (any extension's 'importmap') reach every page through
 * importmap_polyfill. Renderer modules whose framework builds its map outside
 * the library system add those entries in hook_sdc_islands_import_map_alter();
 * elements attach the result as #attached['import_maps'], which
 * AttachedImportMapProcessor merges into the page's one map.
 *
 * Elements attach the complete map, not only the added part: a renderer's
 * framework may read #attached['import_maps'] outside the response pipeline
 * too (e.g. component previews in an editor).
 *
 * Added entries may contain compiled asset_pipeline URLs, so every render
 * array that attaches get() adds getCacheableMetadata(): a new build changes
 * those URLs.
 *
 * AttachedImportMapProcessor puts get() without a renderer, the entries of
 * every renderer, into every full HTML page: a page has one import map that
 * cannot change, so islands that htmx or BigPipe swap in later find every
 * specifier they need. A map is built once and cached in cache.data per active
 * theme and renderer (build()).
 *
 * get() is memoized per renderer for the current main request only (a WeakMap
 * keyed by it): every island asks for the map, and in FrankenPHP worker mode
 * the service outlives the request while a new build may change the map
 * between requests. The persistent cache is what makes a rebuild rare.
 */
final class ImportMap {

  /**
   * The maps per renderer ('' for every renderer), per main request.
   *
   * @var \WeakMap<\Symfony\Component\HttpFoundation\Request, array<string, array{imports: array<string, string>, scopes: array<string, array<string, string>>}>>
   */
  private readonly \WeakMap $maps;

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ImportMapResolver $importMapResolver,
    private readonly AssetUrlResolver $assetUrlResolver,
    private readonly RequestStack $requestStack,
    private readonly CacheBackendInterface $cache,
    private readonly ThemeManagerInterface $themeManager,
  ) {
    $this->maps = new \WeakMap();
  }

  /**
   * The cacheability of the map that get() returns.
   *
   * The 'library_info' tag, because the page map is built from the libraries
   * (importmap_polyfill caches it under that tag), and the tag of the asset
   * build, which changes the compiled URLs.
   */
  public function getCacheableMetadata(): CacheableMetadata {
    return $this->assetUrlResolver->getCacheableMetadata()->addCacheTags(['library_info']);
  }

  /**
   * The map the browser receives for a renderer's islands: to attach, and SSR.
   *
   * Every entry that ends up attached is merged into the page's map
   * (AttachedImportMapProcessor), so an island asks only for its own
   * renderer's entries: a Svelte island must not bring Canvas' Preact map.
   *
   * @param string|null $renderer
   *   (optional) The IslandRenderer plugin ID the map is for; NULL for the
   *   entries of every renderer.
   *
   * @return array{imports: array<string, string>, scopes: array<string, array<string, string>>}
   *   The page map with the entries of hook_sdc_islands_import_map_alter(),
   *   as URLs. An 'integrity' section of the page map is kept.
   */
  public function get(?string $renderer = NULL): array {
    $request = $this->requestStack->getMainRequest();
    if (!$request instanceof Request) {
      return $this->build($renderer);
    }
    $maps = $this->maps[$request] ?? [];
    // Plugin IDs are never empty, so '' cannot collide with a renderer.
    $map = $maps[$renderer ?? ''] ??= $this->build($renderer);
    $this->maps[$request] = $maps;
    return $map;
  }

  /**
   * Builds, or loads from cache, the map that get() returns.
   *
   * Cached per active theme (the page map is) and renderer, with the tags of
   * getCacheableMetadata(). The alter hook must not vary by request. A rebuild
   * of all caches covers a changed set of hook implementations. An empty map
   * (maintenance mode, no build yet) is not cached: nothing would invalidate
   * it when the site comes back.
   *
   * @param string|null $renderer
   *   The IslandRenderer plugin ID the map is for; NULL for every renderer.
   *
   * @return array{imports: array<string,string>, scopes: array<string,array<string,string>>, integrity?: array<string,string>}
   *   The map, as URLs.
   */
  private function build(?string $renderer): array {
    $cid = 'sdc_islands:import_map:' . $this->themeManager->getActiveTheme()->getName() . ':' . ($renderer ?? '*');
    if ($cached = $this->cache->get($cid)) {
      /** @var array{imports: array<string, string>, scopes: array<string, array<string, string>>} $data */
      $data = $cached->data;
      return $data;
    }
    $page = $this->importMapResolver->getBrowserImportMap();
    $map = ['imports' => $page['imports'] ?? [], 'scopes' => $page['scopes'] ?? []];
    $this->moduleHandler->alter('sdc_islands_import_map', $map, $renderer);
    // Implementations may leave anything behind; keep string entries only.
    $map = AttachedImportMapProcessor::normalize(\is_array($map) ? $map : []);
    $integrity = array_filter($page['integrity'] ?? [], \is_string(...));
    if ($integrity !== []) {
      $map['integrity'] = $integrity;
    }
    if ($map['imports'] !== [] || $map['scopes'] !== []) {
      $this->cache->set($cid, $map, CacheBackendInterface::CACHE_PERMANENT, $this->getCacheableMetadata()->getCacheTags());
    }
    return $map;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\importmap_polyfill;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Aggregates the import maps of all known libraries into the one page map.
 *
 * Mirrors \Drupal\Core\Asset\ImportMapBuilder from core MR !16912:
 * - Every library of core, the enabled modules (sorted by machine name) and
 *   the active theme chain (root base theme first, active theme last)
 *   contributes, not only the attached ones: a page has one import map, and
 *   module scripts arriving later (Ajax, BigPipe, htmx) resolve against it.
 * - The first definition of a module specifier wins. A conflicting one is
 *   passed to hook_importmap_alter() and logged unless the hook resolves it.
 *   Entries that differ only in their library version do not conflict.
 * - The result is cached under the 'library_info' tag, so the alter hook must
 *   be static, like hook_library_info_alter().
 *
 * Deviations from the MR:
 * - The 'importmap' key of a library is processed here, because core 11.x
 *   keeps it raw. A theme's libraries-override cannot change it.
 * - No per-instance memoization: under FrankenPHP's worker mode the service
 *   outlives the request, and the active theme or the library information can
 *   differ on the next one. The memory-backed cache.asset_chain makes repeated
 *   calls cheap.
 *
 * @phpstan-type ImportMapEntry array{data: string, external: bool, version: int|string, cache: bool, integrity?: string}
 * @phpstan-type ImportMapSections array{imports: array<string, ImportMapEntry>, scopes: array<string, array<string, ImportMapEntry>>, integrity: array<string, ImportMapEntry>}
 * @phpstan-type ImportMapProvenance array{imports: array<string, string>, scopes: array<string, array<string, string>>, integrity: array<string, string>}
 * @phpstan-type ImportMapBuild array{map: ImportMapSections, provenance: ImportMapProvenance}
 */
final class ImportMapBuilder {

  public function __construct(
    private readonly LibraryDiscoveryInterface $libraryDiscovery,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ThemeManagerInterface $themeManager,
    private readonly StateInterface $state,
    private readonly CacheBackendInterface $cache,
    private readonly LoggerInterface $logger,
    private readonly LibraryImportMapProcessor $processor,
    private readonly ExtensionPathResolver $extensionPathResolver,
  ) {}

  /**
   * Returns the aggregated import map for the active theme.
   *
   * @return array
   *   The keys 'imports', 'scopes' and 'integrity', as documented on
   *   hook_importmap_alter().
   *
   * @phpstan-return ImportMapSections
   */
  public function getImportMap(): array {
    return $this->build()['map'];
  }

  /**
   * Returns the library that provided each entry of the import map.
   *
   * @return array
   *   Keyed like the map ('imports' by specifier, 'scopes' by scope and
   *   specifier, 'integrity' by path), with names like 'module/library'.
   *
   * @phpstan-return ImportMapProvenance
   */
  public function getProvenance(): array {
    return $this->build()['provenance'];
  }

  /**
   * Builds, or loads from cache, the aggregated map and its provenance.
   *
   * @phpstan-return ImportMapBuild
   */
  private function build(): array {
    $empty = ['imports' => [], 'scopes' => [], 'integrity' => []];
    // Building invokes hook_library_info_alter() and hook_importmap_alter()
    // for every extension; implementations may assume an installed site.
    if (\defined('MAINTENANCE_MODE') || $this->state->get('system.maintenance_mode')) {
      return ['map' => $empty, 'provenance' => $empty];
    }
    $active_theme = $this->themeManager->getActiveTheme();
    $extensions = $this->getExtensions();
    // The extension list is part of the key, so installing or uninstalling an
    // extension is picked up even without a 'library_info' invalidation.
    $cid = 'importmap_polyfill:' . $active_theme->getName() . ':' . Crypt::hashBase64(implode(',', array_keys($extensions)));
    if ($cached = $this->cache->get($cid)) {
      /** @phpstan-var ImportMapBuild $data */
      $data = $cached->data;
      return $data;
    }

    $map = $empty;
    $provenance = $empty;
    $conflicts = $empty;
    foreach ($extensions as $extension => $type) {
      $path = $type === 'core' ? 'core' : $this->extensionPathResolver->getPath($type, $extension);
      foreach ($this->libraryDiscovery->getLibrariesByExtension($extension) as $name => $definition) {
        if (!\is_array($definition) || empty($definition['importmap']) || !\is_array($definition['importmap'])) {
          continue;
        }
        $version = $definition['version'] ?? -1;
        $version = \is_int($version) ? $version : (\is_scalar($version) ? (string) $version : -1);
        $importmap = $this->processor->processImportMapDefinition(
          $definition['importmap'],
          (string) $name,
          $extension,
          $path,
          $version
        );
        $this->merge($map, $provenance, $conflicts, $importmap, "$extension/$name");
      }
    }
    $this->moduleHandler->alter('importmap', $map, $conflicts);
    $this->themeManager->alter('importmap', $map, $conflicts);
    /** @phpstan-var ImportMapSections $map */
    /** @phpstan-var array<string, array<array-key, mixed>> $conflicts */
    $this->logConflicts($conflicts, $provenance);

    $result = ['map' => $map, 'provenance' => $provenance];
    $this->cache->set($cid, $result, CacheBackendInterface::CACHE_PERMANENT, ['library_info']);
    return $result;
  }

  /**
   * Returns the contributing extensions in merge order.
   *
   * @return array<string, string>
   *   Extension types ('core', 'module', 'theme'), keyed by machine name.
   */
  private function getExtensions(): array {
    $modules = array_map('strval', array_keys($this->moduleHandler->getModuleList()));
    sort($modules);
    // getBaseThemeExtensions() starts with the direct parent; the most distant
    // ancestor comes first, the active theme last.
    $active_theme = $this->themeManager->getActiveTheme();
    $themes = array_map('strval', array_reverse(array_keys($active_theme->getBaseThemeExtensions())));
    $themes[] = $active_theme->getName();
    return ['core' => 'core']
      + array_fill_keys($modules, 'module')
      + array_fill_keys($themes, 'theme');
  }

  /**
   * Merges the processed import map of one library, first definition wins.
   *
   * @phpstan-param ImportMapSections $map
   * @phpstan-param ImportMapProvenance $provenance
   * @phpstan-param array{imports: array<string, array<string, ImportMapEntry>>, scopes: array<string, array<string, array<string, ImportMapEntry>>>, integrity: array<string, array<string, ImportMapEntry>>} $conflicts
   * @phpstan-param ImportMapSections $library_map
   */
  private function merge(array &$map, array &$provenance, array &$conflicts, array $library_map, string $library): void {
    foreach ($library_map['imports'] as $key => $value) {
      $this->mergeEntry($map['imports'], $provenance['imports'], $conflicts['imports'], (string) $key, $value, $library);
    }
    foreach ($library_map['scopes'] as $scope => $entries) {
      $map['scopes'][$scope] ??= [];
      $provenance['scopes'][$scope] ??= [];
      $conflicts['scopes'][$scope] ??= [];
      foreach ($entries as $key => $value) {
        $this->mergeEntry(
          $map['scopes'][$scope],
          $provenance['scopes'][$scope],
          $conflicts['scopes'][$scope],
          (string) $key,
          $value,
          $library
        );
      }
    }
    foreach ($library_map['integrity'] as $key => $value) {
      $this->mergeEntry($map['integrity'], $provenance['integrity'], $conflicts['integrity'], (string) $key, $value, $library);
    }
  }

  /**
   * Merges one entry; records a conflict when the key maps elsewhere.
   *
   * @phpstan-param array<string, ImportMapEntry> $entries
   * @phpstan-param array<string, string> $provenance
   * @phpstan-param array<string, array<string, ImportMapEntry>> $conflicts
   * @phpstan-param ImportMapEntry $value
   */
  private function mergeEntry(
    array &$entries,
    array &$provenance,
    array &$conflicts,
    string $key,
    array $value,
    string $library,
  ): void {
    if (!\array_key_exists($key, $entries)) {
      $entries[$key] = $value;
      $provenance[$key] = $library;
      return;
    }
    // The version only changes the query string, not the module.
    $existing = $entries[$key];
    if (array_diff_key($existing, ['version' => TRUE]) === array_diff_key($value, ['version' => TRUE])) {
      return;
    }
    $conflicts[$key] ??= [$provenance[$key] => $existing];
    $conflicts[$key][$library] = $value;
  }

  /**
   * Logs the conflicts that hook_importmap_alter() left unresolved.
   *
   * @phpstan-param array<string, array<array-key, mixed>> $conflicts
   * @phpstan-param ImportMapProvenance $provenance
   */
  private function logConflicts(array $conflicts, array $provenance): void {
    foreach (['imports', 'integrity'] as $section) {
      foreach ($conflicts[$section] ?? [] as $key => $definitions) {
        $this->logConflict((string) $key, "'$section'", $definitions, $provenance[$section][$key] ?? NULL);
      }
    }
    foreach ($conflicts['scopes'] ?? [] as $scope => $by_key) {
      foreach (\is_array($by_key) ? $by_key : [] as $key => $definitions) {
        $this->logConflict((string) $key, "scope '$scope'", $definitions, $provenance['scopes'][(string) $scope][$key] ?? NULL);
      }
    }
  }

  /**
   * Logs one conflict per definition that the merge dropped.
   */
  private function logConflict(string $key, string $section, mixed $definitions, ?string $winner): void {
    if (!\is_array($definitions) || $winner === NULL) {
      $this->logger->error(
        'Import map conflict for @key in the @section section, reported by hook_importmap_alter() '
        . 'without a matching library definition.',
        [
          '@key' => $key,
          '@section' => $section,
        ]
      );
      return;
    }
    foreach (array_keys($definitions) as $library) {
      if ($library !== $winner) {
        $this->logger->error(
          'Import map conflict: @key in the @section section is defined by both @winner and @library '
          . 'with different values; the value from @winner is used. Remove one definition, or resolve '
          . 'the conflict in hook_importmap_alter().',
          [
            '@key' => $key,
            '@section' => $section,
            '@winner' => $winner,
            '@library' => $library,
          ]
        );
      }
    }
  }

}

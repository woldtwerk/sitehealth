<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\asset_pipeline\Asset\AssetUrlResolver;

/**
 * Import map hooks: points this module's entries at compiled modules.
 */
final class ImportMapHooks {

  public function __construct(
    private readonly AssetUrlResolver $assetUrlResolver,
    private readonly ModuleExtensionList $moduleExtensionList,
  ) {}

  /**
   * Maps "@sdc-islands/directives" to the compiled js/directives.ts.
   *
   * The library sdc_islands/directives declares the entry with its source,
   * so attaching the library preloads it; the browser needs the compiled
   * module instead. A bare specifier keeps the sources of renderer modules
   * independent of where this module lives. The entry becomes 'external' so
   * that it is used without a query string: the compiled URL is content
   * hashed already. The map is cached under 'library_info', which a new asset
   * build invalidates. Without a build the entry is dropped.
   *
   * @param array{imports: array<string, array{data: string, external: bool}>} $import_map
   *   The aggregated import map, by reference.
   */
  #[Hook('importmap_alter')]
  public function importmapAlter(array &$import_map): void {
    $source = $this->moduleExtensionList->getPath('sdc_islands') . '/js/directives.ts';
    $entry = $import_map['imports']['@sdc-islands/directives'] ?? NULL;
    if ($entry === NULL || $entry['external'] || $entry['data'] !== $source) {
      return;
    }
    $url = $this->assetUrlResolver->url($source);
    if ($url === NULL) {
      unset($import_map['imports']['@sdc-islands/directives']);
      return;
    }
    $import_map['imports']['@sdc-islands/directives']['data'] = $url;
    $import_map['imports']['@sdc-islands/directives']['external'] = TRUE;
  }

}

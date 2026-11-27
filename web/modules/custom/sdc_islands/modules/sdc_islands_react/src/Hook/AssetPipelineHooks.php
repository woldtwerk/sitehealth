<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_react\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Adds the Astro renderer client of React islands to the asset build.
 */
final class AssetPipelineHooks {

  public function __construct(
    private readonly ModuleExtensionList $moduleExtensionList,
  ) {}

  /**
   * Adds js/client.react.tsx, the islands' renderer-url.
   *
   * @param list<string> $entries
   *   The build entries.
   */
  #[Hook('asset_pipeline_entries_alter')]
  public function assetPipelineEntriesAlter(array &$entries): void {
    $entries[] = $this->moduleExtensionList->getPath('sdc_islands_react') . '/js/client.react.tsx';
  }

}

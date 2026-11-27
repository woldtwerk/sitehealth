<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Hook;

use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Keeps the minifier selections valid when their provider goes away.
 */
final class MinifierHooks {

  public function __construct(
    private readonly MinifierPluginManager $minifiers,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Resets a selection to the default when its plugin was uninstalled.
   *
   * The plugin definition is gone at this point, so its provider cannot be
   * read; a configured ID without a definition is the signal instead.
   *
   * @param list<string> $modules
   *   The uninstalled modules.
   */
  #[Hook('modules_uninstalled')]
  public function modulesUninstalled(array $modules): void {
    $this->minifiers->clearCachedDefinitions();
    $config = $this->configFactory->getEditable('asset_pipeline.settings');
    $changed = FALSE;
    foreach (MinifierPluginManager::ASSET_TYPES as $type) {
      if (!$this->minifiers->hasDefinition($this->minifiers->getConfiguredPluginId($type))) {
        $config->set('minifier.' . $type, MinifierPluginManager::DEFAULT);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $config->save();
    }
  }

}

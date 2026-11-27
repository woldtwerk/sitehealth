<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Hook;

use Drupal\asset_pipeline\Transpiler\TranspilerPluginManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Keeps the transpiler selection valid when its provider goes away.
 */
final class TranspilerHooks {

  public function __construct(
    private readonly TranspilerPluginManager $transpilers,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Resets the selection to the default when its plugin was uninstalled.
   *
   * The plugin definition is gone at this point, so its provider cannot be
   * read; a configured ID without a definition is the signal instead.
   *
   * @param list<string> $modules
   *   The uninstalled modules.
   */
  #[Hook('modules_uninstalled')]
  public function modulesUninstalled(array $modules): void {
    $this->transpilers->clearCachedDefinitions();
    $configured = $this->transpilers->getConfiguredPluginId();
    if (!$this->transpilers->hasDefinition($configured)) {
      $this->configFactory->getEditable('asset_pipeline.settings')
        ->set('transpiler', TranspilerPluginManager::DEFAULT)
        ->save();
    }
  }

}

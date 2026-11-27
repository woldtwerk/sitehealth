<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\sdc_islands\ImportMap\IslandModules;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimePluginManager;
use Drupal\sdc_islands\SsrTransport\SsrTransportPluginManager;

/**
 * Server-side rendering hooks.
 */
final class SsrHooks {

  public function __construct(
    private readonly SsrTransportPluginManager $transports,
    private readonly SsrRuntimePluginManager $runtimes,
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Resets the transport and runtime to the defaults when theirs went away.
   *
   * The plugin definition is gone at this point, so its provider cannot be
   * read; a configured ID without a definition is the signal instead.
   *
   * @param list<string> $modules
   *   The uninstalled modules.
   */
  #[Hook('modules_uninstalled')]
  public function modulesUninstalled(array $modules): void {
    $this->transports->clearCachedDefinitions();
    $this->runtimes->clearCachedDefinitions();
    $config = $this->configFactory->getEditable('sdc_islands.ssr');
    $changed = FALSE;
    if (!$this->transports->hasDefinition($this->transports->getConfiguredPluginId())) {
      $config->set('transport', SsrTransportPluginManager::DEFAULT);
      $changed = TRUE;
    }
    if (!$this->runtimes->hasDefinition($this->runtimes->getConfiguredPluginId())) {
      $config->set('runtime', SsrRuntimePluginManager::DEFAULT);
      $changed = TRUE;
    }
    if ($changed) {
      $config->save();
    }
  }

  /**
   * Wraps the island pre_render of #type astro_island with SSR.
   *
   * IslandModules comes last, so it sees the island as it reaches the page.
   * The element comes from Canvas; without it there is nothing to wrap.
   *
   * @param array<string, array<string, mixed>> $info
   *   The element info, keyed by element type.
   */
  #[Hook('element_info_alter')]
  public function elementInfoAlter(array &$info): void {
    if (isset($info['astro_island']['#pre_render']) && \is_array($info['astro_island']['#pre_render'])) {
      array_unshift($info['astro_island']['#pre_render'], 'sdc_islands.island_ssr:preRender');
      $info['astro_island']['#pre_render'][] = 'sdc_islands.island_ssr:postRender';
      $info['astro_island']['#pre_render'][] = [IslandModules::class, 'preRender'];
    }
  }

}

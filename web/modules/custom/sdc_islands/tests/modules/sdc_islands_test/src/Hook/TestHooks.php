<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hooks of the test module.
 */
final class TestHooks {

  /**
   * Lists the lighter "test" renderer last, whatever the order on disk.
   *
   * The manager must sort by weight; without sorting, the heavier test_tsx
   * would win for a component with both source files.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The renderer definitions, keyed by plugin ID.
   */
  #[Hook('sdc_islands_island_renderer_info_alter')]
  public function islandRendererInfoAlter(array &$definitions): void {
    if (isset($definitions['test'])) {
      $test = $definitions['test'];
      unset($definitions['test']);
      $definitions['test'] = $test;
    }
  }

}

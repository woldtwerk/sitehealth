<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_import_map_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Adds an entry per "renderer" to the island import map.
 */
final class ImportMapTestHooks {

  /**
   * The state key of the number of alter calls.
   */
  public const CALLS = 'sdc_islands_import_map_test.calls';

  public function __construct(
    private readonly StateInterface $state,
  ) {}

  /**
   * Adds the entries of renderer "one" and "two", the way a renderer module does.
   *
   * @param array{imports: array<string, string>, scopes: array<string, array<string, string>>} $import_map
   *   The map, by reference.
   * @param string|null $renderer
   *   The renderer the map is for, NULL for every renderer.
   */
  #[Hook('sdc_islands_import_map_alter')]
  public function importMapAlter(array &$import_map, ?string $renderer): void {
    $this->state->set(self::CALLS, (int) $this->state->get(self::CALLS, 0) + 1);
    foreach (['one', 'two'] as $name) {
      if ($renderer === NULL || $renderer === $name) {
        $import_map['imports']['framework-' . $name] = '/test/' . $name . '.js';
      }
    }
  }

}

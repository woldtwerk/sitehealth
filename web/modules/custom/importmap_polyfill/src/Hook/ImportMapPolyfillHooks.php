<?php

declare(strict_types=1);

namespace Drupal\importmap_polyfill\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\importmap_polyfill\ImportMapResolver;

/**
 * Lets core 11.x accept libraries that only declare an import map.
 */
final class ImportMapPolyfillHooks {

  /**
   * Gives importmap-only libraries an empty dependency list.
   *
   * Core 11.x throws IncompleteLibraryDefinitionException for a library
   * without js, css, drupalSettings or dependencies; MR !16912 adds
   * 'importmap' to that check. The alter hook runs before the check. Last, so
   * libraries that other alter hooks add are covered too.
   *
   * @param array<string, array<string, mixed>> $libraries
   *   The library definitions of one extension, by reference.
   */
  #[Hook('library_info_alter', order: Order::Last)]
  public function libraryInfoAlter(array &$libraries): void {
    if (ImportMapResolver::coreProvidesImportMap()) {
      return;
    }
    foreach ($libraries as &$library) {
      if (isset($library['importmap'])) {
        $library['dependencies'] ??= [];
      }
    }
  }

}

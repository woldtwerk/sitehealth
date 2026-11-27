<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Transpiler;

/**
 * The output format of a transform.
 *
 * Esm converts to an ES module. Preserve keeps the input's format: esbuild's
 * default, so a classic script stays a classic script. Transpilers that always
 * emit modules ignore it.
 */
enum Format: string {

  case Esm = 'esm';
  case Preserve = 'preserve';

}

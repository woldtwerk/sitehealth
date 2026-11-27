<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_react\Plugin\SourceCompiler;

use Drupal\asset_pipeline\Attribute\SourceCompiler;
use Drupal\asset_pipeline\SourceCompiler\NodeSourceCompilerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds *.react.tsx and *.react.jsx files with React bundled in.
 *
 * Only the suffix marks a React source: jsxImportSource "react" already means
 * Preact through Canvas' import map.
 */
#[SourceCompiler(
  id: 'react',
  label: new TranslatableMarkup('React'),
  suffixes: ['.react.tsx', '.react.jsx'],
  transform: 'build/transform.mjs',
)]
final class ReactCompiler extends NodeSourceCompilerBase {}

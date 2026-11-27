<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline_test_compiler\Plugin\SourceCompiler;

use Drupal\asset_pipeline\Attribute\SourceCompiler;
use Drupal\asset_pipeline\SourceCompiler\NodeSourceCompilerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds *.testc.tsx files with a transform module that needs only esbuild.
 */
#[SourceCompiler(
  id: 'test_compiler',
  label: new TranslatableMarkup('Test compiler'),
  suffixes: ['.testc.tsx'],
  jsx_import_sources: ['asset-pipeline-test-jsx'],
  transform: 'build/transform.mjs',
)]
final class TestCompiler extends NodeSourceCompilerBase {}

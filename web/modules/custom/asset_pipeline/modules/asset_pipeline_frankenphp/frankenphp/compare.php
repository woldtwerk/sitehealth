<?php

/**
 * @file
 * Compares the sdc_islands_esbuild extension with the esbuild binary.
 *
 * Run through the custom FrankenPHP so the extension is loaded:
 * @code
 * ddev exec frankenphp php-cli vendor/bin/drush.php php:script \
 *   web/modules/custom/asset_pipeline/modules/asset_pipeline_frankenphp/frankenphp/compare.php
 * @endcode
 *
 * Every build entry is compiled both ways (plain and minified),
 * and so is every classic script in core/misc (minified, format preserved)
 * and every stylesheet of core's modules and themes and of Mercury
 * (minified); the outputs must be byte-identical, so content hashes do not
 * depend on which path compiled a file.
 */

declare(strict_types=1);

use Drupal\asset_pipeline\Esbuild\BinaryEsbuild;
use Drupal\asset_pipeline\Esbuild\EsbuildException;
use Drupal\asset_pipeline\Plugin\Minifier\EsbuildMinifier;
use Drupal\asset_pipeline_frankenphp\Esbuild\InProcessEsbuild;
use Drupal\Core\Site\Settings;

$options_factory = \Drupal::service('asset_pipeline.options_factory');
$in_process = \Drupal::service('asset_pipeline.esbuild');
$binary = new BinaryEsbuild(\Drupal::root(), Settings::getInstance(), $options_factory);
// The esbuild Minifier plugin's options, so this compares what aggregation
// runs.
$minifier = \Drupal::service('plugin.manager.asset_pipeline.minifier')->createMinifier('esbuild');
if (!$minifier instanceof EsbuildMinifier) {
  echo 'The esbuild minifier plugin is missing.' . PHP_EOL;
  exit(1);
}

$active = $in_process instanceof InProcessEsbuild && $in_process->isActive();
echo 'In-process available: ' . ($active ? 'yes' : 'no') . PHP_EOL;
if (!$active) {
  exit(1);
}

$collector = \Drupal::service('asset_pipeline.entry_collector');
$files = array_map($collector->absolute(...), $collector->collect());

$identical = 0;
$different = [];
foreach ([FALSE, TRUE] as $minify) {
  foreach ($files as $file) {
    // The compiler's own options, so this compares what the site runs.
    $options = $options_factory->transformOptions($file, $minify);
    $source = (string) file_get_contents($file);
    $in_process->transform($source, $options) === $binary->transform($source, $options)
      ? $identical++
      : $different[] = basename($file) . ($minify ? ' (minified)' : '');
  }
}
printf("Identical: %d of %d%s\n", $identical, 2 * count($files), $different ? '; different: ' . implode(', ', $different) : '');

// Classic scripts, as core's JS aggregation would minify them.
$scripts = glob(DRUPAL_ROOT . '/core/misc/*.js') ?: [];
$identical = 0;
$different = [];
foreach ($scripts as $file) {
  $options = $minifier->transformOptions('js', substr($file, strlen(DRUPAL_ROOT) + 1));
  $source = (string) file_get_contents($file);
  $in_process->transform($source, $options) === $binary->transform($source, $options)
    ? $identical++
    : $different[] = basename($file);
}
printf(
  "Classic scripts identical: %d of %d%s\n",
  $identical,
  count($scripts),
  $different ? '; different: ' . implode(', ', $different) : ''
);

// Stylesheets, as core's CSS aggregation would minify them.
$stylesheets = glob(DRUPAL_ROOT . '/{core/misc/,core/modules/*/css/{,*/},core/themes/*/css/'
  . '{,*/,*/*/,*/*/*/},themes/contrib/mercury/{src,build,components/*}/}*.css', GLOB_BRACE) ?: [];
$identical = 0;
$different = [];
foreach ($stylesheets as $file) {
  $options = $minifier->transformOptions('css', substr($file, strlen(DRUPAL_ROOT) + 1));
  $source = (string) file_get_contents($file);
  $in_process->transform($source, $options) === $binary->transform($source, $options)
    ? $identical++
    : $different[] = substr($file, strlen(DRUPAL_ROOT) + 1);
}
printf(
  "Stylesheets identical: %d of %d%s\n",
  $identical,
  count($stylesheets),
  $different ? '; different: ' . implode(', ', $different) : ''
);

// Rough per-file cost of both paths.
$counter = $files[0];
$source = (string) file_get_contents($counter);
$options = $options_factory->transformOptions($counter, FALSE);
foreach (['In-process' => $in_process, 'Binary' => $binary] as $label => $esbuild) {
  $start = hrtime(TRUE);
  for ($i = 0; $i < 50; $i++) {
    $esbuild->transform($source, $options);
  }
  printf("%-17s %.2f ms per file\n", $label, (hrtime(TRUE) - $start) / 50 / 1e6);
}

// Errors are reported, not swallowed.
try {
  $in_process->transform('const = ;', $options);
  echo "Syntax error: NOT reported\n";
}
catch (EsbuildException $e) {
  echo 'Syntax error reported: ' . strtok($e->getMessage(), "\n") . PHP_EOL;
}

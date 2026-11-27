<?php

/**
 * @file
 * Hooks of the asset pipeline.
 */

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alter the entry points of the asset build.
 *
 * The build bundles every .ts/.tsx/.jsx/.mts JS asset (and every source of a
 * SourceCompiler plugin, e.g. .vue) of the libraries of core, the installed
 * modules and the installed themes. Add sources here that
 * are compiled but not library assets: component modules, modules referenced
 * only from an import map, fixtures.
 *
 * Runs only during a build (drush asset-pipeline:build, or an on-demand
 * build), never at render time. Paths may be absolute or relative to the
 * Drupal root; files outside the root are skipped. Look up the compiled URL
 * of an entry with asset_pipeline.asset_url_resolver.
 *
 * @param list<string> $entries
 *   The entry paths collected so far.
 */
function hook_asset_pipeline_entries_alter(array &$entries): void {
  $path = \Drupal::service('extension.list.module')->getPath('my_module');
  $entries[] = $path . '/js/standalone.ts';
}

/**
 * Act on a finished build after it became the current one.
 *
 * Runs at the end of every build (drush asset-pipeline:build, or an on-demand
 * build), also when the build is unchanged. The build is in place already: an
 * exception is logged, never reported as a failed build. Use
 * Manifest::sources() for the source files of one entry and the keys of
 * Manifest::$inputs for every file the build read.
 *
 * @param \Drupal\asset_pipeline\Manifest\Manifest $manifest
 *   The new current manifest.
 */
function hook_asset_pipeline_build(\Drupal\asset_pipeline\Manifest\Manifest $manifest): void {
  // E.g. register the strings of the compiled sources somewhere.
  foreach (array_keys($manifest->inputs) as $path) {
    \Drupal::logger('my_module')->debug('Built from @path', ['@path' => $path]);
  }
}

/**
 * Alter the definitions of Transpiler plugins.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_asset_pipeline_transpiler_info_alter(array &$definitions): void {
  $definitions['esbuild']['description'] = t('The default bundler.');
}

/**
 * Alter the definitions of SourceCompiler plugins.
 *
 * Runs after the manager resolved "transform" relative to the Drupal root.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_asset_pipeline_source_compiler_info_alter(array &$definitions): void {
  // Also build .tsx files whose tsconfig names "my-jsx" with the Solid
  // compiler.
  $definitions['solid']['jsx_import_sources'][] = 'my-jsx';
}

/**
 * Alter the definitions of Minifier plugins.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_asset_pipeline_minifier_info_alter(array &$definitions): void {
  // Offer esbuild for JavaScript only.
  $definitions['esbuild']['asset_types'] = ['js'];
}

/**
 * Alter the definitions of CssPreprocessor plugins.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_asset_pipeline_css_preprocessor_info_alter(array &$definitions): void {
  $definitions['tailwind']['weight'] = -10;
}

/**
 * @} End of "addtogroup hooks".
 */

<?php

/**
 * @file
 * Post update functions for the Asset pipeline module.
 */

use Drupal\asset_pipeline\Manifest\ManifestStorage;

/**
 * Moves the build directory to the assets:// stream wrapper.
 *
 * Builds, stylesheets and vendored packages now live in
 * assets://asset-pipeline, which follows core's file_assets_path setting.
 * Nothing is moved: pages rendered before the switch still point at
 * public://asset-pipeline, so that directory keeps serving their files until
 * it is removed manually (see "Upgrading from earlier layouts" in the README).
 */
function asset_pipeline_post_update_assets_directory(): ?string {
  $file_system = \Drupal::service('file_system');
  // Compare real paths, never URIs: with the default file_assets_path both
  // schemes resolve to the same directory, so there is nothing to rebuild.
  if ($file_system->realpath('public://asset-pipeline') === $file_system->realpath('assets://asset-pipeline')) {
    return NULL;
  }
  \Drupal::service('cache_tags.invalidator')->invalidateTags([
    ManifestStorage::CACHE_TAG,
    'library_info',
  ]);
  return (string) t('Asset pipeline builds moved to assets://asset-pipeline. Run "drush asset-pipeline:build" to build them there. The old public://asset-pipeline directory is no longer read and can be deleted once its files are no longer requested.');
}

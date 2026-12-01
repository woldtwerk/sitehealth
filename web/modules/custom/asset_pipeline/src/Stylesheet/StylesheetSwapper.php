<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Stylesheet;

use Drupal\asset_pipeline\Build\Builder;
use Drupal\asset_pipeline\Build\CurrentBuild;
use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorPluginManager;
use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Psr\Log\LoggerInterface;

/**
 * Swaps sources of build-time CSS preprocessors for their compiled files.
 *
 * Runs in hook_css_alter(), whose result core caches under library_info; the
 * Builder invalidates that tag when a compiled stylesheet changes.
 */
final class StylesheetSwapper {

  public function __construct(
    private readonly CurrentBuild $currentBuild,
    private readonly Builder $builder,
    private readonly OptionsFactory $optionsFactory,
    private readonly CssPreprocessorPluginManager $cssPreprocessors,
    private readonly LoggerInterface $logger,
    private readonly string $appRoot,
  ) {}

  /**
   * Swaps sources of build-time CSS preprocessors for their compiled files.
   *
   * The manifest knows every library stylesheet the build checked, so this
   * reads no file for those. Others are read: without a build, for a
   * stylesheet the build did not see (added to a library since, or one that
   * is not in a library), and in dev mode, where a new source triggers a
   * rebuild. A source without a compiled file is left out of the page and
   * logged: it must never reach the browser uncompiled.
   *
   * @param array<string, array<string, mixed>> $css
   *   The CSS assets of hook_css_alter().
   */
  public function swap(array &$css): void {
    if (!$this->cssPreprocessors->hasBuildAwarePreprocessors()) {
      return;
    }
    $manifest = $this->currentBuild->manifest();
    $dev = $this->optionsFactory->devMode();
    foreach ($css as $key => $asset) {
      if (($asset['type'] ?? NULL) !== 'file' || !\is_string($asset['data'] ?? NULL)) {
        continue;
      }
      $source = $this->source($asset['data']);
      if ($manifest === NULL || !$manifest->hasStylesheet($source)) {
        $checked = $manifest !== NULL && !$dev && \in_array($source, $manifest->stylesheetCandidates, TRUE);
        if ($checked || !$this->isSource($asset)) {
          continue;
        }
        if ($manifest !== NULL && $dev) {
          $manifest = $this->builder->buildUnderLock(\sprintf('dev mode: %s is a new stylesheet source', $source)) ?? $manifest;
        }
      }
      $file = $manifest?->stylesheet($source);
      if ($manifest !== NULL && $file !== NULL && !is_file(ManifestStorage::storeUri($file))) {
        $manifest = $this->builder->buildUnderLock(\sprintf('the compiled stylesheet of %s is missing', $source)) ?? $manifest;
        $file = $manifest->stylesheet($source);
      }
      if ($file === NULL) {
        $this->logger->error(
          '@source has no compiled stylesheet in the asset build; it is left out of the page. '
          . 'See the status report and run "drush asset-pipeline:build".',
          ['@source' => $source]
        );
        unset($css[$key]);
        continue;
      }
      $css[$key]['data'] = ManifestStorage::storeUri($file);
    }
  }

  /**
   * Whether a build-time CSS preprocessor applies to an asset.
   *
   * Reads the file; see swap() for when this runs.
   *
   * @param array<string, mixed> $asset
   *   The CSS asset.
   */
  private function isSource(array $asset): bool {
    foreach ($this->cssPreprocessors->getBuildAwarePreprocessors() as $preprocessor) {
      if ($preprocessor->applies($asset)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The manifest key of a stylesheet path: relative to the Drupal root.
   *
   * Resolved through the file system like the build's candidates, so
   * "./themes/x.css" and "core/../themes/x.css" match "themes/x.css".
   *
   * @param string $path
   *   The asset's data: relative to the Drupal root, or a stream wrapper URI.
   */
  private function source(string $path): string {
    $real = realpath($this->appRoot . '/' . ltrim($path, '/'));
    return $real !== FALSE && str_starts_with($real, $this->appRoot . '/')
      ? substr($real, \strlen($this->appRoot) + 1)
      : Manifest::entryKey($path, $this->appRoot);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Optimizer;

use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Asset\AssetOptimizerInterface;
use Psr\Log\LoggerInterface;

/**
 * Minifies aggregated JavaScript with the minifier the asset's marker names.
 *
 * Decorates asset.js.optimizer. Unlike CSS, core's optimizer does nothing a
 * minifier needs (its work is the Peast minification itself), so marked
 * assets are read and minified here instead of after core. Unmarked assets,
 * non-file or non-preprocessed ones (core throws for those), files with a BOM
 * or a charset attribute (core converts them to UTF-8) and failed
 * minifications go to core.
 */
final class JsOptimizer implements AssetOptimizerInterface {

  public function __construct(
    private readonly AssetOptimizerInterface $inner,
    private readonly MinifierPluginManager $minifiers,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $js_asset
   *   The JS asset.
   */
  public function optimize(array $js_asset) {
    $minifier = $this->minifiers->fromMarker($js_asset[MinifierPluginManager::MARKER] ?? NULL, 'js');
    $path = $js_asset['data'] ?? NULL;
    if ($minifier === NULL || ($js_asset['type'] ?? NULL) !== 'file' || empty($js_asset['preprocess']) || !\is_string($path)) {
      return $this->inner->optimize($js_asset);
    }
    $data = @file_get_contents($path);
    $attributes = \is_array($js_asset['attributes'] ?? NULL) ? $js_asset['attributes'] : [];
    if ($data === FALSE || Unicode::encodingFromBOM($data) || isset($attributes['charset'])) {
      return $this->inner->optimize($js_asset);
    }
    try {
      return $minifier->minify($data, 'js', $path);
    }
    catch (\RuntimeException $e) {
      // The aggregate must still contain the file.
      $this->logger->warning('@minifier could not minify @file, falling back to Drupal core: @message', [
        '@minifier' => $minifier->getPluginId(),
        '@file' => $path,
        '@message' => $e->getMessage(),
      ]);
      return $this->inner->optimize($js_asset);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function clean($contents) {
    return $this->inner->clean($contents);
  }

}

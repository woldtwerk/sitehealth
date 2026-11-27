<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Optimizer;

use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\Core\Asset\AssetCollectionGroupOptimizerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs the selected minifier once per aggregated CSS group.
 *
 * Decorates asset.css.collection_optimizer, the only place that sees the
 * whole aggregate: core's CssCollectionOptimizerLazy::optimizeGroup() calls
 * the per-file optimizer (decorated by CssOptimizer) for every item, so a
 * minifier there runs once per file. Native minifiers spawn a process per
 * call, so this class reduces that to one call per aggregate.
 *
 * The minifier is read from the markers of the group's assets, not from the
 * current configuration: the asset list that carries them may have been
 * cached before a configuration change. An asset without a marker is never
 * minified; if any preprocessed file has no marker, or the markers name
 * different plugins, the group keeps core's output. A failing minifier is
 * logged and skipped, so the aggregate always remains complete CSS.
 *
 * @see \Drupal\asset_pipeline\Optimizer\CssOptimizer
 * @see \Drupal\asset_pipeline\Minifier\MinifierPluginManager
 */
final class CssCollectionOptimizer implements AssetCollectionGroupOptimizerInterface {

  public function __construct(
    private readonly AssetCollectionGroupOptimizerInterface $inner,
    private readonly MinifierPluginManager $minifiers,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $assets
   *   The CSS asset collection.
   * @param array<string, mixed> $libraries
   *   The library names.
   *
   * @return array<mixed>
   *   The optimized asset collection.
   */
  public function optimize(array $assets, array $libraries) {
    return $this->inner->optimize($assets, $libraries);
  }

  /**
   * {@inheritdoc}
   *
   * @return void
   */
  public function deleteAll() {
    $this->inner->deleteAll();
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $group
   *   The asset group.
   */
  public function optimizeGroup(array $group): string {
    // Core's output: @import inlining, url() rewriting, license comments and
    // the aggregation-time preprocessors, applied per item.
    $data = $this->inner->optimizeGroup($group);
    $minifiers = [];
    $items = \is_array($group['items'] ?? NULL) ? $group['items'] : [];
    foreach ($items as $item) {
      if (!\is_array($item) || ($item['type'] ?? NULL) !== 'file' || empty($item['preprocess'])) {
        continue;
      }
      $minifier = $this->minifiers->fromMarker($item[MinifierPluginManager::MARKER] ?? NULL, 'css');
      if ($minifier === NULL) {
        return $data;
      }
      $minifiers[$minifier->getPluginId()] = $minifier;
    }
    if (\count($minifiers) !== 1) {
      return $data;
    }
    $minifier = reset($minifiers);
    try {
      $minified = $minifier->minify($data, 'css', 'aggregate.css');
    }
    catch (\RuntimeException $e) {
      // Core's output is still complete CSS.
      $this->logger->warning('@minifier could not minify the CSS aggregate, keeping Drupal core\'s minification: @message', [
        '@minifier' => $minifier->getPluginId(),
        '@message' => $e->getMessage(),
      ]);
      return $data;
    }
    return $this->keepLegalComments($data, $minified);
  }

  /**
   * Puts the legal comments of the aggregate back that the minifier removed.
   *
   * @param string $css
   *   Core's output.
   * @param string $minified
   *   The minified output.
   */
  private function keepLegalComments(string $css, string $minified): string {
    if (!preg_match_all('#/\*(?:!|\s*@license\b).*?\*/#s', $css, $matches)) {
      return $minified;
    }
    $missing = array_filter(array_unique($matches[0]), static fn(string $comment): bool => !str_contains($minified, $comment));
    return $missing === [] ? $minified : implode("\n", $missing) . "\n" . $minified;
  }

}

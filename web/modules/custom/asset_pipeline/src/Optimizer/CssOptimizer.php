<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Optimizer;

use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorPluginManager;
use Drupal\Core\Asset\AssetOptimizerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs CSS preprocessors after core's optimizer.
 *
 * Decorates asset.css.optimizer without extending core's class: core's
 * optimizer runs first and does what it always does (inline local @import
 * rules, rewrite relative url() paths, strip comments and whitespace). Its
 * output then goes through the aggregation-time preprocessors. A failing
 * preprocessor is logged and skipped, so the aggregate always contains the
 * file.
 *
 * The minifier runs in CssCollectionOptimizer once per aggregate, not here
 * once per file: this class returns core's output unchanged.
 *
 * Core's minification strips every comment, legal comments ("/*!" comments)
 * included; they are put back in front of the file, so license notices such
 * as Tailwind's survive aggregation.
 *
 * Build-time preprocessors (Tailwind) never reach this class with a source:
 * hook_css_alter() has already swapped it for the compiled file.
 */
final class CssOptimizer implements AssetOptimizerInterface {

  public function __construct(
    private readonly AssetOptimizerInterface $inner,
    private readonly CssPreprocessorPluginManager $preprocessors,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $css_asset
   *   The CSS asset.
   */
  public function optimize(array $css_asset) {
    $css = $this->inner->optimize($css_asset);
    // Core throws for non-file and non-preprocessed assets, so from here on
    // the asset is a preprocessed file.
    if (!\is_string($css)) {
      return $css;
    }
    $path = \is_string($css_asset['data'] ?? NULL) ? $css_asset['data'] : '';
    $css = $this->keepLegalComments($css, $path);
    foreach ($this->preprocessors->getAggregationPreprocessors() as $preprocessor) {
      if (!$preprocessor->applies($css_asset)) {
        continue;
      }
      try {
        $css = $preprocessor->process($css, $css_asset);
      }
      catch (\RuntimeException $e) {
        $this->logger->warning('The CSS preprocessor @preprocessor could not process @file, it is left unprocessed: @message', [
          '@preprocessor' => $preprocessor->getPluginId(),
          '@file' => $path,
          '@message' => $e->getMessage(),
        ]);
      }
    }
    return $css;
  }

  /**
   * Puts the legal comments of the file back that core's minification removed.
   *
   * @param string $css
   *   Core's output.
   * @param string $path
   *   The file.
   */
  private function keepLegalComments(string $css, string $path): string {
    $source = $path !== '' ? @file_get_contents($path) : FALSE;
    if ($source === FALSE || !str_contains($source, '/*!') || !preg_match_all('#/\*!.*?\*/#s', $source, $matches)) {
      return $css;
    }
    $missing = array_filter(array_unique($matches[0]), static fn(string $comment): bool => !str_contains($css, $comment));
    return $missing === [] ? $css : implode("\n", $missing) . "\n" . $css;
  }

  /**
   * {@inheritdoc}
   */
  public function clean($contents) {
    return $this->inner->clean($contents);
  }

}

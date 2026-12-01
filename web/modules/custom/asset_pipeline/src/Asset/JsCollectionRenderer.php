<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Asset;

use Drupal\asset_pipeline\Build\EntryCollector;
use Drupal\asset_pipeline\SourceCompiler\SourceCompilerPluginManager;
use Drupal\Core\Asset\AssetCollectionRendererInterface;

/**
 * Swaps TS/TSX/JSX library assets for their compiled ES modules.
 *
 * Compiled modules are rendered as "external" assets so core appends no
 * cache-busting query string: an ES module's identity is its full URL, and
 * the content-hashed file name already busts caches. The chunks a module
 * imports statically get a modulepreload link, so the browser fetches them
 * in parallel instead of one level at a time.
 *
 * The page carries the asset_pipeline:manifest cache tag (AssetHooks::
 * pageAttachments()), so cached pages drop old URLs after a build.
 */
final class JsCollectionRenderer implements AssetCollectionRendererInterface {

  public function __construct(
    private readonly AssetCollectionRendererInterface $inner,
    private readonly AssetUrlResolver $assetUrlResolver,
    private readonly SourceCompilerPluginManager $sourceCompilers,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param array<string|int, array<string, mixed>> $assets
   *   The JS assets.
   *
   * @return array<mixed>
   *   The render arrays.
   */
  public function render(array $assets) {
    $preloads = [];
    $suffixes = $this->sourceCompilers->suffixes();
    foreach ($assets as $key => $asset) {
      if (($asset['type'] ?? NULL) !== 'file'
        || !\is_string($asset['data'] ?? NULL)
        || !EntryCollector::applies($asset['data'], $suffixes)
      ) {
        continue;
      }
      $compiled = $this->assetUrlResolver->lookup($asset['data']);
      if ($compiled === NULL) {
        // Never ship uncompiled TypeScript to the browser (the lookup logs).
        unset($assets[$key]);
        continue;
      }
      $asset['type'] = 'external';
      $asset['data'] = $compiled['url'];
      $attributes = \is_array($asset['attributes'] ?? NULL) ? $asset['attributes'] : [];
      $attributes['type'] = 'module';
      $asset['attributes'] = $attributes;
      $assets[$key] = $asset;
      foreach ($compiled['preloads'] as $url) {
        $preloads[$url] = TRUE;
      }
    }
    $elements = [];
    foreach (array_keys($preloads) as $url) {
      $elements[] = [
        '#type' => 'html_tag',
        '#tag' => 'link',
        '#attributes' => ['rel' => 'modulepreload', 'href' => $url],
      ];
    }
    return array_merge($elements, $this->inner->render($assets));
  }

}

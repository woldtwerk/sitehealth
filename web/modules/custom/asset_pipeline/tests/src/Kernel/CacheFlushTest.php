<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\asset_pipeline\Build\OutputStore;
use Drupal\asset_pipeline\Manifest\Manifest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that core's aggregate clean-up keeps the current build's files.
 *
 * Bugs this catches: a cache flush deleting a file the current build serves
 * (a browser module, an SSR module, a CSS bundle or a compiled stylesheet)
 * because no build touched it for longer than aggregate_gc_threshold, or
 * because the files are not where core cleans up; the flush creating an empty
 * file for one the manifest lists but that is missing, which would stop
 * CurrentBuild from rebuilding.
 *
 * A kernel test: core's deleteAll() works on assets:// only.
 */
#[CoversClass(OutputStore::class)]
#[Group('asset_pipeline')]
final class CacheFlushTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'asset_pipeline'];

  /**
   * Files the manifest lists survive, files no build uses are deleted.
   */
  public function testCacheFlushKeepsCurrentFiles(): void {
    $this->container->get('asset_pipeline.manifest_storage')->save(new Manifest(
      buildId: '0123456789abcdef',
      options: '',
      transpiler: 'esbuild',
      created: time(),
      entries: [],
      imports: [],
      inputs: [],
      stylesheets: ['themes/custom/theme/style.css' => 'style-3.css', 'themes/custom/theme/broken.css' => ''],
      files: ['card-1.js', 'card-4.css', 'missing-5.js', 'ssr-card-2.js'],
    ));
    $old = time() - 86400 * 60;
    $current = ['js/card-1.js', 'js/ssr-card-2.js', 'css/card-4.css', 'css/style-3.css'];
    foreach ([...$current, 'js/stale-6.js', 'css/stale-7.css'] as $file) {
      $uri = 'assets://' . $file;
      if (!is_dir(\dirname($uri))) {
        mkdir(\dirname($uri), 0775, TRUE);
      }
      file_put_contents($uri, $file);
      touch($this->container->get('file_system')->realpath($uri), $old);
    }

    // What drupal_flush_all_caches() does, in its order.
    $this->container->get('module_handler')->invokeAll('cache_flush');
    $this->container->get('asset.css.collection_optimizer')->deleteAll();
    $this->container->get('asset.js.collection_optimizer')->deleteAll();

    foreach ($current as $file) {
      $this->assertFileExists('assets://' . $file, "$file of the current build survives.");
    }
    $this->assertFileDoesNotExist('assets://js/stale-6.js', 'An old script no build lists is deleted.');
    $this->assertFileDoesNotExist('assets://css/stale-7.css', 'An old stylesheet no build lists is deleted.');
    $this->assertFileDoesNotExist('assets://js/missing-5.js', 'A listed file that is missing is not created.');
  }

}

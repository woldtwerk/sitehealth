<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Core\File\FileSystem;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\asset_pipeline\Build\OutputStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Tests publishing compiled files.
 *
 * Bug this catches: publishing different bytes under an existing URL, which
 * would make the SSR sidecar serve a module other than the one it cached.
 */
#[CoversClass(OutputStore::class)]
#[Group('asset_pipeline')]
final class OutputStoreTest extends UnitTestCase {

  /**
   * The root of the JS and CSS directories, as assets:// in the real layout.
   */
  private string $directory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->directory = sys_get_temp_dir() . '/asset_pipeline_store_' . bin2hex(random_bytes(4));
    mkdir($this->directory, 0777, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->deleteRecursive($this->directory);
    parent::tearDown();
  }

  /**
   * The store, rooted in the temporary directory.
   */
  private function outputStore(): OutputStore {
    return new OutputStore(
      new FileSystem(new StreamWrapperManager(new ServiceLocator([])), new Settings([])),
      $this->directory . '/'
    );
  }

  /**
   * A published name never changes its content.
   */
  public function testPublishRefusesChangedContent(): void {
    $first = $this->directory . '/.tmp-first';
    mkdir($first);
    file_put_contents($first . '/counter-A.js', 'one');
    $store = $this->outputStore();
    $this->assertSame(['counter-A.js'], $store->publish($first));

    $second = $this->directory . '/.tmp-second';
    mkdir($second);
    file_put_contents($second . '/counter-A.js', 'two');
    try {
      $store->publish($second);
      $this->fail('Publishing different bytes under an existing name must fail.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('different bytes', $e->getMessage());
    }
    $this->assertSame('one', file_get_contents($this->directory . '/js/counter-A.js'));
  }

  /**
   * Deletes a directory with everything below it.
   */
  private function deleteRecursive(string $directory): void {
    if (!is_dir($directory)) {
      return;
    }
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
      if ($file instanceof \SplFileInfo) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
      }
    }
    rmdir($directory);
  }

}

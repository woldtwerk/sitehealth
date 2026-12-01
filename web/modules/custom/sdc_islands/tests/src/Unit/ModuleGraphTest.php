<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\ImportMap\ModuleGraph;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the static module graph that pages preload.
 *
 * Catches resolution that differs from the browser's (query strings, scopes,
 * prefix entries), preloading modules nobody imports statically (dynamic
 * import(), unused map entries), endless walks on import cycles, and a cache
 * that does not hold the result.
 */
#[CoversClass(ModuleGraph::class)]
#[Group('sdc_islands')]
final class ModuleGraphTest extends UnitTestCase {

  /**
   * The fixture root, standing in for the Drupal root.
   */
  private string $directory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once $this->root . '/core/includes/common.inc';
    $GLOBALS['base_path'] = '/';
    $this->directory = sys_get_temp_dir() . '/sdc_islands_graph_' . bin2hex(random_bytes(8));
    mkdir($this->directory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $files = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
      \assert($file instanceof \SplFileInfo);
      $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->directory);
    parent::tearDown();
  }

  /**
   * Follows static imports through the map, like the browser, and caches.
   */
  public function testStaticGraph(): void {
    // Minified and plain forms; the import() target must not be followed.
    $this->write('app/entry.js', 'import{a as e}from"./rel.js";const l=()=>import("./lazy.js");');
    $this->write('app/lazy.js', 'import "unused";');
    // Back to the entry: a cycle, and the entry is no preload.
    $this->write('app/rel.js', "import x from 'lib';\nexport * from \"../app/entry.js\";");
    // The referrer carries the map's query string and lies under the scope.
    $this->write('vendor/lib.js', 'import"dep";');
    $this->write('scoped/dep.js', 'export{p}from"pkg/p.js";');
    // Back to lib through a relative URL: another cycle.
    $this->write('vendor/pkg/p.js', 'import"../lib.js?v=1";');
    $map = [
      'imports' => [
        'lib' => '/vendor/lib.js?v=1',
        'dep' => '/vendor/dep.js',
        'pkg/' => '/vendor/pkg/',
        'unused' => '/vendor/unused.js',
      ],
      'scopes' => [
        '/vendor/' => ['dep' => '/scoped/dep.js'],
      ],
    ];
    $expected = ['/app/rel.js', '/vendor/lib.js?v=1', '/scoped/dep.js', '/vendor/pkg/p.js'];

    $cache = new MemoryBackend(new Time());
    $this->assertSame($expected, (new ModuleGraph($cache, $this->directory))->preloads(['/app/entry.js'], $map));

    // A new instance (the next request) reads the cached result.
    unlink($this->directory . '/app/rel.js');
    $this->assertSame($expected, (new ModuleGraph($cache, $this->directory))->preloads(['/app/entry.js'], $map));
  }

  /**
   * Writes a fixture file below the fixture root.
   *
   * @param string $path
   *   The path relative to the root.
   * @param string $code
   *   The file content.
   */
  private function write(string $path, string $code): void {
    $file = $this->directory . '/' . $path;
    if (!is_dir(\dirname($file))) {
      mkdir(\dirname($file), 0777, TRUE);
    }
    file_put_contents($file, $code);
  }

}

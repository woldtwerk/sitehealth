<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Unit;

use Drupal\Core\Asset\AssetCollectionGroupOptimizerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\asset_pipeline\Minifier\MinifierException;
use Drupal\asset_pipeline\Minifier\MinifierInterface;
use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\asset_pipeline\Optimizer\CssCollectionOptimizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests that a CSS aggregate is minified once, and only when it may be.
 *
 * Bugs this catches: the minifier runs per file again (with a native binary,
 * one process per file); an aggregate with an unmarked file or markers of
 * different plugins is minified anyway, so its output no longer matches the
 * cached URL or mixes two minifiers; a failing minifier breaks the aggregate
 * instead of falling back to core's output; the license comments core adds
 * disappear.
 */
#[CoversClass(CssCollectionOptimizer::class)]
#[Group('asset_pipeline')]
final class CssCollectionOptimizerTest extends UnitTestCase {

  /**
   * Core's output for the group: a license comment and minified CSS.
   */
  private const CORE = "/* @license MIT https://example.com */\n.a{color:red}.b{color:blue}\n/*! Tailwind */";

  /**
   * One call per group, and none when a file is unmarked or plugins differ.
   */
  public function testMinifiesOncePerGroup(): void {
    $inner = $this->createMock(AssetCollectionGroupOptimizerInterface::class);
    $inner->method('optimizeGroup')->willReturn(self::CORE);
    $esbuild = $this->minifier('esbuild');
    $esbuild->expects($this->once())->method('minify')
      ->with(self::CORE, 'css', 'aggregate.css')
      ->willReturn('.a{color:red}.b{color:blue}');
    $lightningcss = $this->minifier('lightningcss');
    $lightningcss->expects($this->never())->method('minify');
    $manager = $this->manager(['esbuild' => $esbuild, 'lightningcss' => $lightningcss]);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->never())->method('warning');

    $optimizer = new CssCollectionOptimizer($inner, $manager, $logger);
    $this->assertSame(
      "/* @license MIT https://example.com */\n/*! Tailwind */\n.a{color:red}.b{color:blue}",
      $optimizer->optimizeGroup($this->group(['esbuild:0123', 'esbuild:0123'])),
      'Two files: one minifier call, and core\'s license comments stay.',
    );
    $this->assertSame(self::CORE, $optimizer->optimizeGroup($this->group(['esbuild:0123', NULL])), 'Unmarked: core output.');
    $this->assertSame(
      self::CORE,
      $optimizer->optimizeGroup($this->group(['esbuild:0123', 'lightningcss:4567'])),
      'Mixed markers: core output.'
    );
  }

  /**
   * A failing minifier is logged and core's output stays.
   */
  public function testMinifierFailureKeepsCoreOutput(): void {
    $inner = $this->createMock(AssetCollectionGroupOptimizerInterface::class);
    $inner->method('optimizeGroup')->willReturn(self::CORE);
    $minifier = $this->minifier('esbuild');
    $minifier->expects($this->once())->method('minify')->willThrowException(new MinifierException('boom'));
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');

    $optimizer = new CssCollectionOptimizer($inner, $this->manager(['esbuild' => $minifier]), $logger);
    $this->assertSame(self::CORE, $optimizer->optimizeGroup($this->group(['esbuild:0123'])));
  }

  /**
   * A group of preprocessed file assets with the given markers.
   *
   * @param list<string|null> $markers
   *   The markers; NULL for an asset without one.
   */
  private function group(array $markers): array {
    $items = [];
    foreach ($markers as $marker) {
      $item = ['type' => 'file', 'preprocess' => TRUE, 'data' => 'core.css'];
      if ($marker !== NULL) {
        $item[MinifierPluginManager::MARKER] = $marker;
      }
      $items[] = $item;
    }
    return ['items' => $items];
  }

  /**
   * A minifier with the given plugin ID.
   */
  private function minifier(string $id): MinifierInterface {
    $minifier = $this->createMock(MinifierInterface::class);
    $minifier->method('getPluginId')->willReturn($id);
    return $minifier;
  }

  /**
   * A manager that resolves the marker "id:…" to the given minifier.
   *
   * @param array<string, \Drupal\asset_pipeline\Minifier\MinifierInterface> $minifiers
   *   The minifiers, keyed by plugin ID.
   */
  private function manager(array $minifiers): MinifierPluginManager {
    $manager = $this->createMock(MinifierPluginManager::class);
    $manager->method('fromMarker')->willReturnCallback(
      static fn(mixed $marker): ?MinifierInterface => \is_string($marker)
        ? ($minifiers[explode(':', $marker, 2)[0]] ?? NULL)
        : NULL,
    );
    return $manager;
  }

}

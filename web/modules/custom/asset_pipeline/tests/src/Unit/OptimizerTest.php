<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Unit;

use Drupal\Core\Asset\AssetOptimizerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorInterface;
use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorPluginManager;
use Drupal\asset_pipeline\Minifier\MinifierException;
use Drupal\asset_pipeline\Minifier\MinifierInterface;
use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\asset_pipeline\Optimizer\CssOptimizer;
use Drupal\asset_pipeline\Optimizer\JsOptimizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests that aggregation never loses or double-processes a file.
 *
 * Bugs this catches: a failing minifier (missing binary, a parse error, a
 * timeout) leaves a file out of the aggregate or breaks the page; an asset
 * without a marker (core selected when its asset list was cached) is minified
 * by a plugin, so the output no longer matches the aggregate URL; a CSS
 * preprocessor gets core's input instead of core's processed output, losing
 * the url() rewriting; a license comment ("/*!" comment) disappears from the
 * aggregate.
 */
#[CoversClass(CssOptimizer::class)]
#[CoversClass(JsOptimizer::class)]
#[Group('asset_pipeline')]
final class OptimizerTest extends UnitTestCase {

  /**
   * A temporary script, deleted after the test.
   */
  private string $file;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->file = (string) tempnam(sys_get_temp_dir(), 'asset_pipeline');
    file_put_contents($this->file, 'var answer = 42;');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unlink($this->file);
    parent::tearDown();
  }

  /**
   * CSS: core's output goes through the preprocessors; legal comments stay.
   *
   * The file's legal comment, which core's minification strips, is kept.
   * Minification happens in CssCollectionOptimizer, not per file.
   */
  public function testCss(): void {
    file_put_contents($this->file, "/*! MIT License */\n.a { color: red; }\n");
    $inner = $this->createMock(AssetOptimizerInterface::class);
    $inner->method('optimize')->willReturn('.a{color:red}');
    $preprocessor = $this->createMock(CssPreprocessorInterface::class);
    $preprocessor->method('applies')->willReturn(TRUE);
    $preprocessor->method('process')->willReturnCallback(static fn(string $css): string => $css . '/*preprocessed*/');
    $preprocessors = $this->createMock(CssPreprocessorPluginManager::class);
    $preprocessors->method('getAggregationPreprocessors')->willReturn([$preprocessor]);

    $optimizer = new CssOptimizer($inner, $preprocessors, $this->createMock(LoggerInterface::class));
    $asset = ['type' => 'file', 'data' => $this->file, 'preprocess' => TRUE, 'media' => 'all'];
    $this->assertSame("/*! MIT License */\n.a{color:red}/*preprocessed*/", $optimizer->optimize($asset));
  }

  /**
   * JS: the minifier reads the file itself; on failure core minifies.
   */
  public function testJs(): void {
    $inner = $this->createMock(AssetOptimizerInterface::class);
    $inner->method('optimize')->willReturn('core output');
    $minifier = $this->createMock(MinifierInterface::class);
    $minifier->expects($this->exactly(2))->method('minify')
      ->with('var answer = 42;', 'js', $this->file)
      ->willReturnOnConsecutiveCalls('var answer=42;', $this->throwException(new MinifierException('boom')));
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');

    $optimizer = new JsOptimizer($inner, $this->minifiers($minifier), $logger);
    $asset = ['type' => 'file', 'data' => $this->file, 'preprocess' => TRUE];
    $this->assertSame('core output', $optimizer->optimize($asset), 'Unmarked: core only.');
    $asset[MinifierPluginManager::MARKER] = 'test:0123abcd';
    $this->assertSame('var answer=42;', $optimizer->optimize($asset));
    $this->assertSame('core output', $optimizer->optimize($asset), 'Failure: core output.');
  }

  /**
   * A manager that resolves the marker "test:…" to the given minifier.
   */
  private function minifiers(MinifierInterface $minifier): MinifierPluginManager {
    $manager = $this->createMock(MinifierPluginManager::class);
    $manager->method('fromMarker')->willReturnCallback(
      static fn(mixed $marker): ?MinifierInterface => \is_string($marker) && str_starts_with($marker, 'test:') ? $minifier : NULL,
    );
    return $manager;
  }

}

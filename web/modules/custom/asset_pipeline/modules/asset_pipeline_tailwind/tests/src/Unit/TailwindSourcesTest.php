<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline_tailwind\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\asset_pipeline_tailwind\TailwindSources;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests Tailwind source detection and the inputs the build records.
 *
 * Bugs this catches: dev mode serving stale Tailwind CSS after a template
 * below @source changed or a new one was added (missing input or directory);
 * rebuilding on unrelated or excluded files; reading files outside the
 * Drupal root through a wrong number of '../'.
 */
#[CoversClass(TailwindSources::class)]
#[Group('asset_pipeline_tailwind')]
final class TailwindSourcesTest extends UnitTestCase {

  /**
   * Temporary base directory.
   */
  private string $baseDir;

  /**
   * Application root within the temporary base directory.
   */
  private string $appRoot;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->baseDir = sys_get_temp_dir() . '/asset_pipeline_tailwind_' . $this->randomMachineName();
    $this->appRoot = $this->baseDir . '/app';
    $theme = $this->appRoot . '/themes/custom/test_theme';
    foreach (['src/css', 'src/js', 'templates/ignored', 'components/card'] as $directory) {
      mkdir($theme . '/' . $directory, 0777, TRUE);
    }
    $files = [
      'test_theme.info.yml' => "name: Test theme\n",
      'src/css/main.css' => "@import \"tailwindcss\";\n@import \"./prose.css\";\n"
      . "@source \"../../templates\";\n@source not \"../../templates/ignored\";\n"
      . "@source \"../../../../../../outside.txt\";\n",
      'src/css/prose.css' => ".prose { color: red; }\n",
      'src/css/plain.css' => "body { color: red; }\n",
      'src/js/x.js' => "console.log('x');\n",
      'templates/a.html.twig' => "<div class=\"p-4\"></div>\n",
      'templates/ignored/b.html.twig' => "<div class=\"p-8\"></div>\n",
      'components/card/card.css' => "@reference \"../../src/css/main.css\";\n@source \"./**/*.twig\";\n",
      'components/card/card.twig' => "<div class=\"p-2\"></div>\n",
      'components/card/card.js' => "console.log('card');\n",
    ];
    foreach ($files as $path => $contents) {
      file_put_contents($theme . '/' . $path, $contents);
    }
    file_put_contents($this->baseDir . '/outside.txt', "secret\n");
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->remove($this->baseDir);
    parent::tearDown();
  }

  /**
   * Detection, and the inputs follow imports, @source rules and globs.
   */
  public function testInputs(): void {
    $this->assertTrue(TailwindSources::needsCompilation('@import "tailwindcss";'));
    $this->assertTrue(TailwindSources::needsCompilation("@import 'tailwindcss/utilities.css' source(none);"));
    $this->assertTrue(TailwindSources::needsCompilation('@reference "main.css";'));
    $this->assertFalse(TailwindSources::needsCompilation('@import "./local.css";'));

    $sources = new TailwindSources($this->appRoot);
    $theme = 'themes/custom/test_theme';
    $this->assertSame([], $sources->inputs($theme . '/src/css/plain.css'));

    // Imports and every file and directory below a @source directory, minus
    // the excluded ones; never a file outside the root.
    $this->assertSame([
      $theme . '/src/css/main.css',
      $theme . '/src/css/prose.css',
      $theme . '/templates',
      $theme . '/templates/a.html.twig',
    ], $sources->inputs($theme . '/src/css/main.css'));

    // A glob takes the matching files, plus the directories below its base,
    // so a new matching file is noticed; a referenced file is followed.
    $card = $sources->inputs($theme . '/components/card/card.css');
    $this->assertContains($theme . '/components/card/card.twig', $card);
    $this->assertContains($theme . '/components/card', $card);
    $this->assertContains($theme . '/src/css/main.css', $card);
    $this->assertContains($theme . '/templates/a.html.twig', $card);
    $this->assertNotContains($theme . '/components/card/card.js', $card);

    // A symlinked application root, as with release directories, gives the
    // same paths.
    symlink($this->appRoot, $this->baseDir . '/current');
    $this->assertSame($card, (new TailwindSources($this->baseDir . '/current'))->inputs($theme . '/components/card/card.css'));
  }

  /**
   * Removes a file or a directory with its contents.
   *
   * @param string $path
   *   The path to remove.
   */
  private function remove(string $path): void {
    if (is_link($path) || !is_dir($path)) {
      unlink($path);
      return;
    }
    foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
      $this->remove($path . '/' . $entry);
    }
    rmdir($path);
  }

}

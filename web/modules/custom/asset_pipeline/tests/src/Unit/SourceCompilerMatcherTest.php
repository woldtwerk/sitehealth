<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\asset_pipeline\SourceCompiler\SourceCompilerMatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the one rule that picks the compiler of a source.
 *
 * Bugs this catches: a Preact island (tsconfig "react") or a plain .ts module
 * sent to a framework compiler, a suffix losing against the tsconfig, and a
 * Solid tsconfig not selecting Solid for a plain .tsx file.
 */
#[CoversClass(SourceCompilerMatcher::class)]
#[Group('asset_pipeline')]
final class SourceCompilerMatcherTest extends UnitTestCase {

  /**
   * Suffix first, then jsxImportSource for .tsx/.jsx, else the transpiler.
   */
  public function testMatch(): void {
    $definitions = [
      'react' => ['suffixes' => ['.react.tsx', '.react.jsx'], 'jsx_import_sources' => []],
      'solid' => ['suffixes' => ['.solid.tsx', '.solid.jsx'], 'jsx_import_sources' => ['@solidjs/web', 'solid-js']],
      'vue' => ['suffixes' => ['.vue']],
      'svelte' => ['suffixes' => ['.svelte']],
    ];
    $react = ['jsxImportSource' => 'react'];
    $solid = ['jsxImportSource' => '@solidjs/web'];

    $this->assertSame('react', SourceCompilerMatcher::match('c/counter.react.tsx', $react, $definitions));
    $this->assertSame('solid', SourceCompilerMatcher::match('c/counter.solid.tsx', $react, $definitions));
    // The suffix wins over the tsconfig.
    $this->assertSame('react', SourceCompilerMatcher::match('c/counter.react.tsx', $solid, $definitions));
    $this->assertSame('solid', SourceCompilerMatcher::match('c/badge.tsx', $solid, $definitions));
    $this->assertSame('solid', SourceCompilerMatcher::match('c/badge.jsx', ['jsxImportSource' => 'solid-js'], $definitions));
    // "react" means Preact through Canvas' import map: the transpiler.
    $this->assertNull(SourceCompilerMatcher::match('c/badge.tsx', $react, $definitions));
    $this->assertSame('vue', SourceCompilerMatcher::match('c/hello.vue', $react, $definitions));
    $this->assertSame('svelte', SourceCompilerMatcher::match('c/hello.svelte', $react, $definitions));
    // No JSX, no compiler, whatever the tsconfig says.
    $this->assertNull(SourceCompilerMatcher::match('c/store.ts', $solid, $definitions));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\BuildResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the manifest lookup, the preload graph and dev-mode staleness.
 *
 * Bugs this catches:
 * - a page loading the wrong or no module because the lookup or the JSON
 *   round trip through manifest.json and the cache drops entries;
 * - a missing modulepreload for a chunk two levels down, or a loop on a
 *   chunk cycle;
 * - dev mode serving stale JS after an imported file (not the entry) changed
 *   or was deleted;
 * - an island losing its CSS or SSR importing the browser build, because the
 *   cssBundle or the server pass is dropped on the way into the manifest, and
 *   a manifest written before those maps no longer loading.
 */
#[CoversClass(Manifest::class)]
#[Group('asset_pipeline')]
final class ManifestTest extends UnitTestCase {

  /**
   * A temporary Drupal root.
   */
  private string $directory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->directory = sys_get_temp_dir() . '/asset_pipeline_manifest_' . bin2hex(random_bytes(4));
    mkdir($this->directory . '/components', 0777, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
      \assert($file instanceof \SplFileInfo);
      $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->directory);
    parent::tearDown();
  }

  /**
   * Lookup, preloads and sources survive the JSON round trip; staleness too.
   */
  public function testLookupPreloadsAndStaleness(): void {
    file_put_contents($this->directory . '/components/counter.tsx', 'export default 1;');
    file_put_contents($this->directory . '/components/button.tsx', 'export const b = 1;');
    $manifest = new Manifest(
      buildId: '0123456789abcdef',
      options: 'opts',
      transpiler: 'esbuild',
      created: 1,
      entries: [
        'components/counter.tsx' => 'counter-AAA.js',
        'components/greeting.ts' => 'greeting-BBB.js',
      ],
      imports: [
        'counter-AAA.js' => ['chunk-1.js'],
        // Nested chunk, and a cycle back to the first chunk.
        'chunk-1.js' => ['chunk-2.js'],
        'chunk-2.js' => ['chunk-1.js'],
        'greeting-BBB.js' => [],
      ],
      inputs: [
        'components/counter.tsx' => Manifest::fingerprint($this->directory . '/components/counter.tsx'),
        'components/button.tsx' => Manifest::fingerprint($this->directory . '/components/button.tsx'),
      ],
      sources: [
        'counter-AAA.js' => ['components/counter.tsx', 'components/format.ts'],
        'chunk-1.js' => ['components/button.tsx', 'components/format.ts'],
        'chunk-2.js' => ['components/icon.tsx'],
      ],
      files: ['counter-AAA.js', 'greeting-BBB.js', 'chunk-1.js', 'chunk-2.js'],
    );

    // What load() returns after manifest.json and the cache.
    $restored = Manifest::fromArray(json_decode((string) json_encode($manifest->toArray()), TRUE));
    $this->assertNotNull($restored);
    $this->assertSame('counter-AAA.js', $restored->file('components/counter.tsx'));
    $this->assertNull($restored->file('components/missing.tsx'));
    $this->assertSame(['chunk-1.js', 'chunk-2.js'], $restored->preloads('components/counter.tsx'));
    $this->assertSame([], $restored->preloads('components/greeting.ts'));
    // The sources of the entry's module and of every chunk it imports
    // statically, once each.
    $this->assertSame(
      ['components/counter.tsx', 'components/format.ts', 'components/button.tsx', 'components/icon.tsx'],
      $restored->sources('components/counter.tsx')
    );
    // An output without recorded sources (a manifest from before them).
    $this->assertSame(['components/greeting.ts'], $restored->sources('components/greeting.ts'));
    $this->assertSame([], $restored->sources('components/missing.tsx'));
    // A cache flush keeps what a manifest lists.
    $this->assertSame(['counter-AAA.js', 'greeting-BBB.js', 'chunk-1.js', 'chunk-2.js'], $restored->files);
    $this->assertNull(
      Manifest::fromArray(['build' => '../etc', 'entries' => [], 'imports' => [], 'inputs' => []]),
      'A build ID that is not a hash is rejected.'
    );

    $this->assertSame([], $restored->staleInputs($this->directory));
    // An imported module changes size: the entry itself is untouched.
    file_put_contents($this->directory . '/components/button.tsx', 'export const b = 12;');
    $this->assertSame(['components/button.tsx'], $restored->staleInputs($this->directory));
    unlink($this->directory . '/components/counter.tsx');
    $this->assertSame(['components/counter.tsx', 'components/button.tsx'], $restored->staleInputs($this->directory));
  }

  /**
   * CSS bundles and server outputs reach the manifest; old manifests load.
   */
  public function testStylesAndServerOutputs(): void {
    $out = $this->directory . '/out';
    mkdir($out, 0777, TRUE);
    foreach (['card-A.js', 'card-B.css', 'ssr-card-C.js'] as $file) {
      file_put_contents($out . '/' . $file, '');
    }
    $entry = 'components/card.testc.tsx';
    $request = new BuildRequest([$entry], $this->directory, $out, 'es2022', TRUE, 'react', '{}', 10.0);
    // esbuild-format metafiles, output paths relative to the root.
    $browser = BuildResult::fromMetafile([
      'outputs' => [
        'out/card-A.js' => [
          'entryPoint' => $entry,
          'cssBundle' => 'out/card-B.css',
          'imports' => [],
        ],
        'out/card-B.css' => [],
      ],
      'inputs' => [$entry => [], 'components/card.css' => [], 'asset-pipeline-css:components/card.testc.tsx.css' => []],
    ], $this->directory, $request);
    $server = BuildResult::fromMetafile([
      'outputs' => ['out/ssr-card-C.js' => ['entryPoint' => $entry, 'imports' => []]],
      'inputs' => [$entry => []],
    ], $this->directory, $request);
    $result = $browser->withServer($server);
    $this->assertSame([$entry => 'card-A.js'], $result->entries);
    $this->assertSame([$entry => 'ssr-card-C.js'], $result->serverEntries);
    $this->assertSame([$entry => 'card-B.css'], $result->styles);
    // The server output is no browser preload; virtual CSS is no input.
    $this->assertSame(['card-A.js' => []], $result->imports);
    $this->assertSame([$entry, 'components/card.css'], $result->inputs);

    $manifest = new Manifest(
      '0123456789abcdef',
      'opts',
      'esbuild',
      1,
      $result->entries + ['components/plain.tsx' => 'plain-D.js'],
      $result->imports,
      [],
      server: $result->serverEntries,
      styles: $result->styles
    );
    $restored = Manifest::fromArray(json_decode((string) json_encode($manifest->toArray()), TRUE));
    $this->assertNotNull($restored);
    $this->assertSame('ssr-card-C.js', $restored->serverFile($entry));
    $this->assertSame('card-B.css', $restored->style($entry));
    // A transpiled entry has neither: SSR falls back to the browser module.
    $this->assertNull($restored->serverFile('components/plain.tsx'));
    $this->assertNull($restored->style('components/plain.tsx'));

    // A manifest from before the maps loads, and one without them is written
    // as before.
    $old = Manifest::fromArray([
      'build' => '0123456789abcdef',
      'entries' => [$entry => 'components/card-A.js'],
      'imports' => [],
      'inputs' => [],
    ]);
    $this->assertNotNull($old);
    $this->assertSame([], $old->server);
    $this->assertSame([], $old->styles);
    $this->assertSame([], $old->files);
    $this->assertArrayNotHasKey('server', $old->toArray());
    $this->assertArrayNotHasKey('styles', $old->toArray());
    $this->assertArrayNotHasKey('files', $old->toArray());
  }

}

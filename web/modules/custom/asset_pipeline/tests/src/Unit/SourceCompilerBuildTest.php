<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Unit;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\asset_pipeline\SourceCompiler\NodeSourceCompilerBase;
use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\asset_pipeline\TypeScript\TsconfigReader;
use Drupal\asset_pipeline_test_compiler\Plugin\SourceCompiler\TestCompiler;
use Drupal\sdc_islands_react\Plugin\SourceCompiler\ReactCompiler;
use Drupal\sdc_islands_solid\Plugin\SourceCompiler\SolidCompiler;
use Drupal\sdc_islands_svelte\Plugin\SourceCompiler\SvelteCompiler;
use Drupal\sdc_islands_vue\Plugin\SourceCompiler\VueCompiler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Builds real sources with each SourceCompiler through node/compile.mjs.
 *
 * Bugs this catches: the browser getting server code or the other way round,
 * a package that should be bundled staying external (or the reverse), CSS
 * missing from the entry's styles or leaking into the server output, and
 * stray files in the build directory, and entries of one run that do not
 * share their chunks (two Reacts). One data set per compiler; each is skipped
 * when Node.js, esbuild or the compiler's packages are missing.
 */
#[CoversClass(NodeSourceCompilerBase::class)]
#[Group('asset_pipeline')]
final class SourceCompilerBuildTest extends UnitTestCase {

  /**
   * A temporary root holding the fixture and the output.
   */
  private string $directory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings([]);
    $this->directory = sys_get_temp_dir() . '/asset_pipeline_compile_' . bin2hex(random_bytes(4));
    mkdir($this->directory . '/out', 0777, TRUE);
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
      // The package links are removed, not followed.
      !$file->isLink() && $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->directory);
    parent::tearDown();
  }

  /**
   * One data set per compiler.
   *
   * Keys: the plugin class; its transform module relative to the Drupal
   * root; the packages it needs in the node_modules of its module, linked
   * into the fixture; the fixture files; the entries; and the patterns the
   * browser outputs, the server outputs (chunks included) and the styles must
   * and must not match.
   *
   * @return array<string, array<string, mixed>>
   *   The data sets.
   */
  public static function compilers(): array {
    return [
      'test' => [
        'class' => TestCompiler::class,
        'transform' => 'modules/custom/asset_pipeline/tests/modules/asset_pipeline_test_compiler/build/transform.mjs',
        'packages' => [],
        'files' => [
          'components/card.testc.tsx' => "import { shared } from 'asset-pipeline-test-external';\n"
          . "import { local } from 'asset-pipeline-test-bundled';\n"
          . "import './card.css';\n"
          . "type Props = { label: string };\n"
          . "export default function Card({ label }: Props) {\n"
          . "  return <p class=\"card\">{label}{shared}{local}</p>;\n}\n",
          'components/card.css' => ".card { color: blue; }\n",
          'node_modules/asset-pipeline-test-bundled/package.json' =>
          '{"name": "asset-pipeline-test-bundled", "type": "module", "main": "index.js"}',
          'node_modules/asset-pipeline-test-bundled/index.js' => 'export const local = "bundled-marker";',
        ],
        'entries' => ['components/card.testc.tsx'],
        'browser' => [
          'match' => [
            '/"browser-side"/',
            '/bundled-marker/',
            '/from\s*"asset-pipeline-test-external"/',
            '#"asset-pipeline-test-jsx/jsx-runtime"#',
          ],
          'no_match' => ['/server-side/', '/Props/', '/"asset-pipeline-test-bundled"/'],
        ],
        'server' => [
          'match' => ['/"server-side"/', '/bundled-marker/', '/from\s*"asset-pipeline-test-external"/'],
          'no_match' => ['/browser-side/', '/color:/', '/"asset-pipeline-test-bundled"/'],
        ],
        'styles' => ['/\.testc-injected/', '/\.card/'],
      ],
      'svelte' => [
        'class' => SvelteCompiler::class,
        'transform' => 'modules/custom/sdc_islands/modules/sdc_islands_svelte/build/transform.mjs',
        'packages' => ['svelte'],
        'files' => [
          'components/card.svelte' => "<script lang=\"ts\">let { label }: { label: string } = \$props();</script>\n"
          . "<p class=\"card\">{label}</p>\n"
          . "<style>.card { color: blue; }</style>\n",
        ],
        'entries' => ['components/card.svelte'],
        'browser' => [
          'match' => ['/hydrate:/'],
          'no_match' => ['/render:/', '/lang=/', '/from\s*"(svelte|esm-env|clsx|devalue)[\/"]/', '/#client\//'],
        ],
        'server' => [
          'match' => ['/render:/'],
          'no_match' => ['/hydrate:/', '/color:/', '/from\s*"(svelte|esm-env|clsx|devalue)[\/"]/', '/#client\//'],
        ],
        'styles' => ['/\.card\.svelte-[a-z0-9]+/'],
      ],
      'vue' => [
        'class' => VueCompiler::class,
        'transform' => 'modules/custom/sdc_islands/modules/sdc_islands_vue/build/transform.mjs',
        'packages' => ['vue'],
        'files' => [
          'components/hello.vue' => "<script setup lang=\"ts\">\n"
          . "import { ref } from 'vue';\n"
          . "const props = defineProps<{ label: string }>();\n"
          . "const count = ref<number>(0);\n"
          . "</script>\n"
          . "<template><button class=\"hello\" @click=\"count++\">{{ props.label }} {{ count }}</button></template>\n"
          . "<style scoped>.hello { color: green; }</style>\n",
        ],
        'entries' => ['components/hello.vue'],
        'browser' => [
          'match' => ['/from\s*"vue"/', '/__scopeId\s*=\s*"data-v-[0-9a-f]{8}"/'],
          'no_match' => ['/vue\/server-renderer/', '/\bssrRender/', '/<number>/', '/color:/'],
        ],
        'server' => [
          'match' => [
            '/import\s*\{[^}]*\bssrRenderAttrs\b[^}]*\}\s*from\s*"vue\/server-renderer"/',
            '/data-v-[0-9a-f]{8}/',
          ],
          'no_match' => ['/color:/', '/<number>/'],
        ],
        'styles' => ['/\.hello\[data-v-[0-9a-f]{8}\]/', '/color:\s*green/'],
      ],
      'solid' => [
        'class' => SolidCompiler::class,
        'transform' => 'modules/custom/sdc_islands/modules/sdc_islands_solid/build/transform.mjs',
        'packages' => ['@solidjs/compiler'],
        'files' => [
          'components/badge.solid.tsx' => "import './badge.css';\n"
          . "type Props = { label: string };\n"
          . "export default function Badge(props: Props) {\n"
          . "  return <p class=\"badge\">{props.label}</p>;\n}\n",
          'components/badge.css' => ".badge { color: red; }\n",
        ],
        'entries' => ['components/badge.solid.tsx'],
        'browser' => [
          'match' => ['/import\s*\{[^}]*\btemplate\b[^}]*\}\s*from\s*"@solidjs\/web"/'],
          'no_match' => ['/Props/', '/\bssr\w*\b/'],
        ],
        'server' => [
          'match' => ['/import\s*\{[^}]*\bssr(HydrationKey)?\b[^}]*\}\s*from\s*"@solidjs\/web"/'],
          'no_match' => ['/Props/', '/color:/', '/\btemplate\b/'],
        ],
        'styles' => ['/\.badge\s*\{\s*color:\s*red/'],
      ],
      'react' => [
        'class' => ReactCompiler::class,
        'transform' => 'modules/custom/sdc_islands/modules/sdc_islands_react/build/transform.mjs',
        'packages' => ['react', 'react-dom'],
        'files' => [
          'js/client.react.tsx' => "import { createElement } from 'react';\n"
          . "import { hydrateRoot } from 'react-dom/client';\n"
          . "import type { ComponentType } from 'react';\n"
          . "export default (element: HTMLElement) => (Component: ComponentType, props: Record<string, unknown>) => {\n"
          . "  hydrateRoot(element, createElement(Component, props));\n};\n",
          'components/island.react.tsx' => "import { useState } from 'react';\n"
          . "export default function Island({ label }: { label: string }) {\n"
          . "  const [count] = useState<number>(0);\n"
          . "  return <p>{label}{count}</p>;\n}\n",
        ],
        'entries' => ['js/client.react.tsx', 'components/island.react.tsx'],
        'browser' => [
          'match' => ['/"react\.transitional\.element"/'],
          'no_match' => [
            '/(from|import\(|require\()\s*"(react|react-dom|scheduler)[\/"]/',
            '/process\.env\.NODE_ENV/',
            '/<number>/',
          ],
        ],
        'server' => [
          'match' => ['/__sdcReactRenderToString/'],
          'no_match' => ['/(from|import\(|require\()\s*"(react|react-dom|scheduler)[\/"]/', '/process\.env\.NODE_ENV/'],
        ],
        'styles' => [],
      ],
    ];
  }

  /**
   * Builds the fixture and checks both outputs and the styles.
   *
   * @param class-string<\Drupal\asset_pipeline\SourceCompiler\NodeSourceCompilerBase> $class
   *   The plugin class.
   * @param string $transform
   *   The transform module, relative to the Drupal root.
   * @param list<string> $packages
   *   The packages the transform module needs.
   * @param array<string, string> $files
   *   The fixture files, relative to the temporary root.
   * @param list<string> $entries
   *   The entries, built in one run.
   * @param array{match: list<string>, no_match: list<string>} $browser
   *   The patterns of the browser outputs.
   * @param array{match: list<string>, no_match: list<string>} $server
   *   The patterns of the server outputs.
   * @param list<string> $styles
   *   The patterns of the styles; empty when no entry has any.
   */
  #[DataProvider('compilers')]
  public function testRealBuild(
    string $class,
    string $transform,
    array $packages,
    array $files,
    array $entries,
    array $browser,
    array $server,
    array $styles,
  ): void {
    $modules = \dirname($this->root . '/' . $transform, 2) . '/node_modules';
    $paths = ['esbuild' => $this->root . '/modules/custom/asset_pipeline/node_modules/esbuild']
      + array_map(
        static fn(string $package): string => $modules . '/' . $package,
        array_combine($packages, $packages)
      );
    foreach ($paths as $package => $path) {
      if (!is_dir($path)) {
        $this->markTestSkipped(\sprintf('The package %s is not installed.', $package));
      }
    }
    $options_factory = new OptionsFactory(
      $this->getConfigFactoryStub([]),
      new Settings([]),
      new TsconfigReader($this->root),
      $this->root
    );
    $compiler = new $class(
      [],
      'compiler',
      ['id' => 'compiler', 'label' => 'Compiler', 'transform' => $transform],
      $options_factory,
      new MemoryBackend(new Time()),
      new NullLogger(),
      $this->root
    );
    if (!$compiler->isAvailable()) {
      $this->markTestSkipped('Node.js is not installed in this environment.');
    }
    foreach ($files as $path => $contents) {
      if (!is_dir(\dirname($this->directory . '/' . $path))) {
        mkdir(\dirname($this->directory . '/' . $path), 0777, TRUE);
      }
      file_put_contents($this->directory . '/' . $path, $contents);
    }
    // The packages resolve from the fixture as from their module: esbuild
    // follows the link to the real path, next to which pnpm keeps their
    // dependencies.
    foreach ($packages as $package) {
      $link = $this->directory . '/node_modules/' . $package;
      if (!is_dir(\dirname($link))) {
        mkdir(\dirname($link), 0777, TRUE);
      }
      symlink((string) realpath($modules . '/' . $package), $link);
    }

    $out = $this->directory . '/out';
    $result = $compiler->build(new BuildRequest(
      $entries,
      $this->directory,
      $out,
      'es2022',
      TRUE,
      'react',
      '{"compilerOptions":{"jsxImportSource":"react"}}',
      60.0
    ));

    foreach ($entries as $entry) {
      $this->assertArrayHasKey($entry, $result->entries);
      $this->assertStringStartsWith('ssr-', $result->serverEntries[$entry] ?? '');
    }
    if (\count($entries) > 1) {
      $chunks = array_map(static fn(string $entry): array => $result->imports[$result->entries[$entry]] ?? [], $entries);
      $this->assertNotEmpty(array_intersect(...$chunks), 'The entries share their chunks.');
    }
    // Every output of each side, chunks included.
    $code = ['browser' => '', 'server' => ''];
    $files = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($out, \FilesystemIterator::SKIP_DOTS)) as $file) {
      \assert($file instanceof \SplFileInfo);
      $files[] = $path = substr($file->getPathname(), \strlen($out) + 1);
      if (str_ends_with($path, '.js')) {
        $code[str_starts_with($path, 'ssr-') ? 'server' : 'browser'] .= file_get_contents($file->getPathname()) . "\n";
      }
    }
    foreach (['browser' => $browser, 'server' => $server] as $side => $patterns) {
      foreach ($patterns['match'] as $pattern) {
        $this->assertMatchesRegularExpression($pattern, $code[$side], "The $side output matches $pattern.");
      }
      foreach ($patterns['no_match'] as $pattern) {
        $this->assertDoesNotMatchRegularExpression($pattern, $code[$side], "The $side output does not match $pattern.");
      }
    }
    $entry_styles = array_intersect_key($result->styles, array_flip($entries));
    if ($styles === []) {
      $this->assertSame([], $entry_styles);
    }
    else {
      $this->assertNotEmpty($entry_styles);
      $css = implode("\n", array_map(
        static fn(string $file): string => (string) file_get_contents($out . '/' . $file),
        $entry_styles
      ));
      foreach ($styles as $pattern) {
        $this->assertMatchesRegularExpression($pattern, $css);
      }
    }
    // Only the outputs: no metafile, and no CSS from the server pass.
    $this->assertSame([], array_values(array_filter(
      $files,
      static fn(string $file): bool => !preg_match('/\.(js|css)$/', $file)
        || (str_starts_with($file, 'ssr-') && str_ends_with($file, '.css'))
    )));
  }

}

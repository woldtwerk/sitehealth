<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\sdc_islands\Component\ComponentSource;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimePluginManager;
use Drupal\sdc_islands\SsrTransport\SsrTransportPluginManager;
use Drupal\sdc_islands_test\Plugin\SsrRuntime\TestRuntime;
use Drupal\sdc_islands_test\Plugin\SsrTransport\TestTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the plugin selection of SSR transport and runtime, and renderer order.
 *
 * Bugs this catches: a site whose configured transport or runtime cannot run
 * (a removed sub-module, a disabled plugin) renders nothing on the server
 * instead of falling back to sidecar/node; uninstalling the module of the
 * configured plugin leaves a dangling ID in config, which fails PluginExists
 * validation on the next config import; a component with source files of two
 * renderers picks the one discovered first instead of the lighter one, when
 * the renderer order follows the class files on disk; a plain .tsx goes to a
 * renderer of a SourceCompiler (Solid) although no compiler claims it, or a
 * compiler's file goes to the plain renderer (Preact); a framework's file
 * (.react.tsx, .vue, .svelte, a .tsx under a Solid tsconfig) goes to another
 * renderer, or a .tsx under a React tsconfig to React, although that means
 * Preact through Canvas' import map.
 */
#[CoversClass(SsrTransportPluginManager::class)]
#[CoversClass(SsrRuntimePluginManager::class)]
#[Group('sdc_islands')]
final class SsrPluginManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'asset_pipeline',
    'asset_pipeline_test_compiler',
    'importmap_polyfill',
    'sdc_islands',
    'sdc_islands_test',
    // Not sdc_islands_preact: its services need Canvas. The plain .tsx
    // renderer of sdc_islands_test stands in for it.
    'sdc_islands_react',
  ];

  /**
   * Fallback for unavailable and missing plugins, reset on uninstall.
   */
  public function testFallbackAndResetOnUninstall(): void {
    $this->installConfig(['sdc_islands']);
    $this->config('sdc_islands.ssr')->set('transport', 'test')->set('runtime', 'test')->save();
    $transports = $this->container->get('plugin.manager.sdc_islands.ssr_transport');
    $runtimes = $this->container->get('plugin.manager.sdc_islands.ssr_runtime');
    \assert($transports instanceof SsrTransportPluginManager && $runtimes instanceof SsrRuntimePluginManager);

    $this->assertSame('test', $transports->getActivePluginId());
    $this->assertSame('test', $runtimes->getActivePluginId());

    $this->container->get('state')->set(TestTransport::AVAILABLE, FALSE);
    $this->container->get('state')->set(TestRuntime::AVAILABLE, FALSE);
    $this->assertSame('test', $transports->getConfiguredPluginId());
    $this->assertSame('sidecar', $transports->getActiveTransport()->getPluginId());
    $this->assertSame('test', $runtimes->getConfiguredPluginId());
    $this->assertSame('node', $runtimes->getActiveRuntime()->getPluginId());

    $this->container->get('module_installer')->uninstall(['sdc_islands_test']);
    $this->assertSame('sidecar', $this->config('sdc_islands.ssr')->get('transport'));
    $this->assertSame('node', $this->config('sdc_islands.ssr')->get('runtime'));

    // A dangling ID that bypassed validation (e.g. edited in the database).
    $this->config('sdc_islands.ssr')->set('transport', 'gone')->set('runtime', 'gone')->save(TRUE);
    $transports = $this->container->get('plugin.manager.sdc_islands.ssr_transport');
    $runtimes = $this->container->get('plugin.manager.sdc_islands.ssr_runtime');
    \assert($transports instanceof SsrTransportPluginManager && $runtimes instanceof SsrRuntimePluginManager);
    $this->assertSame('sidecar', $transports->getActivePluginId());
    $this->assertSame('node', $runtimes->getActivePluginId());
  }

  /**
   * Renderers are tried by weight, and must match the file's SourceCompiler.
   *
   * The test module lists its renderer "test" (NAME.ts, weight -10) after
   * "test_tsx" (NAME.tsx, weight 0). "test_compiled" (NAME.testc.tsx and
   * NAME.tsx, weight -5) only takes files of asset_pipeline_test_compiler.
   * The framework renderers come from their modules; "test_tsx" is the plain
   * renderer Preact would be on a site.
   */
  public function testRendererOrder(): void {
    $directory = $this->siteDirectory . '/component';
    mkdir($directory, 0777, TRUE);
    touch($directory . '/counter.tsx');
    $source = $this->container->get('sdc_islands.component_source');
    \assert($source instanceof ComponentSource);
    $this->assertSame('test_tsx', $source->findInDirectory($directory, 'counter')['renderer'] ?? NULL);

    touch($directory . '/counter.ts');
    $this->assertSame(
      ['renderer' => 'test', 'path' => $directory . '/counter.ts'],
      $source->findInDirectory($directory, 'counter')
    );

    // The compiler's suffix, and a plain .tsx whose tsconfig selects it.
    touch($directory . '/badge.testc.tsx');
    $this->assertSame('test_compiled', $source->findInDirectory($directory, 'badge')['renderer'] ?? NULL);
    $compiled = $this->siteDirectory . '/compiled';
    mkdir($compiled, 0777, TRUE);
    file_put_contents($compiled . '/tsconfig.json', '{"compilerOptions": {"jsxImportSource": "asset-pipeline-test-jsx"}}');
    touch($compiled . '/counter.tsx');
    $this->assertSame('test_compiled', $source->findInDirectory($compiled, 'counter')['renderer'] ?? NULL);

    // Each case in a directory of its own: [files, tsconfig, name, renderer].
    $cases = [
      'react_suffix' => [['island.react.tsx'], NULL, 'island', 'react'],
      'react_tsconfig' => [['island.tsx'], 'react', 'island', 'test_tsx'],
      'react_and_plain' => [['island.react.tsx', 'island.tsx'], NULL, 'island', 'react'],
    ];
    foreach ($cases as $case => [$files, $jsx_import_source, $name, $renderer]) {
      $case_directory = $this->siteDirectory . '/' . $case;
      mkdir($case_directory, 0777, TRUE);
      if ($jsx_import_source !== NULL) {
        file_put_contents(
          $case_directory . '/tsconfig.json',
          json_encode(['compilerOptions' => ['jsxImportSource' => $jsx_import_source]])
        );
      }
      foreach ($files as $file) {
        touch($case_directory . '/' . $file);
      }
      $this->assertSame($renderer, $source->findInDirectory($case_directory, $name)['renderer'] ?? NULL, $case);
    }
  }

}

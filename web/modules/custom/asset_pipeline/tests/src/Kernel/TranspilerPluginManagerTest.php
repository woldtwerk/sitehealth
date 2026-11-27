<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\asset_pipeline\Transpiler\TranspilerPluginManager;
use Drupal\asset_pipeline_test\Plugin\Transpiler\TestTranspiler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the transpiler selection: fallback and reset on uninstall.
 *
 * Bugs this catches: a site whose configured transpiler cannot run (its tool
 * not installed on a server) builds with nothing instead of esbuild;
 * uninstalling the module of the configured transpiler leaves a dangling ID in
 * config, which fails PluginExists validation on the next config import.
 */
#[CoversClass(TranspilerPluginManager::class)]
#[Group('asset_pipeline')]
final class TranspilerPluginManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'asset_pipeline'];

  /**
   * Fallback for unavailable and missing plugins, reset on uninstall.
   */
  public function testFallbackAndResetOnUninstall(): void {
    $this->installConfig(['asset_pipeline']);
    $this->container->get('module_installer')->install(['asset_pipeline_test']);
    $config = $this->config('asset_pipeline.settings');
    $config->set('transpiler', 'test')->save();
    $manager = $this->container->get('plugin.manager.asset_pipeline.transpiler');
    \assert($manager instanceof TranspilerPluginManager);

    $this->assertSame('test', $manager->getActivePluginId());

    $this->container->get('state')->set(TestTranspiler::AVAILABLE, FALSE);
    $this->assertSame('test', $manager->getConfiguredPluginId());
    $this->assertSame('esbuild', $manager->getActivePluginId());
    $this->assertSame('esbuild', $manager->getActiveTranspiler()->getPluginId());

    $this->container->get('module_installer')->uninstall(['asset_pipeline_test']);
    $this->assertSame('esbuild', $this->config('asset_pipeline.settings')->get('transpiler'));

    // A dangling ID that bypassed validation (e.g. edited in the database).
    $this->config('asset_pipeline.settings')->set('transpiler', 'gone')->save(TRUE);
    $manager = $this->container->get('plugin.manager.asset_pipeline.transpiler');
    \assert($manager instanceof TranspilerPluginManager);
    $this->assertSame('esbuild', $manager->getActivePluginId());
  }

}

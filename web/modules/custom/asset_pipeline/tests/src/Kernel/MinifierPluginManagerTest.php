<?php

declare(strict_types=1);

namespace Drupal\Tests\asset_pipeline\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\asset_pipeline_test\Plugin\Minifier\TestMinifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the minifier selection: validation, fallback and reset on uninstall.
 *
 * Bugs this catches: a CSS-only minifier saved for JavaScript (config import,
 * drush cset) is accepted; a configured minifier that cannot run gets its own
 * aggregate marker, so core's output lands under the minifier's aggregate
 * name; uninstalling the module of the configured minifier leaves a dangling
 * ID that fails PluginExists validation on the next config import.
 */
#[CoversClass(MinifierPluginManager::class)]
#[Group('asset_pipeline')]
#[RunTestsInSeparateProcesses]
final class MinifierPluginManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'asset_pipeline'];

  /**
   * Asset type validation, per-type fallback, marker and uninstall reset.
   */
  public function testSelection(): void {
    $this->installConfig(['asset_pipeline']);
    $this->container->get('module_installer')->install(['asset_pipeline_test']);
    $config = $this->config('asset_pipeline.settings');

    // A CSS-only plugin is valid for CSS and invalid for JavaScript.
    $typed = $this->container->get('config.typed');
    $config->set('minifier.css', 'test_css')->set('minifier.js', 'test_css');
    $violations = $typed->createFromNameAndData('asset_pipeline.settings', $config->getRawData())->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('minifier.js', $violations->get(0)->getPropertyPath());

    // Stored anyway (validation bypassed), the JS selection falls back.
    $this->container->get('config.storage')->write('asset_pipeline.settings', $config->getRawData());
    $this->container->get('config.factory')->reset('asset_pipeline.settings');
    $manager = $this->container->get('plugin.manager.asset_pipeline.minifier');
    \assert($manager instanceof MinifierPluginManager);
    $this->assertSame('test_css', $manager->getActivePluginId('css'));
    $this->assertSame('core', $manager->getActivePluginId('js'));
    $this->assertSame('test_css:f00d', $manager->marker('css'));
    $this->assertNull($manager->marker('js'));

    // Unavailable: core minifies, and no asset gets the plugin's marker.
    $this->container->get('state')->set(TestMinifier::AVAILABLE, FALSE);
    $this->assertSame('core', $manager->getActivePluginId('css'));
    $this->assertNull($manager->marker('css'));
    $this->assertNull($manager->fromMarker('test_css:f00d', 'css'));

    $this->container->get('module_installer')->uninstall(['asset_pipeline_test']);
    $this->assertSame('core', $this->config('asset_pipeline.settings')->get('minifier.css'));
    $this->assertSame('core', $this->config('asset_pipeline.settings')->get('minifier.js'));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands_virtual_template\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\asset_pipeline\SourceCompiler\SourceCompilerPluginManager;
use Drupal\sdc_islands\Component\ComponentSource;
use Drupal\sdc_islands\IslandRenderer\IslandRendererPluginManager;
use Drupal\sdc_islands_virtual_template\Component\VirtualTwigTemplate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the template convention for JS-backed SDCs.
 *
 * Bugs this catches: a real NAME.twig being shadowed by the synthesized one,
 * a helper module (OTHER.ts) turning a component into an island, and a
 * component without a renderer getting a template that cannot render.
 *
 * @see \Drupal\sdc_islands_virtual_template\Component\VirtualTwigTemplate
 */
#[CoversClass(VirtualTwigTemplate::class)]
#[Group('sdc_islands_virtual_template')]
final class VirtualTwigTemplateTest extends UnitTestCase {

  /**
   * The component directory for the current test.
   */
  private string $directory;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->directory = sys_get_temp_dir() . '/sdc_islands_' . bin2hex(random_bytes(8));
    mkdir($this->directory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach (glob($this->directory . '/*') ?: [] as $file) {
      unlink($file);
    }
    rmdir($this->directory);
    parent::tearDown();
  }

  /**
   * A renderer's same-name sibling yields island(); a real template wins.
   */
  public function testRendererSiblingYieldsIslandUnlessTemplateExists(): void {
    $this->touch('counter.tsx');
    $this->assertSame("{{ island() }}\n", $this->source('counter'));

    $this->touch('greeting.ts');
    $this->assertSame("{{ island() }}\n", $this->source('greeting'));

    $this->touch('greeting.twig', '{{ greeting }}');
    $this->assertNull($this->source('greeting'));
  }

  /**
   * Without a same-name source, core keeps failing with its own error.
   */
  public function testWithoutRendererReturnsNull(): void {
    $this->touch('counter.component.yml', 'name: Counter');
    // A helper module next to it is not the component's source.
    $this->touch('format.ts');
    $this->assertNull($this->source('counter'));

    // Definitions without the keys the convention needs.
    $this->assertNull($this->template()->getSource([]));
    $this->assertNull($this->template()->getSource(['path' => $this->directory]));
  }

  /**
   * Returns the synthesized source for a component in the test directory.
   */
  private function source(string $machine_name): ?string {
    return $this->template()->getSource([
      'path' => $this->directory,
      'machineName' => $machine_name,
    ]);
  }

  /**
   * The convention over a Preact (tsx, jsx) and a Lit (ts) renderer.
   */
  private function template(): VirtualTwigTemplate {
    $renderers = $this->createMock(IslandRendererPluginManager::class);
    $renderers->method('getDefinitions')->willReturn([
      'preact' => ['id' => 'preact', 'extensions' => ['tsx', 'jsx']],
      'lit' => ['id' => 'lit', 'extensions' => ['ts']],
    ]);
    // No SourceCompiler claims any file: plain transpiling, as for Preact.
    $compilers = $this->createMock(SourceCompilerPluginManager::class);
    $compilers->method('compilerFor')->willReturn(NULL);
    return new VirtualTwigTemplate(new ComponentSource($renderers, $compilers));
  }

  /**
   * Creates a file in the test directory.
   */
  private function touch(string $name, string $content = ''): void {
    file_put_contents($this->directory . '/' . $name, $content);
  }

}

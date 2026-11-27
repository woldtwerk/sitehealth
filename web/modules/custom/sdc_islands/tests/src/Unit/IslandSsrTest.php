<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\ClientDirective\ClientDirectivePluginManager;
use Drupal\sdc_islands\Component\ClientDirective;
use Drupal\sdc_islands\ImportMap\ImportMap;
use Drupal\sdc_islands\IslandRenderer\IslandRendererInterface;
use Drupal\sdc_islands\IslandRenderer\IslandRendererPluginManager;
use Drupal\sdc_islands\Ssr\DataFetcher;
use Drupal\sdc_islands\Ssr\IslandSsr;
use Drupal\sdc_islands\Ssr\IslandTranslations;
use Drupal\sdc_islands\Ssr\SsrClientInterface;
use Drupal\sdc_islands\Ssr\SsrFallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the HTML-only island that post-render flattens to its SSR markup.
 *
 * Catches both directions: the flattened markup shipping the island runtime,
 * import map or module preload (JavaScript a component without a directive
 * must not load), and losing the attachments the markup itself needs
 * (#sdc_static_attached) or its cacheability.
 */
#[CoversClass(IslandSsr::class)]
#[Group('sdc_islands')]
final class IslandSsrTest extends UnitTestCase {

  /**
   * The static markup keeps #cache and #sdc_static_attached, nothing else.
   */
  public function testServerOnlyIslandKeepsOnlyStaticAttachments(): void {
    $renderer = $this->createMock(IslandRendererInterface::class);
    $renderer->method('libraries')->willReturn(['test/runtime']);
    $renderers = $this->createMock(IslandRendererPluginManager::class);
    $renderers->method('hasDefinition')->willReturn(TRUE);
    $renderers->method('createRenderer')->willReturn($renderer);
    $directives = $this->createMock(ClientDirectivePluginManager::class);
    $directives->method('directive')->with(NULL)->willReturn(NULL);

    // Collaborators postRender() never uses; their final classes cannot be
    // mocked.
    $unused = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    $ssr = new IslandSsr(
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(RendererInterface::class),
      $unused(ImportMap::class),
      $this->createMock(SsrClientInterface::class),
      $unused(DataFetcher::class),
      $unused(ClientDirective::class),
      $directives,
      $renderers,
      $unused(SsrFallback::class),
      $unused(IslandTranslations::class),
    );

    $static_attached = [
      'library' => ['test/styles'],
      'html_head' => [[['#tag' => 'meta', '#attributes' => ['name' => 'x']], 'x']],
    ];
    $static = $ssr->postRender([
      '#framework' => 'test',
      '#sdc_client' => NULL,
      '#sdc_server_only' => TRUE,
      '#sdc_ssr_html' => Markup::create('<p>Hi</p>'),
      '#prefix' => '<script data-sdc-swr-fallback></script>',
      '#attached' => [
        'library' => ['test/island_runtime'],
        'import_maps' => ['imports' => ['preact' => '/preact.js'], 'scopes' => []],
        'html_head_link' => [[['rel' => 'modulepreload', 'href' => '/c.js'], TRUE]],
      ],
      '#sdc_static_attached' => $static_attached,
      '#cache' => ['tags' => ['node:1']],
    ]);

    $this->assertSame('<p>Hi</p>', (string) $static['#markup']);
    $this->assertArrayNotHasKey('#prefix', $static);
    $this->assertSame(['node:1'], $static['#cache']['tags']);
    $this->assertSame($static_attached, $static['#attached']);
  }

}

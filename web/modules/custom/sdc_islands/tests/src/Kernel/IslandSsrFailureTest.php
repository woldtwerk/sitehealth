<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Kernel;

use Drupal\KernelTests\KernelTestBase;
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
use Drupal\sdc_islands\Ssr\SsrResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how a failed server render is cached.
 *
 * Bug this catches: a component that throws (a failure) getting the transient
 * fallback tag and max-age, which keeps every page with it out of the page
 * cache and retries it every minute, or a missing runtime (NULL) being cached
 * like a render, which pins the client-only markup after the runtime is back.
 */
#[CoversClass(IslandSsr::class)]
#[Group('sdc_islands')]
final class IslandSsrFailureTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Without sdc_islands: it depends on Canvas. IslandSsr is built by hand.
   */
  protected static $modules = [
    'system',
    'user',
    'asset_pipeline',
    'importmap_polyfill',
  ];

  /**
   * A failure caches like a render, no answer only briefly.
   */
  public function testFailureVersusNoAnswer(): void {
    $failure = $this->preRender(SsrResult::failure('Component threw'));
    $this->assertNotContains(SsrFallback::TAG, $failure['#cache']['tags'] ?? []);
    $this->assertNotSame(SsrFallback::MAX_AGE, $failure['#cache']['max-age'] ?? NULL);
    $this->assertArrayNotHasKey('#sdc_ssr_html', $failure);

    $none = $this->preRender(NULL);
    $this->assertContains(SsrFallback::TAG, $none['#cache']['tags']);
    $this->assertSame(SsrFallback::MAX_AGE, $none['#cache']['max-age']);
    $this->assertArrayNotHasKey('#sdc_ssr_html', $none);
  }

  /**
   * Runs preRender() for an island whose render returns the given outcome.
   *
   * @param array<string, mixed>|null $outcome
   *   What the SSR client returns.
   *
   * @return array<mixed>
   *   The element.
   */
  private function preRender(?array $outcome): array {
    $GLOBALS['base_path'] = '/';
    $client = $this->createMock(SsrClientInterface::class);
    $client->method('render')->willReturn($outcome);
    $client->method('isEnabled')->willReturn(TRUE);
    $island_renderer = $this->createMock(IslandRendererInterface::class);
    $island_renderer->method('alterSsrPayload')->willReturnArgument(0);
    $renderers = $this->createMock(IslandRendererPluginManager::class);
    $renderers->method('ssrPayload')->willReturn(['renderer' => 'test']);
    $renderers->method('createRenderer')->willReturn($island_renderer);
    $directives = $this->createMock(ClientDirectivePluginManager::class);
    $directives->method('directive')->willReturn(NULL);
    $unused = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    $ssr = new IslandSsr(
      $this->container->get('config.factory'),
      $this->container->get('renderer'),
      new ImportMap(
        $this->container->get('module_handler'),
        $this->container->get('importmap_polyfill.resolver'),
        $this->container->get('asset_pipeline.asset_url_resolver'),
        $this->container->get('request_stack'),
        $this->container->get('cache.data'),
        $this->container->get('theme.manager'),
      ),
      $client,
      $unused(DataFetcher::class),
      $unused(ClientDirective::class),
      $directives,
      $renderers,
      new SsrFallback($client),
      $unused(IslandTranslations::class),
    );
    return $ssr->preRender([
      '#framework' => 'test',
      '#component_url' => '/modules/test.js',
      '#props' => [],
      '#sdc_client' => 'load',
    ]);
  }

}

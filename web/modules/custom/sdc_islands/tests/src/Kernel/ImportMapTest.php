<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Render\AttachmentsInterface;
use Drupal\Core\Render\AttachmentsResponseProcessorInterface;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\sdc_islands\ImportMap\AttachedImportMapProcessor;
use Drupal\sdc_islands\ImportMap\ImportMap;
use Drupal\sdc_islands\ImportMap\ModuleGraph;
use Drupal\sdc_islands_import_map_test\Hook\ImportMapTestHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the cached island import map and the map of a full page.
 *
 * Bugs this catches: a page whose map lacks the entries of a renderer that has
 * no island on it, so an island that htmx swaps in later fails to resolve its
 * imports (a page's map cannot change); an htmx fragment or BigPipe
 * replacement that gets a map of its own, which the browser ignores or, worse,
 * applies; the map rebuilt on every request, or never rebuilt after a library
 * or an asset build changed it; a page cached without the tags its map
 * depends on.
 */
#[CoversClass(ImportMap::class)]
#[CoversClass(AttachedImportMapProcessor::class)]
#[Group('sdc_islands')]
final class ImportMapTest extends KernelTestBase implements TrustedCallbackInterface {

  /**
   * {@inheritdoc}
   *
   * Without sdc_islands: it depends on Canvas, which the map does not need.
   * The classes are built by hand with the services of the other modules.
   */
  protected static $modules = [
    'system',
    'user',
    'asset_pipeline',
    'importmap_polyfill',
    'sdc_islands_import_map_test',
  ];

  /**
   * A map is built once, per renderer, until its tags are invalidated.
   */
  public function testMapIsCached(): void {
    $this->assertSame(['framework-one' => '/test/one.js'], $this->importMap()->get('one')['imports']);
    $this->assertSame(1, $this->calls());

    // Another request (and another service instance) reads the cache.
    $this->assertSame(['framework-one' => '/test/one.js'], $this->importMap()->get('one')['imports']);
    $this->assertSame(1, $this->calls());

    // The map of every renderer is a map of its own.
    $every = ['framework-one' => '/test/one.js', 'framework-two' => '/test/two.js'];
    $this->assertSame($every, $this->importMap()->get()['imports']);
    $this->assertSame(2, $this->calls());

    // A library change or a new asset build rebuilds it.
    foreach (['library_info', 'asset_pipeline:manifest'] as $tag) {
      $before = $this->calls();
      Cache::invalidateTags([$tag]);
      $this->importMap()->get('one');
      $this->assertSame($before + 1, $this->calls(), $tag);
    }
    $tags = $this->importMap()->getCacheableMetadata()->getCacheTags();
    $this->assertEqualsCanonicalizing(['asset_pipeline:manifest', 'library_info'], $tags);
  }

  /**
   * Every full page gets all renderers' entries; fragments get no map.
   */
  public function testFullPageMapHasEveryRenderer(): void {
    $processor = $this->processor();

    // No island on the page, so nothing attached.
    $page = new HtmlResponse();
    $page->setAttachments(['html_response_attachment_placeholders' => ['head' => '<head-placeholder>']]);
    $processor->processAttachments($page);
    $map = $this->headMap($page);
    $this->assertSame('/test/one.js', $map['imports']['framework-one'] ?? NULL);
    $this->assertSame('/test/two.js', $map['imports']['framework-two'] ?? NULL);
    $this->assertContains('library_info', $page->getCacheableMetadata()->getCacheTags());
    $this->assertArrayNotHasKey('import_maps', $page->getAttachments());

    // Attached entries win over the full map, and the page keeps one map.
    $page = new HtmlResponse();
    $page->setAttachments([
      'html_response_attachment_placeholders' => ['head' => '<head-placeholder>'],
      'import_maps' => ['imports' => ['framework-one' => ['/attached/one.js', '/attached/one.js']]],
    ]);
    $processor->processAttachments($page);
    $map = $this->headMap($page);
    $this->assertSame('/attached/one.js', $map['imports']['framework-one']);
    $this->assertSame('/test/two.js', $map['imports']['framework-two']);
    $heads = array_filter($page->getAttachments()['html_head'] ?? [], static fn (array $item): bool => $item[1] === 'importmap');
    $this->assertCount(1, $heads);

    // A fragment (no head placeholder) gets none, and its attachment is gone.
    $fragment = new HtmlResponse();
    $fragment->setAttachments(['import_maps' => ['imports' => ['framework-one' => '/attached/one.js']]]);
    $processor->processAttachments($fragment);
    $this->assertArrayNotHasKey('html_head', $fragment->getAttachments());
    $this->assertArrayNotHasKey('import_maps', $fragment->getAttachments());
  }

  /**
   * An island in a placeholder (lazy builder) must not break the response.
   *
   * Core renders placeholders inside its attachments processor, after this
   * decorator consumed `import_maps` and `sdc_islands_modules`; what the
   * placeholder bubbles up then made core throw "You are not allowed to use
   * import_maps, sdc_islands_modules in #attached". The placeholders are now
   * rendered first, so the island's entries land in the page's one import map.
   */
  public function testIslandInPlaceholder(): void {
    $build = ['#lazy_builder' => [self::class . '::island', []], '#create_placeholder' => TRUE];
    $renderer = $this->container->get('renderer');
    // Not a root render: the placeholder stays in the markup, as in a response.
    $context = new RenderContext();
    $markup = (string) $renderer->executeInRenderContext($context, static fn () => $renderer->render($build));
    $bubbled = $context->pop();
    $this->assertStringContainsString('drupal-render-placeholder', $markup);

    $page = new HtmlResponse($markup);
    $page->setAttachments(
      $bubbled->getAttachments()
      + ['html_response_attachment_placeholders' => ['head' => '<head-placeholder token="x">']],
    );
    $this->processor()->processAttachments($page);

    $this->assertStringContainsString('<canvas-island>placeholder</canvas-island>', $page->getContent());
    $this->assertStringNotContainsString('drupal-render-placeholder', $page->getContent());
    $this->assertSame('/attached/placeholder.js', $this->headMap($page)['imports']['framework-placeholder']);
    $this->assertArrayNotHasKey('import_maps', $page->getAttachments());
    $this->assertArrayNotHasKey('sdc_islands_modules', $page->getAttachments());
  }

  /**
   * Lazy builder callback: an island with its import map attachments.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public static function island(): array {
    return [
      '#markup' => Markup::create('<canvas-island>placeholder</canvas-island>'),
      '#attached' => [
        'import_maps' => ['imports' => ['framework-placeholder' => '/attached/placeholder.js']],
        'sdc_islands_modules' => ['/sites/default/files/js/placeholder.js'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['island'];
  }

  /**
   * Builds the service by hand: a new instance stands for a new request.
   */
  private function importMap(): ImportMap {
    return new ImportMap(
      $this->container->get('module_handler'),
      $this->container->get('importmap_polyfill.resolver'),
      $this->container->get('asset_pipeline.asset_url_resolver'),
      new RequestStack(),
      $this->container->get('cache.data'),
      $this->container->get('theme.manager'),
    );
  }

  /**
   * The processor around an inner one that does nothing.
   */
  private function processor(): AttachedImportMapProcessor {
    $inner = new class implements AttachmentsResponseProcessorInterface {

      /**
       * {@inheritdoc}
       */
      public function processAttachments(AttachmentsInterface $response) {
        return $response;
      }

    };
    $graph = new ModuleGraph($this->container->get('cache.data'), $this->root);
    return new AttachedImportMapProcessor($inner, $this->importMap(), $graph, $this->container->get('renderer'));
  }

  /**
   * The number of times hook_sdc_islands_import_map_alter() ran.
   */
  private function calls(): int {
    return (int) $this->container->get('state')->get(ImportMapTestHooks::CALLS, 0);
  }

  /**
   * The import map in the head of a processed page.
   *
   * @return array<string, mixed>
   *   The decoded map.
   */
  private function headMap(HtmlResponse $page): array {
    foreach ($page->getAttachments()['html_head'] ?? [] as [$element, $key]) {
      if ($key === 'importmap') {
        return Json::decode($element['#value']);
      }
    }
    $this->fail('The page has no import map.');
  }

}

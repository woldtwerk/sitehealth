<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Template\Attribute;
use Drupal\sdc_islands\ClientDirective\ClientDirectivePluginManager;
use Drupal\sdc_islands\Component\ClientDirective;
use Drupal\sdc_islands\ImportMap\AttachedImportMapProcessor;
use Drupal\sdc_islands\ImportMap\ImportMap;
use Drupal\sdc_islands\IslandRenderer\IslandRendererInterface;
use Drupal\sdc_islands\IslandRenderer\IslandRendererPluginManager;
use Drupal\sdc_islands\Render\TitleAttachmentsProcessor;

/**
 * Server-renders #type astro_island.
 *
 * The island's #framework names the IslandRenderer plugin whose server module
 * renders it. The client side is unchanged Astro island code: with SSR markup
 * inside the island and a hydrating client value, the framework's Astro
 * renderer hydrates instead of rendering.
 *
 * The server module is #sdc_ssr_module when the renderer has a separate server
 * build, else the browser module in #component_url.
 *
 * Data: plain same-origin GET/HEAD fetch() calls (and whatever a renderer's
 * runtime reports the same way) are resolved by Drupal with the current user's
 * access rights (see DataFetcher and FetchPolicy): the runtime reports the
 * URLs, Drupal fetches them as sub-requests and the runtime renders again with
 * the responses.
 *
 * Renderer-specific data and checks stay with the renderer plugin:
 * IslandRendererInterface::alterSsrPayload() adjusts the payload or skips the
 * server render, IslandRendererInterface::alterSsrResult() adjusts the result
 * per island (it may come from the payload cache),
 * IslandRendererInterface::processSsrResult() adds what the browser needs
 * from the result (e.g. hydration data).
 *
 * A component without a client directive (#sdc_server_only) is HTML only: its
 * island is replaced by the SSR markup in postRender(), so neither the island
 * nor its runtime, import map or module preload reach the page. Only
 * #sdc_static_attached (attachments the markup itself needs: its styles
 * library and head tags) becomes the #attached of that markup.
 *
 * Drupal.t() and Drupal.formatPlural() work in the server render: the payload
 * carries the translations of the island's strings (IslandTranslations, from
 * #sdc_source), which ssr/drupal.mjs uses.
 *
 * Head tags the runtime reports ("head", filtered by HeadTags) are attached as
 * html_head; the title only for components that opted in, see
 * TitleAttachmentsProcessor.
 *
 * Wired in by SsrHooks::elementInfoAlter() as "sdc_islands.island_ssr:…"
 * callbacks, so the services are injected instead of looked up statically.
 */
final class IslandSsr implements TrustedCallbackInterface {

  /**
   * Fetch/render rounds; each round can uncover dependent requests.
   */
  private const MAX_ROUNDS = 3;

  /**
   * Astro's client attribute values: hydrate now, and render in the browser.
   */
  private const ASTRO_LOAD = 'load';

  private const ASTRO_ONLY = 'only';

  /**
   * The renderer plugins of this request, keyed by plugin ID.
   *
   * @var array<string, \Drupal\sdc_islands\IslandRenderer\IslandRendererInterface>
   */
  private array $rendererInstances = [];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly RendererInterface $renderer,
    private readonly ImportMap $importMap,
    private readonly SsrClientInterface $ssrClient,
    private readonly DataFetcher $dataFetcher,
    private readonly ClientDirective $clientDirective,
    private readonly ClientDirectivePluginManager $directives,
    private readonly IslandRendererPluginManager $renderers,
    private readonly SsrFallback $fallback,
    private readonly IslandTranslations $translations,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['preRender', 'postRender'];
  }

  /**
   * Runs before the island's own pre-render callback.
   *
   * @param array<mixed> $element
   *   The astro_island render array.
   *
   * @return array<mixed>
   *   The element, with SSR markup in #sdc_ssr_html when rendering worked.
   */
  public function preRender(array $element): array {
    // Every island carries the import map, which holds compiled asset_pipeline
    // URLs: a new build must invalidate the cached island, whether it is
    // server-rendered below or not.
    BubbleableMetadata::createFromRenderArray($element)
      ->addCacheableDependency($this->importMap->getCacheableMetadata())
      ->applyTo($element);

    $url = $element['#sdc_ssr_module'] ?? $element['#component_url'] ?? NULL;
    $props = \is_array($element['#props'] ?? NULL) ? $element['#props'] : [];
    $base_path = base_path();
    $framework = $element['#framework'] ?? NULL;
    $ssr = \is_string($framework) ? $this->renderers->ssrPayload($framework) : NULL;
    if (!\is_string($url) || $url === ''
      || $ssr === NULL
      || !empty($element['#preview'])
      || !empty($element['#sdc_ssr_disabled'])
      // The runtime loads modules from files below the Drupal root.
      || !str_starts_with($url, \is_string($base_path) ? $base_path : '/')) {
      return $element;
    }

    // A directive without server rendering ("only") opts one island out. The
    // island's own defaults then apply unchanged: client-only, an empty island
    // that the browser renders.
    $directive = $this->directives->directive($this->client($element));
    if ($directive !== NULL && empty($directive['server_render'])) {
      return $element;
    }

    $attached = \is_array($element['#attached'] ?? NULL) ? $element['#attached'] : [];
    /** @var array<string, mixed> $attached_map */
    $attached_map = array_merge_recursive(
      \is_array($element['#import_maps'] ?? NULL) ? $element['#import_maps'] : [],
      \is_array($attached['import_maps'] ?? NULL) ? $attached['import_maps'] : [],
    );
    $map = AttachedImportMapProcessor::normalize($attached_map);
    $global = $this->importMap->get($framework);
    $map['imports'] += $global['imports'];
    $map['scopes'] += $global['scopes'];

    $cacheability = new BubbleableMetadata();
    // Rendering depends on the replay toggle: with it off, plain fetch() is
    // not reported at all (the payload differs, so the payload cache is
    // separate too).
    $config = $this->configFactory->get('sdc_islands.ssr');
    $cacheability->addCacheableDependency($config);
    $fetch_replay = $config->get('fetch_replay');
    // The Drupal.t() strings of the island's sources; an island built without
    // astroIsland() (e.g. a Canvas code component) names no source.
    $source = $element['#sdc_source'] ?? NULL;
    $translations = \is_string($source) ? $this->translations->forSource($source, $cacheability) : NULL;
    $island_renderer = $this->islandRenderer($framework);
    $payload = $island_renderer->alterSsrPayload($ssr + [
      'module' => $url,
      'export' => $element['#component_export'] ?? 'default',
      'props' => (object) $props,
      'importMap' => $map,
      'fetchReplay' => $fetch_replay === NULL || $fetch_replay,
    ] + ($translations !== NULL ? ['translations' => $translations] : []), $element, $cacheability);
    if ($payload === NULL) {
      // The renderer skipped the server render; what it decided on still
      // varies the island.
      BubbleableMetadata::createFromRenderArray($element)->merge($cacheability)->applyTo($element);
      return $element;
    }

    // Slots are rendered once here; the rendered markup replaces the render
    // array so the island's <template data-astro-template> prints the same
    // HTML that went into the server render. A slot that renders to nothing
    // (e.g. a menu block without links) is dropped, so the component sees it
    // as absent, like a slot that was never filled. Its cacheability has
    // already bubbled up during render().
    $slots = [];
    $rendered_slots = [];
    foreach (\is_array($element['#slots'] ?? NULL) ? $element['#slots'] : [] as $name => $slot) {
      $html = \is_array($slot) ? (string) $this->renderer->render($slot) : Html::escape(\is_scalar($slot) ? (string) $slot : '');
      if (trim($html) === '') {
        continue;
      }
      $rendered_slots[$name] = ['#markup' => Markup::create($html)];
      $slots[$name] = $html;
    }
    $element['#slots'] = $rendered_slots;
    $payload['slots'] = (object) $slots;

    $responses = [];
    $result = NULL;
    for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
      $result = $this->ssrClient->render($payload + ($responses ? ['responses' => $responses] : []));
      $missing = [];
      foreach ($result['requests'] ?? [] as $request) {
        if (!\array_key_exists($request['url'], $responses)) {
          $missing[] = $request;
        }
      }
      // The last round never renders again, so its requests are not fetched
      // (that would only bubble the cacheability of unused sub-requests).
      if ($result === NULL || SsrResult::isFailure($result) || $missing === [] || $round === self::MAX_ROUNDS - 1) {
        break;
      }
      $responses += $this->dataFetcher->fetch($missing, $cacheability);
    }
    if ($result === NULL || SsrResult::isFailure($result)) {
      BubbleableMetadata::createFromRenderArray($element)->merge($cacheability)->applyTo($element);
      // Client-only either way. No answer (NULL) is transient: the fallback is
      // cached briefly, so that the next render tries again. A failure of the
      // component is cached like a render, without the fallback: it varies by
      // the payload inputs collected in $cacheability and would fail the same
      // way again.
      if ($result === NULL) {
        $this->fallback->apply($element, $result);
      }
      return $element;
    }

    $result = $island_renderer->alterSsrResult($result, $element);
    $element = $island_renderer->processSsrResult($element, $result);
    $element = $this->attachHead($element, $result['head'] ?? []);
    BubbleableMetadata::createFromRenderArray($element)->merge($cacheability)->applyTo($element);
    // SSR markup goes in via a context variable, never into the inline
    // template's source. This also drops render-blocking scripts inside the
    // island: they would be hydration-mismatched children, and with server
    // markup there is nothing to block for.
    $element['#inner_html'] = '{{ sdc_ssr_html }}';
    $element['#sdc_ssr_html'] = Markup::create($result['html']);
    return $element;
  }

  /**
   * Runs after the island's own pre-render callback.
   *
   * @param array<mixed> $element
   *   The astro_island render array.
   *
   * @return array<mixed>
   *   The island, or the bare SSR markup for an HTML-only component.
   */
  public function postRender(array $element): array {
    $inline = \is_array($element['inline-template'] ?? NULL) ? $element['inline-template'] : NULL;
    $context = \is_array($inline['#context'] ?? NULL) ? $inline['#context'] : NULL;
    $attributes = $context['__aie_attributes'] ?? NULL;
    $client = $this->client($element);
    $directive = $this->directives->directive($client);
    $defers = !empty($directive['defers_hydration']);

    // HTML only: no directive anywhere, so no island runtime should ship. The
    // SSR markup becomes the component itself, which also drops everything
    // attached for the island: the island runtime, the import map and the
    // component's module preload. Rewriting the element instead of emptying
    // the island keeps the page free of an empty island element. The
    // element's #cache is carried over, so the static markup is cached exactly
    // like the island was; #sdc_static_attached becomes its #attached.
    if (!empty($element['#sdc_server_only']) && isset($element['#sdc_ssr_html'])) {
      // The island's #prefix held hydration data, which a static component has
      // no use for; it goes with the island.
      $html = $element['#sdc_ssr_html'];
      $static = ['#markup' => Markup::create(\is_scalar($html) || $html instanceof \Stringable ? (string) $html : '')];
      if (isset($element['#cache'])) {
        $static['#cache'] = $element['#cache'];
      }
      if (\is_array($element['#sdc_static_attached'] ?? NULL) && $element['#sdc_static_attached'] !== []) {
        $static['#attached'] = $element['#sdc_static_attached'];
      }
      return $static;
    }

    // The renderer's libraries, among them the loader of a directive that the
    // island runtime does not ship. It is needed even when SSR produced no
    // markup (sidecar down, component threw): without it Astro.idle/visible
    // stay undefined, the island parks on its astro:<value> event and the
    // region stays empty.
    $framework = $element['#framework'] ?? NULL;
    if (\is_string($framework) && $this->renderers->hasDefinition($framework)) {
      $libraries = $this->islandRenderer($framework)->libraries($directive !== NULL ? $client : NULL);
      BubbleableMetadata::createFromRenderArray($element)->addAttachments(['library' => $libraries])->applyTo($element);
    }

    if (!empty($element['#sdc_server_only'])) {
      // HTML only, but the sidecar produced nothing. Keep a working
      // client-only island rather than blanking the component; its
      // attachments are still in place.
      if ($attributes instanceof Attribute) {
        $attributes->setAttribute('client', self::ASTRO_ONLY);
      }
      return $element;
    }

    if ($inline === NULL || $context === NULL) {
      // The island's internals changed: stay as it was built.
      return $element;
    }
    if (isset($element['#sdc_ssr_html']) && $attributes instanceof Attribute) {
      $context['sdc_ssr_html'] = $element['#sdc_ssr_html'];
      // Astro: anything but "only" hydrates the existing DOM. The island always
      // starts from "only" and merges #attributes over it, so the merged
      // attribute cannot tell a request from the default; that is why the
      // request is resolved above. A deferring directive keeps its value (its
      // loader is attached); everything else ("load" or nothing requested)
      // becomes "load": those islands would never hydrate. A directive
      // without server rendering never gets here, because preRender() skips
      // SSR for it.
      if (!$defers) {
        $attributes->setAttribute('client', self::ASTRO_LOAD);
      }
    }
    elseif (isset($element['#sdc_ssr_html'])) {
      // The island's internals changed: stay client-only.
      $context['sdc_ssr_html'] = '';
    }
    $inline['#context'] = $context;
    $element['inline-template'] = $inline;
    return $element;
  }

  /**
   * Attaches the head tags of a server render, and its title on opt-in.
   *
   * The tags passed HeadTags::filter() in SsrResult. They go into #attached
   * and into #sdc_static_attached, so they stay when an HTML-only island is
   * flattened. The title only counts for components that opted in
   * (#sdc_title, see IslandRendererBase::astroIsland()): a stray <title> in a
   * component must not override the page title metatag sets.
   *
   * @param array<mixed> $element
   *   The astro_island render array.
   * @param list<array{tag: string, attributes: array<string, string>, content: string}> $head
   *   The filtered head tags of the result.
   *
   * @return array<mixed>
   *   The element.
   */
  private function attachHead(array $element, array $head): array {
    $items = HeadTags::htmlHead($head);
    if (!empty($element['#sdc_title'])) {
      foreach (array_reverse($head) as $tag) {
        if ($tag['tag'] === 'title') {
          $items[] = TitleAttachmentsProcessor::attachment($tag['content']);
          break;
        }
      }
    }
    if ($items === []) {
      return $element;
    }
    BubbleableMetadata::createFromRenderArray($element)->addAttachments(['html_head' => $items])->applyTo($element);
    $element['#sdc_static_attached'] = BubbleableMetadata::mergeAttachments(
      \is_array($element['#sdc_static_attached'] ?? NULL) ? $element['#sdc_static_attached'] : [],
      ['html_head' => $items],
    );
    return $element;
  }

  /**
   * The renderer plugin, created once per service instance.
   *
   * Renderer plugins are stateless, so the instance can be reused.
   *
   * @param string $id
   *   The plugin ID.
   */
  private function islandRenderer(string $id): IslandRendererInterface {
    return $this->rendererInstances[$id] ??= $this->renderers->createRenderer($id);
  }

  /**
   * The client directive an island resolved to, NULL for HTML only.
   *
   * The island() Twig function resolves it from the SDC placement and the
   * component default and passes the outcome as #sdc_client, because the
   * island's rendered client attribute cannot tell a request from the
   * island's own "only". Islands built without this module's Twig extension
   * (e.g. Canvas code components, a hand-built #type astro_island) can still
   * put client:* on #attributes, so they go through the same resolver instead
   * of parsing the attribute here.
   *
   * @param array<mixed> $element
   *   The island render array.
   *
   * @return string|null
   *   A ClientDirective plugin ID, or NULL when no directive applies.
   */
  private function client(array $element): ?string {
    if (\array_key_exists('#sdc_client', $element)) {
      return \is_string($element['#sdc_client']) ? $element['#sdc_client'] : NULL;
    }
    $attributes = $element['#attributes'] ?? NULL;
    return $this->clientDirective->resolve(
      [],
      $attributes instanceof Attribute ? $attributes : new Attribute(\is_array($attributes) ? $attributes : []),
    );
  }

}

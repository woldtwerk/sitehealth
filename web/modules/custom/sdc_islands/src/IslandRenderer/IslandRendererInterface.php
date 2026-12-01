<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\IslandRenderer;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\Component;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * An IslandRenderer plugin: turns a JS-backed component into a render array.
 *
 * The renderer is chosen by the component's source file (see the attribute's
 * "extensions"); island() in Twig resolves the props, slots and client
 * directive and hands them to build(). The server half of a renderer is an ES
 * module (the attribute's "ssr_module") that the SSR runtime imports.
 *
 * @see \Drupal\sdc_islands\Attribute\IslandRenderer
 * @see \Drupal\sdc_islands\Twig\FrontendTwigExtension::island()
 */
interface IslandRendererInterface extends PluginInspectionInterface {

  /**
   * The name shown in the UI.
   */
  public function label(): TranslatableMarkup|string;

  /**
   * Builds the render array of one placed component.
   *
   * Server rendering happens later, in the pre-render callbacks of the
   * returned element, so building is cheap. An astro_island puts attachments
   * that must survive flattening to HTML only into #sdc_static_attached (see
   * \Drupal\sdc_islands\Ssr\IslandSsr).
   *
   * @param \Drupal\Core\Plugin\Component $component
   *   The component.
   * @param string $source
   *   The absolute path of the component's source file this renderer matched.
   *   The renderer looks up its compiled URL; the path keeps the build graph
   *   (preloads) available, which a URL alone would not.
   * @param array<string, mixed> $props
   *   The declared props, keyed by name.
   * @param array<string, mixed> $slots
   *   The declared, non-empty slots, keyed by name.
   * @param string|null $directive
   *   The resolved ClientDirective plugin ID, NULL for HTML only.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   The cacheability collected so far; the renderer adds its own and
   *   applies the result to the render array it returns.
   *
   * @return array<mixed>
   *   The render array.
   */
  public function build(
    Component $component,
    string $source,
    array $props,
    array $slots,
    ?string $directive,
    CacheableMetadata $cacheability,
  ): array;

  /**
   * The browser libraries a placement with this directive needs on the page.
   *
   * The one place that decides them: the renderer's elements attach them, and
   * code that prints an island outside the page's own render (a deferred
   * fragment) attaches them to the page instead. Directive libraries belong
   * to the renderer that runs them, so only the renderer can tell which ones
   * apply.
   *
   * @param string|null $directive
   *   The resolved ClientDirective plugin ID, NULL for HTML only.
   *
   * @return list<string>
   *   Library names, empty when the placement needs no JavaScript.
   */
  public function libraries(?string $directive): array;

  /**
   * Adjusts the server render of one #type astro_island of this renderer.
   *
   * Called by \Drupal\sdc_islands\Ssr\IslandSsr::preRender() once the
   * generic checks passed, before the slots are rendered. The place for data
   * and checks only this renderer knows about, so the generic SSR flow does
   * not have to.
   *
   * @param array<string, mixed> $payload
   *   The payload for SsrClientInterface::render(): renderer, ssr_module,
   *   module, export, props (object), importMap ({imports, scopes}) and
   *   fetchReplay. The slots are added after this call.
   * @param array<mixed> $element
   *   The astro_island render array.
   * @param \Drupal\Core\Render\BubbleableMetadata $cacheability
   *   Collects the cacheability of what the decision or the payload depends
   *   on; it is applied to the island whether or not it is server-rendered.
   *
   * @return array<string, mixed>|null
   *   The payload to render, or NULL to skip the server render (the island
   *   then stays client-only).
   */
  public function alterSsrPayload(array $payload, array $element, BubbleableMetadata $cacheability): ?array;

  /**
   * Adjusts the result of a successful server render before it is used.
   *
   * Called by \Drupal\sdc_islands\Ssr\IslandSsr::preRender() before
   * ::processSsrResult(), with the result as the SSR runtime or the payload
   * cache returned it. The place for per-island changes that must not be part
   * of the payload, so the payload stays cacheable across islands and
   * requests.
   *
   * @param array{html: string, requests?: array<int, array{url: string, method: string, accept: string|null}>, fallback?: array<mixed>, head?: list<array{tag: string, attributes: array<string, string>, content: string}>} $result
   *   The result of the last render round.
   * @param array<mixed> $element
   *   The astro_island render array.
   *
   * @return array{html: string, requests?: array<int, array{url: string, method: string, accept: string|null}>, fallback?: array<mixed>, head?: list<array{tag: string, attributes: array<string, string>, content: string}>}
   *   The result.
   */
  public function alterSsrResult(array $result, array $element): array;

  /**
   * Adds what the browser needs from a successful server render.
   *
   * Called by \Drupal\sdc_islands\Ssr\IslandSsr::preRender() before the SSR
   * markup is put into the island, e.g. to print hydration data next to it.
   *
   * @param array<mixed> $element
   *   The astro_island render array.
   * @param array{html: string, requests?: array<int, array{url: string, method: string, accept: string|null}>, fallback?: array<mixed>, head?: list<array{tag: string, attributes: array<string, string>, content: string}>} $result
   *   The result of the last render round.
   *
   * @return array<mixed>
   *   The element.
   */
  public function processSsrResult(array $element, array $result): array;

}

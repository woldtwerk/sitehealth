<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\IslandRenderer;

use Drupal\asset_pipeline\Asset\AssetUrlResolver;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\Component;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\Component\IslandSettings;
use Drupal\sdc_islands\ImportMap\ImportMap;

/**
 * Base class for IslandRenderer plugins. Subclasses implement create().
 *
 * An HTML-only astro_island keeps only #sdc_static_attached when IslandSsr
 * flattens it to its SSR markup. Renderers of Canvas' #type astro_island build
 * it with ::astroIsland().
 */
abstract class IslandRendererBase extends PluginBase implements IslandRendererInterface, ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup|string {
    $definition = $this->getPluginDefinition();
    $label = \is_array($definition) ? ($definition['label'] ?? NULL) : NULL;
    return $label instanceof TranslatableMarkup || \is_string($label) ? $label : $this->getPluginId();
  }

  /**
   * {@inheritdoc}
   *
   * The library of the plugin definition, whatever the directive, and the one
   * that unmounts the island when htmx removes it.
   */
  public function libraries(?string $directive): array {
    $definition = $this->getPluginDefinition();
    $library = \is_array($definition) ? ($definition['library'] ?? NULL) : NULL;
    return \is_string($library) && $library !== '' ? [$library, 'sdc_islands/htmx_unmount'] : ['sdc_islands/htmx_unmount'];
  }

  /**
   * {@inheritdoc}
   *
   * The generic payload, unchanged.
   */
  public function alterSsrPayload(array $payload, array $element, BubbleableMetadata $cacheability): ?array {
    return $payload;
  }

  /**
   * {@inheritdoc}
   *
   * The result, unchanged.
   */
  public function alterSsrResult(array $result, array $element): array {
    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * Nothing to add.
   */
  public function processSsrResult(array $element, array $result): array {
    return $element;
  }

  /**
   * Builds the #type astro_island of one placed component.
   *
   * The one place that wires a compiled source into an island, so every
   * astro_island renderer gets the same module preloads, styles, import map,
   * server module and cacheability:
   * - modulepreloads of the module's static imports, only with a client
   *   directive: an HTML-only island is flattened by IslandSsr and loads no
   *   module;
   * - the source's styles library (asset_pipeline/styles.*), in #attached and
   *   in #sdc_static_attached, so the CSS survives flattening; a library also
   *   travels with deferred fragments and BigPipe placeholders;
   * - the import map, also for HTML only: if SSR fails, IslandSsr falls back
   *   to a client-only island, which needs it;
   * - #sdc_ssr_module, the server build of a SourceCompiler source, when it
   *   differs from the browser module;
   * - #sdc_title when the component opts in to setting the page title
   *   (thirdPartySettings.sdc_islands.title in its component.yml);
   * - #sdc_source, the source file, which IslandSsr looks up the
   *   translations of the island's Drupal.t() strings for.
   *
   * The browser needs no attachment for Drupal.t(): Canvas' island runtime
   * depends on core/drupal, which brings locale's translation file as a
   * classic script that runs before any island module.
   *
   * @param \Drupal\Core\Plugin\Component $component
   *   The component.
   * @param string $source
   *   The absolute path of the component's source file.
   * @param array<string, mixed> $props
   *   The declared props, keyed by name.
   * @param array<string, mixed> $slots
   *   The declared, non-empty slots, keyed by name.
   * @param string|null $directive
   *   The resolved ClientDirective plugin ID, NULL for HTML only.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   The cacheability collected so far; applied to the returned element.
   * @param \Drupal\asset_pipeline\Asset\AssetUrlResolver $asset_url_resolver
   *   Looks up the compiled module, its preloads and its styles.
   * @param \Drupal\sdc_islands\ImportMap\ImportMap $import_map
   *   The import map the island attaches.
   *
   * @return array<mixed>
   *   The astro_island render array.
   */
  protected function astroIsland(
    Component $component,
    string $source,
    array $props,
    array $slots,
    ?string $directive,
    CacheableMetadata $cacheability,
    AssetUrlResolver $asset_url_resolver,
    ImportMap $import_map,
  ): array {
    $island_attributes = ['data-component-id' => $component->getPluginId()];
    if ($directive !== NULL) {
      $island_attributes['client'] = $directive;
    }
    $compiled = $asset_url_resolver->lookup($source);
    $library = $compiled['library'] ?? NULL;
    // Canvas preloads the island module; its shared chunks would otherwise
    // load one import level later. A server-only island (no directive) is
    // flattened to HTML by IslandSsr and loads nothing.
    $preloads = [];
    foreach ($directive === NULL ? [] : $compiled['preloads'] ?? [] as $url) {
      $preloads[] = [
        ['#tag' => 'link', '#attributes' => ['rel' => 'modulepreload', 'href' => $url]],
        'asset_pipeline_preload:' . $url,
      ];
    }
    $build = [
      '#type' => 'astro_island',
      '#name' => $component->getPluginId(),
      '#component_url' => $compiled['url'] ?? NULL,
      '#props' => $props,
      '#slots' => $slots,
      '#framework' => $this->getPluginId(),
      '#attributes' => $island_attributes,
      // The import map stays attached even for HTML only: if SSR fails,
      // IslandSsr falls back to a working client-only island, which needs it.
      '#attached' => [
        'import_maps' => $import_map->get($this->getPluginId()),
        'html_head' => $preloads,
      ] + ($library !== NULL ? ['library' => [$library]] : []),
      '#sdc_client' => $directive,
      '#sdc_server_only' => $directive === NULL,
      '#sdc_source' => $source,
    ];
    if ($library !== NULL) {
      $build['#sdc_static_attached'] = ['library' => [$library]];
    }
    $definition = $this->getPluginDefinition();
    if ($compiled !== NULL && \is_array($definition) && \is_string($definition['compiler'] ?? NULL)) {
      $server = $asset_url_resolver->serverUrl($source);
      if ($server !== NULL && $server !== $compiled['url']) {
        $build['#sdc_ssr_module'] = $server;
      }
    }
    if ((IslandSettings::fromDefinition($component->getPluginDefinition())['title'] ?? FALSE) === TRUE) {
      $build['#sdc_title'] = TRUE;
    }
    // The compiled URLs, in the island and in the map, change with every
    // build.
    $cacheability->addCacheableDependency($asset_url_resolver->getCacheableMetadata())
      ->addCacheableDependency($import_map->getCacheableMetadata())
      ->applyTo($build);
    return $build;
  }

}

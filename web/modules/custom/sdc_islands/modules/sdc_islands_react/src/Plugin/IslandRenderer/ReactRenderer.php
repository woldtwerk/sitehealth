<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_react\Plugin\IslandRenderer;

use Drupal\asset_pipeline\Asset\AssetUrlResolver;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Plugin\Component;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\Attribute\IslandRenderer;
use Drupal\sdc_islands\ImportMap\ImportMap;
use Drupal\sdc_islands\IslandRenderer\IslandRendererBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * React 19 islands: Canvas' #type astro_island with React's own client.
 *
 * NAME.react.tsx / NAME.react.jsx, compiled by the "react" SourceCompiler with
 * React bundled in (Canvas maps "react" to Preact). The island's renderer-url
 * is js/client.react.tsx instead of Canvas' Preact client; it is built in the
 * same run as the islands, so all of them share one React. IslandSsr renders
 * the island with ssr/renderers/react.mjs.
 *
 * React's server markup carries Suspense boundary comments (<!--$-->,
 * <!--/$-->), which core htmx drops from a server:defer fragment;
 * preserve_markup makes sdc_islands_defer send the fragment with its
 * comments intact.
 */
#[IslandRenderer(
  id: 'react',
  label: new TranslatableMarkup('React'),
  extensions: ['react.tsx', 'react.jsx'],
  ssr_module: 'ssr/renderers/react.mjs',
  library: 'canvas/astro.hydration',
  weight: -10,
  preserve_markup: TRUE,
  compiler: 'react',
)]
final class ReactRenderer extends IslandRendererBase {

  /**
   * The loader library of each directive Canvas' Astro bundle does not ship.
   */
  private const DIRECTIVE_LIBRARIES = [
    'idle' => 'sdc_islands/astro_directives',
    'visible' => 'sdc_islands/astro_directives',
  ];

  /**
   * The identifierPrefix of every server render, see ::alterSsrPayload().
   *
   * Letters and digits only, so React prints it unescaped wherever it uses
   * the prefix.
   */
  private const ID_PREFIX_PLACEHOLDER = 'sdcReactIdPrefix7f3c9e';

  /**
   * The URL of js/client.react.tsx in the current build, once looked up.
   */
  protected ?string $clientUrl = NULL;

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\asset_pipeline\Asset\AssetUrlResolver $assetUrlResolver
   *   Looks up the compiled modules.
   * @param \Drupal\sdc_islands\ImportMap\ImportMap $importMap
   *   The import map the island attaches.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleExtensionList
   *   Locates js/client.react.tsx.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly AssetUrlResolver $assetUrlResolver,
    protected readonly ImportMap $importMap,
    protected readonly ModuleExtensionList $moduleExtensionList,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $asset_url_resolver = $container->get('asset_pipeline.asset_url_resolver');
    $import_map = $container->get('sdc_islands.import_map');
    $module_extension_list = $container->get('extension.list.module');
    \assert(
      $asset_url_resolver instanceof AssetUrlResolver
      && $import_map instanceof ImportMap
      && $module_extension_list instanceof ModuleExtensionList
    );
    return new static($configuration, $plugin_id, $plugin_definition, $asset_url_resolver, $import_map, $module_extension_list);
  }

  /**
   * {@inheritdoc}
   *
   * Points the island at React's client: as renderer-url, and in the
   * render-blocking script a client-only island prints (Canvas' default would
   * load its Preact client there). Islands with server markup drop that
   * script (IslandSsr); with a directive the client is preloaded.
   *
   * Every island is a React root of its own, so useId() would start at the
   * same ID in each of them. A random "prefix" attribute (Astro's name) is the
   * client's identifierPrefix and replaces the server render's placeholder
   * (::alterSsrResult()); it is cached with the island's SSR markup.
   */
  public function build(
    Component $component,
    string $source,
    array $props,
    array $slots,
    ?string $directive,
    CacheableMetadata $cacheability,
  ): array {
    $build = $this->astroIsland(
      $component,
      $source,
      $props,
      $slots,
      $directive,
      $cacheability,
      $this->assetUrlResolver,
      $this->importMap
    );
    $client = $this->clientUrl ??= $this->assetUrlResolver->url(
      $this->moduleExtensionList->getPath('sdc_islands_react') . '/js/client.react.tsx'
    );
    if ($client === NULL) {
      return $build;
    }
    \assert(\is_array($build['#attributes']));
    $build['#attributes']['prefix'] = 'r' . bin2hex(random_bytes(4));
    $build['#attributes']['renderer-url'] = $client;
    $build['#inner_html'] = '<script type="module" src="' . Html::escape($client) . '" blocking="render"></script>'
      . '<script type="module" src="{{ __aie_component_url }}" blocking="render"></script>';
    if ($directive !== NULL) {
      $preload = [
        ['#tag' => 'link', '#attributes' => ['rel' => 'modulepreload', 'href' => $client]],
        'asset_pipeline_preload:' . $client,
      ];
      BubbleableMetadata::createFromRenderArray($build)->addAttachments(['html_head' => [$preload]])->applyTo($build);
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   *
   * A fixed useId() prefix instead of the island's random one (::build()),
   * so the payload, and with it the payload cache, is the same for every
   * render of the island.
   */
  public function alterSsrPayload(array $payload, array $element, BubbleableMetadata $cacheability): array {
    if ($this->idPrefix($element) !== NULL) {
      $payload['identifierPrefix'] = self::ID_PREFIX_PLACEHOLDER;
    }
    return $payload;
  }

  /**
   * {@inheritdoc}
   *
   * Puts the island's own useId() prefix in place of the placeholder, in the
   * markup and in the head tags React hoisted out of it.
   */
  public function alterSsrResult(array $result, array $element): array {
    $prefix = $this->idPrefix($element);
    if ($prefix === NULL) {
      return $result;
    }
    $result['html'] = str_replace(self::ID_PREFIX_PLACEHOLDER, $prefix, $result['html']);
    if (isset($result['head'])) {
      $result['head'] = array_map(static fn (array $tag): array => [
        'tag' => $tag['tag'],
        'attributes' => str_replace(self::ID_PREFIX_PLACEHOLDER, $prefix, $tag['attributes']),
        'content' => str_replace(self::ID_PREFIX_PLACEHOLDER, $prefix, $tag['content']),
      ], $result['head']);
    }
    return $result;
  }

  /**
   * The island's useId() prefix, set by ::build().
   *
   * @param array<mixed> $element
   *   The astro_island render array.
   *
   * @return string|null
   *   The prefix, or NULL if the island has none.
   */
  private function idPrefix(array $element): ?string {
    $attributes = $element['#attributes'] ?? NULL;
    $prefix = \is_array($attributes) ? ($attributes['prefix'] ?? NULL) : NULL;
    return \is_string($prefix) ? $prefix : NULL;
  }

  /**
   * {@inheritdoc}
   *
   * Canvas' Astro runtime, plus the loader of a directive Canvas' Astro
   * bundle does not ship (idle, visible).
   */
  public function libraries(?string $directive): array {
    $libraries = parent::libraries($directive);
    if ($directive !== NULL && isset(self::DIRECTIVE_LIBRARIES[$directive])) {
      $libraries[] = self::DIRECTIVE_LIBRARIES[$directive];
    }
    return $libraries;
  }

}

<?php

/**
 * @file
 * Hooks of SDC islands.
 */

use Drupal\Core\Template\Attribute;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alter the render array that {{ island() }} returns for a component.
 *
 * Runs after the IslandRenderer plugin built it, and before anything is
 * rendered: server rendering happens later, in the pre-render callbacks of the
 * returned element, so replacing the array skips it. This is how
 * sdc_islands_defer prints a placeholder for server:defer instead of the
 * island.
 *
 * @param array<string, mixed> $build
 *   The render array of the island.
 * @param array<string, mixed> $context
 *   - component: the \Drupal\Core\Plugin\Component.
 *   - renderer: the \Drupal\sdc_islands\IslandRenderer\IslandRendererInterface
 *     that built it.
 *   - source: the absolute path of the component's source file.
 *   - props: the declared props, keyed by name.
 *   - slots: the declared, non-empty slots, keyed by name.
 *   - directive: the resolved ClientDirective plugin ID, NULL for HTML only.
 *   - attributes: the placement's \Drupal\Core\Template\Attribute, or NULL.
 */
function hook_sdc_islands_island_alter(array &$build, array $context): void {
  if ($context['directive'] === NULL && $context['attributes'] instanceof Attribute) {
    $build['#cache']['tags'][] = 'my_module:static_islands';
  }
}

/**
 * Alter the definitions of IslandRenderer plugins.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_sdc_islands_island_renderer_info_alter(array &$definitions): void {
  $definitions['lit']['extensions'][] = 'lit.ts';
}

/**
 * Alter the definitions of client directives (MODULE.client_directives.yml).
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The definitions, keyed by directive ID.
 */
function hook_sdc_islands_client_directive_info_alter(array &$definitions): void {
  $definitions['visible']['defers_hydration'] = FALSE;
}

/**
 * Alter the import map that islands attach and render with.
 *
 * ImportMap::get() starts from the page's import map (library entries,
 * importmap_polyfill) and lets renderer modules add entries their framework
 * builds outside the library system. Elements attach the result as
 * #attached['import_maps'], which is merged into the page's one map, and the
 * SSR runtime resolves bare specifiers through it, exactly like the browser.
 *
 * Every full HTML page gets the map for NULL, so islands that htmx swaps in
 * later find their imports: add the entries of every renderer for NULL.
 * The result is cached in cache.data (tags 'library_info' and the asset
 * build's).
 *
 * The map is read per element, so implementations should be cheap and must not
 * vary by request: entries may only change with an asset build (covered by
 * ImportMap::getCacheableMetadata()) or a cache rebuild.
 *
 * Add entries only for the renderer's own islands: every attached entry ends
 * up in the page's map, and other renderers' islands never import them. Only
 * what the started modules import statically is preloaded (ModuleGraph).
 *
 * @param array{imports: array<string, string>, scopes: array<string, array<string, string>>} $import_map
 *   The map with URLs, keyed by specifier (and scope).
 * @param string|null $renderer
 *   The IslandRenderer plugin ID the map is for, NULL for a map that serves
 *   every renderer.
 */
function hook_sdc_islands_import_map_alter(array &$import_map, ?string $renderer): void {
  if ($renderer === NULL || $renderer === 'my_framework') {
    $import_map['imports'] = ['my-framework' => '/libraries/my-framework/index.js'] + $import_map['imports'];
  }
}

/**
 * Alter the definitions of SsrTransport plugins.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_sdc_islands_ssr_transport_info_alter(array &$definitions): void {
  unset($definitions['cli']);
}

/**
 * Alter the definitions of SsrRuntime plugins.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_sdc_islands_ssr_runtime_info_alter(array &$definitions): void {
  unset($definitions['bun']);
}

/**
 * @} End of "addtogroup hooks".
 */

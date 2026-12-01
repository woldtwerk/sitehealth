<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\ImportMap;

use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Template\Attribute;

/**
 * Attaches the modules an island starts, for their modulepreloads.
 *
 * The last pre-render callback of #type astro_island (SsrHooks), so it sees
 * the island as it reaches the page: every renderer's renderer-url override,
 * Canvas' default renderer and Canvas code components alike. An HTML-only
 * island that IslandSsr flattened to markup starts no module; one whose server
 * render failed stays a client-only island and does. A deferred island is a
 * placeholder here, not an astro_island: it loads lazily.
 *
 * AttachedImportMapProcessor preloads the static imports of the attached
 * modules (#attached['sdc_islands_modules']), see ModuleGraph.
 */
final class IslandModules implements TrustedCallbackInterface {

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['preRender'];
  }

  /**
   * Attaches the island's component module and renderer client.
   *
   * @param array<mixed> $element
   *   The astro_island render array, after Canvas' and IslandSsr's callbacks.
   *
   * @return array<mixed>
   *   The element.
   */
  public static function preRender(array $element): array {
    $inline = \is_array($element['inline-template'] ?? NULL) ? $element['inline-template'] : NULL;
    $context = \is_array($inline['#context'] ?? NULL) ? $inline['#context'] : NULL;
    $attributes = $context['__aie_attributes'] ?? NULL;
    if (!empty($element['#preview']) || !$attributes instanceof Attribute) {
      return $element;
    }
    $modules = [];
    foreach (['component-url', 'renderer-url'] as $name) {
      $value = $attributes[$name]?->value();
      if (\is_string($value) && $value !== '') {
        $modules[] = $value;
      }
    }
    // Canvas' default inner HTML loads its renderer with blocking="render",
    // also when the island names another renderer. SSR markup replaces it.
    $renderer = $context['__aie_renderer'] ?? NULL;
    if (\is_string($renderer)
      && \is_string($element['#inner_html'] ?? NULL)
      && str_contains($element['#inner_html'], '__aie_renderer')
    ) {
      $modules[] = $renderer;
    }
    if ($modules !== []) {
      BubbleableMetadata::createFromRenderArray($element)
        ->addAttachments(['sdc_islands_modules' => array_values(array_unique($modules))])
        ->applyTo($element);
    }
    return $element;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_virtual_template\Component;

use Drupal\sdc_islands\Component\ComponentSource;

/**
 * Synthesizes {{ island() }} for JS-backed SDCs without a NAME.twig file.
 *
 * SDC requires a template for every component, but a component whose markup
 * is a JS module needs nothing more than a one-line delegation into island()
 * (see FrontendTwigExtension). The convention is derived from the component
 * directory:
 * - a real NAME.twig file always wins, so components that need server markup
 *   keep one;
 * - a sibling source file of an IslandRenderer plugin (ComponentSource) gets
 *   {{ island() }}; the renderer and its settings (e.g. a custom element
 *   tag) are resolved when it renders, so nothing from the definition enters
 *   the Twig source.
 *
 * Both the plugin manager (which needs a template name) and the Twig loader
 * (which needs the source) use this class, so the convention lives in one
 * place.
 */
final class VirtualTwigTemplate {

  public function __construct(
    private readonly ComponentSource $componentSource,
  ) {}

  /**
   * The Twig source for a component without a real template file.
   *
   * @param array<string, mixed> $definition
   *   The component plugin definition. Needs 'path' and 'machineName'.
   *
   * @return string|null
   *   The one-line Twig source, or NULL if no renderer has a source file for
   *   the component (or it has a real template file, which takes
   *   precedence). The trailing newline matches the template files this
   *   replaces, so rendering is unchanged.
   */
  public function getSource(array $definition): ?string {
    $path = $definition['path'] ?? NULL;
    $machine_name = $definition['machineName'] ?? NULL;
    if (!\is_string($path) || !\is_string($machine_name) || $path === '' || $machine_name === '') {
      return NULL;
    }

    // A real template wins: such a component renders server markup itself.
    if (is_file(\sprintf('%s/%s.twig', $path, $machine_name))) {
      return NULL;
    }

    // No Twig file and no JS renderer: let core fail with its own error.
    return $this->componentSource->findInDirectory($path, $machine_name) !== NULL ? "{{ island() }}\n" : NULL;
  }

}

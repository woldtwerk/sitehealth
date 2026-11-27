<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Component;

use Drupal\asset_pipeline\SourceCompiler\SourceCompilerPluginManager;
use Drupal\Core\Plugin\Component;
use Drupal\sdc_islands\IslandRenderer\IslandRendererPluginManager;

/**
 * Finds a component's JS source and the renderer that runs it.
 *
 * The source is NAME.<extension> next to NAME.component.yml, for the
 * extensions the IslandRenderer plugins declare, tried in the renderers'
 * weight order: the first renderer with an existing file wins. Only exact
 * same-name siblings count: NAME.ts next to OTHER.tsx is a module imported by
 * the island, not the island itself. A file also has to be compiled by the
 * renderer's SourceCompiler ("compiler" of the attribute; none for a file no
 * compiler claims), so NAME.tsx goes to Preact or Solid depending on the
 * nearest tsconfig, and NAME.solid.tsx never to Preact.
 *
 * Used when rendering (island()), when synthesizing templates and when the
 * asset pipeline collects its build entries, so all of them agree on which
 * file a component runs. It reads renderer definitions only, never the SDC
 * plugin manager, which may itself depend on this class.
 */
final class ComponentSource {

  public function __construct(
    private readonly IslandRendererPluginManager $renderers,
    private readonly SourceCompilerPluginManager $compilers,
  ) {}

  /**
   * The component's source file and its renderer.
   *
   * @param \Drupal\Core\Plugin\Component $component
   *   The component.
   *
   * @return array{renderer: string, path: string}|null
   *   The renderer plugin ID and the absolute file path, or NULL when no
   *   renderer has a source file in the component directory.
   */
  public function find(Component $component): ?array {
    return $this->findInDirectory($component->metadata->path, $component->machineName);
  }

  /**
   * The source file and renderer of a component directory.
   *
   * @param string $path
   *   The component directory.
   * @param string $machine_name
   *   The component machine name.
   *
   * @return array{renderer: string, path: string}|null
   *   The renderer plugin ID and the absolute file path, or NULL.
   */
  public function findInDirectory(string $path, string $machine_name): ?array {
    if ($path === '' || $machine_name === '') {
      return NULL;
    }
    foreach ($this->renderers->getDefinitions() as $definition) {
      $extensions = \is_array($definition) && \is_array($definition['extensions'] ?? NULL) ? $definition['extensions'] : [];
      foreach (array_filter($extensions, \is_string(...)) as $extension) {
        $file = $path . '/' . $machine_name . '.' . $extension;
        if (!is_file($file)) {
          continue;
        }
        $renderer = $this->rendererFor($file);
        if ($renderer !== NULL) {
          return ['renderer' => $renderer, 'path' => $file];
        }
      }
    }
    return NULL;
  }

  /**
   * The renderer that runs a source file.
   *
   * The first renderer in weight order that declares the file's extension and
   * whose "compiler" is the one the file is compiled with, so a plain NAME.jsx
   * goes to Preact unless a Solid tsconfig claims it.
   *
   * @param string $absolute_path
   *   The absolute path of the source file.
   *
   * @return string|null
   *   The renderer plugin ID, NULL when no renderer runs the file.
   */
  public function rendererFor(string $absolute_path): ?string {
    $name = basename($absolute_path);
    $compiler = NULL;
    $looked_up = FALSE;
    foreach ($this->renderers->getDefinitions() as $id => $definition) {
      if (!\is_array($definition)) {
        continue;
      }
      $extensions = \is_array($definition['extensions'] ?? NULL) ? array_filter($definition['extensions'], \is_string(...)) : [];
      // Extensions can have several parts ("react.tsx").
      if (array_filter($extensions, static fn (string $extension): bool => str_ends_with($name, '.' . $extension)) === []) {
        continue;
      }
      if (!$looked_up) {
        $compiler = $this->compilers->compilerFor($absolute_path);
        $looked_up = TRUE;
      }
      $renderer_compiler = \is_string($definition['compiler'] ?? NULL) ? $definition['compiler'] : NULL;
      if ($renderer_compiler === $compiler) {
        return (string) $id;
      }
    }
    return NULL;
  }

}

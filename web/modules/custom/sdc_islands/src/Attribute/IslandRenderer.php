<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines an IslandRenderer plugin: a JS framework that renders components.
 *
 * A component uses the first renderer, by weight, that has a source file
 * NAME.<extension> next to its NAME.component.yml and whose "compiler" is the
 * SourceCompiler that file is compiled by.
 *
 * Plugin namespace: Plugin\IslandRenderer.
 *
 * @see \Drupal\sdc_islands\IslandRenderer\IslandRendererInterface
 * @see \Drupal\sdc_islands\IslandRenderer\IslandRendererPluginManager
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class IslandRenderer extends Plugin {

  /**
   * Constructs an IslandRenderer attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The name shown in the UI.
   * @param list<string> $extensions
   *   The source file extensions this renderer runs, without the dot, e.g.
   *   ['tsx', 'jsx'].
   * @param string $ssr_module
   *   The server renderer, an ES module relative to the providing extension.
   *   It must live in an "ssr/renderers/" directory: the SSR runtime loads no
   *   renderer module from anywhere else (see ssr/resolve.mjs).
   * @param string|null $library
   *   (optional) The library that runs the renderer's islands in the browser.
   * @param int $weight
   *   (optional) Renderers with a lower weight are tried first, so a component
   *   with both NAME.tsx and NAME.ts gets the more specific renderer.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) A short description.
   * @param bool $preserve_markup
   *   (optional) Whether the server markup must reach the browser exactly as
   *   rendered for hydration: HTML comments that mark hydration boundaries
   *   (Lit's `<!--lit-part-->`, Solid's `<!--$-->`, Vue's and Svelte's
   *   `<!--[-->`, React's Suspense `<!--$-->`) and Declarative Shadow DOM
   *   (`<template shadowrootmode>`). Core htmx's Document.parseHTMLUnsafe()
   *   drops both, so code that moves rendered islands around reads this
   *   flag: sdc_islands_defer sends a deferred fragment of such a renderer
   *   JSON-encoded in a script and parses it in the browser with
   *   setHTMLUnsafe().
   * @param string|null $compiler
   *   (optional) The asset_pipeline SourceCompiler plugin ID the source file
   *   must be compiled by, e.g. "solid". NULL for a file no SourceCompiler
   *   claims (plain esbuild/Bun transpiling, e.g. Preact's .tsx). A source
   *   file only counts for this renderer when the compiler that
   *   SourceCompilerPluginManager::compilerFor() picks for it is this one, so
   *   two renderers can share an extension (tsx: Preact or Solid, decided by
   *   the nearest tsconfig).
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly array $extensions,
    public readonly string $ssr_module,
    public readonly ?string $library = NULL,
    public readonly int $weight = 0,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly bool $preserve_markup = FALSE,
    public readonly ?string $compiler = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}

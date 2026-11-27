<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a SourceCompiler plugin: builds the sources of one framework.
 *
 * Unlike the one active Transpiler, every SourceCompiler is active: it builds
 * the entries it matches (SourceCompilerMatcher), the transpiler builds the
 * rest.
 *
 * Plugin namespace: Plugin\SourceCompiler.
 *
 * @see \Drupal\asset_pipeline\SourceCompiler\SourceCompilerInterface
 * @see \Drupal\asset_pipeline\SourceCompiler\SourceCompilerPluginManager
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class SourceCompiler extends Plugin {

  /**
   * Constructs a SourceCompiler attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The name shown in the UI.
   * @param list<string> $suffixes
   *   (optional) The file name suffixes this compiler builds, with the
   *   leading dot, e.g. ".vue" or ".solid.tsx". A suffix always wins.
   * @param list<string> $jsx_import_sources
   *   (optional) The tsconfig "jsxImportSource" values that select this
   *   compiler for a plain .tsx/.jsx file.
   * @param string $transform
   *   (optional) The transform ES module, relative to the providing module.
   *   The manager resolves it relative to the Drupal root.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly array $suffixes = [],
    public readonly array $jsx_import_sources = [],
    public readonly string $transform = '',
    public readonly ?string $deriver = NULL,
  ) {}

}

<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\SourceCompiler;

/**
 * The one rule that decides which SourceCompiler builds a source.
 *
 * Pure, so the Builder (which already has the compiler options of each
 * directory) and SourceCompilerPluginManager::compilerFor() share it.
 */
final class SourceCompilerMatcher {

  /**
   * The ID of the compiler that builds a source, NULL for the transpiler.
   *
   * The longest matching suffix wins ("x.solid.tsx" over a ".tsx" compiler).
   * Without one, a .tsx/.jsx file goes to the compiler that lists its
   * tsconfig "jsxImportSource".
   *
   * @param string $path
   *   The source path.
   * @param array<string, mixed> $compiler_options
   *   The emitting compiler options of the source's directory, see
   *   OptionsFactory::compilerOptions().
   * @param array<string, array<string, mixed>> $definitions
   *   The SourceCompiler definitions, keyed by plugin ID.
   */
  public static function match(string $path, array $compiler_options, array $definitions): ?string {
    $match = NULL;
    $length = 0;
    foreach ($definitions as $id => $definition) {
      foreach ((array) ($definition['suffixes'] ?? []) as $suffix) {
        if (\is_string($suffix) && \strlen($suffix) > $length && str_ends_with($path, $suffix)) {
          $match = (string) $id;
          $length = \strlen($suffix);
        }
      }
    }
    if ($match !== NULL || !preg_match('/\.[jt]sx$/', $path)) {
      return $match;
    }
    $source = $compiler_options['jsxImportSource'] ?? NULL;
    foreach ($definitions as $id => $definition) {
      if (\in_array($source, (array) ($definition['jsx_import_sources'] ?? []), TRUE)) {
        return (string) $id;
      }
    }
    return NULL;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\TypeScript;

/**
 * Reads the tsconfig.json chain that applies to a source directory.
 *
 * The same files the editor uses, so editor and compiled output agree on JSX
 * and decorator settings.
 */
final class TsconfigReader {

  public function __construct(
    private readonly string $appRoot,
  ) {}

  /**
   * Reads compilerOptions from the nearest tsconfig.json, following "extends".
   *
   * @param string $directory
   *   An absolute directory.
   *
   * @return array<mixed>
   *   The merged compiler options.
   */
  public function compilerOptions(string $directory): array {
    $options = [];
    foreach ($this->tsconfigChain($directory) as $data) {
      // Chain is ordered base first, so nearer files override.
      $options = (\is_array($data['compilerOptions'] ?? NULL) ? $data['compilerOptions'] : []) + $options;
    }
    return $options;
  }

  /**
   * The paths of the tsconfig files that apply to a directory, base first.
   *
   * @return list<string>
   *   Absolute paths.
   */
  public function files(string $directory): array {
    return array_keys($this->tsconfigChain($directory));
  }

  /**
   * Parsed tsconfig files, base first, keyed by path.
   *
   * Only relative "extends" (a single file) are followed; package names
   * ("@tsconfig/…") are not resolved.
   *
   * @return array<string, array<mixed>>
   *   The parsed files.
   */
  private function tsconfigChain(string $directory): array {
    $chain = [];
    $file = $this->tsconfigPath($directory);
    while ($file !== NULL && !isset($chain[$file])) {
      // Strip comments and trailing commas; strings containing "//" (URLs)
      // are preserved by matching string literals first.
      $json = preg_replace_callback(
        '#("(?:\\\\.|[^"\\\\])*")|//[^\n]*|/\*.*?\*/#s',
        static fn(array $m) => $m[1] ?? '',
        (string) file_get_contents($file)
      );
      $json = preg_replace('/,\s*([}\]])/', '$1', (string) $json);
      $data = json_decode((string) $json, TRUE);
      $chain[$file] = \is_array($data) ? $data : [];
      $extends = $chain[$file]['extends'] ?? NULL;
      $next = \is_string($extends) && str_starts_with($extends, '.') ? realpath(\dirname($file) . '/' . $extends) : FALSE;
      $file = $next !== FALSE ? $next : NULL;
    }
    return array_reverse($chain, TRUE);
  }

  /**
   * The nearest tsconfig.json, searched up to the project root.
   */
  private function tsconfigPath(string $directory): ?string {
    $stop = \dirname($this->appRoot);
    for ($dir = $directory; strlen($dir) >= strlen($stop); $dir = \dirname($dir)) {
      if (is_file($dir . '/tsconfig.json')) {
        return $dir . '/tsconfig.json';
      }
      if ($dir === '/' || $dir === '.') {
        break;
      }
    }
    return NULL;
  }

}

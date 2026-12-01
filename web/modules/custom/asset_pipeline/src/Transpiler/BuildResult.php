<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Transpiler;

/**
 * The output of one bundle run, normalized from the tool's metafile.
 *
 * All output paths are relative to BuildRequest::$outputDirectory, all input
 * paths relative to BuildRequest::$rootDirectory.
 */
final readonly class BuildResult {

  /**
   * Constructs a build result.
   *
   * @param array<string, string> $entries
   *   The output file of each entry, keyed by the entry path.
   * @param array<string, list<string>> $imports
   *   The static imports (import statements, not import()) of each output
   *   that are other outputs, keyed by output path: the preload graph.
   * @param list<string> $inputs
   *   Every source file the bundle read.
   * @param array<string, string> $serverEntries
   *   The server output file of each entry, keyed by the entry path; only
   *   SourceCompiler plugins build one.
   * @param array<string, string> $styles
   *   The CSS bundle of each entry that imports CSS, keyed by the entry path.
   * @param array<string, list<string>> $sources
   *   The source files bundled into each output, keyed by output path.
   */
  public function __construct(
    public array $entries,
    public array $imports,
    public array $inputs,
    public array $serverEntries = [],
    public array $styles = [],
    public array $sources = [],
  ) {}

  /**
   * This browser result with the entries and inputs of a server pass.
   *
   * The server outputs' imports stay out of $imports, the browser's preload
   * graph, and their sources out of $sources; the server pass has no styles.
   *
   * @param \Drupal\asset_pipeline\Transpiler\BuildResult $server
   *   The result of the server pass.
   */
  public function withServer(self $server): self {
    return new self(
      $this->entries,
      $this->imports,
      array_values(array_unique([...$this->inputs, ...$server->inputs])),
      $server->entries,
      $this->styles,
      $this->sources,
    );
  }

  /**
   * Normalizes an esbuild-format metafile (other bundlers write it too).
   *
   * The tools differ only in the base of output paths: esbuild writes them
   * relative to the working directory, others relative to the output
   * directory. Entry points and inputs are relative to the working directory.
   *
   * @param array<mixed> $metafile
   *   The decoded metafile.
   * @param string $output_base
   *   The directory output keys and their import paths are relative to.
   * @param \Drupal\asset_pipeline\Transpiler\BuildRequest $request
   *   The request the metafile belongs to.
   *
   * @throws \Drupal\asset_pipeline\Transpiler\TranspilerException
   *   When an entry has no output or an output is outside the directory.
   */
  public static function fromMetafile(array $metafile, string $output_base, BuildRequest $request): self {
    $out = realpath($request->outputDirectory);
    if ($out === FALSE) {
      throw new TranspilerException(\sprintf('The output directory %s does not exist.', $request->outputDirectory));
    }
    $relative = static function (string $path) use ($output_base, $out): string {
      $real = realpath(str_starts_with($path, '/') ? $path : $output_base . '/' . $path);
      if ($real === FALSE || !str_starts_with($real, $out . '/')) {
        throw new TranspilerException(\sprintf('The build reported the output %s outside of its output directory.', $path));
      }
      return substr($real, \strlen($out) + 1);
    };

    $entries = [];
    $imports = [];
    $styles = [];
    $sources = [];
    $outputs = \is_array($metafile['outputs'] ?? NULL) ? $metafile['outputs'] : [];
    foreach ($outputs as $key => $output) {
      if (!\is_string($key) || !\is_array($output) || !str_ends_with($key, '.js')) {
        // Source maps and CSS outputs are written, not looked up; an entry's
        // CSS is its cssBundle below.
        continue;
      }
      $file = $relative($key);
      $imports[$file] = [];
      foreach (\is_array($output['imports'] ?? NULL) ? $output['imports'] : [] as $import) {
        if (\is_array($import)
          && empty($import['external'])
          && ($import['kind'] ?? '') === 'import-statement'
          && \is_string($import['path'] ?? NULL)
        ) {
          $imports[$file][] = $relative($import['path']);
        }
      }
      // The sources the output bundles; with the import graph they tell
      // which sources an entry runs (Manifest::sources()).
      $sources[$file] = array_values(array_filter(array_map(
        self::inputPath(...),
        array_keys(\is_array($output['inputs'] ?? NULL) ? $output['inputs'] : [])
      )));
      if (\is_string($output['entryPoint'] ?? NULL)) {
        $entry = ltrim(preg_replace('#^\./#', '', $output['entryPoint']) ?? '', '/');
        $entries[$entry] = $file;
        // The CSS the entry imports, directly or through its chunks.
        if (\is_string($output['cssBundle'] ?? NULL)) {
          $styles[$entry] = $relative($output['cssBundle']);
        }
      }
    }
    foreach ($request->entries as $entry) {
      if (!isset($entries[$entry])) {
        throw new TranspilerException(\sprintf('The build produced no output for the entry %s.', $entry));
      }
    }

    $inputs = array_values(array_filter(array_map(
      self::inputPath(...),
      array_keys(\is_array($metafile['inputs'] ?? NULL) ? $metafile['inputs'] : [])
    )));
    return new self($entries, $imports, $inputs, [], $styles, $sources);
  }

  /**
   * The path of a metafile input relative to the root, NULL for none.
   *
   * @param int|string $input
   *   An input key of the metafile.
   */
  private static function inputPath(int|string $input): ?string {
    // Virtual modules ("<namespace>:<name>" helpers, esbuild's "<runtime>")
    // have no file to watch.
    if (!\is_string($input) || str_contains($input, ':') || str_starts_with($input, '<')) {
      return NULL;
    }
    return preg_replace('#^\./#', '', $input) ?? $input;
  }

}

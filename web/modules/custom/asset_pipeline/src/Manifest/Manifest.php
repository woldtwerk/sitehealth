<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Manifest;

/**
 * One build: which output serves which entry, and what the build read.
 *
 * Outputs are flat file names (ManifestStorage::storeUri() locates them),
 * entry and input paths relative to the Drupal root.
 */
final readonly class Manifest {

  /**
   * The format of a build ID: a content hash of all outputs.
   */
  public const BUILD_ID_PATTERN = '/^[a-f0-9]{16}$/';

  /**
   * Constructs a manifest.
   *
   * @param string $buildId
   *   The build ID: a hash of the published file list.
   * @param string $options
   *   The fingerprint of the options and transpiler that produced the build.
   * @param string $transpiler
   *   The ID of the transpiler that produced the build.
   * @param int $created
   *   The Unix time of the build.
   * @param array<string, string> $entries
   *   The output file of each entry, keyed by entry path.
   * @param array<string, list<string>> $imports
   *   The static imports of each output that are other outputs.
   * @param array<string, string> $inputs
   *   The fingerprint of each file (and directory) the build read, keyed by
   *   path.
   * @param array<string, string> $stylesheets
   *   The compiled file of each source of a build-time CSS preprocessor;
   *   '' when compiling it failed. Keyed by source path.
   * @param list<string> $stylesheetCandidates
   *   Every library stylesheet the build checked for preprocessor sources;
   *   one not listed here is unknown to the build.
   * @param array<string, string> $server
   *   The server output file of each entry a SourceCompiler built, keyed by
   *   entry path. Other entries use their browser output on the server too.
   * @param array<string, string> $styles
   *   The CSS bundle of each entry that imports CSS, keyed by entry path.
   *   Each is served as the library styleLibrary() names.
   * @param array<string, list<string>> $sources
   *   The source files bundled into each browser output, keyed by output
   *   file.
   * @param list<string> $files
   *   Every output file of the build, sorted. A cache flush refreshes these
   *   (and the stylesheets), so core's clean-up keeps them.
   */
  public function __construct(
    public string $buildId,
    public string $options,
    public string $transpiler,
    public int $created,
    public array $entries,
    public array $imports,
    public array $inputs,
    public array $stylesheets = [],
    public array $stylesheetCandidates = [],
    public array $server = [],
    public array $styles = [],
    public array $sources = [],
    public array $files = [],
  ) {}

  /**
   * Restores a manifest from its JSON array, NULL when it is malformed.
   *
   * @param mixed $data
   *   The decoded manifest.json.
   */
  public static function fromArray(mixed $data): ?self {
    if (!\is_array($data)
      || !\is_string($data['build'] ?? NULL) || !preg_match(self::BUILD_ID_PATTERN, $data['build'])
      || !\is_array($data['entries'] ?? NULL) || !\is_array($data['imports'] ?? NULL) || !\is_array($data['inputs'] ?? NULL)) {
      return NULL;
    }
    $entries = [];
    foreach ($data['entries'] as $entry => $file) {
      if (\is_string($file)) {
        $entries[(string) $entry] = $file;
      }
    }
    $imports = [];
    foreach ($data['imports'] as $file => $list) {
      $imports[(string) $file] = \is_array($list) ? array_values(array_filter($list, \is_string(...))) : [];
    }
    $inputs = [];
    foreach ($data['inputs'] as $path => $fingerprint) {
      if (\is_string($fingerprint)) {
        $inputs[(string) $path] = $fingerprint;
      }
    }
    $stylesheets = [];
    foreach (\is_array($data['stylesheets'] ?? NULL) ? $data['stylesheets'] : [] as $source => $file) {
      if (\is_string($file)) {
        $stylesheets[(string) $source] = $file;
      }
    }
    $candidates = \is_array($data['stylesheet_candidates'] ?? NULL)
      ? array_values(array_filter($data['stylesheet_candidates'], \is_string(...)))
      : [];
    // Both maps are new; a manifest written before them has neither.
    $maps = [];
    foreach (['server', 'styles'] as $key) {
      $maps[$key] = [];
      foreach (\is_array($data[$key] ?? NULL) ? $data[$key] : [] as $entry => $file) {
        if (\is_string($file)) {
          $maps[$key][(string) $entry] = $file;
        }
      }
    }
    $sources = [];
    foreach (\is_array($data['sources'] ?? NULL) ? $data['sources'] : [] as $file => $list) {
      $sources[(string) $file] = \is_array($list) ? array_values(array_filter($list, \is_string(...))) : [];
    }
    $files = \is_array($data['files'] ?? NULL) ? array_values(array_filter($data['files'], \is_string(...))) : [];
    return new self(
      $data['build'],
      \is_string($data['options'] ?? NULL) ? $data['options'] : '',
      \is_string($data['transpiler'] ?? NULL) ? $data['transpiler'] : '',
      \is_int($data['created'] ?? NULL) ? $data['created'] : 0,
      $entries,
      $imports,
      $inputs,
      $stylesheets,
      $candidates,
      $maps['server'],
      $maps['styles'],
      $sources,
      $files,
    );
  }

  /**
   * The manifest as written to manifest.json.
   *
   * @return array<string, mixed>
   *   The JSON-ready array.
   */
  public function toArray(): array {
    return [
      'build' => $this->buildId,
      'options' => $this->options,
      'transpiler' => $this->transpiler,
      'created' => $this->created,
      'entries' => $this->entries,
      'imports' => $this->imports,
      'inputs' => $this->inputs,
      'stylesheets' => $this->stylesheets,
      'stylesheet_candidates' => $this->stylesheetCandidates,
    ] + array_filter([
      // Left out when empty, so a build without SourceCompiler plugins or
      // CSS imports writes the manifest it always wrote. A manifest written
      // before these keys loads with empty values.
      'server' => $this->server,
      'styles' => $this->styles,
      'sources' => $this->sources,
      'files' => $this->files,
    ]);
  }

  /**
   * The output file of an entry, or NULL.
   *
   * @param string $entry
   *   The entry path relative to the Drupal root.
   */
  public function file(string $entry): ?string {
    return $this->entries[$entry] ?? NULL;
  }

  /**
   * The output file SSR imports for an entry, NULL when it has no own.
   *
   * @param string $entry
   *   The entry path relative to the Drupal root.
   *
   * @return string|null
   *   The server output; NULL for entries a
   *   transpiler built, whose browser output serves the server too.
   */
  public function serverFile(string $entry): ?string {
    return $this->server[$entry] ?? NULL;
  }

  /**
   * The CSS bundle of an entry, or NULL.
   *
   * @param string $entry
   *   The entry path relative to the Drupal root.
   */
  public function style(string $entry): ?string {
    return $this->styles[$entry] ?? NULL;
  }

  /**
   * The name of the asset_pipeline library that serves an entry's styles.
   *
   * A hash of the entry path, not of the content: the name stays the same
   * across builds, so cached render arrays, BigPipe placeholders and
   * ajax_page_state never name a library that no longer exists. The
   * library's version is the build ID.
   *
   * @param string $entry
   *   The entry path relative to the Drupal root.
   *
   * @return string
   *   The library name without the "asset_pipeline/" prefix.
   */
  public static function styleLibrary(string $entry): string {
    return 'styles.' . hash('xxh64', $entry);
  }

  /**
   * Whether the build found a stylesheet to compile, compiled or not.
   *
   * @param string $source
   *   The source path relative to the Drupal root.
   */
  public function hasStylesheet(string $source): bool {
    return isset($this->stylesheets[$source]);
  }

  /**
   * The compiled file of a stylesheet source, NULL when there is none.
   *
   * @param string $source
   *   The source path relative to the Drupal root.
   *
   * @return string|null
   *   The file; NULL when the source is unknown or compiling it failed.
   */
  public function stylesheet(string $source): ?string {
    $file = $this->stylesheets[$source] ?? '';
    return $file === '' ? NULL : $file;
  }

  /**
   * Every output an entry statically imports, directly or transitively.
   *
   * These are the files to preload: the browser would otherwise discover
   * them one level at a time.
   *
   * @param string $entry
   *   The entry path relative to the Drupal root.
   *
   * @return list<string>
   *   Output files, without the entry's own.
   */
  public function preloads(string $entry): array {
    $file = $this->file($entry);
    if ($file === NULL) {
      return [];
    }
    $seen = [$file => TRUE];
    $queue = [$file];
    while ($queue !== []) {
      foreach ($this->imports[array_shift($queue)] ?? [] as $import) {
        if (!isset($seen[$import])) {
          $seen[$import] = TRUE;
          $queue[] = $import;
        }
      }
    }
    unset($seen[$file]);
    return array_keys($seen);
  }

  /**
   * The source files an entry runs: its own and those of its static imports.
   *
   * Sources reached only through dynamic import() are not included. A
   * manifest written before the per-output sources lists the entry alone.
   *
   * @param string $entry
   *   The entry path relative to the Drupal root.
   *
   * @return list<string>
   *   Source paths relative to the Drupal root.
   */
  public function sources(string $entry): array {
    $file = $this->file($entry);
    if ($file === NULL) {
      return [];
    }
    if (!isset($this->sources[$file])) {
      return [$entry];
    }
    $sources = [];
    foreach ([$file, ...$this->preloads($entry)] as $output) {
      foreach ($this->sources[$output] ?? [] as $source) {
        $sources[$source] = TRUE;
      }
    }
    return array_keys($sources);
  }

  /**
   * The inputs that changed since the build.
   *
   * @param string $root
   *   The Drupal root the input paths are relative to.
   *
   * @return list<string>
   *   The changed, added or deleted input paths.
   */
  public function staleInputs(string $root): array {
    $stale = [];
    foreach ($this->inputs as $path => $fingerprint) {
      if (self::fingerprint($root . '/' . $path) !== $fingerprint) {
        $stale[] = $path;
      }
    }
    return $stale;
  }

  /**
   * The entry key of a path: relative to the Drupal root.
   *
   * @param string $path
   *   An absolute path or a path relative to the Drupal root.
   * @param string $root
   *   The Drupal root.
   */
  public static function entryKey(string $path, string $root): string {
    return str_starts_with($path, $root . '/') ? substr($path, \strlen($root) + 1) : ltrim($path, '/');
  }

  /**
   * A cheap file fingerprint: modification time and size, from one stat.
   *
   * Cheaper than a content hash, which dev mode would pay for every input on
   * every request. A save that keeps both within the same second is missed;
   * the next save or a build catches it.
   *
   * @param string $file
   *   An absolute path.
   */
  public static function fingerprint(string $file): string {
    clearstatcache(TRUE, $file);
    $stat = @stat($file);
    return $stat === FALSE ? 'missing' : $stat['mtime'] . ':' . $stat['size'];
  }

}

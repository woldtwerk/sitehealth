<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline_tailwind;

use Symfony\Component\Finder\Glob;

/**
 * Detects Tailwind sources and lists the files they are compiled from.
 *
 * The inputs of a source are the entry CSS file, the CSS files it imports or
 * references, the files named by its @source rules and the directories below
 * them. The asset build records them, so dev mode rebuilds when a template
 * changes or a new one appears. Nothing is memoized (FrankenPHP worker mode).
 */
final class TailwindSources {

  /**
   * Directories that never contain Tailwind sources.
   */
  private const SKIPPED_DIRECTORIES = ['node_modules', 'vendor'];

  /**
   * Constructs the helper.
   *
   * @param string $appRoot
   *   The Drupal application root.
   */
  public function __construct(
    private readonly string $appRoot,
  ) {}

  /**
   * Determines whether a CSS file needs the Tailwind CLI.
   *
   * @param string $contents
   *   The CSS file contents.
   */
  public static function needsCompilation(string $contents): bool {
    return (bool) preg_match(
      '#@tailwindcss-placeholder|@reference(?:\s|;|$)|@import\s+(?:"|\')tailwindcss#',
      $contents,
    );
  }

  /**
   * The files and directories Tailwind compiles a CSS file from.
   *
   * @param string $relative_path
   *   The CSS path relative to the application root.
   *
   * @return list<string>
   *   Paths relative to the application root, sorted; empty when the file
   *   cannot be read or is not a Tailwind source.
   */
  public function inputs(string $relative_path): array {
    $root = realpath($this->appRoot) ?: $this->appRoot;
    $file = $this->confine($root, $this->appRoot . '/' . $relative_path);
    $contents = $file !== NULL && is_file($file) ? @file_get_contents($file) : FALSE;
    if ($contents === FALSE || !self::needsCompilation($contents)) {
      return [];
    }

    $css_files = $this->collectCssGraph($root, $file);
    $sources = [];
    $excluded = [];
    foreach (array_keys($css_files) as $css_file) {
      $css_contents = @file_get_contents($css_file);
      if ($css_contents === FALSE) {
        continue;
      }
      preg_match_all('/@source\s+(not\s+)?(?:"([^"]+)"|\'([^\']+)\')/', $css_contents, $matches, PREG_SET_ORDER);
      foreach ($matches as $match) {
        $specifier = ($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? '');
        if ($specifier === '') {
          continue;
        }
        $paths = $this->expandSource($root, \dirname($css_file), $specifier);
        if (trim($match[1] ?? '') !== '') {
          $excluded += $paths;
        }
        else {
          $sources += $paths;
        }
      }
    }

    $paths = array_keys($css_files + array_diff_key($sources, $excluded));
    // Relative to the real root, so the release directory that a symlinked
    // root points at does not end up in the build manifest.
    $relative = array_map(static fn(string $path): string => substr($path, \strlen($root) + 1), $paths);
    sort($relative);
    return $relative;
  }

  /**
   * Finds the extension root for a file inside a theme or module.
   *
   * @param string $file
   *   The absolute path to a file inside the extension.
   */
  public function findExtensionRoot(string $file): string {
    $directory = \dirname($file);

    while ($directory !== $this->appRoot && str_starts_with($directory, $this->appRoot)) {
      $info_files = glob($directory . '/*.info.yml');
      if (\is_array($info_files) && $info_files !== []) {
        return $directory;
      }
      $parent = \dirname($directory);
      if ($parent === $directory) {
        break;
      }
      $directory = $parent;
    }

    return \dirname($file);
  }

  /**
   * Collects the CSS files the entry file imports or references.
   *
   * @param string $root
   *   The real application root.
   * @param string $entry
   *   The absolute path to the entry CSS file.
   *
   * @return array<string, true>
   *   CSS file paths keyed by path, including the entry file.
   */
  private function collectCssGraph(string $root, string $entry): array {
    $files = [];
    $stack = [$entry];
    while ($stack !== []) {
      $file = array_pop($stack);
      if (isset($files[$file]) || !is_file($file)) {
        continue;
      }
      $files[$file] = TRUE;

      $contents = @file_get_contents($file);
      if ($contents === FALSE) {
        continue;
      }
      foreach ($this->parseCssDependencies($root, $contents, \dirname($file)) as $dependency) {
        if (!isset($files[$dependency])) {
          $stack[] = $dependency;
        }
      }
    }

    return $files;
  }

  /**
   * Parses @import and @reference rules.
   *
   * @param string $root
   *   The real application root.
   * @param string $contents
   *   The CSS contents.
   * @param string $directory
   *   The directory of the CSS file, used to resolve relative paths.
   *
   * @return list<string>
   *   Absolute paths of existing CSS files.
   */
  private function parseCssDependencies(string $root, string $contents, string $directory): array {
    $dependencies = [];
    preg_match_all(
      '/@import\s+(?:"([^"]+)"|\'([^\']+)\')[^;]*;|@reference\s+(?:"([^"]+)"|\'([^\']+)\')/',
      $contents,
      $matches,
      PREG_SET_ORDER
    );
    foreach ($matches as $match) {
      $specifier = '';
      foreach ([1, 2, 3, 4] as $index) {
        if (($match[$index] ?? '') !== '') {
          $specifier = $match[$index];
          break;
        }
      }
      if ($specifier === '') {
        continue;
      }
      $path = $this->confine($root, $this->resolvePath($directory, $specifier));
      if ($path !== NULL && is_file($path)) {
        $dependencies[$path] = TRUE;
      }
    }

    return array_keys($dependencies);
  }

  /**
   * Expands one @source rule to the files and directories it designates.
   *
   * @param string $root
   *   The real application root.
   * @param string $directory
   *   The directory of the CSS file containing the rule.
   * @param string $specifier
   *   The path, directory or glob from the @source rule.
   *
   * @return array<string, true>
   *   Paths keyed by path.
   */
  private function expandSource(string $root, string $directory, string $specifier): array {
    if (strpbrk($specifier, '*?{') !== FALSE) {
      return $this->expandGlob($root, $directory, $specifier);
    }

    $target = $this->confine($root, $this->resolvePath($directory, $specifier));
    if ($target === NULL) {
      return [];
    }
    if (is_file($target)) {
      return [$target => TRUE];
    }
    if (is_dir($target)) {
      return $this->collectFiles($root, $target);
    }

    return [];
  }

  /**
   * Expands a glob @source rule.
   *
   * @param string $root
   *   The real application root.
   * @param string $directory
   *   The directory of the CSS file containing the rule.
   * @param string $glob
   *   The glob from the @source rule.
   *
   * @return array<string, true>
   *   The matching files and every directory below the glob's base, keyed by
   *   path: a new matching file changes the modification time of one of them.
   */
  private function expandGlob(string $root, string $directory, string $glob): array {
    // Matched against paths relative to $directory, which never start with
    // './'.
    while (str_starts_with($glob, './')) {
      $glob = substr($glob, 2);
    }

    $base_parts = [];
    foreach (explode('/', $glob) as $part) {
      if (strpbrk($part, '*?{') !== FALSE) {
        break;
      }
      $base_parts[] = $part;
    }

    $base = $this->confine($root, $base_parts === [] ? $directory : $this->resolvePath($directory, implode('/', $base_parts)));
    if ($base === NULL || !is_dir($base)) {
      return [];
    }

    // Same semantics as Tailwind: ** matches zero or more directories, * and
    // ? do not cross '/', {a,b} lists alternatives.
    $regex = Glob::toRegex($glob);
    $paths = [];
    foreach (array_keys($this->collectFiles($root, $base)) as $path) {
      if (is_dir($path) || preg_match($regex, $this->relativePath($directory, $path)) === 1) {
        $paths[$path] = TRUE;
      }
    }

    return $paths;
  }

  /**
   * Collects all files and directories below a directory, itself included.
   *
   * @param string $root
   *   The real application root.
   * @param string $directory
   *   The absolute path to the directory.
   *
   * @return array<string, true>
   *   Paths keyed by path.
   */
  private function collectFiles(string $root, string $directory): array {
    $iterator = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($iterator, static function (\SplFileInfo $current): bool {
      if (!$current->isDir()) {
        return TRUE;
      }
      $name = $current->getFilename();
      return $name[0] !== '.' && !\in_array($name, self::SKIPPED_DIRECTORIES, TRUE);
    });

    $paths = [$directory => TRUE];
    foreach (new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::SELF_FIRST) as $file) {
      // A symlinked file may point outside the application root.
      $path = $file instanceof \SplFileInfo ? $this->confine($root, $file->getPathname()) : NULL;
      if ($path !== NULL) {
        $paths[$path] = TRUE;
      }
    }

    return $paths;
  }

  /**
   * Resolves symlinks and keeps a path only when it lies in the app root.
   *
   * The @import, @reference and @source rules come from library CSS, which
   * developers write, but a wrong number of '../' must not make the build
   * read files outside the Drupal installation.
   *
   * @param string $root
   *   The real application root.
   * @param string $path
   *   An absolute path, or an empty string.
   *
   * @return string|null
   *   The real path, or NULL when it does not exist or lies outside the
   *   application root.
   */
  private function confine(string $root, string $path): ?string {
    // realpath('') returns the working directory.
    if ($path === '') {
      return NULL;
    }
    $real = realpath($path);

    return $real !== FALSE && str_starts_with($real, $root . '/') ? $real : NULL;
  }

  /**
   * Resolves a path relative to a directory.
   *
   * @param string $directory
   *   The absolute base directory.
   * @param string $path
   *   The relative path.
   *
   * @return string
   *   The normalized absolute path, or an empty string when the path is not
   *   relative.
   */
  private function resolvePath(string $directory, string $path): string {
    $path = trim($path);
    if ($path === '' || str_starts_with($path, '/') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)) {
      return '';
    }

    $parts = [];
    foreach (explode('/', str_replace('\\', '/', $directory . '/' . $path)) as $part) {
      if ($part === '' || $part === '.') {
        continue;
      }
      if ($part === '..') {
        array_pop($parts);
        continue;
      }
      $parts[] = $part;
    }

    return '/' . implode('/', $parts);
  }

  /**
   * Builds a relative path between two absolute paths.
   *
   * @param string $from
   *   The absolute base path.
   * @param string $to
   *   The absolute target path.
   */
  private function relativePath(string $from, string $to): string {
    $from_parts = array_values(array_filter(explode('/', $from), static fn (string $part): bool => $part !== ''));
    $to_parts = array_values(array_filter(explode('/', $to), static fn (string $part): bool => $part !== ''));

    $common = 0;
    $max = min(\count($from_parts), \count($to_parts));
    while ($common < $max && $from_parts[$common] === $to_parts[$common]) {
      $common++;
    }

    return str_repeat('../', \count($from_parts) - $common) . implode('/', \array_slice($to_parts, $common));
  }

}

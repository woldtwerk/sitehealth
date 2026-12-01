<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Stylesheet;

use Drupal\asset_pipeline\Build\EntryCollector;
use Drupal\asset_pipeline\CssPreprocessor\CssBuildRequest;
use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorPluginManager;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Psr\Log\LoggerInterface;

/**
 * Compiles the sources of build-time CSS preprocessors (BuildAwareInterface).
 *
 * Part of every asset build (Builder::build()): each library stylesheet a
 * preprocessor applies to is compiled into a content-hashed file in
 * ManifestStorage::CSS_DIRECTORY. StylesheetSwapper swaps the sources
 * for these files in hook_css_alter().
 */
final class StylesheetCompiler {

  public function __construct(
    private readonly EntryCollector $entryCollector,
    private readonly CssPreprocessorPluginManager $cssPreprocessors,
    private readonly OptionsFactory $optionsFactory,
    private readonly FileSystemInterface $fileSystem,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly LoggerInterface $logger,
    private readonly string $appRoot,
  ) {}

  /**
   * The parts of the build's options fingerprint that the preprocessors add.
   *
   * @return list<string>
   *   One part per build-time preprocessor.
   */
  public function fingerprints(): array {
    $parts = [];
    foreach ($this->cssPreprocessors->getBuildAwarePreprocessors() as $preprocessor) {
      $parts[] = $preprocessor->getPluginId()
        . ':' . ($preprocessor->isAvailable() ? $preprocessor->fingerprint() : 'unavailable');
    }
    return $parts;
  }

  /**
   * Compiles the sources of the build-time CSS preprocessors.
   *
   * Each library stylesheet goes to the first preprocessor, by weight, that
   * applies to it. Sources of an unavailable preprocessor, or ones it failed
   * to compile, are recorded with '' so pages leave them out instead of
   * shipping them uncompiled.
   *
   * @return array{0: array<string, string>, 1: list<string>, 2: list<string>}
   *   The compiled file of each source ('' when it failed), the inputs and
   *   the stylesheets checked.
   */
  public function compile(): array {
    $preprocessors = $this->cssPreprocessors->getBuildAwarePreprocessors();
    if ($preprocessors === []) {
      return [[], [], []];
    }
    $candidates = $this->entryCollector->stylesheets();
    $stylesheets = [];
    $inputs = [];
    foreach ($preprocessors as $preprocessor) {
      $sources = array_values(array_filter(
        $candidates,
        fn(string $path): bool => !isset($stylesheets[$path]) && $preprocessor->applies([
          'type' => 'file',
          'data' => $path,
          'preprocess' => TRUE,
        ])
      ));
      if ($sources === []) {
        continue;
      }
      $result = NULL;
      if (!$preprocessor->isAvailable()) {
        $this->logger->error('The CSS preprocessor @preprocessor is not available, so @sources are left out of pages.', [
          '@preprocessor' => $preprocessor->getPluginId(),
          '@sources' => implode(', ', $sources),
        ]);
      }
      else {
        try {
          $result = $preprocessor->build(new CssBuildRequest($sources, $this->appRoot, $this->optionsFactory->buildTimeout()));
        }
        catch (\RuntimeException $e) {
          $this->logger->error('The CSS preprocessor @preprocessor failed, so @sources are left out of pages: @message', [
            '@preprocessor' => $preprocessor->getPluginId(),
            '@sources' => implode(', ', $sources),
            '@message' => $e->getMessage(),
          ]);
        }
      }
      foreach ($sources as $source) {
        $css = $result?->css[$source] ?? NULL;
        $stylesheets[$source] = $css === NULL ? '' : $this->write($source, $this->rebaseUrls($css, $source));
        // The source itself, also when it failed: fixing it must rebuild.
        $inputs[] = $source;
      }
      array_push($inputs, ...($result->inputs ?? []));
    }
    ksort($stylesheets);
    return [$stylesheets, $inputs, $candidates];
  }

  /**
   * Writes a compiled stylesheet under a content-hashed name.
   *
   * Names are flat, below ManifestStorage::CSS_DIRECTORY: the source
   * directory is not mirrored. The hash covers the source path too, so two
   * same-named stylesheets from different directories cannot share a file.
   * An existing file is replaced by the same bytes, which refreshes its
   * modification time in one atomic step: core's clean-up treats it as the
   * last build that used the file, and a cache flush running alongside never
   * finds it missing.
   *
   * @param string $source
   *   The source path relative to the Drupal root.
   * @param string $css
   *   The compiled CSS.
   *
   * @return string
   *   The file name, see ManifestStorage::storeUri().
   */
  private function write(string $source, string $css): string {
    $file = basename($source, '.css') . '-' . substr(hash('xxh64', $source . "\0" . $css), 0, 8) . '.css';
    $uri = ManifestStorage::storeUri($file);
    $directory = ManifestStorage::CSS_DIRECTORY;
    if (!$this->fileSystem->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS
    )) {
      throw new \RuntimeException("The directory $directory is not writable.");
    }
    // Same directory as the target, so rename() is atomic.
    $temporary = $directory . '/.tmp-' . bin2hex(random_bytes(6)) . '.css';
    if (file_put_contents($temporary, $css) === FALSE || !rename($temporary, $uri)) {
      @unlink($temporary);
      throw new \RuntimeException("Writing $uri failed.");
    }
    return $file;
  }

  /**
   * Anchors relative url() paths at the source's directory.
   *
   * The compiled file lives in the public files directory, where a path
   * relative to the source would no longer resolve. Adapted from
   * \Drupal\Core\Asset\CssOptimizer::processFile() and rewriteFileURI() of
   * Drupal core (GPL-2.0-or-later); this module is GPL-2.0-or-later as well.
   *
   * @param string $css
   *   The compiled CSS.
   * @param string $source
   *   The source path relative to the Drupal root.
   */
  private function rebaseUrls(string $css, string $source): string {
    $base = \dirname($source) . '/';
    // Ignore external and absolute paths and fragments, like core.
    $pattern = '/url\(\s*[\'"]?(?![a-z]+:|\/+|#|%23)([^\'")]+)[\'"]?\s*\)/i';
    return preg_replace_callback($pattern, function (array $matches) use ($base): string {
      $path = $base . $matches[1];
      $last = '';
      while ($path !== $last) {
        $last = $path;
        $path = (string) preg_replace('`(^|/)(?!\.\./)([^/]+)/\.\./`', '$1', $path);
      }
      return 'url(' . $this->fileUrlGenerator->generateString($path) . ')';
    }, $css) ?? $css;
  }

}

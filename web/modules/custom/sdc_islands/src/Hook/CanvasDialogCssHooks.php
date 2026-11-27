<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Hook;

use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;

/**
 * Works around a Canvas bug with the stylesheets of code components.
 *
 * Canvas (canvas/src/Hook/LibraryHooks.php) copies the raw stream wrapper URIs
 * of code component CSS into drupalSettings.canvas.dialogCss. This affects all
 * Canvas code components, whatever island framework renders them. Acts only on
 * the libraries of the canvas extension, so sdc_islands needs no dependency on
 * Canvas.
 *
 * @todo Remove once Canvas turns these URIs into paths itself.
 */
final class CanvasDialogCssHooks {

  public function __construct(
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly StreamWrapperManagerInterface $streamWrapperManager,
  ) {}

  /**
   * Turns stream wrapper URIs in Canvas' dialogCss setting into paths.
   *
   * Canvas copies the raw CSS keys of the libraries it builds into
   * drupalSettings.canvas.dialogCss, including the stylesheets of code
   * components ("assets://astro-island/<hash>.css"). Its editor fetches each
   * as base URL + path, which turns those URIs into 404s. Paths stay relative
   * to the base path like Canvas' other entries ("/core/…"), because the
   * library info cache does not vary by base path.
   *
   * @param array<string, array<string, mixed>> $libraries
   *   The libraries of the extension, by reference.
   * @param string $extension
   *   The extension that defines the libraries.
   *
   * @see \Drupal\canvas\Hook\LibraryHooks::libraryInfoBuild()
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension !== 'canvas') {
      return;
    }
    $settings = $libraries['canvas.drupal.dialog']['drupalSettings'] ?? NULL;
    $canvas = \is_array($settings) ? ($settings['canvas'] ?? NULL) : NULL;
    $dialog_css = \is_array($canvas) ? ($canvas['dialogCss'] ?? NULL) : NULL;
    // base_path() is untyped in core; it always holds a string at runtime.
    $base_path = base_path();
    if (!\is_array($dialog_css) || !\is_string($base_path)) {
      return;
    }
    foreach ($dialog_css as &$file) {
      if (!\is_string($file)) {
        continue;
      }
      $scheme = StreamWrapperManager::getScheme($file);
      if ($scheme === FALSE || !$this->streamWrapperManager->isValidScheme($scheme)) {
        continue;
      }
      $url = $this->fileUrlGenerator->generateString($file);
      $file = str_starts_with($url, $base_path) ? '/' . substr($url, \strlen($base_path)) : $url;
    }
    unset($file);
    $canvas['dialogCss'] = $dialog_css;
    $settings['canvas'] = $canvas;
    $libraries['canvas.drupal.dialog']['drupalSettings'] = $settings;
  }

}

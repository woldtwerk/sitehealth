<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Minifier;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A Minifier plugin: minifies one aggregated CSS or JavaScript file.
 *
 * The site uses the plugins named by asset_pipeline.settings:minifier.css and
 * minifier.js, see MinifierPluginManager::getActivePluginId(). A plugin keeps
 * its own settings in a config object of its providing module and contributes
 * a subform to the performance form, like an image toolkit.
 */
interface MinifierInterface extends PluginInspectionInterface, ConfigurableInterface, PluginFormInterface {

  /**
   * The name shown in the UI.
   */
  public function label(): TranslatableMarkup|string;

  /**
   * Whether the minifier can run in this environment.
   *
   * An instance method, unlike ImageToolkitInterface::isAvailable(): the
   * answer depends on configuration and settings.php (binary paths).
   */
  public function isAvailable(): bool;

  /**
   * Status report lines of this minifier, keyed by requirement ID.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements in the format of hook_runtime_requirements().
   */
  public function getRequirements(): array;

  /**
   * A short hash of the options that change the output, or ''.
   *
   * It becomes part of the asset marker and so of the aggregate file name:
   * when it changes, aggregates get new URLs. It must be cheap (no process).
   */
  public function fingerprint(): string;

  /**
   * Minifies one file.
   *
   * @param string $data
   *   The contents. For CSS, Drupal core has already inlined local @import
   *   rules, rewritten relative url() paths and stripped comments; for
   *   JavaScript it is the file as it is on disk.
   * @param string $type
   *   The asset type: 'css' or 'js'.
   * @param string $path
   *   The file path, for messages.
   *
   * @return string
   *   The minified contents.
   *
   * @throws \Drupal\asset_pipeline\Minifier\MinifierException
   *   When minification fails; the optimizer then keeps core's output.
   */
  public function minify(string $data, string $type, string $path): string;

}

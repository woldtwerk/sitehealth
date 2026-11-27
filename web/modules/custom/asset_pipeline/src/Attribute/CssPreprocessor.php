<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a CssPreprocessor plugin: turns stylesheets into plain CSS.
 *
 * Plugin namespace: Plugin\CssPreprocessor. Every installed preprocessor is
 * active; they run by weight, before the CSS minifier.
 *
 * @see \Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorInterface
 * @see \Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorPluginManager
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class CssPreprocessor extends Plugin {

  /**
   * Constructs a CssPreprocessor attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The name shown in the UI.
   * @param int $weight
   *   (optional) The order: lower weights run first.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly int $weight = 0,
    public readonly ?string $deriver = NULL,
  ) {}

}

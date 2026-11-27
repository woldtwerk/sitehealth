<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a Minifier plugin: minifies aggregated CSS or JavaScript files.
 *
 * Plugin namespace: Plugin\Minifier.
 *
 * @see \Drupal\asset_pipeline\Minifier\MinifierInterface
 * @see \Drupal\asset_pipeline\Minifier\MinifierPluginManager
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class Minifier extends Plugin {

  /**
   * Constructs a Minifier attribute.
   *
   * @param string $id
   *   The plugin ID, stored in asset_pipeline.settings:minifier.css or .js.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The name shown in the UI.
   * @param list<'css'|'js'> $asset_types
   *   The asset types the plugin minifies.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) A short description shown on the performance form.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly array $asset_types,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}

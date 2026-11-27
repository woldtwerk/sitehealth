<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a Transpiler plugin: turns TS/TSX/JSX sources into ES modules.
 *
 * Plugin namespace: Plugin\Transpiler.
 *
 * @see \Drupal\asset_pipeline\Transpiler\TranspilerInterface
 * @see \Drupal\asset_pipeline\Transpiler\TranspilerPluginManager
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class Transpiler extends Plugin {

  /**
   * Constructs a Transpiler attribute.
   *
   * @param string $id
   *   The plugin ID, stored in asset_pipeline.settings:transpiler.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The name shown in the UI.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) A short description shown on the settings form.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}

<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines an SsrRuntime plugin: the JS runtime that renders components.
 *
 * Plugin namespace: Plugin\SsrRuntime.
 *
 * @see \Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface
 * @see \Drupal\sdc_islands\SsrRuntime\SsrRuntimePluginManager
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class SsrRuntime extends Plugin {

  /**
   * Constructs an SsrRuntime attribute.
   *
   * @param string $id
   *   The plugin ID, stored in sdc_islands.ssr:runtime.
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

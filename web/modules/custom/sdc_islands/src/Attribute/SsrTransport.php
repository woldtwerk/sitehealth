<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines an SsrTransport plugin: how PHP reaches the JS SSR runtime.
 *
 * Plugin namespace: Plugin\SsrTransport.
 *
 * @see \Drupal\sdc_islands\SsrTransport\SsrTransportInterface
 * @see \Drupal\sdc_islands\SsrTransport\SsrTransportPluginManager
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class SsrTransport extends Plugin {

  /**
   * Constructs an SsrTransport attribute.
   *
   * @param string $id
   *   The plugin ID, stored in sdc_islands.ssr:transport.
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

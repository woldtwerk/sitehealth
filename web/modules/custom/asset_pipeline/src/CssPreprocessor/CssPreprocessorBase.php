<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\CssPreprocessor;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Base class for CssPreprocessor plugins.
 *
 * The defaults of process() and cacheKey() mean "no change", which is all a
 * build-time preprocessor (BuildAwareInterface) needs: its sources are
 * swapped for compiled files before the optimizer sees them. Subclasses
 * implement create().
 */
abstract class CssPreprocessorBase extends PluginBase implements CssPreprocessorInterface, ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup|string {
    $definition = $this->getPluginDefinition();
    $label = \is_array($definition) ? ($definition['label'] ?? NULL) : NULL;
    return $label instanceof TranslatableMarkup || \is_string($label) ? $label : $this->getPluginId();
  }

  /**
   * {@inheritdoc}
   */
  public function getRequirements(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function process(string $css, array $css_asset): string {
    return $css;
  }

  /**
   * {@inheritdoc}
   */
  public function cacheKey(array $css_asset): ?string {
    return NULL;
  }

}

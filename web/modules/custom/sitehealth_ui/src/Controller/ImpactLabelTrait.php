<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Controller;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The translated label of an axe impact.
 *
 * The accessibility screen and the page detail show the same severity labels,
 * so they share one set of msgids (context "Accessibility issues").
 */
trait ImpactLabelTrait {

  use StringTranslationTrait;

  /**
   * The translated label of an issue impact; a missing one is unknown.
   */
  private function impactLabel(?string $impact): TranslatableMarkup {
    return match ($impact) {
      'critical' => $this->t('Critical', [], ['context' => 'Accessibility issues']),
      'serious' => $this->t('Serious', [], ['context' => 'Accessibility issues']),
      'moderate' => $this->t('Moderate', [], ['context' => 'Accessibility issues']),
      'minor' => $this->t('Minor', [], ['context' => 'Accessibility issues']),
      default => $this->t('Unknown', [], ['context' => 'Accessibility issues']),
    };
  }

}

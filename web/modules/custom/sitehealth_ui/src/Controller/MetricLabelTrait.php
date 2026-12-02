<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Controller;

use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * The translated names of the four scores.
 *
 * The scan history, the score cards and the trend chart compare the same four
 * metrics, so they share one set of msgids (context "Sitehealth screens").
 */
trait MetricLabelTrait {

  use StringTranslationTrait;

  /**
   * The score keys, in the order the screens show them.
   */
  private const METRICS = ['performance', 'accessibility', 'best_practices', 'seo'];

  /**
   * The translated name of a score.
   */
  private function metricLabel(string $key): string {
    return (string) match ($key) {
      'accessibility' => $this->t('Accessibility'),
      'best_practices' => $this->t('Best practices', [], ['context' => 'Sitehealth screens']),
      'seo' => $this->t('SEO', [], ['context' => 'Sitehealth screens']),
      default => $this->t('Performance', [], ['context' => 'Sitehealth screens']),
    };
  }

  /**
   * The labels of the four scores, keyed like the scores themselves.
   *
   * @return array<string, string>
   *   The labels.
   */
  private function metricLabels(): array {
    $labels = [];
    foreach (self::METRICS as $key) {
      $labels[$key] = $this->metricLabel($key);
    }
    return $labels;
  }

}

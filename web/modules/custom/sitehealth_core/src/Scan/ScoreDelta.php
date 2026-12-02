<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

/**
 * Formats the delta of a score to the previous completed run.
 *
 * Text with a sign, so a change is not conveyed by colour alone. The screens
 * that compare runs share this: the history table and the score cards.
 */
final class ScoreDelta {

  /**
   * The delta of a score to the previous completed run, or NULL.
   *
   * Text with a sign, so a change is not conveyed by colour alone. Without a
   * value on either side there is no delta.
   *
   * @param string|null $current
   *   The score of the run, or NULL.
   * @param string|null $previous
   *   The score of the previous completed run, or NULL.
   *
   * @return string|null
   *   The delta with a sign, or NULL when either side is missing.
   */
  public static function format(?string $current, ?string $previous): ?string {
    if ($current === NULL || $current === '' || $previous === NULL || $previous === '') {
      return NULL;
    }
    $delta = round((float) $current - (float) $previous, 2);
    // Rounding noise below half a hundredth is no change.
    if (abs($delta) < 0.005) {
      return '±0';
    }
    $magnitude = rtrim(rtrim(number_format(abs($delta), 2, '.', ''), '0'), '.');
    return ($delta > 0 ? '+' : "\u{2212}") . $magnitude;
  }

}

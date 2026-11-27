<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_test\Plugin\SsrRuntime;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\Attribute\SsrRuntime;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimeBase;

/**
 * A runtime that is available while state says so.
 */
#[SsrRuntime(
  id: 'test',
  label: new TranslatableMarkup('Test'),
)]
final class TestRuntime extends SsrRuntimeBase {

  /**
   * The state key of the availability flag.
   */
  public const AVAILABLE = 'sdc_islands_test.runtime_available';

  /**
   * {@inheritdoc}
   */
  protected function configName(): string {
    return 'sdc_islands_test.ssr_runtime';
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return (bool) \Drupal::state()->get(self::AVAILABLE, TRUE);
  }

}

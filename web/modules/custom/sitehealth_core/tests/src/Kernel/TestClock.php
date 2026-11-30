<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\Component\Datetime\TimeInterface;

/**
 * A clock a test can hook to simulate a race between two queries.
 */
final class TestClock implements TimeInterface {

  public int $timestamp = 1000;

  public ?\Closure $onRequestTime = NULL;

  /**
   * {@inheritdoc}
   */
  public function getRequestTime() {
    $this->onRequestTime?->__invoke();
    return $this->timestamp;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime() {
    return (float) $this->timestamp;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return $this->timestamp;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime() {
    return (float) $this->timestamp;
  }

}

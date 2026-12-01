<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Scan\ScanEventPublisherInterface;

/**
 * Records the events a test publishes, and can fail on purpose.
 */
final class RecordingPublisher implements ScanEventPublisherInterface {

  /**
   * The published events, in order.
   *
   * @var list<array{topic: string, type: string, payload: array<string, int>}>
   */
  public array $events = [];

  /**
   * Whether the next publish throws.
   */
  public bool $fail = FALSE;

  /**
   * {@inheritdoc}
   */
  public function publish(string $topic, string $type, array $payload): void {
    if ($this->fail) {
      throw new \RuntimeException('The publisher failed.');
    }
    $this->events[] = ['topic' => $topic, 'type' => $type, 'payload' => $payload];
  }

}

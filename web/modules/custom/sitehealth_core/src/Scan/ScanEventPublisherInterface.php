<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

/**
 * Publishes a live scan event to the subscribers of a topic.
 */
interface ScanEventPublisherInterface {

  /**
   * Publishes one event.
   *
   * A failure must never fail the request that caused the event.
   *
   * @param string $topic
   *   The Mercure topic.
   * @param string $type
   *   The named SSE event type.
   * @param array<string, int> $payload
   *   The JSON payload.
   */
  public function publish(string $topic, string $type, array $payload): void;

}

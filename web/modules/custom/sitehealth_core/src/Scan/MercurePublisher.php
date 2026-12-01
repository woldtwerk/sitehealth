<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Psr\Log\LoggerInterface;

/**
 * Publishes scan events through the Mercure hub of FrankenPHP.
 *
 * The hub is private: only a bearer of a valid subscriber token sees an
 * update. `mercure_publish()` exists only in the FrankenPHP SAPI, so from
 * Drush or a test this publisher does nothing. A failed publish is logged and
 * never propagates to the request.
 */
final class MercurePublisher implements ScanEventPublisherInterface {

  public function __construct(
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function publish(string $topic, string $type, array $payload): void {
    if (!function_exists('mercure_publish')) {
      return;
    }
    try {
      $json = json_encode($payload, JSON_THROW_ON_ERROR);
      mercure_publish($topic, $json, TRUE, NULL, $type);
    }
    catch (\Throwable $exception) {
      $this->logger->error('A Sitehealth scan event could not be published: @message', [
        '@message' => $exception->getMessage(),
      ]);
    }
  }

}

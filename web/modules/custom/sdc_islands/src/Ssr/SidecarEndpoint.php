<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

/**
 * Resolves a configured sidecar endpoint to an HTTP request URI and options.
 */
final class SidecarEndpoint {

  /**
   * CURLOPT_UNIX_SOCKET_PATH, including on test builds without ext-curl.
   */
  private const UNIX_SOCKET_CURL_OPTION = 10231;

  /**
   * Whether an endpoint selects a Unix socket rather than TCP.
   */
  public static function isUnix(string $endpoint): bool {
    return str_starts_with($endpoint, 'unix:');
  }

  /**
   * Whether an endpoint is an HTTP(S) URL or an absolute Unix-socket path.
   */
  public static function isValid(string $endpoint): bool {
    return preg_match('#^https?://#', $endpoint) === 1 || self::unixSocketPath($endpoint) !== NULL;
  }

  /**
   * Builds the request target for a sidecar path.
   *
   * Unix sockets use a synthetic localhost origin because Guzzle's request URI
   * remains HTTP; the raw cURL option selects the socket. No proxy may touch
   * this local request.
   *
   * @param string $endpoint
   *   The configured endpoint.
   * @param string $path
   *   The sidecar path, either /render or /health.
   *
   * @return array{0: string, 1: array{curl?: array<int, string>, proxy?: string}}
   *   The request URI and endpoint-specific Guzzle request options.
   *
   * @throws \InvalidArgumentException
   *   If the endpoint is malformed.
   */
  public static function request(string $endpoint, string $path): array {
    if (self::isUnix($endpoint)) {
      $socket = self::unixSocketPath($endpoint);
      if ($socket === NULL) {
        throw new \InvalidArgumentException('A Unix sidecar endpoint must use unix:///absolute/path/to.sock.');
      }
      $option = \defined('CURLOPT_UNIX_SOCKET_PATH')
        ? (int) \constant('CURLOPT_UNIX_SOCKET_PATH')
        : self::UNIX_SOCKET_CURL_OPTION;
      return [
        'http://localhost' . $path,
        [
          'curl' => [$option => $socket],
          'proxy' => '',
        ],
      ];
    }
    if (preg_match('#^https?://#', $endpoint) !== 1) {
      throw new \InvalidArgumentException('The sidecar endpoint must be an HTTP(S) URL or a Unix socket.');
    }
    return [rtrim($endpoint, '/') . $path, []];
  }

  /**
   * Extracts the absolute socket path, or NULL for another/invalid endpoint.
   */
  private static function unixSocketPath(string $endpoint): ?string {
    if (!str_starts_with($endpoint, 'unix://')) {
      return NULL;
    }
    // parse_url() rejects unix:///path on some supported PHP versions. The
    // accepted syntax deliberately has no authority, query or fragment, and a
    // socket path never ends in a slash.
    $path = substr($endpoint, 7);
    if (!str_starts_with($path, '/') || str_ends_with($path, '/')) {
      return NULL;
    }
    return preg_match('/[\x00-\x1F\x7F]/', $path) === 1 || str_contains($path, '?') || str_contains($path, '#') ? NULL : $path;
  }

}

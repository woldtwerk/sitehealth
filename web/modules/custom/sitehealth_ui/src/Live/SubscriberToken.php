<?php

declare(strict_types=1);

namespace Drupal\sitehealth_ui\Live;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\sitehealth_core\ProjectAccess;
use Drupal\sitehealth_core\Scan\ScanEvents;

/**
 * Issues the subscriber token of the Mercure hub for one account.
 *
 * The token is an RFC 9068 access token that may only subscribe to the
 * project topics of the account: the viewed project first, then the other
 * accessible ones, at most 50. Both values come from one settings entry; with
 * one of them missing the dashboard stays without live updates.
 */
final class SubscriberToken {

  /**
   * How long a token is valid, in seconds.
   */
  public const LIFETIME = 900;

  /**
   * The most topics one token covers.
   */
  private const MAX_TOPICS = 50;

  /**
   * The authorization detail type Mercure expects.
   */
  private const DETAIL_TYPE = 'https://mercure.rocks/authorization-detail';

  public function __construct(
    private readonly ProjectAccess $projectAccess,
    private readonly ScanEvents $scanEvents,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Whether the hub URL and the subscriber key are configured.
   */
  public function isConfigured(): bool {
    return self::configuration() !== NULL;
  }

  /**
   * Creates the subscriber token for a project and its account.
   *
   * @return array{token: string, expires: int}|null
   *   The bare JWT and its expiry, or NULL when the hub is not configured.
   */
  public function token(AccountInterface $account, int $project_id): ?array {
    $configuration = self::configuration();
    if ($configuration === NULL) {
      return NULL;
    }
    ['url' => $issuer, 'key' => $key] = $configuration;

    $topics = [['match' => $this->scanEvents->topic($project_id)]];
    foreach ($this->projectAccess->accessibleProjectIds($account, self::MAX_TOPICS) as $id) {
      if ($id === $project_id) {
        continue;
      }
      if (count($topics) >= self::MAX_TOPICS) {
        break;
      }
      $topics[] = ['match' => $this->scanEvents->topic($id)];
    }

    $now = $this->time->getRequestTime();
    $expires = $now + self::LIFETIME;
    $header = ['alg' => 'HS256', 'typ' => 'at+jwt'];
    $claims = [
      'iss' => $issuer,
      'aud' => $issuer . '/.well-known/mercure',
      'sub' => (string) $account->id(),
      'client_id' => $issuer,
      'iat' => $now,
      'exp' => $expires,
      'jti' => bin2hex(random_bytes(16)),
      'authorization_details' => [
        [
          'type' => self::DETAIL_TYPE,
          'actions' => ['subscribe'],
          'topics' => $topics,
        ],
      ],
    ];
    $segments = self::base64Url(json_encode($header, JSON_THROW_ON_ERROR))
      . '.' . self::base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
    $signature = hash_hmac('sha256', $segments, $key, TRUE);

    return ['token' => $segments . '.' . self::base64Url($signature), 'expires' => $expires];
  }

  /**
   * Reads the settings entry, or NULL when it is incomplete.
   *
   * @return array{url: string, key: string}|null
   *   The public URL without trailing slash and the subscriber key.
   */
  private static function configuration(): ?array {
    $configuration = Settings::get('sitehealth_mercure');
    if (!is_array($configuration)) {
      return NULL;
    }
    $url = $configuration['url'] ?? NULL;
    $key = $configuration['subscriber_key'] ?? NULL;
    if (!is_string($url) || $url === '' || !is_string($key) || $key === '') {
      return NULL;
    }
    return ['url' => rtrim($url, '/'), 'key' => $key];
  }

  /**
   * Encodes a JWT segment: base64url without padding.
   */
  private static function base64Url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\sitehealth_ui\Live\SubscriberToken;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the subscriber token of the Mercure hub.
 */
#[Group('sitehealth_ui')]
final class SubscriberTokenTest extends LiveKernelTestBase {

  /**
   * No token without complete settings; otherwise header, claims, signature.
   */
  public function testToken(): void {
    $account = $this->account();
    $tokens = $this->container->get(SubscriberToken::class);
    $this->assertFalse($tokens->isConfigured());
    $this->assertNull($tokens->token($account, 1));

    $this->setSetting('sitehealth_mercure', ['url' => 'https://example.test']);
    $this->assertFalse($tokens->isConfigured());
    $this->assertNull($tokens->token($account, 1));

    $this->configureLive();
    $projects = [
      $this->createProject('One'),
      $this->createProject('Two'),
      $this->createProject('Three'),
    ];
    $viewed = $projects[2];

    $this->assertTrue($tokens->isConfigured());
    $token = $tokens->token($account, (int) $viewed->id());
    $this->assertIsArray($token);

    $segments = explode('.', $token['token']);
    $this->assertCount(3, $segments);
    [$header_segment, $claims_segment, $signature] = $segments;
    $this->assertSame(['alg' => 'HS256', 'typ' => 'at+jwt'], $this->decode($header_segment));

    $claims = $this->decode($claims_segment);
    $this->assertSame('https://example.test', $claims['iss']);
    $this->assertSame('https://example.test/.well-known/mercure', $claims['aud']);
    $this->assertSame((string) $account->id(), $claims['sub']);
    $this->assertSame('https://example.test', $claims['client_id']);
    $this->assertSame(900, $claims['exp'] - $claims['iat']);
    $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $claims['jti']);

    $detail = $claims['authorization_details'][0];
    $this->assertSame('https://mercure.rocks/authorization-detail', $detail['type']);
    $this->assertSame(['subscribe'], $detail['actions']);
    // The viewed project first, then the other accessible ones by ID.
    $this->assertSame([
      '/projects/' . $viewed->id() . '/scan',
      '/projects/' . $projects[0]->id() . '/scan',
      '/projects/' . $projects[1]->id() . '/scan',
    ], array_column($detail['topics'], 'match'));

    $expected = rtrim(strtr(base64_encode(
      hash_hmac('sha256', $header_segment . '.' . $claims_segment, 'subscriber-secret', TRUE),
    ), '+/', '-_'), '=');
    $this->assertSame($expected, $signature);
    $this->assertSame($claims['exp'], $token['expires']);
  }

  /**
   * The root account.
   */
  private function account(): UserInterface {
    $account = User::load(1);
    $this->assertInstanceOf(UserInterface::class, $account);
    return $account;
  }

  /**
   * Decodes a JWT segment.
   *
   * @return array<string, mixed>
   *   The decoded object.
   */
  private function decode(string $segment): array {
    $segment = strtr($segment, '-_', '+/');
    $padding = strlen($segment) % 4;
    if ($padding > 0) {
      $segment .= str_repeat('=', 4 - $padding);
    }
    $json = base64_decode($segment, TRUE);
    $this->assertIsString($json);
    $data = json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertIsArray($data);
    return $data;
  }

}

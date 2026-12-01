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
   * Without both settings values there is no token.
   */
  public function testUnconfigured(): void {
    $account = $this->account();
    $tokens = $this->container->get(SubscriberToken::class);
    $this->assertFalse($tokens->isConfigured());
    $this->assertNull($tokens->token($account, 1));

    $this->setSetting('sitehealth_mercure', ['url' => 'https://example.test']);
    $this->assertFalse($tokens->isConfigured());
    $this->assertNull($tokens->token($account, 1));
  }

  /**
   * Header, claims, signature and topic order of the token.
   */
  public function testToken(): void {
    $this->configureLive();
    $account = $this->account();
    $projects = [
      $this->createProject('One'),
      $this->createProject('Two'),
      $this->createProject('Three'),
    ];
    $viewed = $projects[2];

    $tokens = $this->container->get(SubscriberToken::class);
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
   * The token covers at most 50 topics; the viewed one is always first.
   */
  public function testTopicCap(): void {
    $this->configureLive();
    $account = $this->account();
    $viewed = NULL;
    for ($i = 1; $i <= 55; $i++) {
      $viewed = $this->createProject('Project ' . $i);
    }
    $this->assertNotNull($viewed);

    $token = $this->container->get(SubscriberToken::class)->token($account, (int) $viewed->id());
    $this->assertIsArray($token);
    $claims = $this->decode(explode('.', $token['token'])[1]);
    $topics = array_column($claims['authorization_details'][0]['topics'], 'match');
    $this->assertCount(50, $topics);
    $this->assertSame('/projects/' . $viewed->id() . '/scan', $topics[0]);
    $this->assertCount(50, array_unique($topics));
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

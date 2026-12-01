<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\Plugin\SsrTransport\SidecarTransport;
use Drupal\sdc_islands\Ssr\CircuitBreaker;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/**
 * Tests the shared secret between Drupal and the SSR sidecar.
 *
 * Catches: renders sent without the secret (the sidecar answers 403, so
 * every component renders client-only), an empty secret header when none is
 * configured, and a status report that hides a missing or rejected secret.
 *
 * @see \Drupal\sdc_islands\Plugin\SsrTransport\SidecarTransport
 */
#[CoversClass(SidecarTransport::class)]
#[Group('sdc_islands')]
final class SidecarTransportTest extends UnitTestCase {

  /**
   * Sends the secret only when one is set and reports the sidecar's verdict.
   */
  public function testSecret(): void {
    // With a secret: sent with renders and health checks.
    [$transport, $history] = $this->transport(['sdc_islands_ssr_secret' => 's3cret'], [
      new Response(200, [], '{"html":"<p>ok</p>"}'),
      new Response(200, [], '{"ok":true,"secret":true,"authorized":false}'),
    ]);
    $this->assertSame(['html' => '<p>ok</p>'], $transport->render(['module' => '/a.js'], $this->runtime()));
    $requirement = $transport->getRequirements($this->runtime())['sdc_islands_ssr_sidecar_node'];
    $this->assertSame(RequirementSeverity::Error, $requirement['severity'], 'A rejected secret is an error.');
    foreach ($history as $transaction) {
      $this->assertSame(['s3cret'], $transaction['request']->getHeader(SidecarTransport::SECRET_HEADER));
    }

    // Without a secret: no header, and a sidecar without one is a warning.
    [$transport, $history] = $this->transport([], [
      new Response(200, [], '{"html":"<p>ok</p>"}'),
      new Response(200, [], '{"ok":true,"secret":false,"authorized":true}'),
    ]);
    $this->assertSame(['html' => '<p>ok</p>'], $transport->render(['module' => '/a.js'], $this->runtime()));
    $requirement = $transport->getRequirements($this->runtime())['sdc_islands_ssr_sidecar_node'];
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity'], 'An unauthenticated sidecar is a warning.');
    foreach ($history as $transaction) {
      $this->assertFalse($transaction['request']->hasHeader(SidecarTransport::SECRET_HEADER));
    }
  }

  /**
   * A component error keeps the sidecar in use; its own failures skip it.
   *
   * Catches: a hanging component (504) or a rejected secret (403) costing
   * the timeout or a warning on every island, and one broken component (500)
   * switching server rendering off for all others.
   */
  public function testFailureStatuses(): void {
    foreach ([403, 503, 504] as $status) {
      [$transport, $history] = $this->transport([], [
        new Response(500, [], '{"error":"Component threw"}'),
        new Response($status, [], '{"error":"Sidecar failed"}'),
      ]);
      // A component error is an answer: a failure, not NULL.
      $this->assertSame(['error' => 'Component threw'], $transport->render(['module' => '/a.js'], $this->runtime()));
      $this->assertNull($transport->render(['module' => '/a.js'], $this->runtime()));
      // The breaker now skips the sidecar for the rest of the request.
      $this->assertNull($transport->render(['module' => '/a.js'], $this->runtime()));
      $this->assertCount(2, $history, "HTTP $status opens the breaker, HTTP 500 does not.");
    }
  }

  /**
   * A connection error is no answer (NULL, transient), unlike a 500.
   */
  public function testConnectionErrorReturnsNull(): void {
    [$transport] = $this->transport([], [
      new ConnectException('Connection refused', new Request('POST', 'http://127.0.0.1:3101/render')),
    ]);
    $this->assertNull($transport->render(['module' => '/a.js'], $this->runtime()));
  }

  /**
   * Sends both request types over a Unix socket without changing TCP behavior.
   */
  public function testEndpointTransports(): void {
    [$transport, $history] = $this->transport([], [
      new Response(200, [], '{"html":"<p>unix</p>"}'),
      new Response(200, [], '{"ok":true,"secret":true}'),
      new Response(200, [], '{"html":"<p>tcp</p>"}'),
    ], TRUE);
    $unix = $this->runtime('unix:///tmp/sdc-islands-node.sock');
    $this->assertSame(['html' => '<p>unix</p>'], $transport->render(['module' => '/a.js'], $unix));
    $this->assertSame(RequirementSeverity::Info, $transport->getRequirements($unix)['sdc_islands_ssr_sidecar_node']['severity']);
    $this->assertSame(['html' => '<p>tcp</p>'], $transport->render(['module' => '/a.js'], $this->runtime()));

    $this->assertSame([
      'http://localhost/render',
      'http://localhost/health',
      'http://127.0.0.1:3101/render',
    ], array_map(
      static fn (array $transaction): string => (string) $transaction['request']->getUri(),
      iterator_to_array($history)
    ));
    foreach ([0, 1] as $index) {
      $this->assertSame('/tmp/sdc-islands-node.sock', $history[$index]['options']['curl'][10231]);
      $this->assertSame('', $history[$index]['options']['proxy'], 'A local Unix-socket request never uses a proxy.');
    }
    $this->assertArrayNotHasKey('curl', $history[2]['options']);
    $this->assertArrayNotHasKey('proxy', $history[2]['options']);
  }

  /**
   * Invalid or unsupported Unix endpoints fall back without an HTTP request.
   */
  public function testUnixEndpointsFailSafely(): void {
    foreach ([
      ['unix://relative/sidecar.sock', TRUE],
      ['unix:///tmp/unavailable-sidecar.sock', FALSE],
    ] as [$endpoint, $unix_support]) {
      [$transport, $history] = $this->transport([], [], $unix_support);
      $runtime = $this->runtime($endpoint);
      $this->assertNull($transport->render(['module' => '/a.js'], $runtime));
      $requirement = $transport->getRequirements($runtime)['sdc_islands_ssr_sidecar_node'];
      $this->assertSame(RequirementSeverity::Error, $requirement['severity']);
      if (!$unix_support) {
        $this->assertStringContainsString(
          'cURL',
          (string) $requirement['description'],
          'A missing cURL capability is named in the status report.'
        );
      }
      $this->assertCount(0, $history);
    }
  }

  /**
   * Creates the transport with a mocked HTTP client.
   *
   * @param array<string, mixed> $settings
   *   The site settings.
   * @param list<\GuzzleHttp\Psr7\Response|\Throwable> $responses
   *   The responses of the sidecar, in order.
   * @param bool|null $unixSocketSupport
   *   Overrides the local PHP capability for the request-option test.
   *
   * @return array{0: \Drupal\sdc_islands\Plugin\SsrTransport\SidecarTransport, 1: \ArrayObject<int, array{request: \Psr\Http\Message\RequestInterface, options: array<string, mixed>}>}
   *   The transport and the history of its requests.
   */
  private function transport(array $settings, array $responses, ?bool $unixSocketSupport = NULL): array {
    $history = new \ArrayObject();
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    $config = $this->getConfigFactoryStub(['sdc_islands.ssr' => ['timeout' => 2, 'breaker_ttl' => 30]]);
    $logger = $this->createMock(LoggerInterface::class);
    $breaker = new CircuitBreaker(
      new KeyValueMemoryFactory(),
      $this->createMock(CacheTagsInvalidatorInterface::class),
      $config,
      $this->createMock(TimeInterface::class),
      $logger
    );
    $transport = new SidecarTransport(
      [],
      'sidecar',
      [],
      new Client(['handler' => $stack]),
      $config,
      new Settings($settings),
      $logger,
      $breaker,
      $unixSocketSupport
    );
    $transport->setStringTranslation($this->getStringTranslationStub());
    return [$transport, $history];
  }

  /**
   * A runtime with a sidecar endpoint.
   */
  private function runtime(string $endpoint = 'http://127.0.0.1:3101'): SsrRuntimeInterface {
    $runtime = $this->createMock(SsrRuntimeInterface::class);
    $runtime->method('sidecarEndpoint')->willReturn($endpoint);
    $runtime->method('getPluginId')->willReturn('node');
    $runtime->method('label')->willReturn('Node.js');
    return $runtime;
  }

}

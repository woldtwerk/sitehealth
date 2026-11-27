<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Favicon\FaviconFetcher;
use Drupal\sitehealth_core\Favicon\HostResolverInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

/**
 * Tests discovery, the accepted files and the guards of the favicon fetcher.
 */
#[Group('sitehealth_core')]
final class FaviconFetcherTest extends SitehealthKernelTestBase {

  private const PNG = "\x89PNG\r\n\x1a\nrest";

  private const ICO = "\0\0\1\0rest";

  /**
   * The URLs the mock handler was asked for, in order.
   *
   * @var list<string>
   */
  private array $requested = [];

  /**
   * Builds a fetcher that answers from the queue of responses.
   *
   * @param list<\GuzzleHttp\Psr7\Response> $responses
   *   The answers, in order.
   * @param array<string, list<string>> $hosts
   *   Addresses by host; every other host resolves to a public address.
   * @param \Closure|null $clock
   *   The clock of the fetcher, in seconds.
   */
  private function fetcher(array $responses, array $hosts = [], ?\Closure $clock = NULL): FaviconFetcher {
    $this->requested = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
      $this->requested[] = (string) $request->getUri();
      return $request;
    }));
    $resolver = new class($hosts) implements HostResolverInterface {

      /**
       * @param array<string, list<string>> $hosts
       *   Addresses by host.
       */
      public function __construct(private readonly array $hosts) {}

      /**
       * {@inheritdoc}
       */
      public function resolve(string $host): array {
        return $this->hosts[$host] ?? ['93.184.216.34'];
      }

    };
    return new FaviconFetcher(new Client(['handler' => $stack]), $resolver, new NullLogger(), $clock);
  }

  /**
   * Builds an HTML response with the head.
   */
  private function html(string $head): Response {
    return new Response(200, ['Content-Type' => 'text/html'], '<html><head>' . $head . '</head><body></body></html>');
  }

  /**
   * Tests that the linked icon is taken and a relative href resolved.
   */
  public function testLinkedIconWithRelativeHref(): void {
    $fetcher = $this->fetcher([
      $this->html('<link rel="icon" href="../img/icon.png">'),
      new Response(200, [], self::PNG),
    ]);
    $icon = $fetcher->fetch('https://example.com/a/b/');
    $this->assertSame(['bytes' => self::PNG, 'ext' => 'png'], $icon);
    $this->assertSame(['https://example.com/a/b/', 'https://example.com/a/img/icon.png'], $this->requested);
  }

  /**
   * Tests that the size closest to 32x32 wins over the apple-touch-icon.
   */
  public function testSizePreference(): void {
    $fetcher = $this->fetcher([
      $this->html(
        '<link rel="apple-touch-icon" sizes="180x180" href="/apple.png">'
        . '<link rel="shortcut icon" sizes="16x16" href="/small.png">'
        . '<link rel="icon" sizes="32x32" href="/best.png">'
      ),
      new Response(200, [], self::PNG),
    ]);
    $this->assertSame('png', $fetcher->fetch('https://example.com')['ext'] ?? NULL);
    $this->assertSame('https://example.com/best.png', $this->requested[1]);
  }

  /**
   * Tests the fallback to /favicon.ico.
   */
  public function testFallback(): void {
    $fetcher = $this->fetcher([
      $this->html('<title>No icon</title>'),
      new Response(200, [], self::ICO),
    ]);
    $this->assertSame(['bytes' => self::ICO, 'ext' => 'ico'], $fetcher->fetch('https://example.com/page'));
    $this->assertSame('https://example.com/favicon.ico', $this->requested[1]);
  }

  /**
   * Tests that a data: URL is decoded.
   */
  public function testDataUrl(): void {
    $fetcher = $this->fetcher([
      $this->html('<link rel="icon" href="data:image/png;base64,' . base64_encode(self::PNG) . '">'),
    ]);
    $this->assertSame('png', $fetcher->fetch('https://example.com')['ext'] ?? NULL);
  }

  /**
   * Tests the files that are not accepted.
   *
   * @param string $body
   *   The body of the icon response.
   */
  #[DataProvider('rejectedBodies')]
  public function testRejectedIcon(string $body): void {
    $fetcher = $this->fetcher([
      $this->html('<link rel="icon" href="/icon">'),
      new Response(200, ['Content-Type' => 'image/png'], $body),
      // The fallback is no better.
      new Response(200, [], $body),
    ]);
    $this->assertNull($fetcher->fetch('https://example.com'));
  }

  /**
   * Provides the rejected icon bodies.
   *
   * @return array<string, array{string}>
   *   The bodies.
   */
  public static function rejectedBodies(): array {
    return [
      'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
      'html' => ['<html><body>Not found</body></html>'],
      'oversize' => [self::PNG . str_repeat('a', 262144)],
    ];
  }

  /**
   * Tests that a linked SVG is not even requested.
   */
  public function testSvgLinkIsSkipped(): void {
    $fetcher = $this->fetcher([
      $this->html('<link rel="icon" type="image/svg+xml" href="/icon.svg">'),
      new Response(200, [], self::ICO),
    ]);
    $this->assertSame('ico', $fetcher->fetch('https://example.com')['ext'] ?? NULL);
    $this->assertSame('https://example.com/favicon.ico', $this->requested[1]);
  }

  /**
   * Tests that a private address is refused on the first hop.
   */
  public function testPrivateAddressOnFirstHop(): void {
    $fetcher = $this->fetcher([new Response(200, [], self::PNG)], ['intranet.test' => ['10.0.0.5']]);
    $this->assertNull($fetcher->fetch('https://intranet.test'));
    $this->assertSame([], $this->requested);
  }

  /**
   * Tests that a redirect hop to a private address is refused.
   *
   * @param string $address
   *   The address the redirect target resolves to.
   */
  #[DataProvider('privateAddresses')]
  public function testPrivateAddressOnRedirect(string $address): void {
    $fetcher = $this->fetcher(
      [
        // For the page and, as the fallback, for /favicon.ico.
        new Response(302, ['Location' => 'https://internal.test/x']),
        new Response(302, ['Location' => 'https://internal.test/x']),
        new Response(200, [], self::PNG),
      ],
      ['internal.test' => [$address]],
    );
    $this->assertNull($fetcher->fetch('https://example.com'));
    // Only the first hops were requested: the page and /favicon.ico.
    $this->assertSame(['https://example.com', 'https://example.com/favicon.ico'], $this->requested);
  }

  /**
   * Provides private, loopback, link-local and reserved addresses.
   *
   * @return array<string, array{string}>
   *   The addresses.
   */
  public static function privateAddresses(): array {
    return [
      'rfc1918' => ['192.168.1.1'],
      'loopback' => ['127.0.0.1'],
      'link-local' => ['169.254.169.254'],
      'ipv6 loopback' => ['::1'],
      'ipv6 unique local' => ['fd00::1'],
      'ipv6 link-local' => ['fe80::1'],
      'ipv4-mapped' => ['::ffff:10.0.0.1'],
      'cgnat' => ['100.100.100.200'],
      'ietf protocol' => ['192.0.0.8'],
      'benchmark' => ['198.19.0.1'],
      'test-net-1' => ['192.0.2.1'],
      'test-net-2' => ['198.51.100.1'],
      'test-net-3' => ['203.0.113.1'],
      'multicast' => ['224.0.0.1'],
      'ipv6 documentation' => ['2001:db8::1'],
      'ipv6 multicast' => ['ff02::1'],
      'teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2'],
      'nat64 of private' => ['64:ff9b::a00:1'],
      'nat64 of metadata' => ['64:ff9b::a9fe:a9fe'],
      '6to4 of private' => ['2002:c0a8:101::1'],
      '6to4 of loopback' => ['2002:7f00:1::1'],
    ];
  }

  /**
   * Tests that public addresses, also embedded in IPv6, are fetched.
   *
   * @param string $address
   *   The address of the host.
   */
  #[DataProvider('publicAddresses')]
  public function testPublicAddress(string $address): void {
    $fetcher = $this->fetcher([new Response(200, [], '<html></html>'), new Response(200, [], self::PNG)], ['site.test' => [$address]]);
    $this->assertSame('png', $fetcher->fetch('https://site.test')['ext'] ?? NULL);
  }

  /**
   * Provides public addresses.
   *
   * @return array<string, array{string}>
   *   The addresses.
   */
  public static function publicAddresses(): array {
    return [
      'ipv4' => ['93.184.215.14'],
      'ipv4 next to cgnat' => ['100.128.0.1'],
      'ipv6' => ['2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
      'nat64 of public' => ['64:ff9b::5db8:d80e'],
      '6to4 of public' => ['2002:5db8:d80e::1'],
      'ipv4-mapped public' => ['::ffff:93.184.215.14'],
    ];
  }

  /**
   * Tests that only the ports 80 and 443 are requested.
   *
   * @param string $url
   *   The base URL.
   * @param bool $allowed
   *   Whether it is requested.
   */
  #[DataProvider('ports')]
  public function testPorts(string $url, bool $allowed): void {
    $fetcher = $this->fetcher([new Response(200, [], '<html></html>'), new Response(200, [], self::PNG)]);
    $this->assertSame($allowed, $fetcher->fetch($url) !== NULL);
    $this->assertSame($allowed, $this->requested !== []);
  }

  /**
   * Provides URLs with ports.
   *
   * @return array<string, array{string, bool}>
   *   The URLs and whether they are requested.
   */
  public static function ports(): array {
    return [
      'default' => ['https://example.com', TRUE],
      'explicit 443' => ['https://example.com:443', TRUE],
      'explicit 80' => ['http://example.com:80', TRUE],
      'port 8080' => ['http://example.com:8080', FALSE],
      'ssh' => ['https://example.com:22', FALSE],
    ];
  }

  /**
   * Tests that a redirect to another port is refused.
   */
  public function testRedirectToOtherPort(): void {
    $fetcher = $this->fetcher([
      new Response(302, ['Location' => 'http://example.com:6379/']),
      new Response(200, [], self::PNG),
    ]);
    $fetcher->fetch('https://example.com');
    $this->assertNotContains('http://example.com:6379/', $this->requested);
  }

  /**
   * Tests that the whole fetch ends at the deadline while a body is read.
   */
  public function testDeadlineWhileReadingBody(): void {
    $now = 0.0;
    $reads = 0;
    $inner = Utils::streamFor('<html>' . str_repeat('a', 100000));
    $slow = FnStream::decorate($inner, [
      'read' => function (int $length) use (&$now, &$reads, $inner): string {
        $reads++;
        // Each read takes 4 s: every one stays below the per-read timeout.
        $now += 4;
        return $inner->read($length);
      },
    ]);
    $fetcher = $this->fetcher([new Response(200, [], $slow)], [], static function () use (&$now): float {
      return $now;
    });
    $this->assertNull($fetcher->fetch('https://example.com'));
    // Reads at 0 s, 4 s and 8 s; the check before the fourth, at 12 s, ends it.
    $this->assertSame(3, $reads);
    $this->assertSame(['https://example.com'], $this->requested);
  }

  /**
   * Tests that no hop starts after the deadline.
   */
  public function testDeadlineBetweenHops(): void {
    $now = -4.0;
    $redirect = fn (int $n) => new Response(302, ['Location' => '/r' . $n]);
    $fetcher = $this->fetcher([$redirect(1), $redirect(2), $redirect(3), $redirect(4)], [], static function () use (&$now): float {
      // Every look at the clock is 4 s after the one before.
      return $now += 4;
    });
    $this->assertNull($fetcher->fetch('https://example.com'));
    // Deadline 10 s: the hops at 4 s and 8 s run, the one at 12 s does not.
    $this->assertCount(2, $this->requested);
  }

  /**
   * Tests that the body of a redirect is closed before it is followed.
   */
  public function testRedirectBodyIsClosed(): void {
    $closed = 0;
    $body = FnStream::decorate(Utils::streamFor('moved'), [
      'close' => function () use (&$closed): void {
        $closed++;
      },
    ]);
    $fetcher = $this->fetcher([
      new Response(302, ['Location' => '/home'], $body),
      $this->html(''),
      new Response(200, [], self::PNG),
    ]);
    $this->assertSame('png', $fetcher->fetch('https://example.com')['ext'] ?? NULL);
    $this->assertSame(1, $closed);
  }

  /**
   * Tests that more than 3 redirects are refused.
   */
  public function testTooManyRedirects(): void {
    $redirect = fn (int $n) => new Response(302, ['Location' => '/r' . $n]);
    // 4 redirects for the page, 4 for /favicon.ico; the PNG is never reached.
    $fetcher = $this->fetcher([
      $redirect(1), $redirect(2), $redirect(3), $redirect(4),
      $redirect(5), $redirect(6), $redirect(7), $redirect(8),
      new Response(200, [], self::PNG),
    ]);
    $this->assertNull($fetcher->fetch('https://example.com'));
    $this->assertCount(8, $this->requested);
  }

  /**
   * Tests that 3 redirects are followed.
   */
  public function testThreeRedirectsAreFollowed(): void {
    $fetcher = $this->fetcher([
      new Response(301, ['Location' => 'https://www.example.com/']),
      new Response(302, ['Location' => '/home']),
      new Response(302, ['Location' => 'sub/']),
      $this->html('<link rel="icon" href="i.ico">'),
      new Response(200, [], self::ICO),
    ]);
    $this->assertSame('ico', $fetcher->fetch('https://example.com')['ext'] ?? NULL);
    $this->assertSame('https://www.example.com/sub/i.ico', $this->requested[4]);
  }

  /**
   * Tests the extension of each accepted type.
   */
  public function testMagicBytes(): void {
    $types = [
      'png' => self::PNG,
      'ico' => self::ICO,
      'gif' => 'GIF89a....',
      'jpg' => "\xff\xd8\xff\xe0....",
      'webp' => 'RIFF....WEBPVP8 ',
    ];
    foreach ($types as $ext => $bytes) {
      $fetcher = $this->fetcher([$this->html(''), new Response(200, [], $bytes)]);
      $this->assertSame($ext, $fetcher->fetch('https://example.com')['ext'] ?? NULL);
    }
  }

}

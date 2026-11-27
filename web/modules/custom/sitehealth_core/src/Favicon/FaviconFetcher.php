<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Favicon;

use Drupal\Component\Utility\Html;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Finds a site's favicon and downloads it.
 *
 * Discovery: the <link rel="icon"> candidates of the start page (the one with
 * the declared size closest to 32x32 first), then /favicon.ico. Only ICO, PNG,
 * GIF, JPEG and WebP, recognised by their magic bytes, up to 256 KB. Never
 * SVG: the copy is served from our own origin, where an opened SVG would be
 * stored XSS.
 *
 * The fetch is the application's first outbound request, and the scanner will
 * reuse it, so it is guarded even though base URLs come from administrators:
 * only http and https on the ports 80 and 443; at most 10 s for the whole fetch
 * (checked before every hop and while a body is read), and 5 s per request
 * (the stream handler applies it to the connect and to every read); at most 3
 * redirects, followed by hand so every hop is checked again; every address a
 * hop's host resolves to must be public (no private, loopback, link-local or
 * reserved range); bodies are streamed and cut off at the limit.
 *
 * Known limit: DNS rebinding is not prevented. The host is resolved for the
 * check and again by the HTTP client when it connects, and the connection is
 * not pinned to the checked address. The inputs are admin-only.
 */
final class FaviconFetcher {

  /**
   * The User-Agent of every request.
   */
  private const USER_AGENT = 'SitehealthBot/1.0';

  /**
   * The most bytes of an icon.
   */
  private const MAX_ICON_BYTES = 262144;

  /**
   * The most bytes read of the start page; the icons are linked in the head.
   */
  private const MAX_HTML_BYTES = 1048576;

  /**
   * The most redirects followed per request.
   */
  private const MAX_REDIRECTS = 3;

  /**
   * The most icon candidates of a page that are tried.
   */
  private const MAX_CANDIDATES = 3;

  /**
   * The icon size the sidebar shows (twice the CSS size).
   */
  private const WANTED_SIZE = 32;

  /**
   * The most seconds a whole fetch (every hop and read) may take.
   */
  private const TOTAL_TIMEOUT = 10;

  /**
   * The most seconds of one request: its connect and each of its reads.
   */
  private const REQUEST_TIMEOUT = 5;

  /**
   * The IPv4 ranges that are not public, beyond what filter_var() rejects.
   */
  private const BLOCKED_V4 = [
    '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
    '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16',
    '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
  ];

  /**
   * The IPv6 ranges that are not public.
   *
   * ::ffff:0:0/96, 64:ff9b::/96 and 2002::/16 embed an IPv4 address and are
   * judged by that one instead.
   */
  private const BLOCKED_V6 = [
    '::/128', '::1/128', '100::/64', '2001::/32', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'ff00::/8',
  ];

  /**
   * Returns the current time in seconds.
   *
   * @var \Closure():float
   */
  private readonly \Closure $clock;

  /**
   * The time the running fetch has to end by.
   */
  private float $deadline = 0.0;

  /**
   * Constructs the fetcher.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\sitehealth_core\Favicon\HostResolverInterface $resolver
   *   The host resolver.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param (\Closure(): float)|null $clock
   *   Returns the time in seconds; defaults to microtime().
   */
  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly HostResolverInterface $resolver,
    private readonly LoggerInterface $logger,
    ?\Closure $clock = NULL,
  ) {
    $this->clock = $clock ?? static fn (): float => microtime(TRUE);
  }

  /**
   * Fetches the favicon of a site.
   *
   * @return array{bytes: string, ext: string}|null
   *   The icon and its file extension, or NULL when there is none or the
   *   fetch failed (logged).
   */
  public function fetch(string $baseUrl): ?array {
    $this->deadline = ($this->clock)() + self::TOTAL_TIMEOUT;
    try {
      $page = $this->get($baseUrl, self::MAX_HTML_BYTES, TRUE);
      $finalUrl = $baseUrl;
      if ($page !== NULL) {
        $finalUrl = $page['url'];
        foreach ($this->candidates($page['body'], $finalUrl) as $candidate) {
          $icon = $this->download($candidate);
          if ($icon !== NULL) {
            return $icon;
          }
        }
      }
      $parts = parse_url($finalUrl);
      if (!isset($parts['scheme'], $parts['host'])) {
        return NULL;
      }
      $port = isset($parts['port']) ? ':' . $parts['port'] : '';
      return $this->download($parts['scheme'] . '://' . $parts['host'] . $port . '/favicon.ico');
    }
    catch (GuzzleException | \RuntimeException $exception) {
      $this->logger->warning('Favicon fetch for @url failed: @message', [
        '@url' => $baseUrl,
        '@message' => $exception->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Downloads a candidate (a data: or an http(s) URL) and checks it.
   *
   * @return array{bytes: string, ext: string}|null
   *   The icon, or NULL when it is no accepted image.
   */
  private function download(string $url): ?array {
    if (str_starts_with($url, 'data:')) {
      $bytes = $this->decodeDataUrl($url);
    }
    else {
      $bytes = $this->get($url, self::MAX_ICON_BYTES, FALSE)['body'] ?? NULL;
    }
    $ext = $bytes === NULL ? NULL : $this->sniff($bytes);
    return $ext === NULL ? NULL : ['bytes' => $bytes, 'ext' => $ext];
  }

  /**
   * Requests a URL, following up to 3 redirects that pass the host check.
   *
   * @param string $url
   *   The absolute URL.
   * @param int $limit
   *   The most body bytes.
   * @param bool $truncate
   *   Whether a longer body is cut off (TRUE) or refused (FALSE).
   *
   * @return array{body: string, url: string}|null
   *   The body and the final URL; NULL for a refused URL, a non-200 answer or
   *   a body over the limit.
   */
  private function get(string $url, int $limit, bool $truncate): ?array {
    for ($hops = 0; $hops <= self::MAX_REDIRECTS; $hops++) {
      if (!$this->isPublicUrl($url)) {
        $this->logger->warning('Favicon fetch refused the URL @url', ['@url' => $url]);
        return NULL;
      }
      $response = $this->httpClient->request('GET', $url, [
        RequestOptions::ALLOW_REDIRECTS => FALSE,
        // The stream handler ignores connect_timeout; its timeout bounds the
        // connect and each read.
        RequestOptions::TIMEOUT => min(self::REQUEST_TIMEOUT, $this->remaining()),
        RequestOptions::HTTP_ERRORS => FALSE,
        RequestOptions::STREAM => TRUE,
        RequestOptions::HEADERS => ['User-Agent' => self::USER_AGENT],
      ]);
      $status = $response->getStatusCode();
      if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
        $response->getBody()->close();
        $url = $this->resolveUrl($response->getHeaderLine('Location'), $url);
        continue;
      }
      if ($status !== 200) {
        return NULL;
      }
      $body = $this->readBody($response, $limit, $truncate);
      return $body === NULL ? NULL : ['body' => $body, 'url' => $url];
    }
    $this->logger->warning('Favicon fetch stopped after @count redirects from @url', [
      '@count' => self::MAX_REDIRECTS,
      '@url' => $url,
    ]);
    return NULL;
  }

  /**
   * Returns the seconds left of the fetch.
   *
   * @throws \RuntimeException
   *   When the deadline has passed.
   */
  private function remaining(): float {
    $remaining = $this->deadline - ($this->clock)();
    if ($remaining <= 0) {
      throw new \RuntimeException('The fetch took longer than ' . self::TOTAL_TIMEOUT . ' s');
    }
    return $remaining;
  }

  /**
   * Reads a response body, never more than the limit plus one chunk.
   */
  private function readBody(ResponseInterface $response, int $limit, bool $truncate): ?string {
    $stream = $response->getBody();
    $body = '';
    while (!$stream->eof()) {
      $this->remaining();
      $body .= $stream->read(8192);
      if (strlen($body) > $limit) {
        return $truncate ? substr($body, 0, $limit) : NULL;
      }
    }
    return $body;
  }

  /**
   * Tells whether a URL is http(s) and its host resolves to public addresses.
   */
  private function isPublicUrl(string $url): bool {
    $parts = parse_url($url);
    if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE)
      || ($parts['host'] ?? '') === '' || !in_array($parts['port'] ?? 80, [80, 443], TRUE)) {
      return FALSE;
    }
    $addresses = $this->resolver->resolve($parts['host']);
    if ($addresses === []) {
      return FALSE;
    }
    foreach ($addresses as $address) {
      if (!$this->isPublicAddress($address)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Tells whether an IP address is outside the private and reserved ranges.
   */
  private function isPublicAddress(string $address): bool {
    $packed = @inet_pton($address);
    if ($packed === FALSE) {
      return FALSE;
    }
    if (strlen($packed) === 16) {
      // IPv4-mapped (::ffff:a.b.c.d), NAT64 (64:ff9b::a.b.c.d) and 6to4
      // (2002:ab:cd::/48): judge the embedded IPv4 address.
      $embedded = match (TRUE) {
        str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff"), str_starts_with($packed, "\0\x64\xff\x9b" . str_repeat("\0", 8)) => substr($packed, 12),
        str_starts_with($packed, "\x20\x02") => substr($packed, 2, 4),
        default => NULL,
      };
      if ($embedded !== NULL) {
        return $this->isPublicAddress((string) inet_ntop($embedded));
      }
      foreach (self::BLOCKED_V6 as $cidr) {
        if ($this->inCidr($address, $cidr)) {
          return FALSE;
        }
      }
    }
    else {
      foreach (self::BLOCKED_V4 as $cidr) {
        if ($this->inCidr($address, $cidr)) {
          return FALSE;
        }
      }
    }
    return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== FALSE;
  }

  /**
   * Tells whether an IP address is inside a CIDR range of its own family.
   */
  private function inCidr(string $ip, string $cidr): bool {
    [$subnet, $bits] = explode('/', $cidr);
    $packedIp = inet_pton($ip);
    $packedSubnet = inet_pton($subnet);
    if ($packedIp === FALSE || $packedSubnet === FALSE || strlen($packedIp) !== strlen($packedSubnet)) {
      return FALSE;
    }
    $bytes = intdiv((int) $bits, 8);
    $rest = (int) $bits % 8;
    if (substr($packedIp, 0, $bytes) !== substr($packedSubnet, 0, $bytes)) {
      return FALSE;
    }
    if ($rest === 0) {
      return TRUE;
    }
    $mask = (0xff << (8 - $rest)) & 0xff;
    return (ord($packedIp[$bytes]) & $mask) === (ord($packedSubnet[$bytes]) & $mask);
  }

  /**
   * Lists the icon URLs a page links, best first.
   *
   * @return list<string>
   *   Absolute http(s) or data: URLs, at most MAX_CANDIDATES.
   */
  private function candidates(string $html, string $pageUrl): array {
    $xpath = new \DOMXPath(Html::load($html));
    $scored = [];
    foreach ($xpath->query('//link[@rel and @href]') ?: [] as $link) {
      if (!$link instanceof \DOMElement) {
        continue;
      }
      $rels = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [];
      if (!array_intersect($rels, ['icon', 'apple-touch-icon'])) {
        continue;
      }
      $href = trim($link->getAttribute('href'));
      $type = strtolower($link->getAttribute('type'));
      if ($href === '' || str_contains($type, 'svg') || preg_match('/\.svg([?#]|$)/i', $href)) {
        continue;
      }
      $scored[] = [$this->score($link->getAttribute('sizes')), count($scored), $this->resolveUrl($href, $pageUrl)];
    }
    // Lowest score first; the page order breaks ties.
    sort($scored);
    return array_slice(array_column($scored, 2), 0, self::MAX_CANDIDATES);
  }

  /**
   * Scores a declared size: the lower, the closer to 32x32; below 16 is last.
   */
  private function score(string $sizes): int {
    if (!preg_match('/(\d+)x(\d+)/i', $sizes, $match)) {
      // No size or "any": likely a favicon.ico of a usable size.
      return 20;
    }
    $size = (int) $match[1];
    return $size < 16 ? 1000 : abs($size - self::WANTED_SIZE);
  }

  /**
   * Resolves a reference against the URL of the document it appears in.
   */
  private function resolveUrl(string $reference, string $base): string {
    if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $reference)) {
      return $reference;
    }
    $parts = parse_url($base) ?: [];
    $origin = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (str_starts_with($reference, '//')) {
      return ($parts['scheme'] ?? 'http') . ':' . $reference;
    }
    if (str_starts_with($reference, '/')) {
      return $origin . $this->removeDotSegments($reference);
    }
    $dir = substr($parts['path'] ?? '/', 0, (int) strrpos($parts['path'] ?? '/', '/') + 1);
    return $origin . $this->removeDotSegments($dir . $reference);
  }

  /**
   * Removes "." and ".." segments from a path (with its query).
   */
  private function removeDotSegments(string $pathAndQuery): string {
    $split = explode('?', $pathAndQuery, 2);
    $path = $split[0];
    $rest = $split[1] ?? NULL;
    $out = [];
    foreach (explode('/', $path) as $segment) {
      if ($segment === '..') {
        array_pop($out);
      }
      elseif ($segment !== '.') {
        $out[] = $segment;
      }
    }
    $path = implode('/', $out);
    return ($path === '' ? '/' : $path) . ($rest === NULL ? '' : '?' . $rest);
  }

  /**
   * Decodes a data: URL.
   */
  private function decodeDataUrl(string $url): ?string {
    if (!preg_match('/^data:([^,]*),(.*)$/s', $url, $match)) {
      return NULL;
    }
    $isBase64 = str_ends_with(strtolower($match[1]), ';base64');
    $data = $isBase64 ? base64_decode($match[2], TRUE) : rawurldecode($match[2]);
    return is_string($data) && strlen($data) <= self::MAX_ICON_BYTES ? $data : NULL;
  }

  /**
   * Returns the file extension of an accepted image, judged by its bytes.
   */
  private function sniff(string $bytes): ?string {
    return match (TRUE) {
      str_starts_with($bytes, "\0\0\1\0") => 'ico',
      str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'png',
      str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'gif',
      str_starts_with($bytes, "\xff\xd8\xff") => 'jpg',
      str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'webp',
      default => NULL,
    };
  }

}

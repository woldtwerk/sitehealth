<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

/**
 * The one place that decides what counts as a render result.
 *
 * Both transports receive decoded JSON from the same runtime, and the payload
 * cache returns results that already went through this check. Validating in
 * one place keeps "is this a result?" identical for HTTP, CLI and cache hits,
 * instead of three slightly different array_intersect_key() calls.
 *
 * Requests arrive in two shapes: bare URL strings from older runtimes and
 * payload-cache entries, and {url, method, accept} objects from the replayer
 * that also serves plain fetch(). Both are normalized here, so callers only
 * ever see the object shape.
 *
 * Head tags ({tag, attributes, content}, see ssr/head.mjs) are filtered by
 * HeadTags here, so neither the payload cache nor IslandSsr ever holds a tag
 * that is not allowed.
 */
final class SsrResult {

  /**
   * A failed render: the runtime answered, the component could not render.
   *
   * It would fail the same way with the same payload, so callers treat it like
   * a render (cacheable) and not like an outage (see isFailure()).
   *
   * @param string $message
   *   Why the component could not render.
   *
   * @return array{error: string}
   *   The failure.
   */
  public static function failure(string $message): array {
    return ['error' => $message];
  }

  /**
   * Whether a render() outcome is a failure() of the component.
   *
   * SsrClientInterface::render() has three outcomes: a result with "html"; a
   * failure, i.e. the runtime answered but the component could not render
   * (it would happen again with the same payload); and NULL, i.e. no answer
   * from the runtime (transient: no endpoint, connection failure, timeout,
   * 403/503/504, budget exhausted, breaker open).
   *
   * @param mixed $result
   *   What render() returned.
   *
   * @phpstan-assert-if-true array{error: string} $result
   */
  public static function isFailure(mixed $result): bool {
    return \is_array($result) && \is_string($result['error'] ?? NULL) && !isset($result['html']);
  }

  /**
   * Validates and normalizes a decoded runtime result.
   *
   * @param mixed $data
   *   The decoded JSON: an object becomes an array, anything else is invalid.
   *
   * @return array{html: string, requests?: array<int, array{url: string, method: string, accept: string|null}>, fallback?: array<mixed>, head?: list<array{tag: string, attributes: array<string, string>, content: string}>}|null
   *   The result, or NULL when the data carries no usable HTML.
   */
  public static function fromData(mixed $data): ?array {
    if (!\is_array($data) || !\is_string($data['html'] ?? NULL)) {
      return NULL;
    }
    $result = ['html' => $data['html']];
    if (isset($data['requests']) && \is_array($data['requests'])) {
      $requests = [];
      $seen = [];
      foreach ($data['requests'] as $request) {
        $normalized = self::request($request);
        // Dedupe by URL: the JSON:API client and the plain-fetch replayer can
        // report the same URL within one render, and the caller compares URLs.
        if ($normalized === NULL || isset($seen[$normalized['url']])) {
          continue;
        }
        $seen[$normalized['url']] = TRUE;
        $requests[] = $normalized;
      }
      $result['requests'] = $requests;
    }
    // Fallback data for hydration; its shape is the renderer's business.
    if (isset($data['fallback']) && \is_array($data['fallback'])) {
      $result['fallback'] = $data['fallback'];
    }
    if (isset($data['head'])) {
      $head = HeadTags::filter($data['head']);
      if ($head !== []) {
        $result['head'] = $head;
      }
    }
    return $result;
  }

  /**
   * Normalizes one reported request, or NULL when it is unusable.
   *
   * Only root-relative and http(s) URLs are reported: everything else cannot
   * be a sub-request on this site, and FetchPolicy would refuse it anyway.
   *
   * @param mixed $request
   *   A URL string (older shape) or a {url, method, accept} object.
   *
   * @return array{url: string, method: string, accept: string|null}|null
   *   The normalized request.
   */
  private static function request(mixed $request): ?array {
    if (\is_string($request)) {
      $url = $request;
      $method = 'GET';
      $accept = NULL;
    }
    elseif (\is_array($request) && \is_string($request['url'] ?? NULL)) {
      $url = $request['url'];
      $method = \is_string($request['method'] ?? NULL) ? strtoupper($request['method']) : 'GET';
      $accept = \is_string($request['accept'] ?? NULL) ? $request['accept'] : NULL;
    }
    else {
      return NULL;
    }

    $parts = parse_url($url);
    if ($parts === FALSE || !isset($parts['path'])) {
      return NULL;
    }
    if (isset($parts['scheme'])) {
      if (!\in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE) || !isset($parts['host'])) {
        return NULL;
      }
    }
    elseif (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
      return NULL;
    }
    return ['url' => $url, 'method' => $method, 'accept' => $accept];
  }

}

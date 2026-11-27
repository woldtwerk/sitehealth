<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Render\Markup;

/**
 * Filters the head tags a server render reports, and turns them into html_head.
 *
 * A security boundary: the tags come from component code, which must not be
 * able to put script, redirects or tracking into the page head. Everything
 * not explicitly allowed is dropped, per tag and per attribute (allowlists, no
 * blocklist):
 * - title: its text only (never emitted into html_head, see IslandSsr);
 * - meta: name, property or charset (one of them required), content; never
 *   http-equiv (refresh, set-cookie, CSP);
 * - link: rel tokens from a small list, an http(s) or root-relative href;
 * - script: only type="application/ld+json" with valid JSON, encoded again so
 *   it cannot close its element;
 * - comments ("#comment"), for frameworks' head hydration markers: a short
 *   token without "--" that cannot end the comment early;
 * - data-dh on meta and link: the identity Solid's head registry adopts the
 *   server tag by on hydration (without it the client adds a second tag).
 *
 * Event handler attributes (on*) and every other attribute are dropped with
 * the allowlists; attribute names compare case-insensitively.
 */
final class HeadTags {

  /**
   * The tag name of a comment in the {tag, attributes, content} shape.
   */
  public const COMMENT = '#comment';

  /**
   * The attributes kept per tag.
   */
  private const ATTRIBUTES = [
    'title' => [],
    'meta' => ['name', 'property', 'content', 'charset', 'data-dh'],
    'link' => ['rel', 'href', 'hreflang', 'type', 'as', 'media', 'sizes', 'crossorigin', 'fetchpriority', 'data-dh'],
    'script' => ['type'],
    self::COMMENT => [],
  ];

  /**
   * The link relations a component may add.
   */
  private const LINK_RELS = ['canonical', 'alternate', 'preload', 'modulepreload', 'stylesheet', 'icon'];

  /**
   * Comment text: tokens like Svelte's hash markers, "[" or "]".
   *
   * No "--" (which ends a comment in some parsers), no leading or trailing
   * "-" (which would form "-->" with the delimiter), no "<" or ">".
   */
  private const COMMENT_PATTERN = '/^[A-Za-z0-9_:.=\[\]]*(?:-[A-Za-z0-9_:.=\[\]]+)*$/';

  /**
   * The longest comment kept.
   */
  private const COMMENT_MAX_LENGTH = 128;

  /**
   * Keeps the allowed tags of a runtime result's "head".
   *
   * @param mixed $head
   *   The decoded "head" of a render result: a list of {tag, attributes,
   *   content} objects.
   *
   * @return list<array{tag: string, attributes: array<string, string>, content: string}>
   *   The allowed tags with their allowed attributes, in their order.
   */
  public static function filter(mixed $head): array {
    if (!\is_array($head)) {
      return [];
    }
    $tags = [];
    foreach ($head as $item) {
      $tag = \is_array($item) ? self::tag($item) : NULL;
      if ($tag !== NULL) {
        $tags[] = $tag;
      }
    }
    return $tags;
  }

  /**
   * The html_head attachments of filtered tags, titles left out.
   *
   * Keys are hashes of the tag, so the same tag of two islands is printed
   * once.
   *
   * @param list<array{tag: string, attributes: array<string, string>, content: string}> $tags
   *   Tags from ::filter().
   *
   * @return list<array{0: array<string, mixed>, 1: string}>
   *   html_head items.
   */
  public static function htmlHead(array $tags): array {
    $items = [];
    foreach ($tags as $tag) {
      $key = 'sdc_islands_head:' . hash('xxh3', serialize($tag));
      if ($tag['tag'] === self::COMMENT) {
        // html_tag cannot print a comment, and core makes every item without
        // a #type an html_tag. The text passed ::filter()'s pattern, so it
        // cannot leave the comment.
        $items[] = [
          [
            '#type' => 'inline_template',
            '#template' => '{{ comment }}',
            '#context' => ['comment' => Markup::create('<!--' . $tag['content'] . '-->')],
          ],
          $key,
        ];
      }
      elseif ($tag['tag'] !== 'title') {
        $element = ['#type' => 'html_tag', '#tag' => $tag['tag'], '#attributes' => $tag['attributes']];
        if ($tag['tag'] === 'script') {
          // Re-encoded JSON: <, > and & are \u-escaped (see ::tag()).
          $element['#value'] = Markup::create($tag['content']);
        }
        $items[] = [$element, $key];
      }
    }
    return $items;
  }

  /**
   * One tag, filtered, or NULL when it is not allowed.
   *
   * @param array<mixed> $item
   *   A {tag, attributes, content} object.
   *
   * @return array{tag: string, attributes: array<string, string>, content: string}|null
   *   The tag.
   */
  private static function tag(array $item): ?array {
    $name = \is_string($item['tag'] ?? NULL) ? strtolower($item['tag']) : '';
    if (!isset(self::ATTRIBUTES[$name])) {
      return NULL;
    }
    $content = \is_string($item['content'] ?? NULL) ? $item['content'] : '';
    $attributes = [];
    foreach (\is_array($item['attributes'] ?? NULL) ? $item['attributes'] : [] as $attribute => $value) {
      $attribute = strtolower((string) $attribute);
      if ($name === 'meta' && $attribute === 'http-equiv') {
        return NULL;
      }
      if (\in_array($attribute, self::ATTRIBUTES[$name], TRUE) && (\is_string($value) || \is_int($value) || \is_float($value))) {
        $attributes[$attribute] = (string) $value;
      }
    }

    switch ($name) {
      case 'title':
        return ['tag' => 'title', 'attributes' => [], 'content' => $content];

      case 'meta':
        if (!isset($attributes['name']) && !isset($attributes['property']) && !isset($attributes['charset'])) {
          return NULL;
        }
        return ['tag' => 'meta', 'attributes' => $attributes, 'content' => ''];

      case 'link':
        $rels = preg_split('/\s+/', strtolower(trim($attributes['rel'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($rels === [] || array_diff($rels, self::LINK_RELS) !== [] || !self::url($attributes['href'] ?? '')) {
          return NULL;
        }
        return ['tag' => 'link', 'attributes' => $attributes, 'content' => ''];

      case 'script':
        if (strtolower(trim($attributes['type'] ?? '')) !== 'application/ld+json') {
          return NULL;
        }
        $data = Json::decode($content);
        if (!\is_array($data)) {
          return NULL;
        }
        // Json::encode() \u-escapes <, >, & and quotes: "</script" and
        // "<!--" cannot appear in the element's text.
        return ['tag' => 'script', 'attributes' => ['type' => 'application/ld+json'], 'content' => Json::encode($data)];

      default:
        if (\strlen($content) > self::COMMENT_MAX_LENGTH || !preg_match(self::COMMENT_PATTERN, $content)) {
          return NULL;
        }
        return ['tag' => self::COMMENT, 'attributes' => [], 'content' => $content];
    }
  }

  /**
   * Whether an href is root-relative or an absolute http(s) URL.
   *
   * Everything else (javascript:, data:, protocol-relative "//", "/\" that
   * browsers treat like "//", control characters) is refused.
   */
  private static function url(string $href): bool {
    if ($href === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $href)) {
      return FALSE;
    }
    if (str_starts_with($href, '/')) {
      return !str_starts_with($href, '//');
    }
    $parts = parse_url($href);
    return \is_array($parts)
      && \in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], TRUE)
      && ($parts['host'] ?? '') !== '';
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\sdc_islands\Ssr\HeadTags;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the filter for head tags that component code reports.
 *
 * Catches component code putting script, redirects (meta refresh), event
 * handlers or javascript: links into the page head, closing a JSON-LD script
 * early, or ending a hydration comment early.
 */
#[CoversClass(HeadTags::class)]
#[Group('sdc_islands')]
final class HeadTagsTest extends UnitTestCase {

  /**
   * Only allowed tags and attributes stay; JSON-LD cannot break out.
   */
  public function testFilterKeepsOnlyAllowedTags(): void {
    $tags = HeadTags::filter([
      ['tag' => 'TITLE', 'attributes' => ['onclick' => 'x()'], 'content' => 'A & B'],
      ['tag' => 'meta', 'attributes' => ['name' => 'description', 'content' => 'Hi', 'onload' => 'x()']],
      [
        'tag' => 'meta',
        'attributes' => ['name' => 'x', 'content' => 'y', 'data-dh' => 'meta:name:x', 'data-foo' => 'z'],
      ],
      ['tag' => 'meta', 'attributes' => ['http-equiv' => 'refresh', 'name' => 'x', 'content' => '0;url=//evil']],
      ['tag' => 'meta', 'attributes' => ['content' => 'no name']],
      ['tag' => 'link', 'attributes' => ['rel' => 'canonical', 'href' => '/page', 'OnError' => 'x()']],
      ['tag' => 'link', 'attributes' => ['rel' => 'icon', 'href' => 'javascript:alert(1)']],
      ['tag' => 'link', 'attributes' => ['rel' => 'icon', 'href' => 'data:image/png;base64,AA']],
      ['tag' => 'link', 'attributes' => ['rel' => 'stylesheet', 'href' => '//evil.example/x.css']],
      ['tag' => 'link', 'attributes' => ['rel' => 'stylesheet', 'href' => '/\\evil.example/x.css']],
      ['tag' => 'link', 'attributes' => ['rel' => 'preload prefetch', 'href' => '/x']],
      [
        'tag' => 'script',
        'attributes' => ['type' => 'application/ld+json'],
        'content' => '{"name": "</script><script>alert(1)</script><!--"}',
      ],
      ['tag' => 'script', 'attributes' => ['type' => 'application/ld+json'], 'content' => 'not json'],
      ['tag' => 'script', 'attributes' => ['src' => '/x.js'], 'content' => ''],
      ['tag' => 'style', 'attributes' => [], 'content' => 'body{}'],
      ['tag' => 'base', 'attributes' => ['href' => 'https://evil.example/']],
      ['tag' => '#comment', 'content' => '1x2y3z'],
      ['tag' => '#comment', 'content' => '-->'],
      ['tag' => '#comment', 'content' => 'a--b'],
      ['tag' => '#comment', 'content' => 'x-'],
      'not a tag',
    ]);

    $this->assertSame([
      ['tag' => 'title', 'attributes' => [], 'content' => 'A & B'],
      ['tag' => 'meta', 'attributes' => ['name' => 'description', 'content' => 'Hi'], 'content' => ''],
      ['tag' => 'meta', 'attributes' => ['name' => 'x', 'content' => 'y', 'data-dh' => 'meta:name:x'], 'content' => ''],
      ['tag' => 'link', 'attributes' => ['rel' => 'canonical', 'href' => '/page'], 'content' => ''],
      [
        'tag' => 'script',
        'attributes' => ['type' => 'application/ld+json'],
        'content' => '{"name":"\u003C\/script\u003E\u003Cscript\u003Ealert(1)\u003C\/script\u003E\u003C!--"}',
      ],
      ['tag' => '#comment', 'attributes' => [], 'content' => '1x2y3z'],
    ], $tags);

    // The title never becomes an html_head element (it only sets the page
    // title on opt-in); the comment is printed as filtered markup.
    $items = HeadTags::htmlHead($tags);
    $this->assertSame(
      ['meta', 'meta', 'link', 'script', NULL],
      array_map(static fn(array $item): mixed => $item[0]['#tag'] ?? NULL, $items)
    );
    $this->assertSame('<!--1x2y3z-->', (string) $items[4][0]['#context']['comment']);
  }

}

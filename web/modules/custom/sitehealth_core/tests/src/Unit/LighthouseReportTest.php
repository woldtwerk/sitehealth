<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Unit;

use Drupal\sitehealth_core\Scan\LighthouseReport;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the reader of the raw Lighthouse reports.
 *
 * The fixtures are built here, never taken from a site: the reports of the
 * local installation are private.
 */
#[Group('sitehealth_core')]
final class LighthouseReportTest extends UnitTestCase {

  /**
   * The report groups the audits that did not pass, by category.
   */
  public function testFailedAuditsByCategory(): void {
    $groups = LighthouseReport::fromGzip($this->report([
      'passing' => ['score' => 1, 'title' => 'Passing'],
      'failing' => ['score' => 0.5, 'title' => 'Failing audit', 'displayValue' => '1.2 s'],
      'zero' => ['score' => 0, 'title' => 'Zero'],
      'manual' => ['score' => 0, 'scoreDisplayMode' => 'manual', 'title' => 'Manual'],
      'informative' => ['score' => 0, 'scoreDisplayMode' => 'informative', 'title' => 'Informative'],
      'not_applicable' => ['score' => 0, 'scoreDisplayMode' => 'notApplicable', 'title' => 'N/A'],
      'no_score' => ['score' => NULL, 'title' => 'Binary'],
      'string_score' => ['score' => '0.5', 'title' => 'Not numeric'],
      'mode_numeric' => ['score' => 0.89, 'title' => 'Just below'],
      // A title without text falls back to the audit ID; values are optional.
      'no-title' => ['score' => 0.1],
      'empty-title' => ['score' => 0.1, 'title' => '', 'displayValue' => NULL],
    ], [
      'performance' => [
        'passing', 'failing', 'zero', 'manual', 'informative', 'not_applicable', 'no_score',
        'string_score', 'mode_numeric',
      ],
      'accessibility' => [],
      'seo' => ['no-title', 'empty-title'],
    ]));

    $this->assertIsArray($groups);
    $this->assertSame(LighthouseReport::CATEGORIES, array_keys($groups));
    $this->assertSame([
      ['title' => 'Failing audit', 'value' => '1.2 s'],
      ['title' => 'Zero', 'value' => ''],
      ['title' => 'Just below', 'value' => ''],
    ], $groups['performance']);
    $this->assertSame([], $groups['accessibility']);
    $this->assertSame([], $groups['best-practices']);
    $this->assertSame([
      ['title' => 'no-title', 'value' => ''],
      ['title' => 'empty-title', 'value' => ''],
    ], $groups['seo']);
  }

  /**
   * Long titles and values are truncated; a category shows at most 100.
   */
  public function testLimits(): void {
    $audits = [
      'long' => ['score' => 0.1, 'title' => str_repeat('a', 600), 'displayValue' => str_repeat('b', 600)],
    ];
    $refs = ['long'];
    for ($i = 0; $i < 150; $i++) {
      $audits['audit-' . $i] = ['score' => 0.1, 'title' => 'Audit ' . $i];
      $refs[] = 'audit-' . $i;
    }
    $groups = LighthouseReport::fromGzip($this->report($audits, ['performance' => $refs]));
    $this->assertIsArray($groups);
    $this->assertCount(100, $groups['performance']);
    $this->assertSame(str_repeat('a', 500), $groups['performance'][0]['title']);
    $this->assertSame(str_repeat('b', 500), $groups['performance'][0]['value']);
  }

  /**
   * Anything that is not a report is NULL, never a warning or an exception.
   */
  public function testInvalidInput(): void {
    $this->assertNull(LighthouseReport::fromGzip(''));
    $this->assertNull(LighthouseReport::fromGzip('not gzip'));
    $this->assertNull(LighthouseReport::fromGzip(gzencode('{not json')));
    $this->assertNull(LighthouseReport::fromGzip(gzencode('"a string"')));
    $this->assertNull(LighthouseReport::fromGzip(gzencode('{"axe": {}}')));
    $this->assertNull(LighthouseReport::fromGzip(gzencode('{"lighthouse": "no report"}')));
    $this->assertNull(LighthouseReport::fromGzip(gzencode('{"lighthouse": {"audits": {}}}')));
    // A report without categories has nothing to show, but is a report.
    $empty = LighthouseReport::fromGzip(gzencode('{"lighthouse": {"audits": {}, "categories": {}}}'));
    $this->assertSame(['performance' => [], 'accessibility' => [], 'best-practices' => [], 'seo' => []], $empty);
    // A report larger than the limit is not read.
    $this->assertNull(LighthouseReport::fromGzip(str_repeat('x', LighthouseReport::MAX_BYTES + 1)));
  }

  /**
   * A URI outside the report directory is never read.
   */
  public function testFromUriRejectsForeignPaths(): void {
    $this->assertNull(LighthouseReport::fromUri(NULL));
    $this->assertNull(LighthouseReport::fromUri('public://sitehealth/reports/1/2/3-mobile.json.gz'));
    $this->assertNull(LighthouseReport::fromUri('private://sitehealth/other.json.gz'));
    $this->assertNull(LighthouseReport::fromUri('private://sitehealth/reports/'));
    $this->assertNull(LighthouseReport::fromUri('private://sitehealth/reports/missing.json.gz'));
    // A ".." segment would climb out of the report directory. A UnitTestCase
    // has no private:// wrapper, so these only smoke-test the NULL path; the
    // real traversal proof is
    // PagesScreensTest::testReportReadingStaysInItsDirectory().
    $this->assertNull(LighthouseReport::fromUri('private://sitehealth/reports/../other.json.gz'));
    $this->assertNull(LighthouseReport::fromUri('private://sitehealth/reports/1/../../other.json.gz'));
  }

  /**
   * A report that would not fit in the memory left is not decoded.
   */
  public function testMemoryLimit(): void {
    // The fixtures are built while memory is still plentiful: the JSON of
    // ~256 KiB and its gzip copy need memory themselves.
    $big = $this->report([
      'huge' => ['score' => 0.1, 'title' => str_repeat('a', 256 * 1024)],
    ], ['performance' => ['huge']]);
    $small = $this->report([
      'small' => ['score' => 0.1, 'title' => 'Small'],
    ], ['performance' => ['small']]);
    $old = (string) ini_get('memory_limit');
    // The real usage, which PHP allows no limit below, plus headroom for the
    // decompression of the small report.
    $target = memory_get_usage(TRUE) + 2 * 1024 * 1024;
    ini_set('memory_limit', (string) $target);
    try {
      // Without a changed limit the guard cannot be reached: fail loudly.
      $this->assertSame((string) $target, (string) ini_get('memory_limit'));
      // ~256 KiB of JSON needs ~4 MiB decoded (the pessimistic factor of 16),
      // more than the ~2 MiB left once the report is decompressed.
      $this->assertNull(LighthouseReport::fromGzip($big));
      $groups = LighthouseReport::fromGzip($small);
      $this->assertIsArray($groups);
      $this->assertSame([['title' => 'Small', 'value' => '']], $groups['performance']);
    }
    finally {
      ini_set('memory_limit', $old);
    }
  }

  /**
   * Builds a gzipped report from audits and category references.
   *
   * @param array<string, array<string, mixed>> $audits
   *   The audits, keyed by ID.
   * @param array<string, list<string>> $categories
   *   The audit IDs by category ID.
   */
  private function report(array $audits, array $categories): string {
    $refs = [];
    foreach ($categories as $category => $ids) {
      $refs[$category] = ['auditRefs' => array_map(static fn (string $id): array => ['id' => $id], $ids)];
    }
    return (string) gzencode((string) json_encode([
      'lighthouse' => ['audits' => $audits, 'categories' => $refs],
      'axe' => ['violations' => []],
    ]));
  }

}

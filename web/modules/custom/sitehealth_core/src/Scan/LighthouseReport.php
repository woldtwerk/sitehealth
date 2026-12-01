<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Scan;

use Drupal\Component\Utility\Bytes;

/**
 * The audits of a raw report that did not pass, grouped by category.
 *
 * Pure and static: the worker stores the whole Lighthouse result as gzipped
 * JSON ({"lighthouse": lhr, "axe": …}), so no service and no database row is
 * involved. Everything in the report comes from a scanned site, so the values
 * are returned as plain text with a length limit; the caller escapes them.
 */
final class LighthouseReport {

  /**
   * The categories of the report, in display order.
   */
  public const CATEGORIES = ['performance', 'accessibility', 'best-practices', 'seo'];

  /**
   * How many audits one category shows.
   */
  private const MAX_AUDITS = 100;

  /**
   * How many characters of a title or value are kept.
   */
  private const MAX_TEXT = 500;

  /**
   * The largest report that is read, in bytes.
   */
  public const MAX_BYTES = 20971520;

  /**
   * A score below this is a failed audit.
   */
  private const PASS_SCORE = 0.9;

  /**
   * Audits with these modes were not measured and are never "failed".
   */
  private const SKIP_MODES = ['manual', 'informative', 'notApplicable'];

  /**
   * Estimated decoded size per byte of JSON, for the memory check.
   *
   * Each decoded key and value is a zend_string or hash-table entry, so a
   * decoded report takes several times its JSON size. The factor is
   * deliberately pessimistic: rejecting a readable report is the softer
   * failure.
   */
  private const MEMORY_FACTOR = 16;

  /**
   * The directory of the raw reports, as written by ReportStore.
   */
  private const REPORT_DIRECTORY = 'private://sitehealth/reports/';

  /**
   * Reads the report file of a result, grouped by category.
   *
   * Only files below the report directory of the private file system are
   * read: the URI comes from a database row, and a hand-edited row must not
   * make a page read an arbitrary file. A ".." segment below the directory
   * would climb out of it, so such a URI is rejected as well.
   *
   * @param string|null $uri
   *   The report URI of a page result, or NULL.
   *
   * @return array<string, list<array{title: string, value: string}>>|null
   *   The failed audits by category, or NULL when there is no readable report.
   */
  public static function fromUri(?string $uri): ?array {
    if ($uri === NULL || !str_starts_with($uri, self::REPORT_DIRECTORY)) {
      return NULL;
    }
    // A path segment ".." below the directory would leave it.
    if (preg_match('#(?:^|/)\.\.(?:/|$)#', substr($uri, strlen(self::REPORT_DIRECTORY))) === 1) {
      return NULL;
    }
    // One byte more than allowed, so an oversized file is rejected instead of
    // being read into memory.
    $bytes = @file_get_contents($uri, FALSE, NULL, 0, self::MAX_BYTES + 1);
    return is_string($bytes) ? self::fromGzip($bytes) : NULL;
  }

  /**
   * Returns the audits that did not pass, grouped by category.
   *
   * @param string $bytes
   *   The gzipped JSON of a report.
   *
   * @return array<string, list<array{title: string, value: string}>>|null
   *   One list per category, empty when everything passed, or NULL when the
   *   bytes are not a readable Lighthouse report.
   */
  public static function fromGzip(string $bytes): ?array {
    if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
      return NULL;
    }
    // A report of 20 MiB of JSON is far below the default depth of 512.
    $json = @gzdecode($bytes, self::MAX_BYTES);
    if (!is_string($json)) {
      return NULL;
    }
    // Decoding the JSON takes several times its size in memory: near the limit
    // that is a fatal error, not an exception, so it is checked first.
    if (!self::fitsInMemory($json)) {
      return NULL;
    }
    $report = json_decode($json, TRUE);
    if (!is_array($report)) {
      return NULL;
    }
    $lighthouse = $report['lighthouse'] ?? NULL;
    if (!is_array($lighthouse)) {
      return NULL;
    }
    $categories = $lighthouse['categories'] ?? NULL;
    $audits = $lighthouse['audits'] ?? NULL;
    if (!is_array($categories) || !is_array($audits)) {
      return NULL;
    }

    $groups = [];
    foreach (self::CATEGORIES as $category) {
      $definition = $categories[$category] ?? NULL;
      $refs = is_array($definition) ? ($definition['auditRefs'] ?? NULL) : NULL;
      $groups[$category] = is_array($refs) ? self::failed($refs, $audits) : [];
    }
    return $groups;
  }

  /**
   * Filters the audit references of one category.
   *
   * @param array<mixed> $refs
   *   The `auditRefs` of a category.
   * @param array<mixed> $audits
   *   The `audits` of the report, keyed by audit ID.
   *
   * @return list<array{title: string, value: string}>
   *   The failed audits, in the order of the references.
   */
  private static function failed(array $refs, array $audits): array {
    $failed = [];
    foreach ($refs as $ref) {
      if (count($failed) >= self::MAX_AUDITS) {
        break;
      }
      $id = is_array($ref) ? ($ref['id'] ?? NULL) : NULL;
      if (!is_string($id)) {
        continue;
      }
      $audit = $audits[$id] ?? NULL;
      if (!is_array($audit)) {
        continue;
      }
      // A missing score is not a failure: only a measured, numeric score below
      // the pass mark counts.
      $score = $audit['score'] ?? NULL;
      if (!is_int($score) && !is_float($score)) {
        continue;
      }
      if ($score >= self::PASS_SCORE) {
        continue;
      }
      $mode = $audit['scoreDisplayMode'] ?? NULL;
      if (is_string($mode) && in_array($mode, self::SKIP_MODES, TRUE)) {
        continue;
      }
      $title = self::text($audit['title'] ?? NULL);
      $failed[] = [
        // An audit without a title is shown by its ID.
        'title' => $title === '' ? $id : $title,
        'value' => self::text($audit['displayValue'] ?? NULL),
      ];
    }
    return $failed;
  }

  /**
   * Whether the decoded report fits in the memory left before the limit.
   *
   * The decoded size is estimated with MEMORY_FACTOR bytes per byte of JSON,
   * against the real usage, which is what PHP compares its limit with. A limit
   * of -1 (or none) is unlimited: Bytes::toNumber() would drop the minus sign
   * of -1, so the limit is read first.
   *
   * @param string $json
   *   The JSON of a report.
   */
  private static function fitsInMemory(string $json): bool {
    $limit = trim((string) ini_get('memory_limit'));
    if ((float) $limit <= 0) {
      return TRUE;
    }
    return memory_get_usage(TRUE) + strlen($json) * self::MEMORY_FACTOR
      <= Bytes::toNumber($limit);
  }

  /**
   * Reads a text value of the report, truncated to the length limit.
   */
  private static function text(mixed $value): string {
    return is_string($value) ? mb_substr($value, 0, self::MAX_TEXT) : '';
  }

}

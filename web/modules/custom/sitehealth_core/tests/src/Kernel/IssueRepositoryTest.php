<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Scan\IssueRepository;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the accessibility issue reads the UI uses.
 */
#[Group('sitehealth_core')]
final class IssueRepositoryTest extends SitehealthKernelTestBase {

  /**
   * Rules are grouped, ordered by severity, and carry both counts.
   */
  public function testRulesGrouping(): void {
    $project = $this->createProject();
    $project_id = (int) $project->id();
    $a = $this->page($project_id, '/a');
    $b = $this->page($project_id, '/b');
    $c = $this->page($project_id, '/c');

    // image-alt: 3 elements on 2 pages, help text and documentation.
    $this->issue($project_id, $a, 'image-alt', 'critical', 'open',
      "Images must have alternative text\nFix the <img> element.", 'https://deque.example/image-alt');
    $this->issue($project_id, $a, 'image-alt', 'minor', 'open', 'Images must have alternative text');
    $this->issue($project_id, $b, 'image-alt', 'critical', 'open', 'Images must have alternative text');
    // color-contrast: 1 element on 1 page, no help text or documentation.
    $this->issue($project_id, $c, 'color-contrast', 'serious', 'open');
    // One rule per remaining impact, and one without an impact.
    $this->issue($project_id, $c, 'moderate-rule', 'moderate', 'open');
    $this->issue($project_id, $c, 'unknown-rule', NULL, 'open');

    $repository = $this->container->get(IssueRepository::class);
    $rows = $repository->rules($project, NULL, NULL);

    // Severity order uses the ranks, not the alphabetical string order.
    $this->assertSame(['image-alt', 'color-contrast', 'moderate-rule', 'unknown-rule'], array_column($rows, 'rule_id'));
    $this->assertSame(['critical', 'serious', 'moderate', NULL], array_column($rows, 'impact'));
    $this->assertSame([2, 1, 1, 1], array_column($rows, 'pages'));
    $this->assertSame([3, 1, 1, 1], array_column($rows, 'elements'));
    // The first line of the sample issue is the rule's help text; a rule
    // without text shows its ID.
    $this->assertSame('Images must have alternative text', $rows[0]['help']);
    $this->assertSame('https://deque.example/image-alt', $rows[0]['help_url']);
    $this->assertSame('color-contrast', $rows[1]['help']);
    $this->assertSame('', $rows[1]['help_url']);
    // NULL impact is only listed without an impact filter, and the filter
    // narrows the rows before they are grouped.
    $this->assertNull($rows[3]['impact']);
    $this->assertSame(['image-alt'], array_column($repository->rules($project, NULL, 'minor'), 'rule_id'));
  }

  /**
   * The status and impact filters narrow both queries.
   */
  public function testFilters(): void {
    $project = $this->createProject();
    $project_id = (int) $project->id();
    $a = $this->page($project_id, '/a');
    $b = $this->page($project_id, '/b');
    // Inserted out of page order: the occurrence query sorts by path, then ID.
    $this->issue($project_id, $b, 'image-alt', 'critical', 'open', "Help\nB first");
    $this->issue($project_id, $a, 'image-alt', 'critical', 'open', "Help\nA first");
    $this->issue($project_id, $a, 'image-alt', 'critical', 'open', "Help\nA second");
    $this->issue($project_id, $a, 'image-alt', 'critical', 'fixed');
    $this->issue($project_id, $a, 'image-alt', 'minor', 'open');
    $this->issue($project_id, $b, 'image-alt', 'critical', 'fixed');
    $this->issue($project_id, $b, 'color-contrast', 'minor', 'open');

    $repository = $this->container->get(IssueRepository::class);

    $open = $repository->rules($project, 'open', NULL);
    $this->assertSame(['image-alt', 'color-contrast'], array_column($open, 'rule_id'));
    $this->assertSame([2, 1], array_column($open, 'pages'));
    $this->assertSame([4, 1], array_column($open, 'elements'));

    $fixed = $repository->rules($project, 'fixed', NULL);
    $this->assertSame(['image-alt'], array_column($fixed, 'rule_id'));
    $this->assertSame([2], array_column($fixed, 'pages'));
    $this->assertSame([2], array_column($fixed, 'elements'));

    $critical = $repository->rules($project, 'open', 'critical');
    $this->assertSame(['image-alt'], array_column($critical, 'rule_id'));
    $this->assertSame([3], array_column($critical, 'elements'));

    $occurrences = $repository->occurrences($project, 'image-alt', 'open', 'critical', 50);
    $this->assertSame(['/a', '/a', '/b'], array_column($occurrences, 'page_path'));
    $this->assertSame(['A first', 'A second', 'B first'], array_column($occurrences, 'problem'));
    $this->assertSame(['Help', 'Help', 'Help'], array_column($occurrences, 'help'));
    $this->assertSame('body > image-alt', $occurrences[0]['selector']);
    $this->assertSame('open', $occurrences[0]['status']);
    $this->assertSame('https://www.example.com/a', $occurrences[0]['page_url']);

    // Without the impact filter the minor issue is in the list as well.
    $all = $repository->occurrences($project, 'image-alt', 'open', NULL, 50);
    $this->assertSame(['critical', 'critical', 'minor', 'critical'], array_column($all, 'impact'));
  }

  /**
   * Both queries stay inside the given project.
   */
  public function testProjectIsolation(): void {
    $project = $this->createProject();
    $other = $this->createProject('Other');
    $mine = $this->page((int) $project->id(), '/mine');
    $theirs = $this->page((int) $other->id(), '/theirs');
    $this->issue((int) $project->id(), $mine, 'image-alt', 'critical', 'open');
    $this->issue((int) $other->id(), $theirs, 'color-contrast', 'serious', 'open');

    $repository = $this->container->get(IssueRepository::class);
    $this->assertSame(['image-alt'], array_column($repository->rules($project, NULL, NULL), 'rule_id'));
    $this->assertSame(['color-contrast'], array_column($repository->rules($other, NULL, NULL), 'rule_id'));
    $this->assertCount(1, $repository->occurrences($project, 'image-alt', NULL, NULL, 50));
    $this->assertSame([], $repository->occurrences($project, 'color-contrast', NULL, NULL, 50));
    $this->assertCount(1, $repository->pageOccurrences($project, $mine, 50));
    $this->assertCount(1, $repository->pageOccurrences($other, $theirs, 50));
    $this->assertSame([], $repository->pageOccurrences($other, $mine, 50));
  }

  /**
   * The open issues of a page: severity order, text split, fixed left out.
   */
  public function testPageOccurrences(): void {
    $project = $this->createProject();
    $project_id = (int) $project->id();
    $page_id = $this->page($project_id, '/a');
    $other_page = $this->page($project_id, '/b');

    $this->issue($project_id, $page_id, 'minor-rule', 'minor', 'open', "Minor help\nMinor problem");
    $this->issue($project_id, $page_id, 'critical-rule', 'critical', 'open', "Critical help\nCritical problem");
    $this->issue($project_id, $page_id, 'unknown-rule', NULL, 'open', 'No impact');
    $this->issue($project_id, $page_id, 'serious-rule', 'serious', 'open', "Serious help\nLine two\nLine three");
    $this->issue($project_id, $page_id, 'fixed-rule', 'critical', 'fixed', 'Already fixed');
    $this->issue($project_id, $other_page, 'other-rule', 'critical', 'open', 'Other page');

    $repository = $this->container->get(IssueRepository::class);
    $rows = $repository->pageOccurrences($project, $page_id, 50);
    $this->assertSame(['critical-rule', 'serious-rule', 'minor-rule', 'unknown-rule'], array_column($rows, 'rule_id'));
    $this->assertSame('Critical help', $rows[0]['help']);
    $this->assertSame('Critical problem', $rows[0]['problem']);
    $this->assertSame("Line two\nLine three", $rows[1]['problem']);
    $this->assertNull($rows[3]['impact']);
    $this->assertSame('body > critical-rule', $rows[0]['selector']);
  }

  /**
   * Creates a page and returns its ID.
   */
  private function page(int $project_id, string $path = '/'): int {
    return (int) $this->container->get('database')->insert('sitehealth_page')->fields([
      'project_id' => $project_id,
      'url' => 'https://www.example.com' . $path,
      'url_hash' => hash('sha256', $project_id . $path),
      'path' => $path,
      'active' => 1,
      'first_seen' => 1,
      'last_seen' => 1,
    ])->execute();
  }

  /**
   * Inserts one issue.
   */
  private function issue(
    int $project_id,
    int $page_id,
    string $rule,
    ?string $impact,
    string $status,
    string $summary = '',
    string $help_url = '',
  ): void {
    // first_seen_scan and last_seen_scan point at no run: these are reads only.
    $this->container->get('database')->insert('sitehealth_issue')->fields([
      'project_id' => $project_id,
      'page_id' => $page_id,
      'hash' => hash('sha256', uniqid($project_id . $page_id . $rule, TRUE)),
      'source' => 'axe',
      'rule_id' => $rule,
      'impact' => $impact,
      'selector' => 'body > ' . $rule,
      'summary' => $summary,
      'help_url' => $help_url,
      'status' => $status,
      'first_seen_scan' => 1,
      'last_seen_scan' => 1,
    ])->execute();
  }

}

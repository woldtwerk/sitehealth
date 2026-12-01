<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tests the accessibility issues screen.
 *
 * The htmx navigation is simulated with the request headers an htmx request
 * carries, the way DashboardAndLinksTest does.
 */
#[Group('sitehealth_ui')]
final class AccessibilityPageTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'sitehealth_ui',
    'dynamic_page_cache',
    'sdc_islands_react',
    'sdc_islands_virtual_template',
    'asset_pipeline_tailwind',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A member of the project, with "access sitehealth".
   */
  private UserInterface $member;

  /**
   * The project.
   */
  private Project $project;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('theme_installer')->install(['sitehealth']);
    $this->config('system.theme')->set('default', 'sitehealth')->save();
    $this->member = $this->drupalCreateUser(['access sitehealth']);
    $this->project = Project::create([
      'name' => 'Alpha',
      'base_url' => 'https://www.example.com',
      'members' => [$this->member->id()],
    ]);
    $this->project->save();
  }

  /**
   * The default view lists the open rules, ordered by severity and pages.
   */
  public function testDefaultRules(): void {
    $this->drupalLogin($this->member);
    $this->createRun();
    $a = $this->page('/a');
    $b = $this->page('/b');
    $c = $this->page('/c');
    $this->issue(
      $a, 'image-alt', 'critical', 'open',
      "Images must have alternative text\nFix the <img> element.", 'https://deque.example/image-alt',
    );
    $this->issue($a, 'image-alt', 'minor', 'open', 'Images must have alternative text');
    $this->issue($b, 'image-alt', 'critical', 'open', 'Images must have alternative text');
    $this->issue($c, 'color-contrast', 'serious', 'open', 'Elements must have contrast');
    $this->issue($a, 'label', 'moderate', 'fixed', 'Form elements must have labels');
    $this->issue($a, 'unknown-rule', NULL, 'open', 'No impact');

    $this->drupalGet($this->path());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('css', 'main#main h1', 'Accessibility');
    $crawler = $this->crawler();

    // Only the open rules, highest severity first, then most pages, then ID.
    $rows = $crawler->filter('main#main tbody tr');
    $this->assertCount(3, $rows);
    $this->assertSame([
      'Images must have alternative text',
      'Elements must have contrast',
      'No impact',
    ], $rows->each(static fn (Crawler $row): string => trim($row->filter('th')->first()->text())));
    $this->assertSame([
      'Critical',
      '2',
      '3',
      'Documentation',
    ], $rows->eq(0)->filter('td')->each(static fn (Crawler $cell): string => trim($cell->text())));

    // The generic columns are translated with a context; the caption is for
    // screen readers.
    $this->assertCount(5, $crawler->filter('main#main thead th[scope="col"]'));
    $this->assertSession()->elementTextEquals('css', 'main#main table caption', 'Accessibility issues');

    // The filter groups are labelled lists; the active link is marked.
    $nav = $crawler->filter('main#main nav[aria-label="Filters"]');
    $this->assertCount(1, $nav);
    $groups = $nav->filter('ul');
    $this->assertCount(2, $groups);
    $this->assertSame('Open', trim($groups->eq(0)->filter('a[aria-current="true"]')->text()));
    $this->assertSame('All', trim($groups->eq(1)->filter('a[aria-current="true"]')->text()));

    // The defaults are left out of the URL; the other value is added.
    $this->assertSame([
      'Open' => $this->path(),
      'Fixed' => $this->path() . '?status=fixed',
      'Gone' => $this->path() . '?status=gone',
      'All' => $this->path() . '?status=all',
    ], $this->hrefs($groups->eq(0)));
    $this->assertSame([
      'All' => $this->path(),
      'Critical' => $this->path() . '?severity=critical',
      'Serious' => $this->path() . '?severity=serious',
      'Moderate' => $this->path() . '?severity=moderate',
      'Minor' => $this->path() . '?severity=minor',
    ], $this->hrefs($groups->eq(1)));
    $this->assertSame('Unknown', trim($rows->eq(2)->filter('td')->first()->text()));
  }

  /**
   * The element view of one rule, its heading and its filters.
   */
  public function testRuleView(): void {
    $this->drupalLogin($this->member);
    $this->createRun();
    $a = $this->page('/a');
    $this->issue(
      $a, 'image-alt', 'critical', 'open',
      "Images must have alternative text\nFix the <img> element.", 'https://deque.example/image-alt',
    );
    $this->issue($a, 'image-alt', 'critical', 'fixed', "Images must have alternative text\nFixed one");

    $this->drupalGet($this->path(), ['query' => ['rule' => 'image-alt']]);
    $this->assertSession()->statusCodeEquals(200);
    $crawler = $this->crawler();

    // The heading is the help text of the first row, with documentation. The
    // filter labels are not headings: there is exactly one.
    $this->assertCount(1, $crawler->filter('main#main h2'));
    $this->assertSession()->elementTextEquals('css', 'main#main h2', 'Images must have alternative text');
    $this->assertCount(1, $crawler->filter('main#main table'));
    $this->assertCount(5, $crawler->filter('main#main thead th[scope="col"]'));
    $documentation = $crawler->filter('main#main a[href="https://deque.example/image-alt"]');
    $this->assertCount(1, $documentation);
    $this->assertSame('_blank', $documentation->attr('target'));
    $this->assertSame('nofollow noopener noreferrer', $documentation->attr('rel'));

    // One row per open element; the documentation link goes back to all rules.
    $rows = $crawler->filter('main#main tbody tr');
    $this->assertCount(1, $rows);
    $page = $rows->filter('th a')->first();
    $this->assertSame('https://www.example.com/a', $page->attr('href'));
    $this->assertSame('/a', trim($page->text()));
    $this->assertSame('_blank', $page->attr('target'));
    $this->assertSame('nofollow noopener noreferrer', $page->attr('rel'));
    $this->assertSame(['body > image-alt', 'Fix the <img> element.', 'Critical', 'Open'], $rows->eq(0)
      ->filter('td')->each(static fn (Crawler $cell): string => trim($cell->text())));
    $all_rules = $crawler->filterXPath('//main[@id="main"]//a[normalize-space(.)="All rules"]');
    $this->assertCount(1, $all_rules);
    $this->assertSame($this->path(), $all_rules->attr('href'));

    // A filter keeps the rule; the "all rules" link keeps the other filters.
    $nav = $crawler->filter('main#main nav[aria-label="Filters"]');
    $status = $this->hrefs($nav->filter('ul')->eq(0));
    $this->assertSame($this->path() . '?status=fixed&rule=image-alt', $status['Fixed']);
    $this->assertSame($this->path() . '?rule=image-alt', $status['Open']);

    $this->drupalGet($this->path(), ['query' => ['rule' => 'image-alt', 'status' => 'gone']]);
    $crawler = $this->crawler();
    $this->assertSession()->pageTextContains('No issues match these filters.');
    $this->assertCount(1, $crawler->filter('main#main nav[aria-label="Filters"]'));
    $this->assertSame($this->path() . '?status=gone', $crawler
      ->filterXPath('//main[@id="main"]//a[normalize-space(.)="All rules"]')->attr('href'));
  }

  /**
   * Invalid, array and unknown values fall back without an error.
   */
  public function testInvalidAndArrayValues(): void {
    $this->drupalLogin($this->member);
    $this->createRun();
    $a = $this->page('/a');
    $this->issue($a, 'image-alt', 'critical', 'open', 'Images must have alternative text');
    $this->issue($a, 'label', 'moderate', 'fixed', 'Form elements must have labels');

    // An unknown status falls back to open.
    $this->drupalGet($this->path(), ['query' => ['status' => 'bogus']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Images must have alternative text');
    $this->assertSession()->pageTextNotContains('Form elements must have labels');

    // An array value is ignored: severity "all" lists every severity.
    $this->drupalGet($this->path(), ['query' => ['severity' => ['minor']]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Images must have alternative text');

    // An array or an invalid rule keeps the rules view.
    foreach ([['rule' => ['image-alt']], ['rule' => 'Image-Alt']] as $query) {
      $this->drupalGet($this->path(), ['query' => $query]);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementExists('css', 'main#main table caption');
      $this->assertSession()->elementTextEquals('css', 'main#main thead th:first-child', 'Rule');
    }

    // A well-formed unknown rule is the element view with its empty state.
    $this->drupalGet($this->path(), ['query' => ['rule' => 'no-such-rule']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('No issues match these filters.');
    $this->assertSession()->elementExists('css', 'main#main nav[aria-label="Filters"]');
  }

  /**
   * Selectors and summaries from the scanned site are escaped.
   */
  public function testEscaping(): void {
    $this->drupalLogin($this->member);
    $this->createRun();
    $a = $this->page('/a');
    $this->issue($a, 'image-alt', 'critical', 'open', "Help <b>bold</b>\nProblem <i>detail</i>", '', '<script>alert(1)</script>');

    $this->drupalGet($this->path(), ['query' => ['rule' => 'image-alt']]);
    $content = $this->getSession()->getPage()->getContent();
    $this->assertStringNotContainsString('<script>alert(1)</script>', $content);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $content);
    $this->assertStringContainsString('Help &lt;b&gt;bold&lt;/b&gt;', $content);
    $this->assertStringContainsString('Problem &lt;i&gt;detail&lt;/i&gt;', $content);
    // The line break of the summary is kept.
    $this->assertSession()->elementExists('css', 'main#main tbody td.whitespace-pre-line');
  }

  /**
   * Pager and filter links carry no htmx request parameters.
   */
  public function testHtmxLinksAreClean(): void {
    $this->drupalLogin($this->member);
    $this->createRun();
    $a = $this->page('/a');
    for ($i = 0; $i < 55; $i++) {
      $this->issue($a, 'image-alt', 'critical', 'open', 'Images must have alternative text');
    }
    $this->getSession()->setRequestHeader('HX-Request', 'true');
    $this->getSession()->setRequestHeader('HX-Target', 'main');
    $query = [
      'rule' => 'image-alt',
      '_wrapper_format' => 'drupal_htmx',
      'ajax_page_state' => ['libraries' => 'abc'],
    ];
    $this->drupalGet($this->path(), ['query' => $query]);
    $this->assertSession()->statusCodeEquals(200);

    // Without #main, the response is the main content only.
    $crawler = $this->crawler();
    $this->assertCount(50, $crawler->filter('tbody tr'));
    foreach (['nav.pager a[href]', 'nav[aria-label="Filters"] a[href]'] as $selector) {
      $hrefs = $crawler->filter($selector)->extract(['href']);
      $this->assertNotEmpty($hrefs, $selector);
      foreach ($hrefs as $href) {
        $this->assertIsString($href);
        $this->assertStringNotContainsString('_wrapper_format', $href);
        $this->assertStringNotContainsString('ajax_page_state', $href);
      }
    }
    // No filter link carries the pager's page.
    foreach ($crawler->filter('nav[aria-label="Filters"] a[href]')->extract(['href']) as $href) {
      $this->assertIsString($href);
      $this->assertStringNotContainsString('page=', $href);
    }

    // The second page shows the rest, still with clean pager links.
    $query['page'] = '1';
    $this->drupalGet($this->path(), ['query' => $query]);
    $crawler = $this->crawler();
    $this->assertCount(5, $crawler->filter('tbody tr'));
    foreach ($crawler->filter('nav.pager a[href]')->extract(['href']) as $href) {
      $this->assertIsString($href);
      $this->assertStringNotContainsString('_wrapper_format', $href);
      $this->assertStringNotContainsString('ajax_page_state', $href);
    }
  }

  /**
   * Empty states: no scan at all, or no issue for the filters.
   */
  public function testEmptyStates(): void {
    $this->drupalLogin($this->member);
    $this->drupalGet($this->path());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('No scan yet.');
    $this->assertSession()->elementNotExists('css', 'main#main nav[aria-label="Filters"]');
    $this->assertSession()->elementNotExists('css', 'main#main table');

    $this->createRun();
    $this->drupalGet($this->path());
    $this->assertSession()->pageTextContains('No issues match these filters.');
    $this->assertSession()->elementExists('css', 'main#main nav[aria-label="Filters"]');
    $this->assertSession()->elementNotExists('css', 'main#main table');
  }

  /**
   * The path of the screen of the test project.
   */
  private function path(): string {
    return '/projects/' . $this->project->id() . '/accessibility';
  }

  /**
   * Parses the current page into a crawler.
   */
  private function crawler(): Crawler {
    return new Crawler($this->getSession()->getPage()->getContent());
  }

  /**
   * Returns the links of a node as label => href.
   *
   * @return array<string, string>
   *   The hrefs, keyed by the trimmed link text.
   */
  private function hrefs(Crawler $node): array {
    $hrefs = [];
    foreach ($node->filter('a') as $link) {
      $hrefs[trim($link->textContent)] = $link->getAttribute('href');
    }
    return $hrefs;
  }

  /**
   * Creates a run with an explicit timestamp.
   */
  private function createRun(int $created = 100, string $status = 'completed'): ScanRun {
    $run = ScanRun::create([
      'project' => $this->project->id(),
      'status' => $status,
      'created' => $created,
      'pages_total' => 1,
    ]);
    $run->save();
    return $run;
  }

  /**
   * Inserts a page and returns its ID.
   */
  private function page(string $path): int {
    return (int) $this->container->get('database')->insert('sitehealth_page')->fields([
      'project_id' => $this->project->id(),
      'url' => 'https://www.example.com' . $path,
      'url_hash' => hash('sha256', (int) $this->project->id() . $path),
      'path' => $path,
      'active' => 1,
      'first_seen' => 100,
      'last_seen' => 100,
    ])->execute();
  }

  /**
   * Inserts one issue.
   */
  private function issue(
    int $page_id,
    string $rule,
    ?string $impact,
    string $status,
    string $summary = '',
    string $help_url = '',
    string $selector = '',
  ): void {
    $this->container->get('database')->insert('sitehealth_issue')->fields([
      'project_id' => $this->project->id(),
      'page_id' => $page_id,
      'hash' => hash('sha256', uniqid($page_id . $rule . $status, TRUE)),
      'source' => 'axe',
      'rule_id' => $rule,
      'impact' => $impact,
      'selector' => $selector === '' ? 'body > ' . $rule : $selector,
      'summary' => $summary,
      'help_url' => $help_url,
      'status' => $status,
      'first_seen_scan' => 1,
      'last_seen_scan' => 1,
    ])->execute();
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Render\Markup;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\AuditResultStore;
use Drupal\sitehealth_core\Scan\IssueRepository;
use Drupal\sitehealth_core\Scan\JobQueue;
use Drupal\sitehealth_core\Scan\ScanEvents;
use Drupal\sitehealth_core\Scan\ScanRepository;
use Drupal\sitehealth_ui\Controller\AppPageController;
use Drupal\sitehealth_ui\Live\SubscriberToken;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the dashboard markup with and without the Mercure hub.
 */
#[Group('sitehealth_ui')]
final class DashboardLiveTest extends LiveKernelTestBase {

  /**
   * The dashboard markup without and with the Mercure hub.
   */
  public function testConfiguredMarkup(): void {
    // Without the hub the markup and the manual refresh link stay as before.
    $html = $this->renderDashboard(FALSE);
    $this->assertStringNotContainsString('data-sitehealth-live', $html);
    $this->assertStringNotContainsString('hx-get=', $html);
    $this->assertStringNotContainsString('Live updates disconnected.', $html);
    $this->assertStringContainsString('A scan is currently active. This page does not update by itself.', $html);
    $this->assertStringContainsString('href="/projects/1/dashboard"', $html);
    $this->assertStringContainsString('Refresh status', $html);

    $html = $this->renderDashboard(TRUE);
    $this->assertStringContainsString('data-sitehealth-live="/.well-known/mercure?match=%2Fprojects%2F1%2Fscan"', $html);
    $this->assertStringContainsString('data-sitehealth-live-active="1"', $html);
    $this->assertStringContainsString('id="sitehealth-dashboard"', $html);
    $this->assertStringContainsString('data-sitehealth-live-trigger', $html);
    $this->assertStringContainsString('hx-get="/projects/1/dashboard"', $html);
    $this->assertStringContainsString('hx-trigger="sitehealth:refresh"', $html);
    $this->assertStringContainsString('hx-target="#sitehealth-dashboard"', $html);
    $this->assertStringContainsString('hx-select="#sitehealth-dashboard"', $html);
    $this->assertStringContainsString('hx-swap="outerHTML ignoreTitle:true"', $html);
    $this->assertStringContainsString('hx-sync="this:replace"', $html);
    $this->assertStringContainsString('Live updates disconnected.', $html);
    $this->assertStringContainsString('Reload status', $html);
    $this->assertStringContainsString('Audited pages: 3 of 10', $html);
    $this->assertStringNotContainsString('does not update by itself', $html);
    $this->assertStringNotContainsString('Refresh status', $html);

    // The region itself carries no htmx request attribute.
    $region = $this->node($html, '//*[@id="sitehealth-dashboard"]');
    foreach (self::REQUEST_ATTRIBUTES as $attribute) {
      $this->assertFalse($region->hasAttribute($attribute), $attribute);
    }
  }

  /**
   * No dashboard descendant inherits htmx's request attributes.
   */
  public function testRequestAttributesAreNotInherited(): void {
    $html = $this->renderDashboard(TRUE, [
      '#active' => FALSE,
      '#live_active' => FALSE,
      '#audited' => NULL,
      '#crawled' => [
        'url' => '/projects/1/links',
        'broken_links' => '2',
        'date' => '01.12.2026',
      ],
      '#start_form' => [
        '#markup' => Markup::create('<form hx-post="/projects/1/dashboard"><button type="submit">Start</button></form>'),
      ],
    ]);

    // The trigger is an empty sibling of the region and carries all four.
    $document = $this->document($html);
    $xpath = new \DOMXPath($document);
    $triggers = $xpath->query('//*[@data-sitehealth-live-trigger]');
    $this->assertNotFalse($triggers);
    $this->assertSame(1, $triggers->length);
    $trigger = $triggers->item(0);
    $this->assertInstanceOf(\DOMElement::class, $trigger);
    $this->assertSame(0, $trigger->childNodes->length);
    $this->assertSame('#sitehealth-dashboard', $trigger->getAttribute('hx-target'));
    foreach (self::REQUEST_ATTRIBUTES as $attribute) {
      $this->assertTrue($trigger->hasAttribute($attribute), $attribute);
    }

    // Neither the wrapper nor the region carries one.
    foreach (['//*[@data-sitehealth-live]', '//*[@id="sitehealth-dashboard"]'] as $query) {
      $node = $xpath->query($query)->item(0);
      $this->assertInstanceOf(\DOMElement::class, $node);
      foreach (self::REQUEST_ATTRIBUTES as $attribute) {
        $this->assertFalse($node->hasAttribute($attribute), $attribute);
      }
    }

    // Nor does any ancestor of the start form or of a dashboard link.
    foreach (['//form[@hx-post]', '//a[@href="/projects/1/links"]'] as $query) {
      $node = $xpath->query($query)->item(0);
      $this->assertInstanceOf(\DOMElement::class, $node);
      for ($ancestor = $node->parentNode; $ancestor instanceof \DOMElement; $ancestor = $ancestor->parentNode) {
        if ($ancestor->getAttribute('id') === 'app-shell') {
          continue;
        }
        foreach (self::REQUEST_ATTRIBUTES as $attribute) {
          $this->assertFalse($ancestor->hasAttribute($attribute), $ancestor->nodeName . ' ' . $attribute);
        }
      }
    }
  }

  /**
   * The audited row follows the open jobs and its cache tag is invalidated.
   */
  public function testAuditedPagesFollowOpenJobs(): void {
    $this->configureLive();
    $this->installSchema('sitehealth_core', [
      'sitehealth_page', 'sitehealth_page_result', 'sitehealth_issue', 'sitehealth_link', 'sitehealth_job',
    ]);
    $account = User::load(1);
    $this->assertInstanceOf(UserInterface::class, $account);
    $this->container->get('current_user')->setAccount($account);
    $project = $this->createProject();
    $run = ScanRun::create([
      'project' => $project->id(),
      'status' => 'running',
      'pages_total' => 10,
      'created' => 0,
    ]);
    $run->save();

    $database = $this->container->get('database');
    for ($i = 0; $i < 10; $i++) {
      $path = '/page-' . $i;
      $page_id = (int) $database->insert('sitehealth_page')->fields([
        'project_id' => $project->id(),
        'url' => 'https://www.example.com' . $path,
        'url_hash' => hash('sha256', $path),
        'path' => $path,
        'active' => 1,
        'first_seen' => 1,
        'last_seen' => 1,
      ])->execute();
      $database->insert('sitehealth_job')->fields([
        'scan_run_id' => $run->id(),
        'page_id' => $page_id,
        'type' => 'audit',
        'status' => $i < 4 ? 'done' : 'queued',
        'created' => 1,
        'changed' => 1,
      ])->execute();
    }

    $controller = $this->controller();
    $this->assertSame('Audited pages: 4 of 10', $this->audited($controller, $project));

    // The run tag carries the dashboard; a progress event must clear it.
    $cache = $this->container->get('cache.render');
    $id = 'sitehealth_audited_test';
    $cache->set($id, 'cached', Cache::PERMANENT, $run->getCacheTags());
    $this->assertNotFalse($cache->get($id));

    $job = $this->container->get(JobQueue::class)->claim();
    $this->assertIsArray($job);
    $this->assertSame('audit', $job['type']);
    $this->container->get(AuditResultStore::class)->store((int) $job['id'], (string) $job['leaseToken'], $this->auditResult());

    $this->assertFalse($cache->get($id));
    $this->assertSame('Audited pages: 5 of 10', $this->audited($controller, $project));
  }

  /**
   * The htmx request attributes the region may not pass on.
   */
  private const REQUEST_ATTRIBUTES = ['hx-target', 'hx-select', 'hx-swap', 'hx-sync'];

  /**
   * Builds the dashboard controller from the container.
   */
  private function controller(): AppPageController {
    return new AppPageController(
      $this->container->get(ProjectProviderInterface::class),
      $this->container->get(ScanRepository::class),
      $this->container->get(IssueRepository::class),
      $this->container->get('form_builder'),
      $this->container->get('date.formatter'),
      $this->container->get(ScanEvents::class),
      $this->container->get(SubscriberToken::class),
    );
  }

  /**
   * Renders the controller's dashboard and returns the audited row.
   */
  private function audited(AppPageController $controller, Project $project): string {
    $build = $controller->dashboard($project);
    // The page header component belongs to the theme; the row is below it.
    $build['#header'] = '';
    $html = (string) $this->container->get('renderer')->renderRoot($build);
    $this->assertSame(1, preg_match('/Audited pages: \d+ of \d+/', $html, $matches));
    return $matches[0];
  }

  /**
   * Parses rendered markup into a document.
   */
  private function document(string $html): \DOMDocument {
    $document = new \DOMDocument();
    $document->loadHTML($html);
    return $document;
  }

  /**
   * Returns the first node of a query.
   */
  private function node(string $html, string $query): \DOMElement {
    $nodes = (new \DOMXPath($this->document($html)))->query($query);
    $this->assertNotFalse($nodes);
    $node = $nodes->item(0);
    $this->assertInstanceOf(\DOMElement::class, $node);
    return $node;
  }

  /**
   * A valid audit result without a report or issues.
   */
  private function auditResult(): \stdClass {
    return (object) [
      'status' => 'completed',
      'audits' => [
        (object) [
          'formFactor' => 'mobile',
          'scores' => (object) [
            'performance' => 90,
            'accessibility' => 90,
            'bestPractices' => 90,
            'seo' => 90,
          ],
        ],
      ],
      'axe' => (object) ['violations' => 0, 'incomplete' => 0, 'issues' => []],
    ];
  }

  /**
   * Renders the dashboard template.
   *
   * @param array<string, mixed> $overrides
   *   Render array values that replace the defaults.
   */
  private function renderDashboard(bool $live, array $overrides = []): string {
    $build = $overrides + [
      '#theme' => 'sitehealth_dashboard',
      '#header' => '',
      '#no_scan' => FALSE,
      '#latest' => [
        'status' => 'Running',
        'trigger' => 'Manual',
        'triggered_by' => NULL,
        'created' => '01.12.2026',
        'started' => NULL,
        'finished' => NULL,
        'pages_total' => '10',
        'error' => '',
        'aggregates' => FALSE,
      ],
      '#crawled' => NULL,
      '#active' => TRUE,
      '#live_url' => $live ? '/.well-known/mercure?match=%2Fprojects%2F1%2Fscan' : NULL,
      '#live_active' => TRUE,
      '#audited' => $live ? 'Audited pages: 3 of 10' : NULL,
      '#refresh_url' => '/projects/1/dashboard',
      '#start_form' => NULL,
      '#labels' => [
        'last_scan' => 'Last scan',
        'status' => 'Scan status',
        'trigger' => 'Scan trigger',
        'created' => 'Created',
        'pages_total' => 'Pages total',
        'broken_links' => 'Broken links found',
        'last_crawled' => 'Last crawled scan',
        'active' => $live
          ? 'A scan is currently active.'
          : 'A scan is currently active. This page does not update by itself.',
        'refresh' => 'Refresh status',
        'disconnected' => 'Live updates disconnected.',
        'reload' => 'Reload status',
        'no_scan' => 'No scan yet.',
      ],
    ];
    return (string) $this->container->get('renderer')->renderRoot($build);
  }

}

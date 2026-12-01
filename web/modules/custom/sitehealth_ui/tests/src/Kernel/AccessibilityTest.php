<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\IssueRepository;
use Drupal\sitehealth_core\Scan\ScanEvents;
use Drupal\sitehealth_core\Scan\ScanRepository;
use Drupal\sitehealth_ui\Controller\AppPageController;
use Drupal\sitehealth_ui\Live\SubscriberToken;
use Drupal\sitehealth_ui\Project\ProjectProviderInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the accessibility screen's render array and its cache dependencies.
 */
#[Group('sitehealth_ui')]
final class AccessibilityTest extends LiveKernelTestBase {

  /**
   * The screen depends on the project, the run list and the latest run.
   */
  public function testRenderArrayCacheability(): void {
    $this->installSchema('sitehealth_core', [
      'sitehealth_page', 'sitehealth_page_result', 'sitehealth_issue', 'sitehealth_link', 'sitehealth_job',
    ]);
    $project = $this->createProject();
    $run = ScanRun::create([
      'project' => $project->id(),
      'status' => 'completed',
      'created' => 0,
      'pages_total' => 1,
    ]);
    $run->save();
    $page_id = $this->page((int) $project->id(), '/a');
    $this->issue((int) $project->id(), $page_id, 'image-alt', 'critical', 'open', "Help\nDetail");

    $build = $this->controller()->accessibility($project, $this->request());

    $this->assertSame('sitehealth_accessibility', $build['#theme']);
    $this->assertSame('rules', $build['#view']);
    $this->assertCount(1, $build['#rows']);
    $this->assertCount(2, $build['#filters']);
    foreach ([
      'languages:language_interface',
      'route',
      'url.query_args:status',
      'url.query_args:severity',
      'url.query_args:rule',
      'url.query_args.pagers:0',
    ] as $context) {
      $this->assertContains($context, $build['#cache']['contexts']);
    }
    foreach ([$project->getCacheTags(), ['sitehealth_scan_run_list'], $run->getCacheTags()] as $tags) {
      foreach ($tags as $tag) {
        $this->assertContains($tag, $build['#cache']['tags']);
      }
    }

    // A rule opens the element view; its heading is the first summary line.
    $request = $this->request();
    $request->query->set('rule', 'image-alt');
    $element = $this->controller()->accessibility($project, $request);
    $this->assertSame('elements', $element['#view']);
    $this->assertSame('Help', $element['#help']);
    $this->assertSame('Detail', $element['#rows'][0]['problem']);
    $this->assertSame('/projects/1/accessibility', $element['#all_rules_url']);
  }

  /**
   * Builds the controller from the container.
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
   * The current request.
   */
  private function request(): Request {
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $this->assertInstanceOf(Request::class, $request);
    return $request;
  }

  /**
   * Creates a page and returns its ID.
   */
  private function page(int $project_id, string $path): int {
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
  private function issue(int $project_id, int $page_id, string $rule, ?string $impact, string $status, string $summary): void {
    $this->container->get('database')->insert('sitehealth_issue')->fields([
      'project_id' => $project_id,
      'page_id' => $page_id,
      'hash' => hash('sha256', uniqid($project_id . $page_id . $rule, TRUE)),
      'source' => 'axe',
      'rule_id' => $rule,
      'impact' => $impact,
      'selector' => 'body > ' . $rule,
      'summary' => $summary,
      'help_url' => '',
      'status' => $status,
      'first_seen_scan' => 1,
      'last_seen_scan' => 1,
    ])->execute();
  }

}

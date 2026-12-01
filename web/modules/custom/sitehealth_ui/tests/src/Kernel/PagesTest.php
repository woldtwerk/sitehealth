<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\IssueRepository;
use Drupal\sitehealth_core\Scan\ScanRepository;
use Drupal\sitehealth_ui\Controller\PagesController;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the page detail's render array and its cache dependencies.
 */
#[Group('sitehealth_ui')]
final class PagesTest extends LiveKernelTestBase {

  /**
   * The detail depends on the project, the run list and the latest run.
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

    $build = $this->controller()->page($project, $page_id);

    $this->assertSame('sitehealth_page', $build['#theme']);
    foreach ([
      'languages:language_interface',
      'timezone',
      'route',
      'url.query_args.pagers:0',
    ] as $context) {
      $this->assertContains($context, $build['#cache']['contexts']);
    }
    foreach ([$project->getCacheTags(), ['sitehealth_scan_run_list'], $run->getCacheTags()] as $tags) {
      foreach ($tags as $tag) {
        $this->assertContains($tag, $build['#cache']['tags']);
      }
    }
  }

  /**
   * Builds the controller from the container.
   */
  private function controller(): PagesController {
    return new PagesController(
      $this->container->get(ScanRepository::class),
      $this->container->get(IssueRepository::class),
      $this->container->get('date.formatter'),
    );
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

}

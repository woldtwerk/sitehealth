<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\ScanRepository;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the scan reads the UI uses.
 */
#[Group('sitehealth_core')]
final class ScanRepositoryTest extends SitehealthKernelTestBase {

  /**
   * The newest run, and the newest one with crawled pages.
   */
  public function testLatestRuns(): void {
    $project = $this->createProject();
    $repository = $this->container->get(ScanRepository::class);

    // No run yet.
    $this->assertNull($repository->latestRun($project));
    $this->assertNull($repository->latestCrawledRun($project));

    $crawled = $this->createRun($project, 'completed', 100, 3);
    $queued = $this->createRun($project, 'queued', 200);
    $failed = $this->createRun($project, 'failed', 300);

    // A failed crawl (no pages) and a running run without a crawl leave 0, so
    // the last run with pages wins whatever its status.
    $this->assertSame((int) $failed->id(), (int) $repository->latestRun($project)?->id());
    $this->assertSame((int) $crawled->id(), (int) $repository->latestCrawledRun($project)?->id());

    // A later crawled run wins even while a newer run is active, whether it
    // completed or failed after the audits; equal timestamps use the higher ID.
    $newer = $this->createRun($project, 'failed', 300, 2);
    $this->assertSame((int) $newer->id(), (int) $repository->latestCrawledRun($project)?->id());
    $this->assertSame((int) $newer->id(), (int) $repository->latestRun($project)?->id());

    // Runs of another project are not mixed in.
    $other = $repository->latestRun($this->createProject('Other'));
    $this->assertNull($other);
  }

  /**
   * Links belong to one run; rows, order and count.
   */
  public function testBrokenLinks(): void {
    $project = $this->createProject();
    $project_id = (int) $project->id();
    $repository = $this->container->get(ScanRepository::class);
    $older = $this->createRun($project, 'completed', 100, 1);
    $newer = $this->createRun($project, 'running', 200, 1);
    $page_id = $this->page($project_id, '/start');

    $this->insertLink($older, $page_id, 'https://www.example.com/old', 404);
    $this->insertLink($newer, $page_id, 'https://www.example.com/not-found', 404);
    $this->insertLink($newer, $page_id, 'https://www.example.com/no-response', NULL, 'Connection refused');
    $this->insertLink($newer, $page_id, 'https://www.example.com/error', 503);

    $this->assertSame(1, $repository->countBrokenLinks($older));
    $this->assertSame(3, $repository->countBrokenLinks($newer));
    $this->assertSame(0, $repository->countBrokenLinks($this->createRun($project, 'queued', 300)));

    $rows = $repository->brokenLinks($newer, 50);
    $this->assertSame([
      [
        'source_url' => 'https://www.example.com/start',
        'source_path' => '/start',
        'target_url' => 'https://www.example.com/no-response',
        'http_status' => NULL,
        'error' => 'Connection refused',
      ],
      [
        'source_url' => 'https://www.example.com/start',
        'source_path' => '/start',
        'target_url' => 'https://www.example.com/not-found',
        'http_status' => 404,
        'error' => '',
      ],
      [
        'source_url' => 'https://www.example.com/start',
        'source_path' => '/start',
        'target_url' => 'https://www.example.com/error',
        'http_status' => 503,
        'error' => '',
      ],
    ], $rows);
    $this->assertCount(1, $repository->brokenLinks($older, 50));
  }

  /**
   * The pager returns one page of the links of a run.
   */
  public function testPaging(): void {
    $project = $this->createProject();
    $run = $this->createRun($project, 'completed', 100, 1);
    $page_id = $this->page((int) $project->id());
    for ($i = 0; $i < 55; $i++) {
      $this->insertLink($run, $page_id, 'https://www.example.com/broken-' . $i, 404);
    }
    $repository = $this->container->get(ScanRepository::class);
    $this->assertSame(55, $repository->countBrokenLinks($run));

    $request = $this->container->get('request_stack')->getCurrentRequest();
    $this->assertNotNull($request);
    $request->query->set('page', '1');
    $this->assertCount(5, $repository->brokenLinks($run, 50));

    // The next pager element reads the second value of the query parameter.
    $request->query->set('page', '0,0');
    $this->assertCount(50, $repository->brokenLinks($run, 50));
  }

  /**
   * The completed runs for the charts: oldest first, newest N, one project.
   */
  public function testScoreHistory(): void {
    $project = $this->createProject();
    $repository = $this->container->get(ScanRepository::class);

    // Nothing completed yet.
    $this->assertSame([], $repository->scoreHistory($project));

    // Five completed runs with scores; the newer queued and failed runs stay
    // out of the chart.
    for ($i = 1; $i <= 5; $i++) {
      $this->createRun($project, 'completed', $i * 100, 0, [
        'performance' => sprintf('%d.00', 70 + $i),
        'seo' => sprintf('%d.00', 50 + $i),
      ]);
    }
    $this->createRun($project, 'queued', 600);
    $this->createRun($project, 'failed', 700);

    // Oldest first, in the shape of the run's scores.
    $history = $repository->scoreHistory($project);
    $this->assertSame([100, 200, 300, 400, 500], array_column($history, 'created'));
    $this->assertSame([
      'performance' => '75.00',
      'accessibility' => NULL,
      'best_practices' => NULL,
      'seo' => '55.00',
    ], $history[4]['scores']);

    // The limit keeps the newest runs, still oldest first.
    $this->assertSame([400, 500], array_column($repository->scoreHistory($project, 2), 'created'));

    // Runs of another project are not mixed in.
    $other = $this->createProject('Other');
    $this->createRun($other, 'completed', 800, 0, ['performance' => '99.00']);
    $this->assertSame([800], array_column($repository->scoreHistory($other), 'created'));
  }

  /**
   * Creates a run with an explicit timestamp for deterministic ordering.
   *
   * @param array<string, string> $scores
   *   The scores, keyed without the `score_` prefix.
   */
  private function createRun(Project $project, string $status, int $created, int $pages = 0, array $scores = []): ScanRun {
    $values = [
      'project' => $project->id(),
      'status' => $status,
      'created' => $created,
      'pages_total' => $pages,
    ];
    foreach ($scores as $key => $score) {
      $values['score_' . $key] = $score;
    }
    $run = ScanRun::create($values);
    $run->save();
    return $run;
  }

  /**
   * Creates a source page and returns its ID.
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
   * Inserts one broken link of a run.
   */
  private function insertLink(ScanRun $run, int $page_id, string $target, ?int $status, string $error = ''): void {
    $this->container->get('database')->insert('sitehealth_link')->fields([
      'project_id' => (int) $run->get('project')->getString(),
      'scan_run_id' => (int) $run->id(),
      'source_page_id' => $page_id,
      'target_url' => $target,
      'target_url_hash' => hash('sha256', $target),
      'http_status' => $status,
      'error' => $error,
      'created' => 1,
    ])->execute();
  }

}

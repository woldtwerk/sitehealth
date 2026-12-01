<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\ScanRepository;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the page list, page detail and scan history reads.
 */
#[Group('sitehealth_core')]
final class PagesHistoryRepositoryTest extends SitehealthKernelTestBase {

  /**
   * The rows of the page list: sorting, missing scores and the pager.
   */
  public function testPageResults(): void {
    $project = $this->createProject();
    $run = $this->createRun($project, 'completed', 100);
    $repository = $this->container->get(ScanRepository::class);

    $a = $this->page((int) $project->id(), '/a');
    $b = $this->page((int) $project->id(), '/b');
    $c = $this->page((int) $project->id(), '/c');
    $this->insertResult($run, $a, ['score_performance' => '90.00', 'score_accessibility' => '50.00']);
    $this->insertResult($run, $b, ['score_performance' => '90.00']);
    $this->insertResult($run, $c, ['score_accessibility' => '80.00', 'status' => 'failed', 'error_reason' => 'Timeout']);

    // The default: by path, ascending. A failed page keeps its reason.
    $rows = $repository->pageResults($run, 'path', 'asc', 50);
    $this->assertSame(['/a', '/b', '/c'], array_column($rows, 'path'));
    $this->assertSame('failed', $rows[2]['status']);
    $this->assertSame('Timeout', $rows[2]['error']);
    $this->assertSame([
      'performance' => NULL,
      'accessibility' => '80.00',
      'best_practices' => NULL,
      'seo' => NULL,
    ], $rows[2]['scores']);
    $this->assertSame(['/c', '/b', '/a'], array_column($repository->pageResults($run, 'path', 'desc', 50), 'path'));

    // Ties keep the path order, and a missing score sorts last in both
    // directions: it is not a low score.
    $this->assertSame(['/a', '/b', '/c'], array_column($repository->pageResults($run, 'performance', 'asc', 50), 'path'));
    $this->assertSame(['/a', '/b', '/c'], array_column($repository->pageResults($run, 'performance', 'desc', 50), 'path'));
    $this->assertSame(['/a', '/c', '/b'], array_column($repository->pageResults($run, 'accessibility', 'asc', 50), 'path'));
    $this->assertSame(['/c', '/a', '/b'], array_column($repository->pageResults($run, 'accessibility', 'desc', 50), 'path'));
    $this->assertSame(['/a', '/b', '/c'], array_column($repository->pageResults($run, 'best_practices', 'asc', 50), 'path'));
    $this->assertSame(['/a', '/b', '/c'], array_column($repository->pageResults($run, 'seo', 'asc', 50), 'path'));

    // Only the mobile result of this run is a row of the list.
    $other = $this->createRun($project, 'completed', 200);
    $this->insertResult($other, $a, ['score_performance' => '10.00']);
    $this->insertResult($run, $a, ['form_factor' => 'desktop', 'score_performance' => '20.00'], 'desktop');
    $this->assertSame(['/a', '/b', '/c'], array_column($repository->pageResults($run, 'path', 'asc', 50), 'path'));

    // The pager: one page at a time, the count query counts the same rows.
    for ($i = 0; $i < 55; $i++) {
      $this->insertResult($run, $this->page((int) $project->id(), '/extra-' . $i), ['score_performance' => '50.00']);
    }
    $this->assertCount(50, $repository->pageResults($run, 'path', 'asc', 50));
    $this->setPagerPage(1);
    $this->assertCount(8, $repository->pageResults($run, 'path', 'asc', 50));
  }

  /**
   * A page, its results and its issues belong to one project.
   */
  public function testProjectIsolation(): void {
    $project = $this->createProject();
    $other = $this->createProject('Other');
    $run = $this->createRun($project, 'completed', 100);
    $other_run = $this->createRun($other, 'completed', 100);
    $page_id = $this->page((int) $project->id(), '/a');
    $other_page = $this->page((int) $other->id(), '/a');
    $this->insertResult($run, $page_id, ['score_performance' => '90.00']);
    $this->insertResult($other_run, $other_page, ['score_performance' => '10.00']);

    $repository = $this->container->get(ScanRepository::class);
    $this->assertSame('/a', $repository->page($project, $page_id)['path'] ?? NULL);
    $this->assertNull($repository->page($other, $page_id));
    $this->assertNull($repository->page($project, 9999));

    $results = $repository->latestPageResults($project, $page_id);
    $this->assertCount(1, $results);
    $this->assertSame('90.00', $results[0]['scores']['performance']);
    $this->assertSame([], $repository->latestPageResults($other, $page_id));
    $this->assertSame([], $repository->latestPageResults($project, 9999));
  }

  /**
   * The results of the newest run of a page, both form factors.
   */
  public function testLatestPageResults(): void {
    $project = $this->createProject();
    $page_id = $this->page((int) $project->id(), '/a');
    $older = $this->createRun($project, 'completed', 100);
    $newer = $this->createRun($project, 'completed', 200);
    $repository = $this->container->get(ScanRepository::class);

    $this->assertSame([], $repository->latestPageResults($project, $page_id));

    $this->insertResult($older, $page_id, ['score_performance' => '10.00'], 'mobile', 100);
    $uri = 'private://sitehealth/reports/1/2/3-mobile.json.gz';
    $this->insertResult($newer, $page_id, ['score_performance' => '90.00', 'report_uri' => $uri], 'mobile', 200);
    $this->insertResult($newer, $page_id, ['score_performance' => '95.00'], 'desktop', 200);

    $results = $repository->latestPageResults($project, $page_id);
    $this->assertSame(['mobile', 'desktop'], array_column($results, 'form_factor'));
    $this->assertSame('90.00', $results[0]['scores']['performance']);
    $this->assertSame($uri, $results[0]['report_uri']);
    $this->assertNull($results[1]['report_uri']);
    $this->assertSame(200, $results[0]['run_created']);

    // A failed audit keeps its reason and has no scores.
    $failed = $this->createRun($project, 'completed', 300);
    $this->insertResult($failed, $page_id, ['status' => 'failed', 'error_reason' => 'No HTML'], 'mobile', 300);
    $results = $repository->latestPageResults($project, $page_id);
    $this->assertCount(1, $results);
    $this->assertSame('failed', $results[0]['status']);
    $this->assertSame('No HTML', $results[0]['error']);
  }

  /**
   * Puts the next pager of this request on the given page.
   *
   * A pager takes the next free element ID, so the "page" query value needs
   * one entry per element.
   */
  private function setPagerPage(int $page): void {
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $this->assertNotNull($request);
    $element = $this->container->get('pager.manager')->getMaxPagerElementId() + 1;
    $request->query->set('page', implode(',', array_merge(array_fill(0, $element, '0'), [(string) $page])));
  }

  /**
   * Creates a run with an explicit timestamp.
   */
  private function createRun(Project $project, string $status, int $created): ScanRun {
    $run = ScanRun::create([
      'project' => $project->id(),
      'status' => $status,
      'created' => $created,
    ]);
    $run->save();
    return $run;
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
   * Inserts one page result.
   *
   * @param array<string, mixed> $values
   *   Column values that replace the defaults.
   */
  private function insertResult(
    ScanRun $run,
    int $page_id,
    array $values = [],
    string $form_factor = 'mobile',
    int $created = 0,
  ): void {
    $this->container->get('database')->insert('sitehealth_page_result')->fields($values + [
      'page_id' => $page_id,
      'scan_run_id' => (int) $run->id(),
      'status' => 'ok',
      'form_factor' => $form_factor,
      'created' => $created,
    ])->execute();
  }

}

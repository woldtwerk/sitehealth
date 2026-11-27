<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;

/**
 * Tests the Project and ScanRun entities.
 */
#[Group('sitehealth_core')]
final class ProjectTest extends SitehealthKernelTestBase {

  /**
   * Returns the property paths of the violations of a project.
   *
   * @param string $prefix
   *   Only the paths that start with this.
   *
   * @return list<string>
   *   The property paths.
   */
  private function violatedFields(Project $project, string $prefix = ''): array {
    $fields = [];
    foreach ($project->validate() as $violation) {
      if (str_starts_with($violation->getPropertyPath(), $prefix)) {
        $fields[] = $violation->getPropertyPath();
      }
    }
    return $fields;
  }

  /**
   * Tests the defaults and a valid project.
   */
  public function testDefaults(): void {
    $project = $this->createProject();
    $this->assertSame([], $this->violatedFields($project));
    $this->assertSame('500', $project->get('page_limit')->getString());
    $this->assertSame('weekly', $project->get('schedule')->value);
    $this->assertEmpty($project->get('audit_desktop')->value);
  }

  /**
   * Tests the name and base URL are required.
   */
  public function testRequired(): void {
    $project = Project::create([]);
    $fields = $this->violatedFields($project);
    $this->assertContains('name', $fields);
    $this->assertContains('base_url', $fields);
  }

  /**
   * Tests the base URL constraint.
   */
  #[TestWith(["https://www.example.com", TRUE])]
  #[TestWith(["http://example.com/path?x=1", TRUE])]
  #[TestWith(["ftp://example.com", FALSE])]
  #[TestWith(["javascript:alert(1)", FALSE])]
  #[TestWith(["/relative", FALSE])]
  #[TestWith(["https://user:pw@example.com", FALSE])]
  public function testBaseUrl(string $url, bool $valid): void {
    $project = Project::create(['name' => 'x', 'base_url' => $url]);
    $violated = $this->violatedFields($project, 'base_url');
    $this->assertSame($valid, $violated === [], $url);
  }

  /**
   * Tests the page limit range.
   */
  #[TestWith([0, FALSE])]
  #[TestWith([1, TRUE])]
  #[TestWith([10000, TRUE])]
  #[TestWith([10001, FALSE])]
  public function testPageLimit(int $limit, bool $valid): void {
    $project = Project::create(['name' => 'x', 'base_url' => 'https://example.com', 'page_limit' => $limit]);
    $violated = $this->violatedFields($project, 'page_limit');
    $this->assertSame($valid, $violated === []);
  }

  /**
   * Tests the schedule only takes its allowed values.
   */
  public function testSchedule(): void {
    $project = Project::create(['name' => 'x', 'base_url' => 'https://example.com', 'schedule' => 'hourly']);
    $violated = $this->violatedFields($project, 'schedule');
    $this->assertNotSame([], $violated);
  }

  /**
   * Tests a scan run's defaults and that its scores are empty at first.
   */
  public function testScanRun(): void {
    $run = $this->createScanRun($this->createProject());
    $this->assertSame('queued', $run->get('status')->value);
    $this->assertSame('manual', $run->get('trigger')->value);
    $this->assertTrue($run->get('score_seo')->isEmpty());
    $this->assertTrue($run->get('started')->isEmpty());
    $this->assertSame('0', $run->get('pages_total')->getString());
    $run->set('score_seo', '92.5')->save();
    $reloaded = ScanRun::load($run->id());
    $this->assertInstanceOf(ScanRun::class, $reloaded);
    $this->assertSame('92.50', $reloaded->get('score_seo')->value);
  }

}

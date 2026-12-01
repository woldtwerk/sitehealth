<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Drupal\sitehealth_core\Entity\Project;

/**
 * Tests the base URL constraint of the Project entity.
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

}

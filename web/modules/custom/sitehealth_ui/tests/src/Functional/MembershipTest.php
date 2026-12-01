<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Functional;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\Tests\BrowserTestBase;

/**
 * Tests that members only see their own projects.
 *
 * The switcher in the sidebar is an island (nothing renders without the SSR
 * sidecar): its props are checked in ShellBuilderTest.
 *
 * @group sitehealth_ui
 */
class MembershipTest extends BrowserTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('theme_installer')->install(['sitehealth']);
    $this->config('system.theme')->set('default', 'sitehealth')->save();
  }

  /**
   * Member A sees A only and gets 403 on B; the administrator sees both.
   *
   * A user of the project without the permission sees nothing.
   */
  public function testMembersSeeOnlyTheirProjects(): void {
    $a = $this->drupalCreateUser(['access sitehealth']);
    $b = $this->drupalCreateUser(['access sitehealth']);
    $admin = $this->drupalCreateUser(['administer sitehealth projects']);
    $projectA = Project::create([
      'name' => 'Project A',
      'base_url' => 'https://a.example.com',
      'members' => [$a->id()],
    ]);
    $projectA->save();
    $projectB = Project::create(['name' => 'Project B', 'base_url' => 'https://b.example.com', 'members' => [$b->id()]]);
    $projectB->save();

    $this->drupalLogin($a);
    $this->drupalGet('/projects');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextEquals('css', 'main#main tbody tr th', 'Project A');
    $this->assertCount(1, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    $this->assertSession()->pageTextNotContains('Project B');
    $this->drupalGet('/projects/' . $projectA->id() . '/dashboard');
    $this->assertSession()->statusCodeEquals(200);
    foreach (['', '/dashboard', '/pages', '/accessibility', '/links', '/scans', '/settings', '/delete'] as $suffix) {
      $this->drupalGet('/projects/' . $projectB->id() . $suffix);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($admin);
    $this->drupalGet('/projects');
    $this->assertCount(2, $this->getSession()->getPage()->findAll('css', 'main#main tbody tr'));
    foreach ([$projectA, $projectB] as $project) {
      $this->drupalGet('/projects/' . $project->id() . '/dashboard');
      $this->assertSession()->statusCodeEquals(200);
    }

    // A user of the project without "access sitehealth" sees nothing.
    $no_permission = $this->drupalCreateUser();
    $projectC = Project::create([
      'name' => 'Project C',
      'base_url' => 'https://c.example.com',
      'members' => [$no_permission->id()],
    ]);
    $projectC->save();

    $this->drupalLogin($no_permission);
    $this->drupalGet('/projects');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('/projects/' . $projectC->id() . '/dashboard');
    $this->assertSession()->statusCodeEquals(403);
  }

}

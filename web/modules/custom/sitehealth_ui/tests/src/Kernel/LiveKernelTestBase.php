<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_ui\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\sdc_islands\Ssr\DataFetcher;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\user\Entity\User;

/**
 * Shared set-up of the sitehealth_ui tests around live scan status.
 */
abstract class LiveKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'options', 'sitehealth_core', 'sitehealth_ui'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(DataFetcher::class)->setSynthetic(TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('sitehealth_project');
    $this->installEntitySchema('sitehealth_scan_run');
    // Takes uid 1, which bypasses every access check.
    User::create(['name' => 'root', 'status' => 1])->save();
  }

  /**
   * Configures the Mercure hub in the settings.
   */
  protected function configureLive(): void {
    $this->setSetting('sitehealth_mercure', [
      'url' => 'https://example.test',
      'subscriber_key' => 'subscriber-secret',
    ]);
  }

  /**
   * Creates and saves a project.
   *
   * @param list<int|string> $members
   *   The member user IDs.
   */
  protected function createProject(string $name = 'Example', array $members = []): Project {
    $project = Project::create([
      'name' => $name,
      'base_url' => 'https://www.example.com',
      'members' => $members,
    ]);
    $project->save();
    return $project;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\ProjectAccess;

/**
 * Tests the access handlers and the project listing.
 */
#[Group('sitehealth_core')]
final class AccessTest extends SitehealthKernelTestBase {

  private const ADMIN = 'administer sitehealth projects';

  private const ACCESS = 'access sitehealth';

  private Project $project;

  private ScanRun $run;

  /**
   * The accounts by label.
   *
   * @var array<string, \Drupal\Core\Session\AccountInterface>
   */
  private array $accounts;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $member = $this->createUser('member', [self::ACCESS]);
    $this->accounts = [
      'anonymous' => new AnonymousUserSession(),
      'authenticated' => $this->createUser('plain'),
      'member' => $member,
      'member_without_permission' => $this->createUser('nopermission'),
      'non_member' => $this->createUser('nonmember', [self::ACCESS]),
      'admin' => $this->createUser('admin', [self::ADMIN]),
    ];
    $members = [(int) $member->id(), (int) $this->accounts['member_without_permission']->id()];
    $this->project = $this->createProject('Example', $members);
    $this->run = $this->createScanRun($this->project);
  }

  /**
   * Returns the expected matrix: account => [view, update, delete, scan].
   *
   * @return array<string, array{bool, bool, bool, bool}>
   *   The expected access.
   */
  private function matrix(): array {
    return [
      'anonymous' => [FALSE, FALSE, FALSE, FALSE],
      'authenticated' => [FALSE, FALSE, FALSE, FALSE],
      'member' => [TRUE, FALSE, FALSE, TRUE],
      'member_without_permission' => [FALSE, FALSE, FALSE, FALSE],
      'non_member' => [FALSE, FALSE, FALSE, FALSE],
      'admin' => [TRUE, TRUE, TRUE, TRUE],
    ];
  }

  /**
   * Tests the project and scan run operations.
   */
  public function testProjectAccess(): void {
    foreach ($this->matrix() as $label => $expected) {
      $account = $this->accounts[$label];
      foreach (['view', 'update', 'delete', 'scan'] as $i => $operation) {
        $this->assertSame($expected[$i], $this->project->access($operation, $account), "$label project $operation");
        // The scan run delegates "view" and "scan" to its project.
        $this->assertSame($expected[$i], $this->run->access($operation, $account), "$label scan run $operation");
      }
    }
  }

  /**
   * Tests that only administrators create projects, and nobody scan runs.
   */
  public function testCreateAccess(): void {
    $project_handler = $this->container->get('entity_type.manager')->getAccessControlHandler('sitehealth_project');
    $run_handler = $this->container->get('entity_type.manager')->getAccessControlHandler('sitehealth_scan_run');
    foreach ($this->accounts as $label => $account) {
      $this->assertSame($label === 'admin', $project_handler->createAccess(NULL, $account), "$label project");
      $this->assertFalse($run_handler->createAccess(NULL, $account), "$label scan run");
    }
  }

  /**
   * Tests that a result of a member depends on the user and the project.
   */
  public function testCacheability(): void {
    $access = $this->project->access('view', $this->accounts['member'], TRUE);
    $this->assertTrue($access->isAllowed());
    $result = CacheableMetadata::createFromObject($access);
    $this->assertContains('user', $result->getCacheContexts());
    $this->assertContains('user.permissions', $result->getCacheContexts());
    $this->assertContains($this->project->getCacheTags()[0], $result->getCacheTags());

    $result = CacheableMetadata::createFromObject($this->run->access('view', $this->accounts['member'], TRUE));
    $this->assertContains('user', $result->getCacheContexts());
    $this->assertContains($this->project->getCacheTags()[0], $result->getCacheTags());
    $this->assertContains($this->run->getCacheTags()[0], $result->getCacheTags());

    // A denied non-member still varies by user, so it is not cached for others.
    $access = $this->project->access('view', $this->accounts['non_member'], TRUE);
    $this->assertTrue($access->isNeutral());
    $result = CacheableMetadata::createFromObject($access);
    $this->assertContains('user', $result->getCacheContexts());
  }

  /**
   * Tests the project listing.
   */
  public function testAccessibleProjectIds(): void {
    $other = $this->createProject('Other', []);
    $service = $this->container->get(ProjectAccess::class);
    $this->assertInstanceOf(ProjectAccess::class, $service);
    $ids = static fn (AccountInterface $account): array => $service->accessibleProjectIds($account);

    $this->assertSame([(int) $this->project->id()], $ids($this->accounts['member']));
    $this->assertSame([], $ids($this->accounts['member_without_permission']));
    $this->assertSame([], $ids($this->accounts['non_member']));
    $this->assertSame([], $ids($this->accounts['authenticated']));
    $this->assertSame([], $ids($this->accounts['anonymous']));
    $this->assertSame([(int) $this->project->id(), (int) $other->id()], $ids($this->accounts['admin']));
  }

}

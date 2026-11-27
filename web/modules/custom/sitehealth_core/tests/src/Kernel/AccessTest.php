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
   * Tests the project operations.
   */
  public function testProjectAccess(): void {
    foreach ($this->matrix() as $label => $expected) {
      foreach (['view', 'update', 'delete', 'scan'] as $i => $operation) {
        $this->assertSame($expected[$i], $this->project->access($operation, $this->accounts[$label]), "$label $operation");
      }
    }
  }

  /**
   * Tests the scan run operations: view and scan follow the project.
   */
  public function testScanRunAccess(): void {
    foreach ($this->matrix() as $label => $expected) {
      $account = $this->accounts[$label];
      $this->assertSame($expected[0], $this->run->access('view', $account), "$label view");
      $this->assertSame($expected[3], $this->run->access('scan', $account), "$label scan");
      $this->assertSame($expected[1], $this->run->access('update', $account), "$label update");
      $this->assertSame($expected[2], $this->run->access('delete', $account), "$label delete");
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
   * Tests that changing the members is picked up.
   */
  public function testMembershipChange(): void {
    $non_member = $this->accounts['non_member'];
    $this->assertFalse($this->project->access('view', $non_member));
    $this->project->set('members', [(int) $non_member->id()])->save();
    // The handler remembers results within a request.
    $this->container->get('entity_type.manager')->getAccessControlHandler('sitehealth_project')->resetCache();
    $this->assertTrue($this->project->access('view', $non_member));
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

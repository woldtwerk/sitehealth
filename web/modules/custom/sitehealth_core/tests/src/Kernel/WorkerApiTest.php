<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Entity\ScanRun;
use Drupal\sitehealth_core\Scan\CrawlResultStore;
use Drupal\sitehealth_core\Scan\ScanManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the worker API through the HTTP kernel.
 */
#[Group('sitehealth_core')]
final class WorkerApiTest extends SitehealthKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('sitehealth_worker_token', 'secret');
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Every route needs a configured token and a matching bearer token.
   */
  public function testToken(): void {
    $this->manager()->start($this->createProject());
    $this->assertSame(403, $this->api('/api/worker/claim', token: NULL)->getStatusCode());
    $this->assertSame(403, $this->api('/api/worker/claim', token: 'wrong')->getStatusCode());
    $this->assertSame(403, $this->api('/api/worker/claim', token: '')->getStatusCode());

    $this->setSetting('sitehealth_worker_token', NULL);
    $this->assertSame(403, $this->api('/api/worker/claim')->getStatusCode());
    $this->setSetting('sitehealth_worker_token', '');
    $this->assertSame(403, $this->api('/api/worker/claim')->getStatusCode());
    $this->setSetting('sitehealth_worker_token', 'secret');
    $this->assertSame(200, $this->api('/api/worker/claim')->getStatusCode());
  }

  /**
   * A claim carries the project settings, and a second claim gets nothing.
   */
  public function testClaim(): void {
    $project = $this->createProject();
    $project->set('include_patterns', " /blog\r\ninvalid\n/shop ")
      ->set('exclude_patterns', "/admin\n nope")
      ->save();
    $run = $this->manager()->start($project);

    $response = $this->api('/api/worker/claim');
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($data);
    $job = $data['job'] ?? NULL;
    $this->assertIsArray($job);
    $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $job['leaseToken']);
    $this->assertSame(120, $job['leaseSeconds']);
    $this->assertSame('crawl', $job['type']);
    $this->assertGreaterThan(0, (int) $job['id']);
    $this->assertSame('https://www.example.com', $job['project']['baseUrl']);
    $this->assertSame(500, $job['project']['pageLimit']);
    $this->assertSame(['/blog', '/shop'], $job['project']['includePatterns']);
    $this->assertSame(['/admin'], $job['project']['excludePatterns']);
    $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
    $this->assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());

    $this->assertSame(204, $this->api('/api/worker/claim')->getStatusCode());

    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertNotNull($fresh);
    $this->assertSame('running', $fresh->get('status')->getString());
    $this->assertGreaterThan(0, (int) $fresh->get('started')->getString());
  }

  /**
   * A heartbeat extends a live lease and fails when the lease is lost.
   */
  public function testHeartbeat(): void {
    $project = $this->createProject();
    $run = $this->manager()->start($project);
    $job = $this->claim();

    $path = '/api/worker/jobs/' . $job['id'] . '/heartbeat';
    $response = $this->api($path, ['leaseToken' => $job['token']]);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['leaseSeconds' => 120], json_decode((string) $response->getContent(), TRUE));
    $this->assertSame(403, $this->api($path, ['leaseToken' => ''], token: 'wrong')->getStatusCode());
    $this->assertSame(400, $this->api($path, [])->getStatusCode());
    $this->assertSame(409, $this->api($path, ['leaseToken' => 'stale'])->getStatusCode());

    $this->manager()->cancel($run);
    $this->assertSame(409, $this->api($path, ['leaseToken' => $job['token']])->getStatusCode());
  }

  /**
   * An expired lease is requeued twice, then fails the job and the run.
   */
  public function testExpiry(): void {
    $run = $this->manager()->start($this->createProject());
    $this->claim();
    $db = $this->container->get('database');

    for ($round = 1; $round <= 3; $round++) {
      $db->update('sitehealth_job')->fields(['lease_expires' => 0])->execute();
      $response = $this->api('/api/worker/claim');
      if ($round < 3) {
        $this->assertSame(200, $response->getStatusCode());
        $job = $db->select('sitehealth_job', 'j')->fields('j', ['attempts', 'status'])->execute()->fetchAssoc();
        $this->assertIsArray($job);
        $this->assertSame($round + 1, (int) $job['attempts']);
        $this->assertSame('leased', $job['status']);
      }
      else {
        $this->assertSame(204, $response->getStatusCode());
      }
    }

    $job = $db->select('sitehealth_job', 'j')->fields('j')->execute()->fetchAssoc();
    $this->assertIsArray($job);
    $this->assertSame('failed', $job['status']);
    $this->assertSame('', $job['lease_token']);
    $this->assertSame('The job lease expired.', $job['error']);
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertNotNull($fresh);
    $this->assertSame('failed', $fresh->get('status')->getString());
    $this->assertSame('The job lease expired.', $fresh->get('error')->getString());
    $this->assertGreaterThan(0, (int) $fresh->get('finished')->getString());
  }

  /**
   * A reported failure retries twice and fails on the third attempt.
   */
  public function testReportedFailure(): void {
    $run = $this->manager()->start($this->createProject());
    $db = $this->container->get('database');

    for ($round = 1; $round <= 3; $round++) {
      $job = $this->claim();
      $error = $round === 3 ? str_repeat('e', 300) : 'Crawl failed';
      $response = $this->api('/api/worker/jobs/' . $job['id'] . '/result', [
        'leaseToken' => $job['token'],
        'status' => 'failed',
        'error' => $error,
      ]);
      $this->assertSame(204, $response->getStatusCode());
      $row = $db->select('sitehealth_job', 'j')->fields('j', ['status', 'attempts', 'error'])->execute()->fetchAssoc();
      $this->assertIsArray($row);
      $this->assertSame($round < 3 ? 'queued' : 'failed', $row['status']);
      $this->assertSame($round, (int) $row['attempts']);
    }

    $row = $db->select('sitehealth_job', 'j')->fields('j', ['error'])->execute()->fetchAssoc();
    $this->assertIsArray($row);
    $this->assertSame(255, strlen((string) $row['error']));
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertNotNull($fresh);
    $this->assertSame('failed', $fresh->get('status')->getString());
    $this->assertSame(255, strlen($fresh->get('error')->getString()));
  }

  /**
   * A result stores pages and links, closes issues and completes the run.
   */
  public function testResultStoresCrawl(): void {
    $project = $this->createProject();
    $run = $this->manager()->start($project);
    $job = $this->claim();
    $db = $this->container->get('database');
    $project_id = (int) $project->id();
    $old_page_id = $this->insertPage($project_id, 'https://www.example.com/old');
    $db->insert('sitehealth_issue')->fields([
      'project_id' => $project_id,
      'page_id' => $old_page_id,
      'hash' => 'issue-hash',
      'source' => 'axe',
      'rule_id' => 'image-alt',
      'status' => 'open',
      'first_seen_scan' => (int) $run->id(),
      'last_seen_scan' => (int) $run->id(),
    ])->execute();

    $pages = ['https://www.example.com/', 'https://www.example.com/blog', 'https://www.example.com/?a=1'];
    $response = $this->api('/api/worker/jobs/' . $job['id'] . '/result', [
      'leaseToken' => $job['token'],
      'status' => 'completed',
      'pages' => $pages,
      'brokenLinks' => [
        [
          'source' => 'https://www.example.com/',
          'target' => 'https://other.example/x',
          'httpStatus' => 404,
          'error' => '',
        ],
        [
          'source' => 'https://www.example.com/blog',
          'target' => 'https://other.example/y',
          'httpStatus' => NULL,
          'error' => 'No response',
        ],
      ],
    ]);
    $this->assertSame(204, $response->getStatusCode());

    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertNotNull($fresh);
    // A crawl alone leaves the run running: the audits complete it.
    $this->assertSame('running', $fresh->get('status')->getString());
    $this->assertSame(3, (int) $fresh->get('pages_total')->getString());
    $this->assertSame(0, (int) $fresh->get('pages_ok')->getString());
    $this->assertSame('', $fresh->get('score_performance')->getString());
    $this->assertSame(0, (int) $fresh->get('finished')->getString());

    $jobs = $db->select('sitehealth_job', 'j')->fields('j', ['type', 'status', 'page_id'])
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(4, $jobs);
    $this->assertSame(['crawl'], array_column(array_filter($jobs, static fn(array $j): bool => $j['type'] === 'crawl'), 'type'));
    $audits = array_filter($jobs, static fn(array $j): bool => $j['type'] === 'audit');
    $this->assertCount(3, $audits);
    foreach ($audits as $audit) {
      $this->assertSame('queued', $audit['status']);
      $this->assertGreaterThan(0, (int) $audit['page_id']);
    }

    $job_row = $db->select('sitehealth_job', 'j')->fields('j')
      ->condition('type', 'crawl')->execute()->fetchAssoc();
    $this->assertIsArray($job_row);
    $this->assertSame('done', $job_row['status']);
    $this->assertSame('', $job_row['lease_token']);

    $this->assertSame(4, $this->countRows('sitehealth_page'));
    $this->assertSame(1, (int) $db->select('sitehealth_page', 'p')->fields('p', ['active'])
      ->condition('url_hash', hash('sha256', $pages[0]))->execute()->fetchField());
    $this->assertSame('/?a=1', $db->select('sitehealth_page', 'p')->fields('p', ['path'])
      ->condition('url_hash', hash('sha256', $pages[2]))->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('sitehealth_page', 'p')->fields('p', ['active'])
      ->condition('id', $old_page_id)->execute()->fetchField());
    $this->assertSame('gone', $db->select('sitehealth_issue', 'i')->fields('i', ['status'])
      ->condition('page_id', $old_page_id)->execute()->fetchField());

    $this->assertSame(2, $this->countRows('sitehealth_link'));
    $link = $db->select('sitehealth_link', 'l')->fields('l')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(2, $link);
    $statuses = array_column($link, 'http_status', 'target_url');
    $this->assertSame('404', (string) $statuses['https://other.example/x']);
    $this->assertNull($statuses['https://other.example/y']);
    foreach ($link as $row) {
      $this->assertSame(hash('sha256', (string) $row['target_url']), $row['target_url_hash']);
      $this->assertGreaterThan(0, (int) $row['source_page_id']);
      $this->assertSame((int) $run->id(), (int) $row['scan_run_id']);
    }

    // A later scan re-activates a page that had gone inactive. The first run
    // still has open audit jobs, so cancel it before starting another.
    $this->manager()->cancel($fresh);
    $second = $this->manager()->start($project);
    $job = $this->claim();
    $this->assertSame(204, $this->api('/api/worker/jobs/' . $job['id'] . '/result', [
      'leaseToken' => $job['token'],
      'status' => 'completed',
      'pages' => ['https://www.example.com/old', $pages[0]],
      'brokenLinks' => [],
    ])->getStatusCode());
    $this->assertSame(4, $this->countRows('sitehealth_page'));
    $this->assertSame(1, (int) $db->select('sitehealth_page', 'p')->fields('p', ['active'])
      ->condition('id', $old_page_id)->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('sitehealth_page', 'p')->fields('p', ['active'])
      ->condition('url_hash', hash('sha256', $pages[1]))->execute()->fetchField());
    $second_run = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($second->id());
    $this->assertNotNull($second_run);
    $this->assertSame('running', $second_run->get('status')->getString());
    $this->assertSame(2, $this->countRows('sitehealth_link'));
  }

  /**
   * The default ports of http and https count as the same port.
   */
  public function testResultAcceptsOtherScheme(): void {
    $this->manager()->start($this->createProject());
    $job = $this->claim();

    $response = $this->api('/api/worker/jobs/' . $job['id'] . '/result', [
      'leaseToken' => $job['token'],
      'status' => 'completed',
      'pages' => ['http://www.example.com/', 'https://www.example.com:443/a'],
      'brokenLinks' => [],
    ]);
    $this->assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    $this->assertSame(2, $this->countRows('sitehealth_page'));
  }

  /**
   * Invalid content is rejected with 422 and stores nothing.
   *
   * @param array<string, mixed> $overrides
   *   Fields of an otherwise valid result.
   */
  #[DataProvider('invalidResultProvider')]
  public function testInvalidResult(array $overrides): void {
    $project = $this->createProject();
    $project->set('page_limit', 2)->save();
    $run = $this->manager()->start($project);
    $job = $this->claim();
    $body = array_replace([
      'leaseToken' => $job['token'],
      'status' => 'completed',
      'pages' => ['https://www.example.com/'],
      'brokenLinks' => [],
    ], $overrides);

    $response = $this->api('/api/worker/jobs/' . $job['id'] . '/result', $body);
    $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
    $db = $this->container->get('database');
    $row = $db->select('sitehealth_job', 'j')->fields('j', ['status', 'attempts'])->execute()->fetchAssoc();
    $this->assertIsArray($row);
    $this->assertSame('leased', $row['status']);
    $this->assertSame(1, (int) $row['attempts']);
    $this->assertSame(0, $this->countRows('sitehealth_page'));
    $this->assertSame(0, $this->countRows('sitehealth_link'));
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertNotNull($fresh);
    $this->assertSame('running', $fresh->get('status')->getString());
  }

  /**
   * The result bodies that must be refused.
   *
   * @return array<string, array{array<string, mixed>}>
   *   The test cases, keyed by name.
   */
  public static function invalidResultProvider(): array {
    $link = [
      'source' => 'https://www.example.com/',
      'target' => 'https://other.example/x',
      'httpStatus' => 404,
      'error' => '',
    ];
    $many_pages = [
      'https://www.example.com/1',
      'https://www.example.com/2',
      'https://www.example.com/3',
    ];
    return [
      'unknown status' => [['status' => 'weird']],
      'no pages' => [['pages' => NULL]],
      'empty pages' => [['pages' => []]],
      'too many pages' => [['pages' => $many_pages]],
      'page not a string' => [['pages' => [123]]],
      'page too long' => [['pages' => ['https://www.example.com/' . str_repeat('a', 2048)]]],
      'page with fragment' => [['pages' => ['https://www.example.com/#top']]],
      'page with user info' => [['pages' => ['https://user:pass@www.example.com/']]],
      'page with space' => [['pages' => ['https://www.example.com/a b']]],
      'page off host' => [['pages' => ['https://other.example/']]],
      'page with other port' => [['pages' => ['https://www.example.com:8443/']]],
      'page with the port of the other scheme' => [['pages' => ['https://www.example.com:80/']]],
      'links not a list' => [['brokenLinks' => ['source' => 'https://www.example.com/']]],
      'too many links' => [['brokenLinks' => array_fill(0, 20001, $link)]],
      'unknown source' => [['brokenLinks' => [['source' => 'https://www.example.com/other'] + $link]]],
      'target not a URL' => [['brokenLinks' => [['target' => 'not-a-url'] + $link]]],
      'target too long' => [['brokenLinks' => [['target' => 'https://other.example/' . str_repeat('a', 2048)] + $link]]],
      'status too low' => [['brokenLinks' => [['httpStatus' => 99] + $link]]],
      'status too high' => [['brokenLinks' => [['httpStatus' => 1000] + $link]]],
      'status not an integer' => [['brokenLinks' => [['httpStatus' => '404'] + $link]]],
      'error not a string' => [['brokenLinks' => [['error' => 5] + $link]]],
    ];
  }

  /**
   * A body that is not a JSON object, or has no lease token, is 400.
   */
  public function testBadBody(): void {
    $this->manager()->start($this->createProject());
    $job = $this->claim();
    $path = '/api/worker/jobs/' . $job['id'] . '/result';
    $this->assertSame(400, $this->api($path, raw: '[]')->getStatusCode());
    $this->assertSame(400, $this->api($path, raw: 'not json')->getStatusCode());
    $this->assertSame(400, $this->api($path, ['status' => 'completed'])->getStatusCode());
  }

  /**
   * An oversized body is 413.
   */
  public function testOversizedBody(): void {
    $this->manager()->start($this->createProject());
    $job = $this->claim();
    $response = $this->api('/api/worker/jobs/' . $job['id'] . '/result', raw: str_repeat('x', 20971521));
    $this->assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
  }

  /**
   * A stale token or a cancelled run cannot store a result.
   */
  public function testLostLease(): void {
    $project = $this->createProject();
    $run = $this->manager()->start($project);
    $job = $this->claim();
    $path = '/api/worker/jobs/' . $job['id'] . '/result';
    $body = ['leaseToken' => $job['token'], 'status' => 'completed', 'pages' => ['https://www.example.com/']];
    $this->assertSame(409, $this->api($path, ['leaseToken' => 'stale'] + $body)->getStatusCode());
    $this->assertSame(204, $this->api($path, $body)->getStatusCode());
    $this->assertSame(409, $this->api($path, $body)->getStatusCode());

    // The first run stays active, so it has to be cancelled before the next
    // one can start.
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertInstanceOf(ScanRun::class, $fresh);
    $this->manager()->cancel($fresh);
    $second = $this->manager()->start($project);
    $job = $this->claim();
    $body = ['leaseToken' => $job['token'], 'status' => 'completed', 'pages' => ['https://www.example.com/']];
    $this->manager()->cancel($second);
    $this->assertSame(409, $this->api('/api/worker/jobs/' . $job['id'] . '/result', $body)->getStatusCode());
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($second->id());
    $this->assertNotNull($fresh);
    $this->assertSame('cancelled', $fresh->get('status')->getString());
    $this->assertNotNull(ScanRun::load($run->id()));
  }

  /**
   * GET is not a method of any worker route.
   */
  public function testGetRejected(): void {
    $this->manager()->start($this->createProject());
    foreach (['/api/worker/claim', '/api/worker/jobs/1/heartbeat', '/api/worker/jobs/1/result'] as $path) {
      $request = Request::create($path, 'GET');
      $this->container->get('router')->getContext()->setMethod('GET');
      $response = $this->container->get('http_kernel')->handle($request);
      $this->assertSame(405, $response->getStatusCode(), $path);
    }
  }

  /**
   * A database error while storing the links rolls the whole result back.
   */
  public function testResultRollbackOnDbError(): void {
    $project = $this->createProject();
    $run = $this->manager()->start($project);
    $job = $this->claim();
    $db = $this->container->get('database');
    $db->schema()->dropTable('sitehealth_link');
    $link = [
      'source' => 'https://www.example.com/',
      'target' => 'https://other.example/x',
      'httpStatus' => 404,
      'error' => '',
    ];
    try {
      $this->container->get(CrawlResultStore::class)->store($job['id'], $job['token'], (object) [
        'status' => 'completed',
        'pages' => ['https://www.example.com/'],
        'brokenLinks' => [$link],
      ]);
      $this->fail('Storing links in a missing table must fail.');
    }
    catch (\Throwable) {
      // The insert into the missing table fails after the pages were written.
    }

    $this->assertSame(0, $this->countRows('sitehealth_page'));
    $row = $db->select('sitehealth_job', 'j')->fields('j')->execute()->fetchAssoc();
    $this->assertIsArray($row);
    $this->assertSame('leased', $row['status']);
    $this->assertSame($job['token'], $row['lease_token']);
    $this->assertSame(1, (int) $row['attempts']);
    $fresh = $this->container->get('entity_type.manager')->getStorage('sitehealth_scan_run')->loadUnchanged($run->id());
    $this->assertNotNull($fresh);
    $this->assertSame('running', $fresh->get('status')->getString());
  }

  /**
   * A 409 for a cancelled run leaves the leased job and the pages untouched.
   */
  public function testCancelledRunLeavesJobUnchanged(): void {
    $project = $this->createProject();
    $run = $this->manager()->start($project);
    $job = $this->claim();
    // Cancel out of band, leaving the job in place: cancel() itself deletes
    // jobs, so this is the race the store has to detect.
    $run->set('status', 'cancelled')->save();

    $response = $this->api('/api/worker/jobs/' . $job['id'] . '/result', [
      'leaseToken' => $job['token'],
      'status' => 'completed',
      'pages' => ['https://www.example.com/'],
    ]);
    $this->assertSame(409, $response->getStatusCode());
    $row = $this->container->get('database')->select('sitehealth_job', 'j')->fields('j')->execute()->fetchAssoc();
    $this->assertIsArray($row);
    $this->assertSame('leased', $row['status']);
    $this->assertSame($job['token'], $row['lease_token']);
    $this->assertSame(0, $this->countRows('sitehealth_page'));
  }

  /**
   * Sends an API request and returns its response.
   *
   * @param array<string, mixed>|null $body
   *   The JSON body, used when $raw is NULL.
   * @param string|null $token
   *   The bearer token; NULL sends no Authorization header.
   * @param string|null $raw
   *   A raw body, for malformed or oversized requests.
   */
  private function api(string $path, ?array $body = NULL, ?string $token = 'secret', ?string $raw = NULL): Response {
    $content = $raw ?? ($body === NULL ? '{}' : json_encode($body, JSON_THROW_ON_ERROR));
    $request = Request::create($path, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);
    if ($token !== NULL) {
      $request->headers->set('Authorization', 'Bearer ' . $token);
    }
    // The router's own request context is not refreshed by kernel tests.
    $this->container->get('router')->getContext()->setMethod('POST');
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Claims the only job and returns its ID and lease token.
   *
   * @return array{id: int, token: string}
   *   The job.
   */
  private function claim(): array {
    $response = $this->api('/api/worker/claim');
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($data);
    $job = $data['job'] ?? NULL;
    $this->assertIsArray($job);
    return ['id' => (int) $job['id'], 'token' => (string) $job['leaseToken']];
  }

  /**
   * Creates a page with the hash the result store uses.
   */
  private function insertPage(int $project_id, string $url): int {
    $parts = parse_url($url);
    return (int) $this->container->get('database')->insert('sitehealth_page')->fields([
      'project_id' => $project_id,
      'url' => $url,
      'url_hash' => hash('sha256', $url),
      'path' => ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''),
      'active' => 1,
      'first_seen' => 1,
      'last_seen' => 1,
    ])->execute();
  }

  /**
   * The scan manager service.
   */
  private function manager(): ScanManager {
    return $this->container->get(ScanManager::class);
  }

}

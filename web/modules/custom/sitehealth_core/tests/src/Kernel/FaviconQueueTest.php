<?php

declare(strict_types=1);

namespace Drupal\Tests\sitehealth_core\Kernel;

use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Favicon\FaviconFetcher;
use Drupal\sitehealth_core\Favicon\HostResolverInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Tests the favicon queue: what enqueues, and what the worker stores.
 */
#[Group('sitehealth_core')]
final class FaviconQueueTest extends SitehealthKernelTestBase {

  private const PNG = "\x89PNG\r\n\x1a\nfirst";

  private const PNG2 = "\x89PNG\r\n\x1a\nsecond";

  private const PNG3 = "\x89PNG\r\n\x1a\nthird";

  /**
   * Replaces the fetcher with one that answers from the responses.
   *
   * @param list<\GuzzleHttp\Psr7\Response> $responses
   *   The answers, in order.
   */
  private function mockHttp(array $responses): void {
    $resolver = new class() implements HostResolverInterface {

      /**
       * {@inheritdoc}
       */
      public function resolve(string $host): array {
        return ['93.184.216.34'];
      }

    };
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    $this->container->set(FaviconFetcher::class, new FaviconFetcher($client, $resolver, new NullLogger()));
  }

  /**
   * Counts the queued items.
   */
  private function queueSize(): int {
    return $this->container->get('queue')->get('sitehealth_favicon')->numberOfItems();
  }

  /**
   * Runs every queued item through the worker.
   */
  private function runQueue(): void {
    $queue = $this->container->get('queue')->get('sitehealth_favicon');
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('sitehealth_favicon');
    while (($item = $queue->claimItem()) instanceof \stdClass) {
      $worker->processItem($item->data);
      $queue->deleteItem($item);
    }
  }

  /**
   * Loads the project again from storage.
   */
  private function reload(Project $project): Project {
    $reloaded = Project::load($project->id());
    $this->assertInstanceOf(Project::class, $reloaded);
    return $reloaded;
  }

  /**
   * Tests what enqueues a fetch.
   */
  public function testEnqueue(): void {
    $project = $this->createProject();
    $this->assertSame(1, $this->queueSize());

    $project->set('name', 'Renamed')->save();
    $this->assertSame(1, $this->queueSize());

    $project->set('base_url', 'https://www.example.org')->save();
    $this->assertSame(2, $this->queueSize());
  }

  /**
   * Tests that the worker stores the icon, refetches and resets it.
   */
  public function testWorkerStoresIcon(): void {
    $project = $this->createProject();
    $project->set('changed', 1000)->setSyncing(TRUE)->save();
    $this->mockHttp([new Response(200, [], '<html></html>'), new Response(200, [], self::PNG)]);
    $this->runQueue();

    $project = $this->reload($project);
    $uri = $project->getFaviconUri();
    $this->assertNotNull($uri);
    $this->assertMatchesRegularExpression('#^public://sitehealth/favicons/' . $project->uuid() . '-[0-9a-f]{12}\.png$#', $uri);
    $this->assertSame(self::PNG, file_get_contents($uri));
    $this->assertSame(1000, (int) $project->getChangedTime());

    // A refetch replaces the file and deletes the old one.
    $this->container->get('queue')->get('sitehealth_favicon')->createItem(['id' => $project->id()]);
    $this->mockHttp([new Response(200, [], '<html></html>'), new Response(200, [], self::PNG2)]);
    $this->runQueue();
    $new = $this->reload($project)->getFaviconUri();
    $this->assertNotSame($uri, $new);
    $this->assertFileDoesNotExist((string) $uri);
    $this->assertFileExists((string) $new);

    // A reset item with a working fetch replaces the icon as well.
    $this->container->get('queue')->get('sitehealth_favicon')->createItem(['id' => $project->id(), 'reset' => TRUE]);
    $this->mockHttp([new Response(200, [], '<html></html>'), new Response(200, [], self::PNG3)]);
    $this->runQueue();
    $reset = (string) $this->reload($project)->getFaviconUri();
    $this->assertNotSame((string) $new, $reset);
    $this->assertFileDoesNotExist((string) $new);
    $this->assertFileExists($reset);
  }

  /**
   * Tests that a failed fetch keeps the existing icon.
   */
  public function testFailedFetchKeepsIcon(): void {
    $project = $this->createProject();
    $this->mockHttp([new Response(200, [], '<html></html>'), new Response(200, [], self::PNG)]);
    $this->runQueue();
    $uri = $this->reload($project)->getFaviconUri();

    $this->container->get('queue')->get('sitehealth_favicon')->createItem(['id' => $project->id()]);
    $this->mockHttp([new Response(500), new Response(404)]);
    $this->runQueue();

    $this->assertSame($uri, $this->reload($project)->getFaviconUri());
    $this->assertFileExists((string) $uri);
  }

  /**
   * Tests that a failed fetch after a base URL change drops the old icon.
   */
  public function testBaseUrlChangeFailedFetchClearsIcon(): void {
    $project = $this->createProject();
    $this->mockHttp([new Response(200, [], '<html></html>'), new Response(200, [], self::PNG)]);
    $this->runQueue();
    $project = $this->reload($project);
    $uri = (string) $project->getFaviconUri();
    $this->assertFileExists($uri);

    $project->set('base_url', 'https://www.example.org')->save();
    $this->mockHttp([new Response(500), new Response(404)]);
    $this->runQueue();

    $this->assertNull($this->reload($project)->getFaviconUri());
    $this->assertFileDoesNotExist($uri);
  }

  /**
   * Tests that a delete removes the file and a gone project is skipped.
   */
  public function testDeleteRemovesFile(): void {
    $project = $this->createProject();
    $this->mockHttp([new Response(200, [], '<html></html>'), new Response(200, [], self::PNG)]);
    $this->runQueue();
    $project = $this->reload($project);
    $uri = (string) $project->getFaviconUri();
    $this->assertFileExists($uri);

    $project->delete();
    $this->assertFileDoesNotExist($uri);

    // An item of a project that is gone is skipped.
    $gone = $this->createProject('Gone');
    $gone->delete();
    $this->mockHttp([]);
    $this->runQueue();
    $this->assertSame(0, $this->queueSize());
  }

}

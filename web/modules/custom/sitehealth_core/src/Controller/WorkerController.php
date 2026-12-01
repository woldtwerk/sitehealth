<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\sitehealth_core\Scan\AuditResultStore;
use Drupal\sitehealth_core\Scan\CrawlResultStore;
use Drupal\sitehealth_core\Scan\InvalidResultException;
use Drupal\sitehealth_core\Scan\JobQueue;
use Drupal\sitehealth_core\Scan\LeaseLostException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The worker API: claim a job, keep its lease, post the result.
 *
 * Every response is uncacheable, as is every route. The bearer token is
 * checked by the route's access check; heartbeat and result use the lease
 * token from the JSON body.
 */
final class WorkerController extends ControllerBase {

  use AutowireTrait;

  /**
   * The most bytes of a result body.
   */
  private const MAX_BODY = 20971520;

  public function __construct(
    private readonly JobQueue $jobQueue,
    private readonly CrawlResultStore $crawlResultStore,
    private readonly AuditResultStore $auditResultStore,
  ) {}

  /**
   * Claims a job, or answers 204 when the queue is empty.
   */
  public function claim(): Response {
    $job = $this->jobQueue->claim();
    if ($job === NULL) {
      return $this->status(Response::HTTP_NO_CONTENT);
    }
    return $this->uncacheable(new CacheableJsonResponse(['job' => $job]));
  }

  /**
   * Extends the lease of a job whose token still matches.
   */
  public function heartbeat(Request $request, int $job): Response {
    $data = $this->payload($request);
    if ($data instanceof Response) {
      return $data;
    }
    $token = $data->leaseToken ?? NULL;
    if (!is_string($token) || $token === '') {
      return $this->status(Response::HTTP_BAD_REQUEST);
    }
    if (!$this->jobQueue->heartbeat($job, $token)) {
      return $this->status(Response::HTTP_CONFLICT);
    }
    return $this->uncacheable(new CacheableJsonResponse(['leaseSeconds' => JobQueue::LEASE_SECONDS]));
  }

  /**
   * Stores a completed result, or requeues/fails a reported failure.
   */
  public function result(Request $request, int $job): Response {
    $data = $this->payload($request);
    if ($data instanceof Response) {
      return $data;
    }
    $token = $data->leaseToken ?? NULL;
    if (!is_string($token) || $token === '') {
      return $this->status(Response::HTTP_BAD_REQUEST);
    }
    // A missing job, or an unknown type, cannot become a result.
    $store = match ($this->jobQueue->type($job)) {
      'crawl' => $this->crawlResultStore,
      'audit' => $this->auditResultStore,
      default => NULL,
    };
    if ($store === NULL) {
      return $this->status(Response::HTTP_CONFLICT);
    }
    try {
      $store->store($job, $token, $data);
    }
    catch (LeaseLostException) {
      return $this->status(Response::HTTP_CONFLICT);
    }
    catch (InvalidResultException $exception) {
      return $this->uncacheable(new CacheableJsonResponse(
        ['error' => $exception->getMessage()],
        Response::HTTP_UNPROCESSABLE_ENTITY,
      ));
    }
    return $this->status(Response::HTTP_NO_CONTENT);
  }

  /**
   * Reads a JSON object from the body, or the response to send instead.
   */
  private function payload(Request $request): \stdClass|Response {
    $length = $request->headers->get('Content-Length');
    if (is_string($length) && ctype_digit($length) && (int) $length > self::MAX_BODY) {
      return $this->status(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
    }
    $content = $request->getContent();
    if (!is_string($content) || strlen($content) > self::MAX_BODY) {
      return $this->status(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
    }
    try {
      $data = json_decode($content, FALSE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return $this->status(Response::HTTP_BAD_REQUEST);
    }
    return $data instanceof \stdClass ? $data : $this->status(Response::HTTP_BAD_REQUEST);
  }

  /**
   * A response with no body.
   */
  private function status(int $code): Response {
    return $this->uncacheable(new CacheableResponse('', $code));
  }

  /**
   * Marks a response uncacheable for Drupal and for HTTP caches.
   */
  private function uncacheable(Response $response): Response {
    if ($response instanceof CacheableResponseInterface) {
      $response->getCacheableMetadata()->setCacheMaxAge(0);
    }
    $response->setPrivate()->setMaxAge(0);
    return $response;
  }

}

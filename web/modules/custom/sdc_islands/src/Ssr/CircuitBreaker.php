<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Skips SSR targets that keep failing, across requests.
 *
 * A target is one transport with one runtime, keyed "transport:runtime".
 * Transports report transport failures (no connection, timeout, a process
 * that does not start) and healthy answers; a component that throws is a
 * healthy answer, because the runtime itself works.
 *
 * - Within one request the first failure skips the target for the rest of the
 *   request, so a down runtime costs one timeout per page, not one per island.
 *   That request counts as one failure.
 * - After FAILURE_THRESHOLD failing requests in a row the breaker opens for
 *   every request: islands render client-only without trying.
 * - After sdc_islands.ssr:breaker_ttl seconds it is half-open: the next
 *   request tries again and re-arms the TTL first, so concurrent requests keep
 *   skipping while it probes. A failure keeps it open for another TTL.
 * - The first healthy answer closes it and invalidates SsrFallback::TAG once,
 *   so pages that were cached with the client-only fallback render again (also
 *   those the page cache keeps until SsrFallbackExpiry's Expires).
 *
 * The state lives in the key-value store, so it is shared by all PHP
 * processes and workers. It is read once per request and target and written
 * only when it changes, so a healthy site pays one read per page that renders
 * islands and nothing else. The per-request memory is reset at the start of
 * every main request: in FrankenPHP worker mode the service outlives the
 * request. Sub-requests (DataFetcher's prefetches) keep it.
 */
final class CircuitBreaker implements EventSubscriberInterface {

  /**
   * Failing requests in a row that open the breaker.
   */
  public const FAILURE_THRESHOLD = 3;

  /**
   * Seconds the breaker stays open when the setting is missing.
   */
  public const DEFAULT_TTL = 30;

  private const COLLECTION = 'sdc_islands.ssr_circuit_breaker';

  /**
   * The stored state per target, as read in this request.
   *
   * @var array<string, array{failures: int, opened: float|null}>
   */
  private array $state = [];

  /**
   * Targets that failed in this request.
   *
   * @var array<string, true>
   */
  private array $failed = [];

  /**
   * Targets this request probes while the breaker is half-open.
   *
   * @var array<string, true>
   */
  private array $probing = [];

  public function __construct(
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Early, before anything renders.
    return [KernelEvents::REQUEST => ['onRequest', 1000]];
  }

  /**
   * Forgets what the previous request read and remembered.
   */
  public function onRequest(RequestEvent $event): void {
    if ($event->isMainRequest()) {
      $this->state = [];
      $this->failed = [];
      $this->probing = [];
    }
  }

  /**
   * Whether the target must be skipped.
   *
   * When the open period is over, the first caller becomes the probe: it gets
   * FALSE, and the open period starts again for everyone else.
   *
   * @param string $key
   *   The target, e.g. "sidecar:node".
   */
  public function isOpen(string $key): bool {
    if (isset($this->failed[$key])) {
      return TRUE;
    }
    if (isset($this->probing[$key])) {
      return FALSE;
    }
    $state = $this->load($key);
    if ($state['opened'] === NULL) {
      return FALSE;
    }
    $now = $this->time->getCurrentMicroTime();
    if ($now < $state['opened'] + $this->ttl()) {
      return TRUE;
    }
    $this->probing[$key] = TRUE;
    $this->save($key, ['opened' => $now] + $state);
    return FALSE;
  }

  /**
   * Records a transport failure; skips the target for the rest of the request.
   *
   * @param string $key
   *   The target, e.g. "sidecar:node".
   */
  public function recordFailure(string $key): void {
    if (isset($this->failed[$key])) {
      return;
    }
    $this->failed[$key] = TRUE;
    unset($this->probing[$key]);
    $state = $this->load($key);
    $state['failures']++;
    if ($state['opened'] !== NULL || $state['failures'] >= self::FAILURE_THRESHOLD) {
      if ($state['opened'] === NULL) {
        $this->logger->warning(
          'SSR target @key failed in @count requests in a row; rendering client-only for @ttl s before trying again.',
          [
            '@key' => $key,
            '@count' => $state['failures'],
            '@ttl' => $this->ttl(),
          ]
        );
      }
      $state['opened'] = $this->time->getCurrentMicroTime();
    }
    $this->save($key, $state);
  }

  /**
   * Records a healthy answer: closes the breaker if anything was recorded.
   *
   * Pages rendered while the target failed carry SsrFallback::TAG; it is
   * invalidated once here, on the transition back to healthy, so the next
   * request renders them with server markup again.
   *
   * @param string $key
   *   The target, e.g. "sidecar:node".
   */
  public function recordSuccess(string $key): void {
    unset($this->probing[$key]);
    $state = $this->load($key);
    if ($state['failures'] === 0 && $state['opened'] === NULL) {
      return;
    }
    $this->state[$key] = ['failures' => 0, 'opened' => NULL];
    $this->store()->delete($key);
    if ($state['opened'] !== NULL) {
      $this->logger->notice('SSR target @key answers again; server rendering resumed.', ['@key' => $key]);
    }
    $this->cacheTagsInvalidator->invalidateTags([SsrFallback::TAG]);
  }

  /**
   * The state of a target, read once per request.
   *
   * @param string $key
   *   The target.
   *
   * @return array{failures: int, opened: float|null}
   *   Failing requests in a row, and when the breaker opened (NULL: closed).
   */
  private function load(string $key): array {
    if (!isset($this->state[$key])) {
      $stored = $this->store()->get($key);
      $this->state[$key] = [
        'failures' => \is_array($stored) && \is_int($stored['failures'] ?? NULL) ? $stored['failures'] : 0,
        'opened' => \is_array($stored) && is_numeric($stored['opened'] ?? NULL) ? (float) $stored['opened'] : NULL,
      ];
    }
    return $this->state[$key];
  }

  /**
   * Stores the state of a target.
   *
   * @param string $key
   *   The target.
   * @param array{failures: int, opened: float|null} $state
   *   The state.
   */
  private function save(string $key, array $state): void {
    $this->state[$key] = $state;
    $this->store()->set($key, $state);
  }

  /**
   * The key-value collection of the breaker.
   */
  private function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get(self::COLLECTION);
  }

  /**
   * Seconds the breaker stays open before a request tries again.
   */
  private function ttl(): int {
    $ttl = $this->configFactory->get('sdc_islands.ssr')->get('breaker_ttl');
    return \is_int($ttl) && $ttl > 0 ? $ttl : self::DEFAULT_TTL;
  }

}

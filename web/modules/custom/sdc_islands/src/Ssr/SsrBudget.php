<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\sdc_islands\SsrTransport\SsrTransportBase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The wall time one page may spend in server rendering.
 *
 * The timeout bounds one island; a slow runtime that answers just inside it
 * would still cost the timeout once per island. SsrClient adds the time of
 * every render to this budget, and once it is used up the remaining islands of
 * the page render client-only. The budget is sdc_islands.ssr:page_budget
 * seconds, by default three times the timeout. A page can overrun it by at
 * most one render, which is bounded by the timeout.
 *
 * It belongs to the main request: sub-requests (DataFetcher's prefetches) run
 * in the middle of the page and spend from the same budget. It is reset at the
 * start of every main request, because in FrankenPHP worker mode the service
 * outlives the request.
 */
final class SsrBudget implements EventSubscriberInterface {

  /**
   * Seconds spent in server rendering during this main request.
   */
  private float $spent = 0.0;

  /**
   * Whether the exhaustion was logged in this main request.
   */
  private bool $logged = FALSE;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly Settings $settings,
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
   * Starts a new budget for every main request.
   */
  public function onRequest(RequestEvent $event): void {
    if ($event->isMainRequest()) {
      $this->spent = 0.0;
      $this->logged = FALSE;
    }
  }

  /**
   * Whether the page has no time left for server rendering.
   *
   * Logs once per request when it ran out.
   */
  public function isExhausted(): bool {
    $budget = $this->budget();
    if ($this->spent < $budget) {
      return FALSE;
    }
    if (!$this->logged) {
      $this->logged = TRUE;
      $this->logger->warning(
        'This page spent @spent s in server rendering, its budget is @budget s; the remaining islands render client-only.',
        [
          '@spent' => round($this->spent, 2),
          '@budget' => $budget,
        ]
      );
    }
    return TRUE;
  }

  /**
   * Adds the duration of one render.
   *
   * @param float $seconds
   *   The wall time of the render.
   */
  public function spend(float $seconds): void {
    $this->spent += max(0.0, $seconds);
  }

  /**
   * The budget in seconds.
   */
  private function budget(): float {
    $budget = $this->configFactory->get('sdc_islands.ssr')->get('page_budget');
    if (is_numeric($budget) && (float) $budget > 0) {
      return (float) $budget;
    }
    return 3 * SsrTransportBase::timeout($this->configFactory, $this->settings);
  }

}

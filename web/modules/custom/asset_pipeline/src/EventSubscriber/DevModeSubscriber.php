<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\EventSubscriber;

use Drupal\asset_pipeline\Build\CurrentBuild;
use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorPluginManager;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * In dev mode, rebuilds stale compiled stylesheets before a page resolves them.
 *
 * Compiled JavaScript is checked when a page looks it up, at render time.
 * Compiled stylesheets are swapped in by hook_css_alter(), whose result is
 * cached, so nothing on a page would notice a changed Tailwind template. A
 * rebuild that changes a stylesheet invalidates that cache, and this request
 * already gets the new file. Does nothing outside dev mode.
 */
final class DevModeSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly OptionsFactory $optionsFactory,
    private readonly CssPreprocessorPluginManager $cssPreprocessors,
    private readonly CurrentBuild $currentBuild,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => 'onRequest'];
  }

  /**
   * Runs the dev-mode staleness check of the build.
   */
  public function onRequest(RequestEvent $event): void {
    if ($event->isMainRequest() && $this->optionsFactory->devMode() && $this->cssPreprocessors->hasBuildAwarePreprocessors()) {
      $this->currentBuild->manifest();
    }
  }

}

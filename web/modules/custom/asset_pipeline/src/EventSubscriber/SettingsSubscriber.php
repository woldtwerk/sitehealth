<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\EventSubscriber;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Invalidates aggregate URLs when the minifier selection changes.
 *
 * The minifier marker sits in the asset lists of hook_css_alter() and
 * hook_js_alter(), which the asset resolver caches under library_info only;
 * the page cache stores HTML with the aggregate URLs under rendered. Config
 * import saves through Config::save() as well, so this covers the
 * performance form, "drush cset" and config import alike.
 */
final class SettingsSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => 'onSave'];
  }

  /**
   * Invalidates the asset lists when a minifier selection changed.
   */
  public function onSave(ConfigCrudEvent $event): void {
    if ($event->getConfig()->getName() === 'asset_pipeline.settings' && $event->isChanged('minifier')) {
      $this->cacheTagsInvalidator->invalidateTags(['library_info', 'rendered']);
    }
  }

}

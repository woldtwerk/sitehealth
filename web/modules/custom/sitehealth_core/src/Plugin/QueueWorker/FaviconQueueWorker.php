<?php

declare(strict_types=1);

namespace Drupal\sitehealth_core\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sitehealth_core\Entity\Project;
use Drupal\sitehealth_core\Favicon\FaviconFetcher;
use Drupal\sitehealth_core\Favicon\FaviconStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Fetches the favicon of a project and stores a local copy.
 *
 * A failure is logged and the item dropped, so a broken site is not retried in
 * a loop; an icon the project already has is kept, unless the item is a reset
 * (the base URL changed): the old icon belongs to the previous site and goes.
 */
#[QueueWorker(
  id: 'sitehealth_favicon',
  title: new TranslatableMarkup('Project favicon'),
  cron: ['time' => 30],
)]
final class FaviconQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the worker.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\sitehealth_core\Favicon\FaviconFetcher $fetcher
   *   The favicon fetcher.
   * @param \Drupal\sitehealth_core\Favicon\FaviconStore $store
   *   The favicon store.
   * @param \Psr\Log\LoggerInterface $logger
   *   The sitehealth log channel.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly FaviconFetcher $fetcher,
    protected readonly FaviconStore $store,
    protected readonly LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get(FaviconFetcher::class),
      $container->get(FaviconStore::class),
      $container->get('logger.channel.sitehealth'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $id = is_array($data) && is_numeric($data['id'] ?? NULL) ? (int) $data['id'] : 0;
    $project = $this->entityTypeManager->getStorage('sitehealth_project')->load($id);
    if (!$project instanceof Project) {
      return;
    }
    try {
      $baseUrl = $project->get('base_url')->value;
      $icon = is_string($baseUrl) ? $this->fetcher->fetch($baseUrl) : NULL;
      $old = $project->getFaviconUri();
      if ($icon === NULL) {
        if ($old !== NULL && is_array($data) && !empty($data['reset'])) {
          $project->setSyncing(TRUE)->set('favicon', NULL)->save();
          $this->store->remove($old);
        }
        return;
      }
      $uri = $this->store->store($project, $icon['bytes'], $icon['ext']);
      if ($uri !== $old) {
        try {
          // Syncing: the icon is no edit by a user, so "changed" stays.
          $project->setSyncing(TRUE)->set('favicon', $uri)->save();
        }
        catch (\Throwable $exception) {
          $this->store->remove($uri);
          throw $exception;
        }
        if ($old !== NULL) {
          $this->store->remove($old);
        }
      }
    }
    catch (\Exception $exception) {
      $this->logger->warning('Favicon of project @id failed: @message', [
        '@id' => $project->id(),
        '@message' => $exception->getMessage(),
      ]);
    }
  }

}

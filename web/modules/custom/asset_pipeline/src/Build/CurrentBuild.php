<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Build;

use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\asset_pipeline\Transpiler\TranspilerPluginManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The current build, built or rebuilt on demand when it is unusable.
 *
 * Render time never compiles. Only when there is no usable build at all
 * (fresh install, a forgotten build step, deleted files) does this build once
 * under a lock. In dev mode ($settings['asset_pipeline_dev']) it also rebuilds
 * when a source, a tsconfig file or the transpiler changed, or a new entry
 * appeared.
 *
 * The dev-mode check of the sources and the transpiler stats every input, and
 * every asset URL asks for the manifest. So it runs once per build ID and main
 * request (a WeakMap keyed by it): in FrankenPHP worker mode the service
 * outlives the request, and the next request must see a file edited since.
 */
final class CurrentBuild {

  /**
   * The ID of the build that passed the dev-mode check, per main request.
   *
   * @var \WeakMap<\Symfony\Component\HttpFoundation\Request, string>
   */
  private readonly \WeakMap $checked;

  public function __construct(
    private readonly ManifestStorage $manifestStorage,
    private readonly Builder $builder,
    private readonly OptionsFactory $optionsFactory,
    private readonly TranspilerPluginManager $transpilers,
    private readonly string $appRoot,
    private readonly RequestStack $requestStack,
  ) {
    $this->checked = new \WeakMap();
  }

  /**
   * The current manifest, built or rebuilt on demand when it is unusable.
   *
   * In dev mode this is also the staleness check. DevModeSubscriber calls it
   * early in dev mode, so a changed stylesheet input is rebuilt before the
   * page's asset lists are resolved.
   *
   * @param string|null $entry
   *   The entry being looked up, if any.
   */
  public function manifest(?string $entry = NULL): ?Manifest {
    $manifest = $this->manifestStorage->load();
    if ($manifest === NULL) {
      return $this->builder->buildUnderLock('there is no build manifest');
    }
    $file = $entry === NULL ? NULL : $manifest->file($entry);
    if ($file !== NULL && !is_file(ManifestStorage::storeUri($file))) {
      return $this->builder->buildUnderLock(\sprintf('the output of %s is missing', $entry)) ?? $manifest;
    }
    if (!$this->optionsFactory->devMode() || $this->builder->isBuilding()) {
      return $manifest;
    }
    // Only a file newer than the build: one that no library or hook names
    // would otherwise rebuild on every request.
    if ($entry !== NULL
      && $file === NULL
      && is_file($this->appRoot . '/' . $entry)
      && filemtime($this->appRoot . '/' . $entry) >= $manifest->created
    ) {
      return $this->builder->buildUnderLock(\sprintf('dev mode: %s is a new entry', $entry)) ?? $manifest;
    }
    $request = $this->requestStack->getMainRequest();
    if ($request instanceof Request && ($this->checked[$request] ?? NULL) === $manifest->buildId) {
      return $manifest;
    }
    $reason = match (TRUE) {
      ($stale = $manifest->staleInputs($this->appRoot)) !== []
        => \sprintf('%s changed', implode(', ', \array_slice($stale, 0, 3))),
      $manifest->options !== $this->builder->optionsFingerprint($this->transpilers->getActiveTranspiler())
        => 'the transpiler or its options changed',
      default => NULL,
    };
    if ($reason !== NULL) {
      // A failed build keeps the stale manifest; Builder does not retry it
      // for a while anyway.
      $manifest = $this->builder->buildUnderLock('dev mode: ' . $reason) ?? $manifest;
    }
    if ($request instanceof Request) {
      $this->checked[$request] = $manifest->buildId;
    }
    return $manifest;
  }

}

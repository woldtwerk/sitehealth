<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Build;

use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\asset_pipeline\SourceCompiler\SourceCompilerMatcher;
use Drupal\asset_pipeline\SourceCompiler\SourceCompilerPluginManager;
use Drupal\asset_pipeline\Stylesheet\StylesheetCompiler;
use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\asset_pipeline\Transpiler\TranspilerInterface;
use Drupal\asset_pipeline\Transpiler\TranspilerPluginManager;
use Drupal\asset_pipeline\TypeScript\TsconfigReader;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheCollectorInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs the active transpiler over all entries and switches to the result.
 *
 * Entries a SourceCompiler plugin matches (SourceCompilerMatcher) go to that
 * compiler instead, which also builds their server output and CSS.
 *
 * A build writes into a temporary directory and publishes every file flat
 * into core's aggregate directories (OutputStore), so a file the build did
 * not change keeps its URL. The build ID is a hash of the published
 * file list; the manifest switch follows (ManifestStorage::save()). Rebuilding
 * without changes keeps the ID, so no URL changes.
 *
 * The same run compiles the sources of build-time CSS preprocessors through
 * StylesheetCompiler.
 *
 * After the switch, hook_asset_pipeline_build() tells other modules about the
 * new manifest.
 */
final class Builder {

  /**
   * The lock that serializes builds, across processes and heads.
   */
  private const LOCK = 'asset_pipeline_build';

  /**
   * The cache ID of the marker that stops retrying a failed on-demand build.
   */
  private const FAILED_CID = 'asset_pipeline:build_failed';

  /**
   * Whether this process is inside build() right now.
   *
   * The lock backend is re-entrant within one request, so a lookup that a
   * build triggers (a hook asking for a compiled URL) must not start a second
   * build. Reset in a finally block: never outlives the build.
   */
  private bool $building = FALSE;

  public function __construct(
    private readonly EntryCollector $entryCollector,
    private readonly TranspilerPluginManager $transpilers,
    private readonly OptionsFactory $optionsFactory,
    private readonly TsconfigReader $tsconfigReader,
    private readonly ManifestStorage $manifestStorage,
    private readonly OutputStore $outputStore,
    private readonly FileSystemInterface $fileSystem,
    private readonly LockBackendInterface $lock,
    private readonly CacheBackendInterface $cache,
    private readonly LoggerInterface $logger,
    private readonly string $appRoot,
    private readonly StylesheetCompiler $stylesheetCompiler,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly SourceCompilerPluginManager $sourceCompilers,
    private readonly CacheCollectorInterface $libraryDiscovery,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * The fingerprint of everything besides the sources that changes a build.
   *
   * @param \Drupal\asset_pipeline\Transpiler\TranspilerInterface $transpiler
   *   The transpiler.
   */
  public function optionsFingerprint(TranspilerInterface $transpiler): string {
    $parts = [
      $transpiler->getPluginId(),
      $transpiler->fingerprint(),
      $this->optionsFactory->target(),
      (int) $this->optionsFactory->minify(),
      ...$this->stylesheetCompiler->fingerprints(),
    ];
    // Only when there are compilers: the fingerprint of a site without any
    // stays what it was, so its build does not look outdated.
    $compilers = $this->sourceCompilers->fingerprints();
    if ($compilers !== []) {
      array_push($parts, 'source_compilers', ...$compilers);
    }
    return substr(hash('xxh64', implode("\0", $parts)), 0, 8);
  }

  /**
   * Whether a build is running in this process.
   */
  public function isBuilding(): bool {
    return $this->building;
  }

  /**
   * Builds all entries and makes the result the current build.
   *
   * Takes the build lock, so a drush build and an on-demand build of another
   * request never publish at the same time.
   *
   * @return \Drupal\asset_pipeline\Manifest\Manifest
   *   The new current manifest.
   *
   * @throws \RuntimeException
   *   When another build is running, or the build fails; the previous build
   *   stays current.
   */
  public function build(): Manifest {
    if ($this->building) {
      throw new \LogicException('A build is already running in this process.');
    }
    $timeout = $this->optionsFactory->buildTimeout() + 30;
    if (!$this->lock->acquire(self::LOCK, $timeout)) {
      throw new \RuntimeException('Another asset build is running; wait for it to finish and try again.');
    }
    try {
      return $this->buildLocked();
    }
    finally {
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * Builds while the caller holds the build lock.
   *
   * @throws \RuntimeException
   *   When the build fails; the previous build stays current.
   */
  private function buildLocked(): Manifest {
    if ($this->building) {
      throw new \LogicException('A build is already running in this process.');
    }
    $this->building = TRUE;
    $temporary = NULL;
    try {
      $previous = $this->manifestStorage->load();
      $transpiler = $this->transpilers->getActiveTranspiler();
      $entries = $this->entryCollector->collect();

      $temporary = $this->outputStore->createTemporaryDirectory();

      $result_entries = [];
      $imports = [];
      $inputs = [];
      $server = [];
      $styles = [];
      $sources = [];
      foreach ($this->groups($entries) as [$compiler_id, $compiler_options, $group]) {
        $request = new BuildRequest(
          entries: $group,
          rootDirectory: $this->appRoot,
          outputDirectory: $temporary,
          target: $this->optionsFactory->target(),
          minify: $this->optionsFactory->minify(),
          jsxImportSource: $this->optionsFactory->jsxImportSource($compiler_options),
          tsconfigRaw: $this->optionsFactory->tsconfigRaw($compiler_options),
          timeout: $this->optionsFactory->buildTimeout(),
        );
        if ($compiler_id === NULL) {
          $result = $transpiler->build($request);
        }
        else {
          $compiler = $this->sourceCompilers->createCompiler($compiler_id);
          if (!$compiler->isAvailable()) {
            throw new \RuntimeException(\sprintf(
              'The source compiler "%s" is not available here, so %s cannot be built; see the status report.',
              $compiler_id,
              implode(', ', $group)
            ));
          }
          $result = $compiler->build($request);
        }
        $result_entries += $result->entries;
        $imports += $result->imports;
        $server += $result->serverEntries;
        $styles += $result->styles;
        $sources += $result->sources;
        array_push($inputs, ...$result->inputs);
      }
      [$stylesheets, $stylesheet_inputs, $candidates] = $this->stylesheetCompiler->compile();
      array_push($inputs, ...$stylesheet_inputs);
      // The tsconfig files decide the compiler options, but no bundler lists
      // them as inputs.
      foreach ($entries as $entry) {
        foreach ($this->tsconfigReader->files(\dirname($this->appRoot . '/' . $entry)) as $tsconfig) {
          $inputs[] = substr($tsconfig, \strlen($this->appRoot) + 1);
        }
      }
      $fingerprints = [];
      foreach (array_unique($inputs) as $input) {
        $fingerprints[$input] = Manifest::fingerprint($this->appRoot . '/' . $input);
      }
      ksort($fingerprints);

      // Publish every output under its content-hashed name: a file this
      // build did not change keeps its URL. Dotfiles (bundler state) stay.
      $files = $this->outputStore->publish($temporary);
      $this->fileSystem->deleteRecursive($temporary);
      $temporary = NULL;
      $build_id = $this->hashFiles($files);

      $manifest = new Manifest(
        buildId: $build_id,
        options: $this->optionsFingerprint($transpiler),
        transpiler: $transpiler->getPluginId(),
        created: time(),
        entries: $result_entries,
        imports: $imports,
        inputs: $fingerprints,
        stylesheets: $stylesheets,
        stylesheetCandidates: $candidates,
        server: $server,
        styles: $styles,
        sources: $sources,
        files: $files,
      );
      $this->manifestStorage->save($manifest);
      $this->cache->delete(self::FAILED_CID);
      // hook_css_alter() swaps stylesheet sources for the compiled files, and
      // core caches its result under library_info only. Every compiled name is
      // content-hashed, so both maps differ only when a stylesheet changed.
      if (($previous->stylesheets ?? []) !== $stylesheets || ($previous->styles ?? []) !== $styles) {
        $this->cacheTagsInvalidator->invalidateTags(['library_info']);
        // The build read the libraries (EntryCollector) before the switch; a
        // page that triggered an on-demand build must see the new ones.
        $this->libraryDiscovery->reset();
      }
      $this->logger->info('Built @count entries and @stylesheets stylesheets with @transpiler into build @id.', [
        '@count' => \count($result_entries),
        '@stylesheets' => \count(array_filter($stylesheets)),
        '@transpiler' => $transpiler->getPluginId(),
        '@id' => $build_id,
      ]);
      // The build is in place whatever an implementation does.
      try {
        $this->moduleHandler->invokeAll('asset_pipeline_build', [$manifest]);
      }
      catch (\Throwable $e) {
        $this->logger->error(
          'An implementation of hook_asset_pipeline_build() failed: @message',
          ['@message' => $e->getMessage()]
        );
      }
      return $manifest;
    }
    finally {
      if ($temporary !== NULL && is_dir($temporary)) {
        $this->fileSystem->deleteRecursive($temporary);
      }
      $this->building = FALSE;
    }
  }

  /**
   * Builds on demand, once per lock; never throws.
   *
   * For requests that find no manifest (fresh install, a forgotten build
   * step) or, in dev mode, a stale one. A failure is remembered for a while,
   * so a broken build does not make every request retry it.
   *
   * @param string $reason
   *   Why the build is needed, for the log.
   *
   * @return \Drupal\asset_pipeline\Manifest\Manifest|null
   *   The current manifest afterwards, NULL when there is none.
   */
  public function buildUnderLock(string $reason): ?Manifest {
    if ($this->building || $this->cache->get(self::FAILED_CID) !== FALSE) {
      return $this->manifestStorage->load();
    }
    $timeout = $this->optionsFactory->buildTimeout() + 30;
    if (!$this->lock->acquire(self::LOCK, $timeout)) {
      // Another process builds: wait for it and use its result.
      $this->lock->wait(self::LOCK, (int) ceil($timeout));
      return $this->manifestStorage->load();
    }
    try {
      $this->logger->warning(
        'Building assets on demand: @reason. Run "drush asset-pipeline:build" during deployment instead.',
        ['@reason' => $reason]
      );
      return $this->buildLocked();
    }
    catch (\Throwable $e) {
      $this->logger->error('The on-demand asset build failed: @message', ['@message' => $e->getMessage()]);
      $retry = $this->optionsFactory->devMode() ? 10 : 300;
      $this->cache->set(self::FAILED_CID, $e->getMessage(), time() + $retry, [ManifestStorage::CACHE_TAG]);
      return $this->manifestStorage->load();
    }
    finally {
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * The message of the last failed on-demand build, if it is still remembered.
   */
  public function lastFailure(): ?string {
    $cached = $this->cache->get(self::FAILED_CID);
    return $cached !== FALSE && \is_string($cached->data) ? $cached->data : NULL;
  }

  /**
   * Prepares the compiled files for core's clean-up on a cache flush.
   *
   * Core's deleteAll() runs right after hook_cache_flush() and removes files
   * older than aggregate_gc_threshold from the JS and CSS directories. This
   * refreshes the files of the current build first, so only files no build
   * used for that long go: pages cached before a switch keep working. Reads
   * the stored manifest only: a cache flush must never start a build.
   *
   * The refresh runs without the build lock, as core's clean-up follows also
   * while a build runs. The removal of legacy and dead temporary directories
   * takes the lock and is skipped when another process holds it, so it never
   * runs alongside a build.
   */
  public function cleanup(): void {
    $manifest = $this->manifestStorage->load();
    if ($manifest !== NULL) {
      $this->outputStore->keepAlive($manifest);
    }
    if (!$this->lock->acquire(self::LOCK, 300)) {
      return;
    }
    try {
      $this->outputStore->removeLegacy($this->optionsFactory->aggregateGcThreshold());
    }
    finally {
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * Groups entries by their SourceCompiler and emitting compiler options.
   *
   * One bundle run per group: a bundler applies one tsconfig to all entries
   * of a run. Code shared between groups is duplicated, so a module that
   * keeps state should be imported from one group only. Usually there is one
   * group per compiler.
   *
   * @param list<string> $entries
   *   The entries.
   *
   * @return list<array{0: string|null, 1: array<string, mixed>, 2: list<string>}>
   *   The compiler ID (NULL for the transpiler), the compiler options and the
   *   entries of each group.
   */
  private function groups(array $entries): array {
    $groups = [];
    $by_directory = [];
    $definitions = $this->sourceCompilers->getCompilerDefinitions();
    foreach ($entries as $entry) {
      $directory = \dirname($this->appRoot . '/' . $entry);
      $options = $by_directory[$directory] ??= $this->optionsFactory->compilerOptions($directory);
      $compiler = $definitions === [] ? NULL : SourceCompilerMatcher::match($entry, $options, $definitions);
      $key = $compiler . '|' . $this->optionsFactory->tsconfigRaw($options);
      $groups[$key] ??= [$compiler, $options, []];
      $groups[$key][2][] = $entry;
    }
    return array_values($groups);
  }

  /**
   * A hash of the published files: their names and contents.
   *
   * @param list<string> $files
   *   The file names, see ManifestStorage::storeUri().
   */
  private function hashFiles(array $files): string {
    $hashes = [];
    foreach ($files as $file) {
      $hashes[$file] = hash_file('xxh128', ManifestStorage::storeUri($file));
    }
    ksort($hashes);
    return substr(hash('xxh128', serialize($hashes)), 0, 16);
  }

}

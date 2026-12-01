<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\SourceCompiler;

use Drupal\asset_pipeline\Attribute\SourceCompiler;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Discovers SourceCompiler plugins and picks the one for a source.
 *
 * Every plugin is active; SourceCompilerMatcher decides which one builds a
 * source. The tsconfig options are memoized per directory for the current
 * main request only (a WeakMap keyed by it), because in FrankenPHP worker
 * mode the service outlives the request and a tsconfig may change between
 * requests.
 *
 * @see \Drupal\asset_pipeline\Attribute\SourceCompiler
 * @see \Drupal\asset_pipeline\SourceCompiler\SourceCompilerInterface
 * @see plugin_api
 */
class SourceCompilerPluginManager extends DefaultPluginManager {

  /**
   * The compiler options per directory, per main request.
   *
   * @var \WeakMap<\Symfony\Component\HttpFoundation\Request, array<string, array<string, mixed>>>
   */
  private readonly \WeakMap $compilerOptions;

  /**
   * Constructs the manager.
   *
   * @param \Traversable<string, list<string>|string> $namespaces
   *   The namespaces to search for plugins.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler, for the alter hook and the providers' paths.
   * @param \Drupal\asset_pipeline\Transpiler\OptionsFactory $optionsFactory
   *   Reads the tsconfig options of a directory.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   Scopes the memoized options to the main request.
   */
  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
    private readonly OptionsFactory $optionsFactory,
    private readonly RequestStack $requestStack,
  ) {
    parent::__construct(
      'Plugin/SourceCompiler',
      $namespaces,
      $module_handler,
      SourceCompilerInterface::class,
      SourceCompiler::class,
    );
    $this->alterInfo('asset_pipeline_source_compiler_info');
    $this->setCacheBackend($cache_backend, 'asset_pipeline_source_compiler_plugins');
    $this->compilerOptions = new \WeakMap();
  }

  /**
   * {@inheritdoc}
   *
   * Resolves "transform" relative to the Drupal root.
   *
   * @param mixed $definition
   *   The definition.
   * @param string $plugin_id
   *   The plugin ID.
   */
  public function processDefinition(&$definition, $plugin_id): void {
    parent::processDefinition($definition, $plugin_id);
    if (!\is_array($definition)
      || !\is_string($definition['transform'] ?? NULL)
      || $definition['transform'] === ''
      || str_starts_with($definition['transform'], '/')
    ) {
      return;
    }
    $provider = $definition['provider'] ?? NULL;
    if (\is_string($provider) && $this->moduleHandler->moduleExists($provider)) {
      $definition['transform'] = $this->moduleHandler->getModule($provider)->getPath() . '/' . $definition['transform'];
    }
  }

  /**
   * Creates a compiler.
   *
   * @param string $id
   *   The plugin ID.
   */
  public function createCompiler(string $id): SourceCompilerInterface {
    $compiler = $this->createInstance($id);
    \assert($compiler instanceof SourceCompilerInterface);
    return $compiler;
  }

  /**
   * The definitions, keyed by plugin ID, in the shape the matcher reads.
   *
   * @return array<string, array<string, mixed>>
   *   The definitions.
   */
  public function getCompilerDefinitions(): array {
    $definitions = [];
    foreach ($this->getDefinitions() as $id => $definition) {
      if (\is_array($definition)) {
        $definitions[(string) $id] = array_filter($definition, \is_string(...), ARRAY_FILTER_USE_KEY);
      }
    }
    return $definitions;
  }

  /**
   * All compilers, keyed by plugin ID.
   *
   * @return array<string, \Drupal\asset_pipeline\SourceCompiler\SourceCompilerInterface>
   *   The compilers.
   */
  public function getCompilers(): array {
    $compilers = [];
    foreach (array_keys($this->getCompilerDefinitions()) as $id) {
      $compilers[$id] = $this->createCompiler($id);
    }
    return $compilers;
  }

  /**
   * The file name suffixes of all compilers, e.g. ".vue".
   *
   * @return list<string>
   *   The suffixes.
   */
  public function suffixes(): array {
    $suffixes = [];
    foreach ($this->getCompilerDefinitions() as $definition) {
      foreach ((array) ($definition['suffixes'] ?? []) as $suffix) {
        if (\is_string($suffix) && $suffix !== '') {
          $suffixes[$suffix] = $suffix;
        }
      }
    }
    return array_values($suffixes);
  }

  /**
   * The ID of the compiler that builds a source, NULL for the transpiler.
   *
   * @param string $absolute_path
   *   The absolute path of the source.
   */
  public function compilerFor(string $absolute_path): ?string {
    $definitions = $this->getCompilerDefinitions();
    if ($definitions === []) {
      return NULL;
    }
    $directory = \dirname($absolute_path);
    $request = $this->requestStack->getMainRequest();
    if (!$request instanceof Request) {
      $options = $this->optionsFactory->compilerOptions($directory);
    }
    else {
      $memo = $this->compilerOptions[$request] ?? [];
      $options = $memo[$directory] ??= $this->optionsFactory->compilerOptions($directory);
      $this->compilerOptions[$request] = $memo;
    }
    return SourceCompilerMatcher::match($absolute_path, $options, $definitions);
  }

  /**
   * The fingerprints of all compilers, for Builder::optionsFingerprint().
   *
   * @return list<string>
   *   "<id>:<fingerprint>" per compiler, sorted by ID; empty without any.
   */
  public function fingerprints(): array {
    $fingerprints = [];
    foreach ($this->getCompilers() as $id => $compiler) {
      $fingerprints[$id] = $id . ':' . $compiler->fingerprint();
    }
    ksort($fingerprints);
    return array_values($fingerprints);
  }

}

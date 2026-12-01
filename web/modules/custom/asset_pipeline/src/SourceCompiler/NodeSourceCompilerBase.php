<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\SourceCompiler;

use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\asset_pipeline\Process\StdioProcess;
use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\BuildResult;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\asset_pipeline\Transpiler\TranspilerException;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base class of compilers that run their transform module in Node.js.
 *
 * A plugin only declares the attribute: node/compile.mjs loads the module
 * named by "transform" and runs two esbuild passes, one for the browser and
 * one for the server (see the module's README for the module contract).
 *
 * The Node.js executable is $settings['asset_pipeline_node'] (default
 * "node", looked up in the PATH of the PHP process).
 *
 * Subclasses keep the constructor: create() instantiates them with it.
 *
 * @phpstan-consistent-constructor
 */
abstract class NodeSourceCompilerBase extends PluginBase implements SourceCompilerInterface, ContainerFactoryPluginInterface {

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition; "transform" is relative to the Drupal root.
   * @param \Drupal\asset_pipeline\Transpiler\OptionsFactory $optionsFactory
   *   Provides the Node.js executable and the timeouts.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Caches the versions the transform module reports.
   * @param \Psr\Log\LoggerInterface $logger
   *   Logs stderr of Node.js at debug level.
   * @param string $appRoot
   *   The Drupal root.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly OptionsFactory $optionsFactory,
    protected readonly CacheBackendInterface $cache,
    protected readonly LoggerInterface $logger,
    protected readonly string $appRoot,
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
    $options_factory = $container->get('asset_pipeline.options_factory');
    $cache = $container->get('cache.default');
    $logger = $container->get('logger.channel.asset_pipeline');
    $app_root = $container->getParameter('app.root');
    \assert(
      $options_factory instanceof OptionsFactory
      && $cache instanceof CacheBackendInterface
      && $logger instanceof LoggerInterface
      && \is_string($app_root)
    );
    return new static($configuration, $plugin_id, $plugin_definition, $options_factory, $cache, $logger, $app_root);
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup|string {
    $definition = $this->getPluginDefinition();
    $label = \is_array($definition) ? ($definition['label'] ?? NULL) : NULL;
    return $label instanceof TranslatableMarkup || \is_string($label) ? $label : $this->getPluginId();
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return $this->executable() !== NULL && is_file($this->transformModule());
  }

  /**
   * {@inheritdoc}
   *
   * File stats only, plus the version the transform module reports, which is
   * cached per stat: compile.mjs, the transform module, the Node.js
   * executable and the workspace's pnpm-lock.yaml (a package upgrade changes
   * it, the transform module does not).
   */
  public function fingerprint(): string {
    $version = $this->version();
    return substr(hash('xxh64', implode("\0", [$this->stats(), $version === NULL ? 'unknown' : json_encode($version)])), 0, 8);
  }

  /**
   * {@inheritdoc}
   */
  public function getRequirements(): array {
    $executable = $this->executable();
    $version = $executable !== NULL ? $this->version() : NULL;
    $requirement = ['title' => $this->t('Asset pipeline: @label compiler', ['@label' => $this->label()])];
    if ($executable === NULL) {
      $requirement += [
        'value' => $this->t('Not found'),
        'description' => $this->t('The Node.js executable "@executable" was not found. Set $settings[\'asset_pipeline_node\'] in settings.php or put Node.js in the PATH of the PHP process; until then sources of this compiler cannot be built.', ['@executable' => $this->optionsFactory->nodeExecutable()]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    elseif ($version === NULL) {
      $requirement += [
        'value' => $this->t('Not working'),
        'description' => $this->t('The transform module @module could not be loaded; its packages may be missing. Run "drush asset-pipeline:build" to see the error.', ['@module' => $this->transformModule()]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    else {
      $requirement += [
        'value' => $this->t('@version (esbuild @esbuild, Node.js @node)', [
          '@version' => $version['version'] !== '' ? $version['version'] : $this->getPluginId(),
          '@esbuild' => $version['esbuild'],
          '@node' => $version['node'],
        ]),
        'severity' => RequirementSeverity::Info,
      ];
    }
    return ['asset_pipeline_source_compiler_' . $this->getPluginId() => $requirement];
  }

  /**
   * {@inheritdoc}
   */
  public function build(BuildRequest $request): BuildResult {
    $data = $this->compile([
      'transform' => $this->transformModule(),
      'entries' => $request->entries,
      'root' => $request->rootDirectory,
      'outdir' => $request->outputDirectory,
      'target' => $request->target,
      'minify' => $request->minify,
      'jsxImportSource' => $request->jsxImportSource,
      'tsconfigRaw' => $request->tsconfigRaw,
    ], $request->timeout, $request->rootDirectory);
    if (!\is_array($data['browser'] ?? NULL) || !\is_array($data['server'] ?? NULL)) {
      throw new TranspilerException(\sprintf('The %s compiler returned no metafiles.', $this->getPluginId()));
    }
    // The esbuild JS API writes output paths relative to the working
    // directory, the root.
    $browser = BuildResult::fromMetafile($data['browser'], $request->rootDirectory, $request);
    $server = BuildResult::fromMetafile($data['server'], $request->rootDirectory, $request);
    return $browser->withServer($server);
  }

  /**
   * The executable, resolved through PATH, or NULL.
   */
  public function executable(): ?string {
    return StdioProcess::findExecutable($this->optionsFactory->nodeExecutable());
  }

  /**
   * The versions compile.mjs reports, cached per file stats; NULL on failure.
   *
   * @return array{version: string, esbuild: string, node: string}|null
   *   The transform module's version, esbuild's and Node.js'.
   */
  public function version(): ?array {
    if ($this->executable() === NULL) {
      return NULL;
    }
    $cid = 'asset_pipeline:source_compiler_version:' . $this->getPluginId() . ':' . hash('xxh64', $this->stats());
    $cached = $this->cache->get($cid);
    if ($cached !== FALSE) {
      return \is_array($cached->data) ? self::versions($cached->data) : NULL;
    }
    try {
      $version = self::versions($this->compile(
        ['transform' => $this->transformModule(), 'version' => TRUE],
        $this->optionsFactory->transformTimeout(),
        $this->appRoot
      ));
      $this->cache->set($cid, $version);
      return $version;
    }
    catch (TranspilerException $e) {
      // Retried after a minute, not on every dev mode request.
      $this->logger->debug('The @id compiler reported no version: @message', [
        '@id' => $this->getPluginId(),
        '@message' => $e->getMessage(),
      ]);
      $this->cache->set($cid, NULL, time() + 60);
      return NULL;
    }
  }

  /**
   * The versions of a compile.mjs version result, as strings.
   *
   * @param array<mixed> $data
   *   The decoded result.
   *
   * @return array{version: string, esbuild: string, node: string}
   *   The versions; '' for a missing one.
   */
  private static function versions(array $data): array {
    $string = static fn(mixed $value): string => \is_scalar($value) ? (string) $value : '';
    return [
      'version' => $string($data['version'] ?? NULL),
      'esbuild' => $string($data['esbuild'] ?? NULL),
      'node' => $string($data['node'] ?? NULL),
    ];
  }

  /**
   * The absolute path of the transform module.
   */
  public function transformModule(): string {
    $definition = $this->getPluginDefinition();
    $transform = \is_array($definition) && \is_string($definition['transform'] ?? NULL) ? $definition['transform'] : '';
    return str_starts_with($transform, '/') ? $transform : $this->appRoot . '/' . $transform;
  }

  /**
   * The absolute path of node/compile.mjs.
   */
  public static function script(): string {
    return \dirname(__DIR__, 2) . '/node/compile.mjs';
  }

  /**
   * The stats of every file that changes the compiler's behaviour.
   */
  private function stats(): string {
    $executable = $this->executable();
    return implode("\0", [
      $this->getPluginId(),
      Manifest::fingerprint(self::script()),
      $this->transformModule(),
      Manifest::fingerprint($this->transformModule()),
      $executable ?? 'missing',
      $executable !== NULL ? Manifest::fingerprint($executable) : '',
      Manifest::fingerprint(\dirname($this->appRoot) . '/pnpm-lock.yaml'),
    ]);
  }

  /**
   * Runs compile.mjs with a JSON payload and returns its JSON result.
   *
   * @param array<string, mixed> $payload
   *   The payload.
   * @param float $timeout
   *   Seconds until the process is killed.
   * @param string $cwd
   *   The working directory.
   *
   * @return array<mixed>
   *   The decoded result.
   *
   * @throws \Drupal\asset_pipeline\Transpiler\TranspilerException
   *   When Node.js is missing, fails or returns no JSON.
   */
  private function compile(array $payload, float $timeout, string $cwd): array {
    $executable = $this->executable();
    if ($executable === NULL) {
      throw new TranspilerException(\sprintf(
        'The Node.js executable "%s" was not found; set $settings[\'asset_pipeline_node\'] '
        . 'or put Node.js in the PATH of the PHP process.',
        $this->optionsFactory->nodeExecutable()
      ));
    }
    $result = StdioProcess::run(
      [$executable, self::script()],
      json_encode($payload, JSON_UNESCAPED_SLASHES),
      $cwd,
      StdioProcess::minimalEnvironment(),
      $timeout
    );
    if ($result === NULL) {
      throw new TranspilerException(\sprintf('Node.js ("%s") could not be started.', $executable));
    }
    [$stdout, $stderr, $exit] = $result;
    if ($stderr !== '') {
      $this->logger->debug('@id compiler stderr: @stderr', ['@id' => $this->getPluginId(), '@stderr' => trim($stderr)]);
    }
    if ($exit === NULL) {
      throw new TranspilerException(\sprintf('The %s compiler did not finish within %.1f s.', $this->getPluginId(), $timeout));
    }
    $data = json_decode($stdout, TRUE);
    if ($exit !== 0 || !\is_array($data)) {
      $reported = \is_array($data) && \is_scalar($data['error'] ?? NULL) ? (string) $data['error'] : '';
      throw new TranspilerException(
        $reported !== ''
          ? $reported
          : (trim($stderr) ?: \sprintf('The %s compiler exited with code %d.', $this->getPluginId(), (int) $exit))
      );
    }
    return $data;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline_tailwind\Plugin\CssPreprocessor;

use Drupal\asset_pipeline\Attribute\CssPreprocessor;
use Drupal\asset_pipeline\CssPreprocessor\BuildAwareInterface;
use Drupal\asset_pipeline\CssPreprocessor\CssBuildRequest;
use Drupal\asset_pipeline\CssPreprocessor\CssBuildResult;
use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorBase;
use Drupal\asset_pipeline\Process\StdioProcess;
use Drupal\asset_pipeline_tailwind\TailwindSources;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Compiles Tailwind CSS sources with the Tailwind CLI in the asset build.
 *
 * A library stylesheet is a Tailwind source when it imports "tailwindcss",
 * has a @reference rule or the @tailwindcss-placeholder comment. The build
 * compiles it without minification, so the CSS minifier selected on the
 * performance page (and its browser targets) applies to Tailwind's output
 * like to any other stylesheet.
 */
#[CssPreprocessor(
  id: 'tailwind',
  label: new TranslatableMarkup('Tailwind CSS'),
)]
final class TailwindPreprocessor extends CssPreprocessorBase implements BuildAwareInterface {

  /**
   * The settings.php key of the binary path.
   */
  public const BINARY_SETTING = 'asset_pipeline_tailwind';

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\asset_pipeline_tailwind\TailwindSources $sources
   *   Detects sources and lists their inputs.
   * @param \Drupal\Core\Site\Settings $settings
   *   The settings.php values (binary path).
   * @param \Psr\Log\LoggerInterface $logger
   *   Logs failed compiles.
   * @param string $appRoot
   *   The Drupal root.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly TailwindSources $sources,
    protected readonly Settings $settings,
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
    $sources = $container->get('asset_pipeline_tailwind.sources');
    $settings = $container->get('settings');
    $logger = $container->get('logger.channel.asset_pipeline');
    $app_root = $container->getParameter('app.root');
    \assert(
      $sources instanceof TailwindSources
      && $settings instanceof Settings
      && $logger instanceof LoggerInterface
      && \is_string($app_root)
    );
    return new static($configuration, $plugin_id, $plugin_definition, $sources, $settings, $logger, $app_root);
  }

  /**
   * The Tailwind CLI, or NULL when it is missing.
   *
   * Looks in settings.php first, then in this module's node_modules, then in
   * the project root's (hoisted dependencies).
   */
  public function binary(): ?string {
    $configured = $this->settings->get(self::BINARY_SETTING);
    $candidates = \is_string($configured) && $configured !== '' ? [$configured] : [
      \dirname(__DIR__, 3) . '/node_modules/.bin/tailwindcss',
      \dirname($this->appRoot) . '/node_modules/.bin/tailwindcss',
    ];
    foreach ($candidates as $candidate) {
      if (is_file($candidate) && is_executable($candidate)) {
        return realpath($candidate) ?: $candidate;
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return $this->binary() !== NULL;
  }

  /**
   * {@inheritdoc}
   *
   * Path and modification time: an upgrade replaces the CLI.
   */
  public function fingerprint(): string {
    $binary = $this->binary();
    return substr(hash('xxh64', ($binary ?? '') . "\0" . ($binary !== NULL ? (string) filemtime($binary) : 'missing')), 0, 8);
  }

  /**
   * {@inheritdoc}
   */
  public function getRequirements(): array {
    $binary = $this->binary();
    $description = $binary !== NULL ? $this->t(
      'Tailwind sources are compiled by "drush asset-pipeline:build" with @binary.',
      ['@binary' => $binary]
    ) : $this->t(
      "The Tailwind CLI is missing, so Tailwind sources are left out of pages. Run pnpm install, or set \$settings['@setting'].",
      ['@setting' => self::BINARY_SETTING]
    );
    return [
      'asset_pipeline_tailwind' => [
        'title' => $this->t('Asset pipeline: Tailwind CSS'),
        'value' => $binary !== NULL ? $this->t('Tailwind CLI found') : $this->t('Not found'),
        'description' => $description,
        'severity' => $binary !== NULL ? RequirementSeverity::Info : RequirementSeverity::Error,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * Only local files: stream wrapper URIs (e.g. Canvas' assets://) are never
   * Tailwind sources and are not read.
   */
  public function applies(array $css_asset): bool {
    $data = $css_asset['data'] ?? NULL;
    if (($css_asset['type'] ?? NULL) !== 'file' || !\is_string($data) || StreamWrapperManager::getScheme($data) !== FALSE) {
      return FALSE;
    }
    $contents = @file_get_contents($this->appRoot . '/' . ltrim($data, '/'));
    return $contents !== FALSE && TailwindSources::needsCompilation($contents);
  }

  /**
   * {@inheritdoc}
   */
  public function build(CssBuildRequest $request): CssBuildResult {
    $binary = $this->binary();
    $css = [];
    $inputs = [];
    foreach ($request->sources as $source) {
      array_push($inputs, ...$this->sources->inputs($source));
      $css[$source] = $binary === NULL ? NULL : $this->compile($binary, $source, $request);
    }
    return new CssBuildResult($css, $inputs);
  }

  /**
   * Compiles one source, NULL on failure (logged).
   *
   * @param string $binary
   *   The Tailwind CLI.
   * @param string $source
   *   The source relative to the Drupal root.
   * @param \Drupal\asset_pipeline\CssPreprocessor\CssBuildRequest $request
   *   The build request.
   */
  private function compile(string $binary, string $source, CssBuildRequest $request): ?string {
    $file = $request->rootDirectory . '/' . $source;
    $cwd = $this->sources->findExtensionRoot($file);
    // No --minify: the CSS minifier of the site minifies the result.
    $result = StdioProcess::run(
      [$binary, '--input', $file, '--cwd', $cwd],
      '',
      $cwd,
      StdioProcess::minimalEnvironment(),
      $request->timeout
    );
    $error = match (TRUE) {
      $result === NULL => 'the Tailwind CLI could not be started',
      $result[2] === NULL => \sprintf('the Tailwind CLI did not finish within %.0f s', $request->timeout),
      $result[2] !== 0 => trim($result[1] . "\n" . $result[0]) ?: \sprintf('the Tailwind CLI exited with %d', $result[2]),
      trim($result[0]) === '' => 'the Tailwind CLI returned no CSS',
      default => NULL,
    };
    if ($error !== NULL) {
      $this->logger->error('Compiling @source with Tailwind failed: @error', ['@source' => $source, '@error' => $error]);
      return NULL;
    }
    return $result[0] ?? NULL;
  }

}

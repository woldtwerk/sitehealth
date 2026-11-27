<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Transpiler;

use Drupal\asset_pipeline\TypeScript\TsconfigReader;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;

/**
 * Builds transform and build options; the one reader of their settings.
 *
 * Keys in settings.php, all optional:
 * - asset_pipeline_target: the ES target (default es2022). Never 'esnext':
 *   syntax minification could otherwise emit syntax newer than the browsers.
 * - asset_pipeline_dev: dev mode, see the README.
 * - asset_pipeline_transform_timeout: seconds for one file transform
 *   (default 10).
 * - asset_pipeline_build_timeout: seconds for one bundle run (default 120).
 * - asset_pipeline_node: the Node.js executable of the SourceCompiler plugins
 *   (default "node", looked up in the PATH of the PHP process).
 */
final class OptionsFactory {

  /**
   * The tsconfig compiler options that change the emitted code.
   *
   * Everything else (paths, types, strict…) is for the editor and the type
   * checker; "paths" in particular maps packages to type declarations.
   */
  private const COMPILER_OPTIONS = [
    'experimentalDecorators',
    'useDefineForClassFields',
    'verbatimModuleSyntax',
    'preserveValueImports',
    'jsx',
    'jsxFactory',
    'jsxFragmentFactory',
    'jsxImportSource',
  ];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly Settings $settings,
    private readonly TsconfigReader $tsconfigReader,
    private readonly string $appRoot,
  ) {}

  /**
   * The ES target of transpiled and minified output.
   */
  public function target(): string {
    $target = $this->settings->get('asset_pipeline_target', 'es2022');
    return \is_string($target) && $target !== '' ? $target : 'es2022';
  }

  /**
   * Whether compiled modules are minified: follows JS aggregation.
   */
  public function minify(): bool {
    return (bool) $this->configFactory->get('system.performance')->get('js.preprocess');
  }

  /**
   * Whether dev mode is on: rebuild when sources change.
   */
  public function devMode(): bool {
    return (bool) $this->settings->get('asset_pipeline_dev', FALSE);
  }

  /**
   * Core's aggregate garbage-collection threshold, in seconds.
   *
   * $settings['aggregate_gc_threshold'], 45 days by default: core removes
   * compiled files unused for longer on a cache flush, and the clean-up of
   * legacy directories uses the same age.
   */
  public function aggregateGcThreshold(): int {
    $threshold = $this->settings->get('aggregate_gc_threshold', 86400 * 45);
    return is_numeric($threshold) ? (int) $threshold : 86400 * 45;
  }

  /**
   * Seconds one file transform may take.
   */
  public function transformTimeout(): float {
    return $this->seconds('asset_pipeline_transform_timeout', 10.0);
  }

  /**
   * Seconds one bundle run may take.
   */
  public function buildTimeout(): float {
    return $this->seconds('asset_pipeline_build_timeout', 120.0);
  }

  /**
   * The configured Node.js executable: a bare name or a path.
   */
  public function nodeExecutable(): string {
    $executable = $this->settings->get('asset_pipeline_node', 'node');
    return \is_string($executable) && $executable !== '' ? $executable : 'node';
  }

  /**
   * The emitting compiler options of the tsconfig chain of a directory.
   *
   * @param string $directory
   *   An absolute directory.
   *
   * @return array<string, mixed>
   *   The options, with jsxImportSource always set.
   */
  public function compilerOptions(string $directory): array {
    $options = array_intersect_key($this->tsconfigReader->compilerOptions($directory), array_flip(self::COMPILER_OPTIONS));
    $options['jsxImportSource'] = $this->jsxImportSource($options);
    return $options;
  }

  /**
   * The automatic JSX runtime's import source of compiler options.
   *
   * @param array<string, mixed> $compiler_options
   *   The result of compilerOptions().
   */
  public function jsxImportSource(array $compiler_options): string {
    // Same runtime as Canvas code components: "react/jsx-runtime" is mapped
    // to Preact by Canvas' import map, so islands and code components share
    // one Preact instance.
    $source = $compiler_options['jsxImportSource'] ?? NULL;
    return \is_string($source) && $source !== '' ? $source : 'react';
  }

  /**
   * The compiler options as the tsconfig JSON string the transpilers read.
   *
   * @param array<string, mixed> $compiler_options
   *   The result of compilerOptions().
   */
  public function tsconfigRaw(array $compiler_options): string {
    return (string) json_encode(['compilerOptions' => $compiler_options], JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES);
  }

  /**
   * The transform options for one file, as the site would compile it.
   *
   * @param string $real
   *   The absolute path of the source.
   * @param bool $minify
   *   Whether to minify.
   */
  public function transformOptions(string $real, bool $minify): TransformOptions {
    $extension = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    $compiler_options = $this->compilerOptions(\dirname($real));
    return new TransformOptions(
      loader: match ($extension) {
        'mts' => 'ts',
        'mjs' => 'js',
        default => $extension,
      },
      target: $this->target(),
      format: Format::Esm,
      minify: $minify,
      sourcemap: !$minify,
      sourcefile: $this->relativeToRoot($real),
      jsxImportSource: $this->jsxImportSource($compiler_options),
      tsconfigRaw: $this->tsconfigRaw($compiler_options),
    );
  }

  /**
   * A path relative to the Drupal root, or the base name outside of it.
   *
   * @param string $real
   *   An absolute path.
   */
  public function relativeToRoot(string $real): string {
    return str_starts_with($real, $this->appRoot . '/') ? substr($real, \strlen($this->appRoot) + 1) : basename($real);
  }

  /**
   * Reads a positive number of seconds from settings.php.
   */
  private function seconds(string $name, float $default): float {
    $value = $this->settings->get($name, $default);
    return is_numeric($value) && (float) $value > 0 ? (float) $value : $default;
  }

}

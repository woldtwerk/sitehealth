<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline_frankenphp\Esbuild;

use Drupal\asset_pipeline\Esbuild\EsbuildException;
use Drupal\asset_pipeline\Esbuild\EsbuildInterface;
use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\TransformOptions;
use Drupal\Core\Site\Settings;

/**
 * Transforms with esbuild's Go API inside FrankenPHP: no process, no binary.
 *
 * Decorates asset_pipeline.esbuild. Active only when PHP runs inside a
 * FrankenPHP built with the extension in frankenphp/ (`ddev frankenphp-build`)
 * and $settings['asset_pipeline_esbuild_extension'] is not FALSE; otherwise,
 * and always for bundling, it hands over to the decorated binary. The check
 * runs per call, not at container build time: drush (plain PHP CLI) and the
 * FrankenPHP web server share one container.
 *
 * The PHP function keeps its name sdc_islands_esbuild_transform(): renaming
 * it needs a FrankenPHP rebuild.
 */
final class InProcessEsbuild implements EsbuildInterface {

  public function __construct(
    private readonly EsbuildInterface $inner,
    private readonly Settings $settings,
  ) {}

  /**
   * Whether this PHP process has the extension (FrankenPHP built with it).
   */
  public function isLoaded(): bool {
    return \function_exists('sdc_islands_esbuild_transform');
  }

  /**
   * Whether settings.php allows the extension.
   */
  public function isEnabled(): bool {
    return $this->settings->get('asset_pipeline_esbuild_extension', TRUE) !== FALSE;
  }

  /**
   * Whether the extension is loaded and enabled.
   */
  public function isActive(): bool {
    return $this->isLoaded() && $this->isEnabled();
  }

  /**
   * {@inheritdoc}
   */
  public function mode(): string {
    return $this->isActive() ? 'in-process' : $this->inner->mode();
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return $this->isActive() || $this->inner->isAvailable();
  }

  /**
   * {@inheritdoc}
   *
   * The binary's: it bundles, and both produce identical transforms for the
   * same esbuild version (see frankenphp/compare.php).
   */
  public function fingerprint(): string {
    return $this->inner->fingerprint();
  }

  /**
   * {@inheritdoc}
   */
  public function build(BuildRequest $request, string $metafile): array {
    return $this->inner->build($request, $metafile);
  }

  /**
   * {@inheritdoc}
   */
  public function transform(string $source, TransformOptions $options): string {
    if (!$this->isActive()) {
      return $this->inner->transform($source, $options);
    }
    $result = json_decode(sdc_islands_esbuild_transform($source, (string) json_encode($options->toArray())), TRUE);
    if (!\is_array($result)) {
      throw new EsbuildException('sdc_islands_esbuild_transform() returned invalid JSON.');
    }
    $errors = $result['errors'] ?? [];
    if (\is_array($errors) && $errors !== []) {
      throw new EsbuildException(implode("\n", array_map(self::message(...), $errors)));
    }
    $code = $result['code'] ?? '';
    return \is_string($code) ? $code : '';
  }

  /**
   * Formats one error, as "file:line:col: text" when it has a location.
   */
  private static function message(mixed $error): string {
    if (!\is_array($error) || !isset($error['text']) || !\is_string($error['text'])) {
      return 'sdc_islands_esbuild_transform() returned an invalid error.';
    }
    if (!isset($error['file']) || !\is_string($error['file'])) {
      return $error['text'];
    }
    // The extension omits zero values (e.g. column 0).
    $line = $error['line'] ?? 0;
    $column = $error['column'] ?? 0;
    return \sprintf('%s:%d:%d: %s', $error['file'], \is_int($line) ? $line : 0, \is_int($column) ? $column : 0, $error['text']);
  }

}

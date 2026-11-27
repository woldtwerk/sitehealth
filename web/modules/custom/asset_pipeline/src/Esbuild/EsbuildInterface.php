<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Esbuild;

use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\TransformOptions;

/**
 * Esbuild: the service asset_pipeline.esbuild.
 *
 * The base implementation is the binary; other modules may decorate it, e.g.
 * to transform without a process. Bundling always needs the binary.
 */
interface EsbuildInterface {

  /**
   * Transforms one source (no bundling).
   *
   * @param string $source
   *   The source code.
   * @param \Drupal\asset_pipeline\Transpiler\TransformOptions $options
   *   The transform options.
   *
   * @return string
   *   The transformed code.
   *
   * @throws \Drupal\asset_pipeline\Esbuild\EsbuildException
   *   When esbuild reports errors or cannot run; the message has the reason.
   */
  public function transform(string $source, TransformOptions $options): string;

  /**
   * Bundles entries and returns esbuild's metafile.
   *
   * @param \Drupal\asset_pipeline\Transpiler\BuildRequest $request
   *   The entries and options.
   * @param string $metafile
   *   The absolute path esbuild writes the metafile to.
   *
   * @return array<mixed>
   *   The decoded metafile.
   *
   * @throws \Drupal\asset_pipeline\Esbuild\EsbuildException
   *   When the build fails.
   */
  public function build(BuildRequest $request, string $metafile): array;

  /**
   * A short machine name of how transforms run, for reports.
   *
   * The binary returns 'binary'; a decorator returns its own name. Callers
   * show it, they do not branch on it.
   */
  public function mode(): string;

  /**
   * Whether esbuild can run here at all.
   */
  public function isAvailable(): bool;

  /**
   * A short hash of the esbuild that bundles: path and modification time.
   */
  public function fingerprint(): string;

}

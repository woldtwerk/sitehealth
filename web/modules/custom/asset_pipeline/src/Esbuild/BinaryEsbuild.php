<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Esbuild;

use Drupal\asset_pipeline\Process\StdioProcess;
use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\Format;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\asset_pipeline\Transpiler\TransformOptions;
use Drupal\Core\Site\Settings;
use Symfony\Component\Process\Process;

/**
 * The esbuild binary: a static Go executable, no Node.js needed at runtime.
 *
 * The binary comes from this module's node_modules (pnpm install), or from
 * $settings['asset_pipeline_esbuild'] in settings.php.
 */
final class BinaryEsbuild implements EsbuildInterface {

  public function __construct(
    private readonly string $appRoot,
    private readonly Settings $settings,
    private readonly OptionsFactory $optionsFactory,
  ) {}

  /**
   * The path of the binary.
   */
  public function path(): string {
    $path = $this->settings->get('asset_pipeline_esbuild');
    return \is_string($path) && $path !== '' ? $path : \dirname(__DIR__, 2) . '/node_modules/esbuild/bin/esbuild';
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    $path = $this->path();
    return is_file($path) && is_executable($path);
  }

  /**
   * {@inheritdoc}
   */
  public function mode(): string {
    return 'binary';
  }

  /**
   * {@inheritdoc}
   *
   * A stat, no process: pnpm replaces the binary on an upgrade, which changes
   * its modification time.
   */
  public function fingerprint(): string {
    $path = $this->path();
    $mtime = is_file($path) ? (string) filemtime($path) : 'missing';
    return substr(hash('xxh64', $path . "\0" . $mtime), 0, 8);
  }

  /**
   * {@inheritdoc}
   */
  public function transform(string $source, TransformOptions $options): string {
    $args = [
      $this->path(),
      '--loader=' . $options->loader,
      '--target=' . $options->target,
      '--charset=utf8',
      '--log-level=error',
      '--tsconfig-raw=' . $options->tsconfigRaw,
    ];
    // Without --format, esbuild keeps the input's format (no conversion).
    if ($options->format === Format::Esm) {
      $args[] = '--format=esm';
    }
    if ($options->jsxImportSource !== NULL) {
      $args[] = '--jsx=automatic';
      $args[] = '--jsx-import-source=' . $options->jsxImportSource;
    }
    if ($options->sourcefile !== '') {
      $args[] = '--sourcefile=' . $options->sourcefile;
    }
    if ($options->minify) {
      $args[] = '--minify';
    }
    if ($options->sourcemap) {
      $args[] = '--sourcemap=inline';
    }
    return $this->run($args, $source, $this->optionsFactory->transformTimeout());
  }

  /**
   * {@inheritdoc}
   */
  public function build(BuildRequest $request, string $metafile): array {
    $args = [
      $this->path(),
      ...$request->entries,
      '--bundle',
      '--splitting',
      '--format=esm',
      // Bare specifiers resolve through the page's import map, in the browser
      // and in the SSR runtime alike; only relative imports are bundled.
      '--packages=external',
      '--outdir=' . $request->outputDirectory,
      '--outbase=.',
      '--entry-names=[name]-[hash]',
      '--chunk-names=[name]-[hash]',
      '--metafile=' . $metafile,
      '--target=' . $request->target,
      '--charset=utf8',
      '--log-level=error',
      '--jsx=automatic',
      '--jsx-import-source=' . $request->jsxImportSource,
      '--tsconfig-raw=' . $request->tsconfigRaw,
      $request->minify ? '--minify' : '--sourcemap=inline',
    ];
    $this->run($args, '', $request->timeout, $request->rootDirectory);
    $data = json_decode((string) file_get_contents($metafile), TRUE);
    if (!\is_array($data)) {
      throw new EsbuildException('esbuild wrote no readable metafile.');
    }
    return $data;
  }

  /**
   * Runs the binary with a minimal environment.
   *
   * @param list<string> $args
   *   The argv array.
   * @param string $input
   *   Standard input.
   * @param float $timeout
   *   Seconds until the process is killed.
   * @param string|null $cwd
   *   The working directory; the Drupal root by default.
   */
  private function run(array $args, string $input, float $timeout, ?string $cwd = NULL): string {
    if (!$this->isAvailable()) {
      throw new EsbuildException(\sprintf(
        'The esbuild binary "%s" is missing or not executable; run pnpm install or set $settings[\'asset_pipeline_esbuild\'].',
        $this->path()
      ));
    }
    $process = new Process($args, $cwd ?? $this->appRoot, StdioProcess::minimalEnvironment(), $input, $timeout);
    try {
      $process->run();
    }
    catch (\RuntimeException $e) {
      // Timeout or a start-up failure of Symfony Process.
      throw new EsbuildException($e->getMessage(), 0, $e);
    }
    if (!$process->isSuccessful()) {
      throw new EsbuildException(trim($process->getErrorOutput()) ?: 'esbuild exited with ' . $process->getExitCode());
    }
    return $process->getOutput();
  }

}

<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Plugin\Transpiler;

use Drupal\asset_pipeline\Attribute\Transpiler;
use Drupal\asset_pipeline\Esbuild\EsbuildInterface;
use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\BuildResult;
use Drupal\asset_pipeline\Transpiler\TransformOptions;
use Drupal\asset_pipeline\Transpiler\TranspilerBase;
use Drupal\asset_pipeline\Transpiler\TranspilerException;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Bundles with esbuild, the default transpiler.
 *
 * Bundling runs the esbuild binary. Single-file transforms run through the
 * asset_pipeline.esbuild service, which another module may decorate.
 */
#[Transpiler(
  id: 'esbuild',
  label: new TranslatableMarkup('esbuild'),
  description: new TranslatableMarkup('A static Go binary: bundles all entries in one run, typically well below a second.'),
)]
final class EsbuildTranspiler extends TranspilerBase {

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\asset_pipeline\Esbuild\EsbuildInterface $esbuild
   *   The esbuild service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly EsbuildInterface $esbuild,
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
    $esbuild = $container->get('asset_pipeline.esbuild');
    \assert($esbuild instanceof EsbuildInterface);
    return new static($configuration, $plugin_id, $plugin_definition, $esbuild);
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return $this->esbuild->isAvailable();
  }

  /**
   * {@inheritdoc}
   */
  public function fingerprint(): string {
    return $this->esbuild->fingerprint();
  }

  /**
   * {@inheritdoc}
   */
  public function getRequirements(): array {
    $available = $this->esbuild->isAvailable();
    $description = $available
      ? ''
      : $this->t(
        "The esbuild binary is missing: run <code>pnpm install</code> or set <code>\$settings['asset_pipeline_esbuild']</code>."
      );
    return [
      'asset_pipeline_transpiler_esbuild' => [
        'title' => $this->t('Asset pipeline: esbuild'),
        'value' => $available ? $this->t('Available') : $this->t('Missing'),
        'description' => $description,
        'severity' => $available ? RequirementSeverity::Info : RequirementSeverity::Error,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function transform(string $source, TransformOptions $options): string {
    try {
      return $this->esbuild->transform($source, $options);
    }
    catch (\RuntimeException $e) {
      throw new TranspilerException($e->getMessage(), 0, $e);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function build(BuildRequest $request): BuildResult {
    $metafile = $request->outputDirectory . '/.metafile.json';
    try {
      $data = $this->esbuild->build($request, $metafile);
    }
    catch (\RuntimeException $e) {
      throw new TranspilerException($e->getMessage(), 0, $e);
    }
    finally {
      if (is_file($metafile)) {
        unlink($metafile);
      }
    }
    return BuildResult::fromMetafile($data, $request->rootDirectory, $request);
  }

}

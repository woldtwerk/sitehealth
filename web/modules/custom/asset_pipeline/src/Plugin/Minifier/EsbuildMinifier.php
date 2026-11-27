<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Plugin\Minifier;

use Drupal\asset_pipeline\Attribute\Minifier;
use Drupal\asset_pipeline\Esbuild\EsbuildInterface;
use Drupal\asset_pipeline\Minifier\MinifierBase;
use Drupal\asset_pipeline\Minifier\MinifierException;
use Drupal\asset_pipeline\Transpiler\Format;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\asset_pipeline\Transpiler\TransformOptions;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Minifies CSS and classic scripts with esbuild (asset_pipeline.esbuild).
 */
#[Minifier(
  id: 'esbuild',
  label: new TranslatableMarkup('esbuild'),
  asset_types: ['css', 'js'],
  description: new TranslatableMarkup('Minifies with esbuild: the binary, unless a module replaces how esbuild runs.'),
)]
final class EsbuildMinifier extends MinifierBase {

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
   * @param \Drupal\asset_pipeline\Transpiler\OptionsFactory $optionsFactory
   *   Provides the ES target.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected readonly EsbuildInterface $esbuild,
    protected readonly OptionsFactory $optionsFactory,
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
    $options_factory = $container->get('asset_pipeline.options_factory');
    \assert($esbuild instanceof EsbuildInterface && $options_factory instanceof OptionsFactory);
    return new static($configuration, $plugin_id, $plugin_definition, $esbuild, $options_factory);
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return $this->esbuild->isAvailable();
  }

  /**
   * {@inheritdoc}
   *
   * The ES target changes JavaScript output (syntax lowering).
   */
  public function fingerprint(): string {
    return substr(hash('xxh64', $this->optionsFactory->target()), 0, 8);
  }

  /**
   * {@inheritdoc}
   */
  public function getRequirements(): array {
    if ($this->esbuild->isAvailable()) {
      return [];
    }
    return [
      'asset_pipeline_minifier_esbuild' => [
        'title' => $this->t('Asset pipeline: esbuild minifier'),
        'value' => $this->t('Not available'),
        'description' => $this->t('The esbuild binary is missing; Drupal core minifies instead. Run pnpm install.'),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

  /**
   * The esbuild options for minifying one file.
   *
   * Public so measurement scripts use exactly these options.
   *
   * @param string $type
   *   The asset type: 'css' or 'js'.
   * @param string $path
   *   The file path, used in messages.
   */
  public function transformOptions(string $type, string $path): TransformOptions {
    // An ES target does not lower CSS (only browser targets do), so CSS
    // output is the same for every target.
    return new TransformOptions(
      loader: $type === 'css' ? 'css' : 'js',
      target: $this->optionsFactory->target(),
      // Keep classic scripts classic (no import/export conversion).
      format: Format::Preserve,
      minify: TRUE,
      sourcemap: FALSE,
      sourcefile: $path,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function minify(string $data, string $type, string $path): string {
    // Legal comments (/*! */, @license) stay inline by esbuild's default.
    try {
      return $this->esbuild->transform($data, $this->transformOptions($type, $path));
    }
    catch (\RuntimeException $e) {
      // EsbuildException, or a timeout of the binary.
      throw new MinifierException($e->getMessage(), 0, $e);
    }
  }

}

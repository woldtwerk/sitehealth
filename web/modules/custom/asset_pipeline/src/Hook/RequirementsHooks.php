<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Hook;

use Drupal\asset_pipeline\Build\Builder;
use Drupal\asset_pipeline\CssPreprocessor\CssPreprocessorPluginManager;
use Drupal\asset_pipeline\Manifest\ManifestStorage;
use Drupal\asset_pipeline\Minifier\MinifierPluginManager;
use Drupal\asset_pipeline\SourceCompiler\SourceCompilerPluginManager;
use Drupal\asset_pipeline\Transpiler\OptionsFactory;
use Drupal\asset_pipeline\Transpiler\TranspilerInterface;
use Drupal\asset_pipeline\Transpiler\TranspilerPluginManager;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Status report: transpiler, compilers, minifiers, preprocessors, the build.
 *
 * Plugin-specific lines come from the plugins' getRequirements().
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly TranspilerPluginManager $transpilers,
    private readonly ManifestStorage $manifestStorage,
    private readonly Builder $builder,
    private readonly OptionsFactory $optionsFactory,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly MinifierPluginManager $minifiers,
    private readonly CssPreprocessorPluginManager $cssPreprocessors,
    private readonly SourceCompilerPluginManager $sourceCompilers,
  ) {}

  /**
   * Reports the active transpiler's requirements and the build.
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $configured = $this->transpilers->getConfiguredPluginId();
    $transpiler = $this->transpilers->getActiveTranspiler();
    $fallback = $configured !== $transpiler->getPluginId();
    $requirements = [
      'asset_pipeline_transpiler' => [
        'title' => $this->t('Asset pipeline: transpiler'),
        'value' => $transpiler->label(),
        'description' => $fallback
          ? $this->t('The configured transpiler "@configured" is missing or not available, so @used builds instead.', [
            '@configured' => $configured,
            '@used' => $transpiler->getPluginId(),
          ])
          : $this->t('Configured on <a href=":url">the asset pipeline settings page</a>.', [
            ':url' => Url::fromRoute('asset_pipeline.settings')->toString(),
          ]),
        'severity' => $fallback ? RequirementSeverity::Warning : RequirementSeverity::Info,
      ],
      'asset_pipeline_build' => $this->buildRequirement($transpiler),
    ];
    $requirements += $transpiler->getRequirements();
    foreach ($this->sourceCompilers->getCompilers() as $compiler) {
      $requirements += $compiler->getRequirements();
    }
    foreach (MinifierPluginManager::ASSET_TYPES as $type) {
      $configured = $this->minifiers->getConfiguredPluginId($type);
      $minifier = $this->minifiers->createMinifier($this->minifiers->getActivePluginId($type));
      $fallback = $configured !== $minifier->getPluginId();
      $description = $fallback
        ? $this->t(
          'The configured minifier "@configured" is missing or not available, so Drupal core minifies instead.',
          ['@configured' => $configured]
        )
        : $this->t('Configured on <a href=":url">the performance page</a>.', [
          ':url' => Url::fromRoute('system.performance_settings')->toString(),
        ]);
      $requirements['asset_pipeline_minifier_' . $type] = [
        'title' => $type === 'css' ? $this->t('Asset pipeline: CSS minifier') : $this->t('Asset pipeline: JavaScript minifier'),
        'value' => $minifier->label(),
        'description' => $description,
        'severity' => $fallback ? RequirementSeverity::Warning : RequirementSeverity::Info,
      ];
      $requirements += $minifier->getRequirements();
    }
    foreach ($this->cssPreprocessors->getPreprocessors() as $preprocessor) {
      $requirements += $preprocessor->getRequirements();
    }
    return $requirements;
  }

  /**
   * The status of the current build.
   *
   * @param \Drupal\asset_pipeline\Transpiler\TranspilerInterface $transpiler
   *   The active transpiler.
   *
   * @return array<string, mixed>
   *   The requirement.
   */
  private function buildRequirement(TranspilerInterface $transpiler): array {
    $requirement = ['title' => $this->t('Asset pipeline: build')];
    $failure = $this->builder->lastFailure();
    $manifest = $this->manifestStorage->load();
    $dev = $this->optionsFactory->devMode() ? ' ' . $this->t('Dev mode is on: sources are rebuilt when they change.') : '';
    if ($failure !== NULL) {
      return $requirement + [
        'value' => $this->t('The last build failed'),
        'description' => $this->t('@message Run "drush asset-pipeline:build" to see the full output.', ['@message' => $failure]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    if ($manifest === NULL) {
      return $requirement + [
        'value' => $this->t('No build'),
        'description' => $this->t('Run "drush asset-pipeline:build" during deployment. Until then the first request that needs a compiled module builds once.'),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    $outdated = $manifest->options !== $this->builder->optionsFingerprint($transpiler);
    $failed = array_keys(array_filter($manifest->stylesheets, static fn(string $file): bool => $file === ''));
    if ($failed !== []) {
      return $requirement + [
        'value' => $this->t('Build @id: @count stylesheets failed to compile', [
          '@id' => $manifest->buildId,
          '@count' => \count($failed),
        ]),
        'description' => $this->t(
          '@sources are left out of pages. Check the log and run "drush asset-pipeline:build".',
          ['@sources' => implode(', ', $failed)]
        ),
        'severity' => RequirementSeverity::Error,
      ];
    }
    return $requirement + [
      'value' => $this->t('Build @id (@count entries, @stylesheets stylesheets, @transpiler, @date)', [
        '@id' => $manifest->buildId,
        '@count' => \count($manifest->entries),
        '@stylesheets' => \count($manifest->stylesheets),
        '@transpiler' => $manifest->transpiler,
        '@date' => $this->dateFormatter->format($manifest->created, 'short'),
      ]),
      'description' => ($outdated
        ? $this->t('The transpiler or the build options changed since this build; run "drush asset-pipeline:build".')
        : $this->t('Directories: @js and @css.', [
          '@js' => ManifestStorage::JS_DIRECTORY,
          '@css' => ManifestStorage::CSS_DIRECTORY,
        ])) . $dev,
      'severity' => $outdated ? RequirementSeverity::Warning : RequirementSeverity::Info,
    ];
  }

}

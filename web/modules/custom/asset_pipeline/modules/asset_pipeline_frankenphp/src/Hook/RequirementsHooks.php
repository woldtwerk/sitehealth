<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline_frankenphp\Hook;

use Drupal\asset_pipeline_frankenphp\Esbuild\InProcessEsbuild;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Status report: whether esbuild transforms run in-process.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly InProcessEsbuild $esbuild,
  ) {}

  /**
   * Reports whether the extension is loaded and enabled.
   *
   * Always informational: without the extension the binary transforms, and
   * drush (plain PHP CLI) never has it.
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $description = match (TRUE) {
      $this->esbuild->isActive() => '',
      !$this->esbuild->isLoaded() => $this->t(
        'Build FrankenPHP with the Go extension for in-process transforms: ddev frankenphp-build'
      ),
      default => $this->t("The extension is loaded, but \$settings['asset_pipeline_esbuild_extension'] turns it off."),
    };
    return [
      'asset_pipeline_frankenphp' => [
        'title' => $this->t('Asset pipeline: esbuild transforms'),
        'value' => $this->esbuild->isActive() ? $this->t('In-process (FrankenPHP extension)') : $this->t('esbuild binary'),
        'description' => $description,
        'severity' => RequirementSeverity::Info,
      ],
    ];
  }

}

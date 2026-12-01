<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\sdc_islands\IslandRenderer\IslandRendererPluginManager;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimePluginManager;
use Drupal\sdc_islands\SsrTransport\SsrTransportPluginManager;

/**
 * Status report: island renderers and server rendering.
 *
 * Plugin-specific lines (the sidecar's health, an executable) come from the
 * active plugins' getRequirements(). The transpiler, the minifiers and the
 * build are asset_pipeline's.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly SsrTransportPluginManager $transports,
    private readonly SsrRuntimePluginManager $runtimes,
    private readonly IslandRendererPluginManager $renderers,
  ) {}

  /**
   * Reports the renderers, the SSR selection and the plugins' requirements.
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $transport = $this->transports->getActiveTransport();
    $runtime = $this->runtimes->getActiveRuntime();
    $requirements = [
      'sdc_islands_renderers' => $this->renderers(),
      'sdc_islands_ssr_transport' => $this->selection(
        $this->t('SSR transport'),
        $this->transports->getConfiguredPluginId(),
        $transport->getPluginId(),
        $transport->label()
      ),
      'sdc_islands_ssr_runtime' => $this->selection(
        $this->t('SSR runtime'),
        $this->runtimes->getConfiguredPluginId(),
        $runtime->getPluginId(),
        $runtime->label()
      ),
    ];
    return $requirements + $transport->getRequirements($runtime) + $runtime->getRequirements();
  }

  /**
   * The installed island renderers; a warning when there is none.
   *
   * Without a renderer, island() renders only a component's fallback slot,
   * so a site without any renders no island at all.
   *
   * @return array<string, mixed>
   *   The requirement.
   */
  private function renderers(): array {
    $labels = [];
    foreach ($this->renderers->getDefinitions() as $definition) {
      $label = \is_array($definition) ? ($definition['label'] ?? NULL) : NULL;
      if ($label instanceof \Stringable || \is_string($label)) {
        $labels[] = (string) $label;
      }
    }
    if ($labels === []) {
      return [
        'title' => $this->t('Island renderers'),
        'value' => $this->t('None'),
        'description' => $this->t('No island renderer installed: enable sdc_islands_preact or sdc_islands_lit. Components that call island() render only their fallback slot.'),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    return [
      'title' => $this->t('Island renderers'),
      'value' => implode(', ', $labels),
      'severity' => RequirementSeverity::Info,
    ];
  }

  /**
   * One selection line: the active plugin, a warning when it fell back.
   *
   * @param \Stringable $title
   *   The requirement title.
   * @param string $configured
   *   The configured plugin ID.
   * @param string $active
   *   The plugin ID in use.
   * @param \Stringable|string $label
   *   The label of the plugin in use.
   *
   * @return array<string, mixed>
   *   The requirement.
   */
  private function selection(\Stringable $title, string $configured, string $active, \Stringable|string $label): array {
    $fallback = $configured !== $active;
    return [
      'title' => $title,
      'value' => $label,
      'description' => $fallback
        ? $this->t('The configured plugin "@configured" is missing or not available, so @used is used instead.', [
          '@configured' => $configured,
          '@used' => $active,
        ])
        : $this->t('Configured on <a href=":url">the server rendering settings page</a>.', [
          ':url' => Url::fromRoute('sdc_islands.ssr_settings')->toString(),
        ]),
      'severity' => $fallback ? RequirementSeverity::Warning : RequirementSeverity::Info,
    ];
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\SsrTransport;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface;

/**
 * An SsrTransport plugin: how a payload reaches the runtime and back.
 *
 * The site uses the plugin named by sdc_islands.ssr:transport, see
 * SsrTransportPluginManager::getActivePluginId(). Payload and result are the
 * same for every transport, so callers and the payload cache never need to
 * know which one is configured.
 */
interface SsrTransportInterface extends PluginInspectionInterface, ConfigurableInterface, PluginFormInterface {

  /**
   * The name shown in the UI.
   */
  public function label(): TranslatableMarkup|string;

  /**
   * Whether the transport can be used in this environment.
   *
   * Cheap: the manager asks on every render, so no network or process.
   */
  public function isAvailable(): bool;

  /**
   * Whether the configuration switches server rendering on for a runtime.
   *
   * Cheap, like isAvailable(). FALSE when the site deliberately renders
   * client-only (e.g. no sidecar endpoint); render() then returns NULL without
   * that being a failure.
   *
   * @param \Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface $runtime
   *   The runtime the transport would talk to.
   */
  public function isEnabled(SsrRuntimeInterface $runtime): bool;

  /**
   * Status report lines of this transport with the given runtime.
   *
   * May be expensive (a health check); only the status report and the
   * benchmark call it. A line with RequirementSeverity::Error means the
   * combination cannot render.
   *
   * @param \Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface $runtime
   *   The runtime the transport talks to.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements in the format of hook_runtime_requirements().
   */
  public function getRequirements(SsrRuntimeInterface $runtime): array;

  /**
   * Renders a component.
   *
   * @param array<string, mixed> $payload
   *   Keys: renderer (IslandRenderer plugin ID), ssr_module (root-relative
   *   path of the renderer's server module), module (root-relative URL of the
   *   component), export, tag, attributes, props, slots (name => HTML),
   *   importMap, fetchReplay (bool), responses (prefetched responses keyed by
   *   URL as the component requested them), and any keys the renderer's
   *   server module reads (e.g. canvas, the canvasData of sdc_islands_preact).
   * @param \Drupal\sdc_islands\SsrRuntime\SsrRuntimeInterface $runtime
   *   The runtime to render in.
   *
   * @return array{html: string, requests?: array<int, array{url: string, method: string, accept: string|null}>, fallback?: array<mixed>, head?: list<array{tag: string, attributes: array<string, string>, content: string}>}|array{error: string}|null
   *   A SsrResult::failure() when the runtime answered but the component could
   *   not render; NULL when SSR is unavailable (no answer,
   *   transient). "requests" lists the URLs the component asked for
   *   that are not in "responses" yet.
   *
   * @phpstan-impure
   */
  public function render(array $payload, SsrRuntimeInterface $runtime): ?array;

}

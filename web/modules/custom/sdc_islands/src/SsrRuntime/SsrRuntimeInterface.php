<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\SsrRuntime;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * An SsrRuntime plugin: the JS runtime that executes the server renderers.
 *
 * The site uses the plugin named by sdc_islands.ssr:runtime, see
 * SsrRuntimePluginManager::getActivePluginId(). A runtime says where its
 * sidecar listens and how to start it as a process; the transport decides
 * which of the two it uses. Everything that differs between runtimes (flags,
 * preloads, module resolution hooks) stays inside the plugin.
 */
interface SsrRuntimeInterface extends PluginInspectionInterface, ConfigurableInterface, PluginFormInterface {

  /**
   * The name shown in the UI.
   */
  public function label(): TranslatableMarkup|string;

  /**
   * Whether the runtime is configured to be used at all.
   *
   * Cheap and configuration-based: the manager asks on every render. It does
   * not look for the executable on the PHP side, because a sidecar may run in
   * another container; transports report what they miss in getRequirements().
   */
  public function isAvailable(): bool;

  /**
   * Status report lines of this runtime, keyed by requirement ID.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements in the format of hook_runtime_requirements().
   */
  public function getRequirements(): array;

  /**
   * A short hash of the settings that select this runtime's processes.
   */
  public function fingerprint(): string;

  /**
   * The executable, resolved through the PATH of the PHP process, or NULL.
   */
  public function executable(): ?string;

  /**
   * The argv that runs one of the module's SSR scripts in this runtime.
   *
   * @param string $script
   *   The absolute path of the script, e.g. a transport's entry script.
   *
   * @return list<string>
   *   The command, executable first; NULL entries never occur. The caller
   *   checks executable() first.
   */
  public function command(string $script): array;

  /**
   * The base URL of this runtime's sidecar, NULL when SSR is switched off.
   */
  public function sidecarEndpoint(): ?string;

}

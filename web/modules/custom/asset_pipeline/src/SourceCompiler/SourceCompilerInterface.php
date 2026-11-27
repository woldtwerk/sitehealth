<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\SourceCompiler;

use Drupal\asset_pipeline\Transpiler\BuildRequest;
use Drupal\asset_pipeline\Transpiler\BuildResult;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A SourceCompiler plugin: builds the entries of one framework.
 *
 * Builds a browser and a server output of every entry (the server output is
 * what SSR imports) and reports the CSS of each entry as its styles.
 */
interface SourceCompilerInterface extends PluginInspectionInterface {

  /**
   * The name shown in the UI.
   */
  public function label(): TranslatableMarkup|string;

  /**
   * Whether the compiler can run in this environment.
   */
  public function isAvailable(): bool;

  /**
   * Status report lines of this compiler, keyed by requirement ID.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements in the format of hook_runtime_requirements().
   */
  public function getRequirements(): array;

  /**
   * A short hash of everything besides the sources that changes the output.
   *
   * It must be cheap: dev mode compares it with the build on each request.
   * A process may run only when a cached value is missing.
   */
  public function fingerprint(): string;

  /**
   * Bundles all entries at once into BuildRequest::$outputDirectory.
   *
   * The browser output follows TranspilerInterface::build(); the server
   * output goes into the "server" subdirectory and is reported in
   * BuildResult::$serverEntries.
   *
   * @param \Drupal\asset_pipeline\Transpiler\BuildRequest $request
   *   The entries and options.
   *
   * @return \Drupal\asset_pipeline\Transpiler\BuildResult
   *   The browser and server outputs, the import graph and the styles.
   *
   * @throws \Drupal\asset_pipeline\Transpiler\TranspilerException
   *   When the build fails; the message contains the errors.
   */
  public function build(BuildRequest $request): BuildResult;

}

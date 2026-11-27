<?php

declare(strict_types=1);

namespace Drupal\asset_pipeline\Transpiler;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A Transpiler plugin: bundles TS/TSX/JSX entries into ES modules.
 *
 * The site uses the plugin named by asset_pipeline.settings:transpiler, see
 * TranspilerPluginManager::getActivePluginId(). A plugin keeps its own
 * settings in a config object of its providing module and contributes a
 * subform to the settings form, like an image toolkit.
 */
interface TranspilerInterface extends PluginInspectionInterface, ConfigurableInterface, PluginFormInterface {

  /**
   * The name shown in the UI.
   */
  public function label(): TranslatableMarkup|string;

  /**
   * Whether the transpiler can run in this environment.
   *
   * An instance method, unlike ImageToolkitInterface::isAvailable(): the
   * answer depends on configuration and settings.php (executable paths).
   */
  public function isAvailable(): bool;

  /**
   * Status report lines of this transpiler, keyed by requirement ID.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements in the format of hook_runtime_requirements().
   */
  public function getRequirements(): array;

  /**
   * A short hash of everything besides the sources that changes the output.
   *
   * It must be cheap (no process per call): dev mode compares it with the
   * build on each request. Executable path and modification time are fine;
   * a version that needs a process is not.
   */
  public function fingerprint(): string;

  /**
   * Transforms one source file, without bundling.
   *
   * For measurement and tooling (benchmarks, comparison scripts); pages
   * use the output of build().
   *
   * @param string $source
   *   The source code.
   * @param \Drupal\asset_pipeline\Transpiler\TransformOptions $options
   *   The transform options.
   *
   * @return string
   *   The transformed code.
   *
   * @throws \Drupal\asset_pipeline\Transpiler\TranspilerException
   *   When the transpiler reports errors; the message contains all of them.
   */
  public function transform(string $source, TransformOptions $options): string;

  /**
   * Bundles all entries at once into BuildRequest::$outputDirectory.
   *
   * Requirements for the output: ES modules with code splitting, so modules
   * shared by several entries exist once; every bare specifier (package
   * import) stays external and resolves through the page's import map;
   * content-hashed file names; every file is written flat to the root of
   * BuildRequest::$outputDirectory ("[name]-[hash].js", chunks too), their
   * source directory is not mirrored, as the files are published flat.
   *
   * @param \Drupal\asset_pipeline\Transpiler\BuildRequest $request
   *   The entries and options.
   *
   * @return \Drupal\asset_pipeline\Transpiler\BuildResult
   *   The entry outputs and the static import graph.
   *
   * @throws \Drupal\asset_pipeline\Transpiler\TranspilerException
   *   When the build fails; the message contains the errors.
   */
  public function build(BuildRequest $request): BuildResult;

}

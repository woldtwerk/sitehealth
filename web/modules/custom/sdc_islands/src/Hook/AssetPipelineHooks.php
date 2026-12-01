<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Hook;

use Drupal\asset_pipeline\Manifest\Manifest;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Theme\ComponentPluginManager;
use Drupal\sdc_islands\Component\ComponentSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Tells the asset pipeline which sources islands need compiled.
 *
 * And tells locale which Drupal.t() strings the compiled sources use.
 */
final class AssetPipelineHooks {

  /**
   * The script sources locale's parser reads: JavaScript, TypeScript, SFCs.
   */
  private const SCRIPT_PATTERN = '/\.(?:[cm]?[jt]sx?|vue|svelte)$/';

  public function __construct(
    private readonly ComponentSource $componentSource,
    private readonly ComponentPluginManager $componentManager,
    private readonly ModuleExtensionList $moduleExtensionList,
    private readonly ModuleHandlerInterface $moduleHandler,
    #[Autowire(param: 'app.root')]
    private readonly string $appRoot,
  ) {}

  /**
   * Adds component modules and the modules only the import map references.
   *
   * Library JavaScript is an entry already; import map entries are not.
   *
   * @param list<string> $entries
   *   The build entries.
   */
  #[Hook('asset_pipeline_entries_alter')]
  public function assetPipelineEntriesAlter(array &$entries): void {
    foreach ($this->componentManager->getDefinitions() as $definition) {
      $path = \is_array($definition) ? ($definition['path'] ?? NULL) : NULL;
      $machine_name = \is_array($definition) ? ($definition['machineName'] ?? NULL) : NULL;
      if (\is_string($path) && \is_string($machine_name)) {
        $source = $this->componentSource->findInDirectory($path, $machine_name);
        if ($source !== NULL) {
          $entries[] = $source['path'];
        }
      }
    }
    // Mapped as "@sdc-islands/directives" (ImportMapHooks).
    $entries[] = $this->moduleExtensionList->getPath('sdc_islands') . '/js/directives.ts';
  }

  /**
   * Registers the Drupal.t() strings of every built source with locale.
   *
   * Locale finds strings only in library JavaScript (hook_js_alter()); island
   * modules are loaded through the import map and never pass there. The same
   * parser (_locale_parse_js_file()) reads the sources here, so their strings
   * get "javascript" locations: they go into locale's translation file for
   * the browser and, by location, into the SSR payload (IslandTranslations).
   * It reads the sources, not the compiled output, so the location names stay
   * the same across builds. The regex matches Drupal.t('…') in .vue and
   * .svelte files as well as in JSX and TypeScript; packages in node_modules
   * are left out.
   *
   * @param \Drupal\asset_pipeline\Manifest\Manifest $manifest
   *   The new build.
   */
  #[Hook('asset_pipeline_build')]
  public function assetPipelineBuild(Manifest $manifest): void {
    if (!$this->moduleHandler->moduleExists('locale')) {
      return;
    }
    // The parser reads the path relative to the working directory and stores
    // it as the location name, which must be relative to the Drupal root.
    $cwd = getcwd();
    if ($cwd !== $this->appRoot) {
      chdir($this->appRoot);
    }
    try {
      foreach (array_keys($manifest->inputs) as $path) {
        $path = (string) $path;
        if (preg_match(self::SCRIPT_PATTERN, $path)
          && !str_starts_with($path, '../')
          && !str_contains('/' . $path, '/node_modules/')
          && is_file($path)
        ) {
          _locale_parse_js_file($path);
        }
      }
    }
    finally {
      if (\is_string($cwd) && $cwd !== $this->appRoot) {
        chdir($cwd);
      }
    }
    // Rebuild the translation files with the strings found.
    _locale_invalidate_js();
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_virtual_template\Theme;

use Drupal\Component\Discovery\YamlDirectoryDiscovery;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Theme\Component\ComponentValidator;
use Drupal\Core\Theme\Component\SchemaCompatibilityChecker;
use Drupal\Core\Theme\ComponentNegotiator;
use Drupal\Core\Theme\ExtensionType;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\sdc_islands_virtual_template\Component\VirtualTwigTemplate;

/**
 * Gives JS-backed components a template name without a template file.
 *
 * Core's plugin manager reads the template name from the component directory
 * and falls back to basename(NULL) when NAME.twig is missing, which both
 * breaks rendering and raises a deprecation on every discovery. Components
 * whose source is a sibling .tsx/.ts file get a virtual NAME.twig name here;
 * the matching source is provided by VirtualComponentLoader.
 *
 * This trait is shared by two plugin manager subclasses: Canvas swaps the
 * class of plugin.manager.sdc for its own subclass (to resolve JSON schema
 * references), so a Canvas site needs a subclass of that class instead of a
 * subclass of core's.
 *
 * @see \Drupal\sdc_islands_virtual_template\Template\VirtualComponentLoader
 */
trait VirtualTemplateDefinitionTrait {

  /**
   * Constructs the plugin manager.
   *
   * The parameters mirror the parent constructor, so the service definition
   * stays comparable to core's; the virtual template source is added last.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   * @param \Drupal\Core\Extension\ThemeHandlerInterface $theme_handler
   *   The theme handler.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   Cache backend instance to use.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The configuration factory.
   * @param \Drupal\Core\Theme\ThemeManagerInterface $theme_manager
   *   The theme manager.
   * @param \Drupal\Core\Theme\ComponentNegotiator $component_negotiator
   *   The component negotiator.
   * @param \Drupal\Core\File\FileSystemInterface $file_system
   *   The file system service.
   * @param \Drupal\Core\Theme\Component\SchemaCompatibilityChecker $compatibility_checker
   *   The compatibility checker.
   * @param \Drupal\Core\Theme\Component\ComponentValidator $component_validator
   *   The component validator.
   * @param string $app_root
   *   The application root.
   * @param \Drupal\sdc_islands_virtual_template\Component\VirtualTwigTemplate $virtualTwigTemplate
   *   The virtual template source.
   */
  public function __construct(
    ModuleHandlerInterface $module_handler,
    ThemeHandlerInterface $theme_handler,
    CacheBackendInterface $cache_backend,
    ConfigFactoryInterface $config_factory,
    ThemeManagerInterface $theme_manager,
    ComponentNegotiator $component_negotiator,
    FileSystemInterface $file_system,
    SchemaCompatibilityChecker $compatibility_checker,
    ComponentValidator $component_validator,
    string $app_root,
    protected readonly VirtualTwigTemplate $virtualTwigTemplate,
  ) {
    parent::__construct(
      $module_handler,
      $theme_handler,
      $cache_backend,
      $config_factory,
      $theme_manager,
      $component_negotiator,
      $file_system,
      $compatibility_checker,
      $component_validator,
      $app_root,
    );
  }

  /**
   * {@inheritdoc}
   *
   * This mirrors ComponentPluginManager::alterDefinition() on purpose instead
   * of calling the parent and patching the result: the parent calls
   * basename(NULL) when NAME.twig is missing, which raises a PHP deprecation
   * on every discovery. The only difference is the template name of
   * components that have a virtual template.
   *
   * @param array<string, mixed> $definition
   *   The discovered component definition.
   *
   * @return array<string, mixed>
   *   The definition with the keys core's alterDefinition() adds.
   */
  protected function alterDefinition(array $definition): array {
    $provider = $definition['provider'];
    $metadata_path = $definition[YamlDirectoryDiscovery::FILE_KEY];
    $id = $definition['id'];
    // YamlDirectoryDiscovery and the plugin manager always set these.
    \assert(\is_string($provider) && \is_string($metadata_path) && \is_string($id));
    $definition['extension_type'] = $this->moduleHandler->moduleExists($provider)
      ? ExtensionType::Module
      : ExtensionType::Theme;
    $component_directory = $this->fileSystem->dirname($metadata_path);
    $definition['path'] = $component_directory;
    [, $machine_name] = explode(':', $id);
    $definition['machineName'] = $machine_name;
    $definition['library'] = $this->libraryFromDefinition($definition);
    // Discover the template.
    $template = sprintf('%s%s%s.twig', $component_directory, DIRECTORY_SEPARATOR, $machine_name);
    if (is_file($template)) {
      $definition['template'] = basename($template);
    }
    elseif ($this->virtualTwigTemplate->getSource($definition) !== NULL) {
      // A name that intentionally does not exist on disk: the Twig loader
      // synthesizes the source for it.
      $definition['template'] = $machine_name . '.twig';
    }
    else {
      // No renderer: behave like core (empty template, Component throws) but
      // without basename(NULL)'s deprecation.
      $definition['template'] = '';
    }
    $definition['documentation'] = 'No documentation found. Add a README.md in your component directory.';
    $documentation_path = sprintf('%s/README.md', $component_directory);
    if (file_exists($documentation_path)) {
      $definition['documentation'] = file_get_contents($documentation_path);
    }
    return $definition;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\sdc_islands_virtual_template\Template;

use Drupal\Component\Discovery\YamlDirectoryDiscovery;
use Drupal\Core\Plugin\Component;
use Drupal\Core\Render\Component\Exception\ComponentNotFoundException;
use Drupal\Core\Theme\ComponentPluginManager;
use Drupal\sdc_islands_virtual_template\Component\VirtualTwigTemplate;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Loads the synthesized Twig source of JS-backed components.
 *
 * Core's ComponentLoader reads NAME.twig from the component directory. This
 * decorator keeps that behaviour for real template files and returns the
 * source from VirtualTwigTemplate otherwise, so the plugin manager can point
 * at a virtual template name that has no file on disk.
 *
 * Everything that is not a component, and every component with a real
 * template, is delegated to the decorated loader unchanged.
 *
 * @see \Drupal\sdc_islands_virtual_template\Component\VirtualTwigTemplate
 * @see \Drupal\sdc_islands_virtual_template\Theme\VirtualTemplateComponentPluginManager
 */
final class VirtualComponentLoader implements LoaderInterface {

  public function __construct(
    private readonly LoaderInterface $inner,
    private readonly ComponentPluginManager $componentManager,
    private readonly VirtualTwigTemplate $virtualTwigTemplate,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getSourceContext(string $name): Source {
    $component = $this->findComponent($name);
    if ($component === NULL) {
      return $this->inner->getSourceContext($name);
    }
    $path = $component->getTemplatePath();
    if ($path === NULL || is_file($path)) {
      return $this->inner->getSourceContext($name);
    }
    $source = $this->virtualSource($component);
    if ($source === NULL) {
      return $this->inner->getSourceContext($name);
    }
    return new Source($source, $name, $path);
  }

  /**
   * {@inheritdoc}
   */
  public function exists(string $name): bool {
    return $this->inner->exists($name);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheKey(string $name): string {
    return $this->inner->getCacheKey($name);
  }

  /**
   * {@inheritdoc}
   */
  public function isFresh(string $name, int $time): bool {
    $component = $this->findComponent($name);
    if ($component === NULL) {
      return $this->inner->isFresh($name, $time);
    }
    $path = $component->getTemplatePath();
    if ($path !== NULL && is_file($path)) {
      return $this->inner->isFresh($name, $time);
    }
    if ($this->virtualSource($component) === NULL) {
      return $this->inner->isFresh($name, $time);
    }
    // The synthesized source never changes; only the metadata file can. Never
    // stat the template path, it does not exist.
    $metadata_path = $this->definition($component)[YamlDirectoryDiscovery::FILE_KEY] ?? NULL;
    if (!is_string($metadata_path) || !is_file($metadata_path)) {
      return $this->inner->isFresh($name, $time);
    }
    clearstatcache(TRUE, $metadata_path);
    return filemtime($metadata_path) < $time;
  }

  /**
   * Resolves the plugin definition to a component, if it is one.
   */
  private function findComponent(string $name): ?Component {
    try {
      return $this->componentManager->find($name);
    }
    catch (ComponentNotFoundException) {
      return NULL;
    }
  }

  /**
   * Returns the plugin definition as an array.
   *
   * @return array<string, mixed>
   *   The plugin definition, empty if the component uses a definition object.
   */
  private function definition(Component $component): array {
    /** @var array<string, mixed>|object $definition */
    $definition = $component->getPluginDefinition();
    return is_array($definition) ? $definition : [];
  }

  /**
   * Returns the virtual template source of a component, if it has one.
   */
  private function virtualSource(Component $component): ?string {
    return $this->virtualTwigTemplate->getSource($this->definition($component));
  }

}

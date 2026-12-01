<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Twig;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\Component;
use Drupal\Core\Render\Markup;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Theme\ComponentPluginManager;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\sdc_islands\Component\ClientDirective;
use Drupal\sdc_islands\Component\ComponentSource;
use Drupal\sdc_islands\IslandRenderer\IslandRendererPluginManager;
use Psr\Log\LoggerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Bridges SDC templates to JS-rendered components: {{ island() }}.
 *
 * The SDC stays a normal SDC (component.yml schema, slots, placeable in a
 * page builder); its NAME.twig only contains {{ island() }}. The function
 * finds the component, picks the IslandRenderer plugin of its source file,
 * splits the template context into props and slots, resolves the client
 * directive and lets the renderer build the render array. Modules and the
 * active theme alter that render array in hook_sdc_islands_island_alter();
 * sdc_islands_defer replaces it with a placeholder for server:defer.
 */
final class FrontendTwigExtension extends AbstractExtension {

  public function __construct(
    private readonly ComponentPluginManager $componentManager,
    private readonly ComponentSource $componentSource,
    private readonly IslandRendererPluginManager $renderers,
    private readonly ClientDirective $clientDirective,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ThemeManagerInterface $themeManager,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @return list<\Twig\TwigFunction>
   *   The functions.
   */
  public function getFunctions(): array {
    return [
      new TwigFunction('island', $this->island(...), ['needs_context' => TRUE]),
    ];
  }

  /**
   * Renders the component through the renderer of its source file.
   *
   * The directive comes from ClientDirective: the placement's client:*
   * attribute, else the component's default in component.yml, else NULL (HTML
   * only, Astro's default). It is resolved here, not read back from the
   * rendered attributes, because those cannot tell a placement's directive
   * from a renderer default.
   *
   * A component without a source file of any renderer (a NAME.twig with
   * island() whose script was removed) logs a warning and prints only its
   * fallback slot, if it has one.
   *
   * @param array<string, mixed> $context
   *   The SDC template's context.
   *
   * @return array<mixed>
   *   The render array.
   */
  public function island(array $context): array {
    $component = $this->component($context);
    [$props, $slots] = $this->inputs($component, $context);
    $source = $this->componentSource->find($component);
    if ($source === NULL) {
      $this->logger->warning(
        'Component "@component" calls island() but has no source file of any island renderer '
        . 'next to its component.yml; rendering its fallback slot only.',
        ['@component' => $component->getPluginId()]
      );
      $fallback = $slots['fallback'] ?? [];
      return \is_array($fallback) ? $fallback : ['#plain_text' => \is_scalar($fallback) ? (string) $fallback : ''];
    }

    $slots = self::canvasSlotMarkers($context, $slots);
    $attributes = $context['attributes'] ?? NULL;
    $attributes = $attributes instanceof Attribute ? $attributes : NULL;
    /** @var array<string, mixed> $definition */
    $definition = \is_array($component->getPluginDefinition()) ? $component->getPluginDefinition() : [];
    $directive = $this->clientDirective->resolve($definition, $attributes);
    $renderer = $this->renderers->createRenderer($source['renderer']);

    $build = $renderer->build($component, $source['path'], $props, $slots, $directive, new CacheableMetadata());
    $island_context = [
      'component' => $component,
      'renderer' => $renderer,
      'source' => $source['path'],
      'props' => $props,
      'slots' => $slots,
      'directive' => $directive,
      'attributes' => $attributes,
    ];
    $this->moduleHandler->alter('sdc_islands_island', $build, $island_context);
    $this->themeManager->alter('sdc_islands_island', $build, $island_context);
    return \is_array($build) ? $build : [];
  }

  /**
   * Finds the component the SDC template belongs to.
   *
   * @param array<string, mixed> $context
   *   The SDC template's context.
   *
   * @return \Drupal\Core\Plugin\Component
   *   The component.
   */
  private function component(array $context): Component {
    $attributes = $context['attributes'] ?? NULL;
    $id = $attributes instanceof Attribute ? (string) $attributes['data-component-id'] : '';
    if ($id === '') {
      throw new \LogicException('island() must be called from an SDC template.');
    }
    return $this->componentManager->find($id);
  }

  /**
   * Picks declared props and slots out of the template context.
   *
   * @param \Drupal\Core\Plugin\Component $component
   *   The component.
   * @param array<string, mixed> $context
   *   The SDC template's context.
   *
   * @return array{0: array<string, mixed>, 1: array<string, mixed>}
   *   The declared props and the declared slots, both keyed by name.
   */
  private function inputs(Component $component, array $context): array {
    $props = [];
    $properties = $component->metadata->schema['properties'] ?? [];
    foreach (\is_array($properties) ? array_keys($properties) : [] as $name) {
      if ($name !== 'attributes' && \array_key_exists($name, $context)) {
        $props[$name] = $context[$name];
      }
    }
    $slots = [];
    foreach (array_keys($component->metadata->slots) as $name) {
      $name = (string) $name;
      if (isset($context[$name]) && $context[$name] !== []) {
        $slots[$name] = $context[$name];
      }
    }
    return [$props, $slots];
  }

  /**
   * Wraps the slots in Canvas' slot markers while Canvas previews the island.
   *
   * Canvas' editor maps the preview DOM to the component tree by HTML
   * comments. For a Twig SDC, Canvas' CanvasPropVisitor wraps each printed
   * slot variable in canvas-slot-start/end comments; an island's template only
   * prints island(), so no slot variable is ever printed and the editor cannot
   * select components placed in the island's slots. The markers are added to
   * the slot content here instead, so they travel with the slot HTML into the
   * server render (<astro-slot>) and into the island's slot templates.
   *
   * Canvas passes canvas_is_preview, canvas_uuid and canvas_slot_ids only to
   * the preview; the live output is unchanged. In the preview every declared
   * slot is a render array (its children or Canvas' empty-slot placeholder).
   *
   * @param array<string, mixed> $context
   *   The SDC template's context.
   * @param array<string, mixed> $slots
   *   The declared, non-empty slots, keyed by name.
   *
   * @return array<string, mixed>
   *   The slots, wrapped in markers in Canvas' preview.
   *
   * @see \Drupal\canvas\Twig\CanvasWrapperNode
   */
  private static function canvasSlotMarkers(array $context, array $slots): array {
    $uuid = $context['canvas_uuid'] ?? NULL;
    $slot_ids = $context['canvas_slot_ids'] ?? NULL;
    if (empty($context['canvas_is_preview']) || !\is_string($uuid) || !\is_array($slot_ids)) {
      return $slots;
    }
    foreach ($slots as $name => $slot) {
      if (\is_array($slot) && \in_array($name, $slot_ids, TRUE)) {
        $slots[$name] = [
          '#prefix' => Markup::create(\sprintf('<!-- canvas-slot-start-%s/%s -->', $uuid, $name)),
          '#suffix' => Markup::create(\sprintf('<!-- canvas-slot-end-%s/%s -->', $uuid, $name)),
          'content' => $slot,
        ];
      }
    }
    return $slots;
  }

}

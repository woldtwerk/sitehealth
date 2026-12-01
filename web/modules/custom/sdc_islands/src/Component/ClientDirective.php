<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Component;

use Drupal\Core\Template\Attribute;
use Drupal\Core\Template\AttributeValueBase;
use Drupal\sdc_islands\ClientDirective\ClientDirectivePluginManager;
use Psr\Log\LoggerInterface;

/**
 * Decides which Astro client directive a JS-backed component renders with.
 *
 * The directives are plugins (MODULE.client_directives.yml); this class only
 * knows where a component asks for one.
 *
 * Three places can answer that question, in this order:
 *
 * 1. The placement, on the SDC element, using Astro's syntax:
 *    @code
 *    '#type' => 'component',
 *    '#attributes' => ['client:visible' => TRUE],
 *    @endcode
 *    Drupal's Attribute prints a TRUE value as the bare attribute name, so the
 *    component's attribute bag carries "client:visible", exactly as an .astro
 *    file would spell it.
 * 2. The component, in NAME.component.yml, for components that are always
 *    interactive:
 *    @code
 *    thirdPartySettings:
 *      sdc_islands:
 *        client: load
 *    @endcode
 * 3. Nobody: NULL.
 *
 * NULL means HTML only, which is Astro's own default for a component without a
 * directive: the component is server-rendered, the island is flattened to that
 * markup, and the page ships neither the island runtime nor an import map for
 * it (see \Drupal\sdc_islands\Ssr\IslandSsr).
 *
 * An unknown value is a typo in a template or in a component.yml, never a
 * reason to fail a page: it logs a warning and is ignored, so the next level of
 * the precedence applies and the site keeps rendering.
 *
 * Other Astro attributes on the same placement (server:defer, implemented in
 * sdc_islands_defer) are not client directives and have their own resolvers;
 * they borrow the attribute value semantics through ::isRequested().
 */
final class ClientDirective {

  /**
   * The prefix of the placement attribute, e.g. "client:" in "client:visible".
   */
  private const ATTRIBUTE_PREFIX = 'client:';

  public function __construct(
    private readonly LoggerInterface $logger,
    private readonly ClientDirectivePluginManager $directives,
  ) {}

  /**
   * Resolves the directive: placement, then component default, then NULL.
   *
   * @param array<string, mixed> $definition
   *   The component's plugin definition, as read from NAME.component.yml. It
   *   may be empty for an island that is not an SDC (a Canvas code component).
   * @param \Drupal\Core\Template\Attribute|null $attributes
   *   The attributes the component was placed with, i.e. the SDC template's
   *   attributes variable. NULL when there is no placement to read.
   *
   * @return string|null
   *   A ClientDirective plugin ID, or NULL for HTML only.
   */
  public function resolve(array $definition, ?Attribute $attributes): ?string {
    return $this->fromPlacement($attributes, $definition)
      ?? $this->fromDefinition($definition);
  }

  /**
   * Reads a client:* attribute from the placement.
   *
   * @param \Drupal\Core\Template\Attribute|null $attributes
   *   The placement attributes.
   * @param array<string, mixed> $definition
   *   The component definition, only for the warning's context.
   *
   * @return string|null
   *   The requested directive, or NULL when the placement does not say.
   */
  private function fromPlacement(?Attribute $attributes, array $definition): ?string {
    if ($attributes === NULL) {
      return NULL;
    }
    // In definition order: several directives on one placement are a
    // mistake, and picking one deterministically beats picking whichever the
    // attribute array happens to list first.
    foreach (array_keys($this->directives->getDefinitions()) as $value) {
      if (self::isRequested($attributes[self::ATTRIBUTE_PREFIX . $value] ?? NULL)) {
        return (string) $value;
      }
    }
    // A misspelled directive ("client:vissible") is reported instead of
    // silently rendering the component without JavaScript.
    $storage = $attributes->storage();
    foreach (\is_iterable($storage) ? $storage : [] as $name => $attribute) {
      if (is_string($name)
        && str_starts_with($name, self::ATTRIBUTE_PREFIX)
        && self::isRequested($attribute)) {
        $this->warn(substr($name, \strlen(self::ATTRIBUTE_PREFIX)), 'set on the placement', $definition);
      }
    }
    return NULL;
  }

  /**
   * Reads thirdPartySettings.sdc_islands.client from the component.
   *
   * @param array<string, mixed> $definition
   *   The component plugin definition.
   *
   * @return string|null
   *   The component's default directive, or NULL when it has none.
   */
  private function fromDefinition(array $definition): ?string {
    $settings = IslandSettings::fromDefinition($definition)['client'] ?? NULL;
    if ($settings === NULL) {
      return NULL;
    }
    if (is_string($settings) && $this->directives->hasDefinition($settings)) {
      return $settings;
    }
    $this->warn(
      is_scalar($settings) ? (string) $settings : get_debug_type($settings),
      'configured in thirdPartySettings.sdc_islands.client',
      $definition,
    );
    return NULL;
  }

  /**
   * Whether an attribute requests its directive.
   *
   * Drupal's Attribute stores a boolean value as AttributeBoolean: TRUE renders
   * the bare attribute name, which is Astro's syntax. FALSE and NULL mean the
   * attribute is absent, while an empty string or any other truthy value (a
   * template may repeat the name as the value) requests the directive too.
   *
   * Public and static because other Astro attributes are spelled on the same
   * attribute bag and mean the same thing (server:defer in sdc_islands_defer).
   *
   * @param mixed $attribute
   *   The Attribute's stored value or the NULL of a missing attribute.
   *
   * @return bool
   *   TRUE when the directive is requested.
   */
  public static function isRequested(mixed $attribute): bool {
    $value = $attribute instanceof AttributeValueBase ? $attribute->value() : $attribute;
    return $value === TRUE || $value === '' || (is_scalar($value) && (bool) $value);
  }

  /**
   * Logs an unsupported value without interrupting the render.
   *
   * @param string $value
   *   The unsupported value.
   * @param string $origin
   *   Where it was found, for the log message.
   * @param array<string, mixed> $definition
   *   The component definition, for its ID in the log message.
   */
  private function warn(string $value, string $origin, array $definition): void {
    $this->logger->warning(
      'Ignoring unknown Astro client directive "@value" @origin of component "@component"; '
      . 'supported are "@supported". The component follows the next level of the precedence instead.',
      [
        '@value' => $value,
        '@origin' => $origin,
        '@component' => \is_string($definition['id'] ?? NULL) ? $definition['id'] : 'unknown',
        '@supported' => implode('", "', array_keys($this->directives->getDefinitions())),
      ]
    );
  }

}

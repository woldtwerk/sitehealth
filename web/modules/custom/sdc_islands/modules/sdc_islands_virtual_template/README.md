# SDC islands: virtual templates

Opt-in: a JS-backed component may ship without `NAME.twig`. For a component
whose directory holds `NAME.<extension of an IslandRenderer>` (`NAME.tsx`,
`NAME.jsx`, or `NAME.ts` with `sdc_islands_lit`) but no `NAME.twig`, the
template is a synthesized `{{ island() }}`. A real `NAME.twig` always wins.

- **`Component\VirtualTwigTemplate`** decides the convention: the source is
  `{{ island() }}` when `ComponentSource` finds a renderer's source file and
  no template file exists.
- **The SDC plugin manager** gets a template name for such components.
  `SdcIslandsVirtualTemplateServiceProvider::alter()` sets the class of
  `plugin.manager.sdc` to `Theme\VirtualTemplateComponentPluginManager` (or
  `Theme\CanvasVirtualTemplateComponentPluginManager` when Canvas' class is
  set) and appends `VirtualTwigTemplate` to core's arguments; the rest of the
  service stays core's. Canvas sets its own class in its `alter()` too, in an
  order that depends on module order, so
  `DependencyInjection\Compiler\VirtualTemplatePluginManagerPass` replaces a
  bare Canvas class after all `alter()` calls.
- **`VirtualTemplateDefinitionTrait`** mirrors core's
  `ComponentPluginManager::alterDefinition()`: core calls `basename(NULL)`
  when `NAME.twig` is missing, which raises a deprecation on every discovery.
  Re-check it against core after core updates.
- **`Template\VirtualComponentLoader`** decorates core's component Twig loader
  and returns the synthesized source for those template names.

Depends on `sdc_islands`; no config.

## Without this module

`sdc_islands` runs with core's (or Canvas') unmodified SDC plugin manager and
expects every component to ship `NAME.twig` with `{{ island() }}`. A
component without one fails with core's own error when it renders; pages
that don't render it are unaffected.

## Setup

```sh
ddev drush pm:enable --yes sdc_islands_virtual_template
```

## Removal

Add a `NAME.twig` with `{{ island() }}` to every component that relies on a
synthesized template, then uninstall the module.

# Import map polyfill

Polyfills the import map API that Drupal core is adding in
[#3398525](https://www.drupal.org/project/drupal/issues/3398525), so extensions
can declare import maps the way core will read them. **Delete this module once
core ships the API.**

Mirrored from MR [!16912](https://git.drupalcode.org/project/drupal/-/merge_requests/16912),
pinned at head `79076028767efd4a1ef793233875d4e274bf7139` (2026-10-17). The MR
is not merged; re-check this module against it when it changes.

## Module map

No sub-modules. Related modules in this codebase:

| Module               | Purpose                                                              |
| -------------------- | -------------------------------------------------------------------- |
| `importmap_polyfill` | The import map API of core issue #3398525, until core ships it       |
| `asset_pipeline`     | Builds TS/TSX/JSX, vendors npm packages that import map entries name |
| `sdc_islands`        | Server-rendered SDC and Canvas islands; reads the map for SSR        |

No dependencies besides core, no configuration, no routes, no settings.php
keys.

## Declaring entries

An `importmap` key on any library in `*.libraries.yml`, with the sections of the
browser's import map JSON:

```yaml
my_library:
  version: "1.0"
  importmap:
    imports:
      my-lib: js/dist/my-lib.js
      my-lib/: js/dist/my-lib/
      fresh: { path: js/fresh.js, cache: false }
    scopes:
      js/v1/:
        my-lib: js/dist/my-lib-v1.js
    integrity:
      js/dist/my-lib.js: sha384-…
```

- Sources and scopes resolve like `js` sources: relative to the extension,
  `/absolute` to the Drupal root, `/libraries/…`, stream wrappers, or URLs.
- A library may declare only an `importmap`.
- Libraries that import an entry depend on the library that provides it.

## What the polyfill does (as in the MR)

- One `<script type="importmap">` per HTML page, first in the head, before any
  module script or `modulepreload`.
- The map contains the entries of **all** libraries of core, the enabled modules
  and the active theme chain, not only of attached ones: a page has one map, and
  scripts that arrive later (Ajax, BigPipe, htmx) resolve against it.
- `<link rel="modulepreload">` for the entries of the attached libraries and
  their dependencies.
- Conflicts: the first definition wins (core, modules by machine name, base
  themes, active theme). Others are logged unless `hook_importmap_alter()`
  resolves them. A different library version alone is not a conflict.
- URLs get the query string of an unaggregated JS asset (`?v=VERSION`, else the
  asset query string, or the request time for `cache: false`).
- Responses without a head placeholder (htmx fragments, BigPipe replacements)
  get neither the map nor preloads.
- The map is cached under the `library_info` tag; skipped in maintenance mode.

## Deviations from the MR

- **Prefix entries get no query string.** The MR renders `js/prefix/?v=1.0`
  (its own `ImportMapTest` expects that). The HTML spec's "sort and normalize a
  specifier map" sets a prefix entry to null when its address does not end in
  `/`, so browsers would drop it. Worth reporting upstream.
- `cache` defaults to `TRUE` when an entry mapping has only `path`; the MR reads
  the missing key.
- The definition is processed by `ImportMapBuilder`, not by
  `LibraryDiscoveryParser`. A theme's `libraries-override` cannot change it.
- No per-instance memoization (FrankenPHP worker mode); the memory-backed
  `cache.asset_chain` keeps repeated calls cheap.
- Not polyfilled: module preloads in Ajax responses (`AddModulePreloadCommand`)
  and htmx responses (`modulepreload` placeholder), and the CSP hash.
- Polyfill-only API: `ImportMapResolver::getBrowserImportMap()` returns the map
  with URLs as the browser receives it (e.g. for an SSR runtime).

## Services

| Polyfill                                                              | Core (MR)                                                  |
| --------------------------------------------------------------------- | ---------------------------------------------------------- |
| `importmap_polyfill.resolver` `getImportMap()`, `getModulePreloads()` | `asset.resolver`                                           |
| `importmap_polyfill.import_map_builder`                               | `asset.import_map_builder`                                 |
| `importmap_polyfill.renderer`                                         | `asset.importmap.renderer`, `asset.modulepreload.renderer` |
| `hook_importmap_alter(&$import_map, &$conflicts)`                     | same hook                                                  |

The IDs differ on purpose: a module service with a core ID would silently
replace core's.

## Removal

When core provides `AssetResolverInterface::getImportMap()`, the polyfill
already steps aside: the service provider removes its attachments processor,
`ImportMapResolver::getImportMap()` reads core's map, and the library shim does
nothing. Then:

1. Move callers of `getImportMap()` and `getModulePreloads()` to
   `asset.resolver`. `getBrowserImportMap()` has no core counterpart: its
   callers need their own copy of the URL rendering, or core's
   `asset.importmap.renderer` output decoded.
2. Code that edits the `importmap` element in `#attached['html_head']` stops
   working: core renders the map directly into the head and its `importmap`
   key wins over an `html_head` entry with the same key. Such additions must
   move to `hook_importmap_alter()` first.
3. Remove `importmap_polyfill:importmap_polyfill` from dependent `info.yml`
   files, uninstall the module and delete it.

Library definitions and `hook_importmap_alter()` implementations stay as they
are.

In this codebase, steps 1 and 2 concern `sdc_islands`: `ImportMap::get()` (SSR
payload) uses `getBrowserImportMap()`, and `AttachedImportMapProcessor` reads
it too and merges the per-element map (Canvas' map, added by
`sdc_islands_preact`) into the `html_head` element. Both need
a follow-up when core ships, unless Canvas has moved to `hook_importmap_alter()`
by then.

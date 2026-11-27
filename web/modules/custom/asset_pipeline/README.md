# Asset pipeline

Builds the `.ts`/`.tsx`/`.jsx`/`.mts` sources of libraries and components into
content-hashed ES modules. The browser and the SSR runtime of `sdc_islands`
load the same files. Pages never compile: rendering is a lookup in the build
manifest.

It also owns the minification of aggregated CSS and JavaScript (Minifier
plugins, selected on the performance page) and CSS preprocessing
(CssPreprocessor plugins, e.g. Tailwind in `asset_pipeline_tailwind`).

## Module map

| Module                                                                         | Purpose                                                           |
| ------------------------------------------------------------------------------ | ----------------------------------------------------------------- |
| `asset_pipeline`                                                               | Build step, manifest, plugin types, esbuild transpiler/minifier   |
| [`asset_pipeline_bun`](modules/asset_pipeline_bun/README.md)                   | `bun` Transpiler plugin                                           |
| [`asset_pipeline_frankenphp`](modules/asset_pipeline_frankenphp/README.md)     | esbuild transforms in-process through a FrankenPHP Go extension   |
| [`asset_pipeline_lightningcss`](modules/asset_pipeline_lightningcss/README.md) | `lightningcss` Minifier plugin                                    |
| [`asset_pipeline_tailwind`](modules/asset_pipeline_tailwind/README.md)         | `tailwind` CssPreprocessor plugin, compiles Tailwind in the build |
| [`asset_pipeline_benchmark`](modules/asset_pipeline_benchmark/README.md)       | Transpiler and minifier benchmarks; not for production            |

Depends on core only (`^11.3`). The esbuild binary comes from this module's
`package.json` (`pnpm install`). `importmap_polyfill` is optional:
`PackageVendorHooks` implements its `hook_importmap_alter()`.

## Build step

```sh
drush asset-pipeline:build     # alias: apb
```

Run it on every deployment, before or together with `drush cr`. Deployments
are production-critical: they need a human go-ahead.

One run of the active transpiler bundles all entries:

- **Bundling with code splitting.** A module that several entries import
  exists once, as a chunk (`chunk-<hash>.js`), so state shared between
  islands (e.g. a signal store) stays one instance.
- **Bare specifiers stay external** (`--packages=external`). They resolve
  through the page's import map, in the browser and in the SSR runtime alike.
  Only relative imports are bundled. This replaces the old regex rewriting of
  relative imports, which missed template-literal `import()` and
  `new URL(…, import.meta.url)`, matched inside strings and rejected cycles.
- **Content-hashed, flat names**, `<name>-<hash>.js`: the source directory is
  not mirrored and there are no subdirectories. Chunks are named the same
  way; the server output of SourceCompilers is prefixed `ssr-`
  (`ssr-<name>-<hash>.js`), so relative imports between all files resolve in
  one directory.
- **Output directories.** Core's aggregate directories below `assets://`,
  core's stream wrapper for optimized assets, so the location follows
  `file_assets_path`: scripts (browser modules, chunks, SSR modules) in
  `assets://js/`, CSS (entry CSS bundles, compiled stylesheets) in
  `assets://css/`. Core's own aggregates there are named `js_<hash>.js` /
  `css_<hash>.css`, so names never collide. Keep them below the Drupal root:
  `sdc_islands` server-renders an island only when its module is a
  root-relative URL (`Ssr\IslandSsr::preRender()`), and its SSR runtime loads
  modules only from files below the docroot (`ssr/resolve.mjs`).
- **Shared by all builds.** Every output is published into those directories,
  so a file a build did not change keeps its URL. Files are moved from a
  temporary directory at the same depth (`assets://.asset-pipeline-<random>/`,
  so inline source maps resolve from the final location and hashes stay
  stable); a file already there with the same bytes is replaced by them, one
  with different bytes fails the build (a URL must never change its content:
  the SSR sidecar caches modules by URL). The build ID is a hash of the
  published file list. `assets://asset-pipeline/manifest.json` points to the
  current build; it is replaced with a temp file and `rename()` in the same
  directory, so a request sees either the old or the new manifest.
- **Preloads.** The manifest stores each output's static imports.
  `JsCollectionRenderer` adds `<link rel="modulepreload">` for the chunks of
  library scripts, and `sdc_islands` adds them for hydrated islands.
- **Clean-up by core.** The pipeline deletes no compiled file itself. On every
  cache flush (`drupal_flush_all_caches()`, e.g. `drush cr`) core's
  collection optimizers' `deleteAll()` remove files from `assets://js/` and
  `assets://css/` whose modification time is older than
  `$settings['aggregate_gc_threshold']` (45 days by default). Right before,
  `hook_cache_flush()` (`Builder::cleanup()`) touches every file the current
  manifest lists (`files` and `stylesheets`), and a build replaces the files
  it reuses, so their modification time is the last build or flush that used
  them. Files of superseded builds therefore stay until the threshold has
  passed since their last use (pages rendered and browser-cached before a
  switch keep working), then the next cache flush removes them. A file the
  manifest lists but that is missing is never recreated: the next lookup
  rebuilds. Core deletes aggregates in two more places: saving the
  performance settings form (`PerformanceForm::submitForm()`, without
  `hook_cache_flush()`; `PerformanceFormHooks` runs the same refresh first)
  and uninstalling a theme (`ThemeInstaller::uninstall()` deletes CSS
  aggregates before any hook; `hook_themes_uninstalled()` rebuilds when a CSS
  file of the current build is missing, which publishes it again).
- **Stylesheets.** The same run compiles the sources of build-time CSS
  preprocessors (`Stylesheet\StylesheetCompiler`, see below) into
  `assets://css/`, with content-hashed names shared by all builds, recorded in
  the manifest's `stylesheets`.
- **Sources.** The manifest's `sources` lists the source files bundled into
  each output (from the metafile). `Manifest::sources()` /
  `AssetUrlResolver::sources()` return the sources an entry runs: its own and
  those of its static imports (not of dynamic `import()`). `sdc_islands` uses
  them to send an island's `Drupal.t()` translations to SSR.
- **After the build.** `hook_asset_pipeline_build(Manifest $manifest)` runs
  once the new build is current (also when it is unchanged); a failing
  implementation is logged, the build stays. `sdc_islands` registers the
  `Drupal.t()` strings of the built sources with locale there: locale only
  parses library JavaScript, and it does so by source path, so minified or
  compiled output does not affect translations.

### Entries

- Every `.ts/.tsx/.jsx/.mts` JS asset of the libraries of core, the installed
  modules and the installed themes. Such assets are excluded from
  aggregation and rendered as `type="module"`.
- Whatever `hook_asset_pipeline_entries_alter()` adds (see
  `asset_pipeline.api.php`). `sdc_islands` adds its component modules
  (`NAME.tsx/.jsx/.ts` next to `component.yml`), `js/fetch.ts`, `js/swr.ts`
  and `js/directives.ts`; its demo and benchmark sub-modules add their
  fixtures.

Entries are grouped by their SourceCompiler (see below; none means the
active transpiler) and their emitting tsconfig options; each group is one
bundle run. The bundlers get those options (esbuild as `tsconfigRaw`) instead
of reading `tsconfig.json` from disk, because the editor `paths` in
`sdc_islands/tsconfig.json` map packages to type declarations and would
otherwise be bundled. Code shared between two groups is
duplicated; usually there is one group.

### Lookup at render time

`asset_pipeline.asset_url_resolver` (`AssetUrlResolver::url()` and `lookup()`)
returns the compiled URL of a source. `lookup()` returns
`{url, preloads, styles, library}`: the module, the chunks to preload, the
URLs of the entry's CSS bundle and the library to attach for it (`NULL`
without CSS). `serverUrl()` returns the module SSR imports: the server output
of a SourceCompiler, otherwise the browser module (`url()`). It reads the manifest through
`asset_pipeline.current_build` (`Build\CurrentBuild::manifest()`), which
builds on demand and, in dev mode, checks staleness. The manifest is cached in
`cache.asset_chain` (memory, then `cache.data`) under the tag
`asset_pipeline:manifest`. Every render array that prints a compiled URL must
add `AssetUrlResolver::getCacheableMetadata()`; every page carries the tag
(`hook_page_attachments`), so a build invalidates cached pages.

- **No manifest** (fresh install, forgotten build step) or **missing output
  files**: the first request builds once under the lock
  `asset_pipeline_build`; concurrent requests wait for it. A warning is
  logged and the status report shows the state. A failed on-demand build is
  remembered for 5 minutes (10 s in dev mode), so requests do not retry it in
  a loop.
- **A source that is not an entry**: logged, and the asset is left out of the
  page rather than shipping TypeScript.
- **Read-only files directory**: the build fails with a clear message (status
  report, log, drush exit code); the previous build stays current.

### Styles

The CSS an entry imports (`import './x.css'`, or CSS a SourceCompiler's
transform returns) is bundled per entry; the bundler reports it as the
entry output's `cssBundle` in the metafile (esbuild and Bun both do), and the
manifest keeps it in `styles`. `hook_library_info_build`
(`AssetHooks::libraryInfoBuild()`) registers one library per entry with CSS:

- **Name:** `asset_pipeline/styles.<xxh64 of the entry path>`
  (`Manifest::styleLibrary()`). It depends on the entry, not the content, so
  it stays the same across builds: cached render arrays, BigPipe placeholders
  and `ajax_page_state` never name a library that no longer exists.
- **Version:** none. The CSS file is
  `assets://css/<name>-<hash>.css`, content-hashed, so its URL
  changes only when the CSS changes; aggregates of other builds keep their
  keys.
- The Builder invalidates `library_info` when a stylesheet or an entry's CSS
  bundle changed. The hook reads the stored manifest only and never starts a
  build (library discovery runs inside a build).

A manifest without `server`/`styles` (older builds, sites without CSS
imports) loads with empty maps; empty maps are left out of `manifest.json`.

## Dev mode

```php
// settings.local.php: like Twig's auto_reload, never in production.
$settings['asset_pipeline_dev'] = TRUE;
```

In dev mode each lookup also checks whether the build is stale and rebuilds
under the lock if so. Stale means:

- a source, an imported file or a `tsconfig.json` changed (modification time
  and size of every metafile input, one `stat` each);
- the transpiler or its options changed, or a SourceCompiler's fingerprint
  did (its `compile.mjs`, transform module, Node.js executable, the
  workspace's `pnpm-lock.yaml`, or the version its transform module reports);
- a new entry appeared.

Outside dev mode, nothing is ever compiled on a request that has a usable
build.

Every rebuild leaves the superseded files in `assets://js/` and
`assets://css/` until core removes them (see "Clean-up by core"), 45 days
after their last use by default. To clean up faster locally, lower the
threshold in `settings.local.php`, e.g.
`$settings['aggregate_gc_threshold'] = 3600;`: the next `drush cr` then
removes files no build used in the last hour.

## Transpilers (plugin type)

Modelled on core's ImageToolkit:

- **Discovery.** Attribute `#[Transpiler]` in `src/Plugin/Transpiler/`,
  manager `plugin.manager.asset_pipeline.transpiler`, alter hook
  `hook_asset_pipeline_transpiler_info_alter()`.
- **Interface.** `TranspilerInterface`: `isAvailable()`,
  `getRequirements()`, `fingerprint()` (cheap, no process), `build()` (the
  bundle) and `transform()` (one file, for benchmarks and tooling), plus
  `ConfigurableInterface` and `PluginFormInterface`.
- **Selection.** `asset_pipeline.settings:transpiler`, validated with
  `PluginExists`. A missing or unavailable plugin falls back to `esbuild`
  (logged, status report warning). Uninstalling the module that provides the
  selected plugin resets the selection to `esbuild`.
- **Settings.** Each plugin keeps its own settings in its own config object
  and shows a subform on `/admin/config/development/asset-pipeline`.

| Plugin              | How it builds                          | Module               | Own settings                                 |
| ------------------- | -------------------------------------- | -------------------- | -------------------------------------------- |
| `esbuild` (default) | the esbuild binary from `pnpm install` | asset_pipeline       | none (`$settings['asset_pipeline_esbuild']`) |
| `bun`               | `bun --no-install build`               | `asset_pipeline_bun` | `asset_pipeline_bun.settings:executable`     |

What a transpiler plugin cannot do is documented in its module's README.

The sub-module `asset_pipeline_benchmark` times single-file transforms of
every plugin on the build entries (`drush asset-pipeline:transpiler-benchmark`).

## Source compilers (plugin type)

Frameworks whose sources need their own compiler (Solid, Vue, Svelte) or
their own bundling (React) provide a SourceCompiler plugin. Unlike
transpilers, every compiler is active: it builds the entries it matches, the
transpiler builds the rest. `asset_pipeline` itself ships none; the
framework sub-modules of `sdc_islands` do.

- **Discovery.** Attribute `#[SourceCompiler]` in `src/Plugin/SourceCompiler/`
  with `id`, `label`, `suffixes`, `jsx_import_sources` and `transform`
  (an ES module, relative to the providing module); manager
  `plugin.manager.asset_pipeline.source_compiler`, alter hook
  `hook_asset_pipeline_source_compiler_info_alter()`.
- **Matching** (`SourceCompilerMatcher::match()`, the one rule): the longest
  matching suffix wins (`.vue`, `.solid.tsx`); otherwise a `.tsx`/`.jsx`
  file goes to the compiler that lists its tsconfig `jsxImportSource`.
  `SourceCompilerPluginManager::compilerFor($absolute_path)` applies it with
  the tsconfig options, memoized per directory for the main request.
  The suffixes also make files entries (`EntryCollector::applies()`).
- **Interface.** `SourceCompilerInterface`: `isAvailable()`,
  `getRequirements()`, `fingerprint()` (cheap; a process only on a cache
  miss) and `build()`, which writes the browser output like a transpiler and
  the server output, prefixed `ssr-`, next to it (manifest `server`).
- **`NodeSourceCompilerBase`.** A plugin usually only declares the attribute.
  The base runs `node/compile.mjs` with the Node.js executable
  `$settings['asset_pipeline_node']` (default `node`, looked up in `PATH`),
  with JSON on stdin and stdout and the minimal environment. An unavailable
  compiler fails the build with a clear message; the previous build stays
  current.

`node/compile.mjs` runs two esbuild JS API passes over the group's entries,
into the same flat output directory, with the transpiler's naming
(`<name>-<hash>` for entries and chunks):

- **browser**, for the browser;
- **server**, prefixed `ssr-`, `platform: node`, CSS dropped (`empty`
  loader).

In both, package imports stay external, except the packages the transform
module lists in `bundle` (and their subpaths). Its stdout is
`{browser, server}` (the two metafiles), or `{error}` with exit code 1; it
writes nothing but the outputs. esbuild resolves from this module's
`node_modules` (`pnpm install`).

The transform module exports:

| Export            | Meaning                                                                   |
| ----------------- | ------------------------------------------------------------------------- |
| `filter`          | RegExp of the files `transform` handles                                   |
| `transform`       | optional `(code, {filename, ssr}) → {code, loader, css?}`                 |
| `jsxImportSource` | optional; replaces the tsconfig's for the compiler's entries              |
| `bundle`          | optional `string[]`: packages bundled into both passes, not kept external |
| `version`         | optional; shown on the status report and part of the fingerprint          |

CSS a transform returns becomes a virtual CSS module the file imports, so it
lands in the entry's CSS bundle (`styles`). The test module
`tests/modules/asset_pipeline_test_compiler` is a complete example that needs
only esbuild.

## Minifiers (plugin type)

Minify aggregated files after Drupal core's optimizer, for CSS and
JavaScript separately. Modelled on ImageToolkit like the transpilers:

- **Discovery.** Attribute `#[Minifier(id, label, asset_types)]` in
  `src/Plugin/Minifier/`, manager `plugin.manager.asset_pipeline.minifier`,
  alter hook `hook_asset_pipeline_minifier_info_alter()`.
- **Interface.** `MinifierInterface`: `isAvailable()`, `getRequirements()`,
  `fingerprint()` (cheap, part of the aggregate URL), `minify($data, $type,
  $path)`, plus `ConfigurableInterface` and `PluginFormInterface`.
- **Selection.** `asset_pipeline.settings:minifier.css` and `minifier.js`, on
  the performance page (`/admin/config/development/performance`), validated
  with `PluginExists` and `AssetPipelineMinifierAssetType` (the plugin must
  declare the asset type). A missing, unsuitable or unavailable plugin falls
  back to `core` (logged, status report warning); uninstalling its module
  resets the selection to `core`.
- **Settings.** Each plugin keeps its own settings in its own config object
  and shows a subform below the radios, visible while it is selected.

| Plugin           | CSS | JS  | Module                        | Own settings                                        |
| ---------------- | --- | --- | ----------------------------- | --------------------------------------------------- |
| `core` (default) | ✓   | ✓   | asset_pipeline                | none: Drupal core's optimizers minify               |
| `esbuild`        | ✓   | ✓   | asset_pipeline                | none (the esbuild service, see below)               |
| `lightningcss`   | ✓   |     | `asset_pipeline_lightningcss` | `asset_pipeline_lightningcss.settings:browserslist` |

How it works:

- **Optimizer decorators.** `Optimizer\CssCollectionOptimizer` decorates
  `asset.css.collection_optimizer` and runs the minifier once per aggregate;
  `Optimizer\CssOptimizer` and `Optimizer\JsOptimizer` decorate
  `asset.css.optimizer` and `asset.js.optimizer` without extending core's
  classes. CSS: core's optimizer runs first (inlines local `@import` rules,
  rewrites relative `url()` paths, strips comments and whitespace), then the
  aggregation-time CSS preprocessors; the minifier sees the whole aggregate.
  The file's legal comments (`/*! … */`, e.g. Tailwind's MIT header) are put
  back in front, because core strips every comment. JS: core's Peast is the
  minification itself, so marked scripts are read and minified by the plugin
  instead; files with a BOM or a `charset` attribute go to core.
- **No stale aggregates.** Core names aggregates by a hash of the asset arrays,
  not of the optimizer. `hook_css_alter()`/`hook_js_alter()` add the key
  `asset_pipeline_minifier` (`<id>` or `<id>:<fingerprint>`) to aggregated
  files, so each minifier and option set gets its own URLs; `core` adds none,
  so its URLs are core's. The optimizers pick the plugin from the marker, not
  from the current config. `EventSubscriber\SettingsSubscriber` invalidates
  `library_info` and `rendered` when the selection changes (form, `drush cset`,
  config import). A changed option outside config (a `.browserslistrc`) needs
  `drush cr`.
- **Fallback.** A failing minifier (missing binary, parse error, timeout) is
  logged and the aggregate keeps core's output, so it never loses a file.

`asset_pipeline_benchmark` compares every minifier with core on the
front end's and on all aggregatable files; see its README for the numbers.

## CSS preprocessors (plugin type)

Turn stylesheets into plain CSS before the minifier. Every installed
preprocessor is active, by weight; there is no selection.

- **Discovery.** Attribute `#[CssPreprocessor(id, label, weight)]` in
  `src/Plugin/CssPreprocessor/`, manager
  `plugin.manager.asset_pipeline.css_preprocessor`, alter hook
  `hook_asset_pipeline_css_preprocessor_info_alter()`.
- **Interface.** `CssPreprocessorInterface`: `applies($css_asset)`,
  `process($css, $css_asset)`, `cacheKey($css_asset)` (added to the aggregate
  URL under `asset_pipeline_css_preprocessors`), `isAvailable()`,
  `getRequirements()`.
- **Aggregation time.** `process()` runs in the CSS optimizer on aggregated
  files only, on core's output: core's `@import` inlining drops imports it
  cannot resolve, such as `@import "tailwindcss"`.
- **Build time.** A preprocessor that needs the raw source implements
  `BuildAwareInterface` (`fingerprint()`, `build(CssBuildRequest)`). The build
  passes it the library stylesheets it applies to;
  `Stylesheet\StylesheetCompiler` (`asset_pipeline.stylesheet_compiler`)
  writes the returned CSS to
  `assets://css/<name>-<hash>.css` (relative `url()`
  paths rebased to the source directory) and records it in the manifest.
  `Stylesheet\StylesheetSwapper::swap()` (`asset_pipeline.stylesheet_swapper`,
  called from `hook_css_alter()` in `Hook\AssetHooks`) swaps each source for
  its compiled file, on every page, aggregated or not; the minifier then
  treats it like any other stylesheet. The Builder invalidates `library_info`
  when a compiled stylesheet changed, because core caches the altered asset
  lists under that tag.
- **Never shipped raw.** A source the build could not compile (preprocessor
  unavailable, compile error) is recorded with an empty file: pages leave it
  out, the log and the status report say why, and `drush
  asset-pipeline:build` exits with an error listing it (the build is still
  switched to, so the JavaScript of the deployment is live). The manifest
  also lists every stylesheet the build checked; a stylesheet it did not
  check (added to a library after the build) is read, and left out and
  logged if it is a source. Without any build, the first request builds once
  (like for JS). A source only reaches pages compiled when its preprocessor's
  module is installed: without `asset_pipeline_tailwind`, a Tailwind source is
  an ordinary stylesheet.
- **Dev mode.** The build records the preprocessor's inputs, directories
  included, so a changed or a new file below Tailwind's `@source` rebuilds.
  `EventSubscriber\DevModeSubscriber` runs the staleness check at the start of
  every request in dev mode, so even a page without compiled JS gets the new
  stylesheet in the same request.

## esbuild service

`asset_pipeline.esbuild` (`EsbuildInterface`) is the binary (`BinaryEsbuild`):
the esbuild Transpiler and Minifier plugins bundle and transform through it.
Other modules may decorate it; `asset_pipeline_frankenphp` runs single-file
transforms in-process when its FrankenPHP extension is loaded. Bundling always
runs the binary.

Processes (the esbuild binary, transpiler plugins) get only `PATH` and `HOME`
as environment, never the PHP process' variables.

## settings.php

| Key                                | Default         | Meaning                                                  |
| ---------------------------------- | --------------- | -------------------------------------------------------- |
| `asset_pipeline_dev`               | `FALSE`         | Dev mode, see above                                      |
| `asset_pipeline_target`            | `es2022`        | ES target of builds and esbuild minifiers                |
| `asset_pipeline_esbuild`           | module's binary | Path of the esbuild binary                               |
| `asset_pipeline_transform_timeout` | `10`            | Seconds for one single-file transform                    |
| `asset_pipeline_build_timeout`     | `120`           | Seconds for one bundle run, and for one Tailwind compile |
| `asset_pipeline_node`              | `node`          | Node.js executable of the SourceCompiler plugins         |

The sub-modules read their own keys (`asset_pipeline_esbuild_extension`,
`asset_pipeline_lightningcss`, `asset_pipeline_lightningcss_browserslist`,
`asset_pipeline_tailwind`); see their READMEs.

## Configuration, routes, commands

- Config `asset_pipeline.settings`: `transpiler` (default `esbuild`),
  `minifier.css` and `minifier.js` (default `core`).
- `/admin/config/development/asset-pipeline` (route `asset_pipeline.settings`,
  permission `administer site configuration`): the transpiler and its subform.
  The minifiers are on core's performance page (`PerformanceFormHooks`).
- `drush asset-pipeline:build` (alias `apb`, `Drush\Commands\BuildCommand`).
- Hooks: `asset_pipeline.api.php`.

## npm package vendoring

`PackageVendor` copies npm packages that import map entries point to
(`node_modules/…`) into `assets://asset-pipeline/vendor/NAME@VERSION/`,
because `node_modules` is not web-accessible. `PackageVendorHooks`
(`hook_importmap_alter()` of `importmap_polyfill`) rewrites the entries.
`drush asset-pipeline:build` builds the import map, so vendoring happens
during deployment. A request that finds a package missing copies it on
demand, under a lock per package version.

## Upgrading from earlier layouts

Earlier versions built into `public://asset-pipeline/`, then into
`assets://asset-pipeline/<build-id>/`, then into a shared store
`assets://asset-pipeline/build/` with stylesheets in
`assets://asset-pipeline/css/` and a manifest archive in
`assets://asset-pipeline/manifests/`. Compiled files now live flat in
`assets://js/` and `assets://css/`; a site that sets `file_assets_path` gets
them there. With the default `file_assets_path`, `public://` and `assets://`
resolve to the same directory. Run `drush asset-pipeline:build` after the
update: a manifest of the old layout names files that are not in the new
directories, so the first lookup would otherwise build on demand.

The post update function (`asset_pipeline_post_update_assets_directory()`)
invalidates the manifest and library caches and asks for a rebuild. Nothing
moves old files: pages rendered and browser-cached before the switch still
reference the old locations, so they keep serving them. On every cache flush
the pipeline deletes the files of those legacy directories (and of temporary
directories of builds that died more than an hour ago) once they are older
than `aggregate_gc_threshold`, then the empty directories; nothing reads them
anymore. A manual `public://asset-pipeline/` after the post update is not
touched; delete it once its files are no longer requested.

## Removal

1. Uninstall the sub-modules first (`asset_pipeline_bun`,
   `asset_pipeline_frankenphp`, `asset_pipeline_lightningcss`,
   `asset_pipeline_tailwind`, `asset_pipeline_benchmark`) and every module
   that depends on this one (`sdc_islands`, `sdc_islands_demo`, …).
2. Remove `.ts`/`.tsx`/`.jsx`/`.mts` assets from libraries: without this
   module nothing compiles them.
3. Uninstall `asset_pipeline`. Its config object goes with it.
4. Delete `assets://asset-pipeline/` (`vendor/`, the manifest): no uninstall
   hook removes it. The compiled files in `assets://js/` and `assets://css/`
   go with core's clean-up once they are older than `aggregate_gc_threshold`.

## Tests

```sh
ddev exec -d /var/www/html/web php core/scripts/run-tests.sh --sqlite /tmp/rt.sqlite \
  --dburl mysql://db:db@db/db --url http://localhost --suppress-deprecations --non-html \
  --concurrency 4 --directory modules/custom/asset_pipeline
```

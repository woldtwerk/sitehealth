# sdc_islands (PoC)

Drupal builds TS/TSX/JSX with esbuild or Bun (no Vite; the `asset_pipeline` module), the browser loads native ES modules through one import map, and SDCs (and, with `sdc_islands_preact`, Canvas code components) are rendered on the server, then hydrated.

This module is the framework-agnostic core: the SSR client (transports, runtimes, payload cache, circuit breaker, page budget, fallback, the multi-round data fetching protocol of `DataFetcher`/`FetchPolicy`), the plugin types and their managers, the client directive definitions, the `{{ island() }}` Twig bridge, `ComponentSource`, the settings form and the status report. It ships **no renderer**: every frontend framework is its own module.

The evaluation and its rationale are in [docs/EVALUATION.md](docs/EVALUATION.md) (historical, like [docs/HANDOFF.md](docs/HANDOFF.md)).

Known gaps compared to Astro (CSS Modules, `url()` assets in component CSS, …) and their workarounds are listed in [LIMITATIONS.md](LIMITATIONS.md).

## Module map

| Module                                                                                            | Purpose                                                                                    |
| ------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------ |
| `sdc_islands`                                                                                     | `{{ island() }}`, SSR client (`sidecar` transport, `node` runtime), data fetching protocol |
| [`sdc_islands_preact`](modules/sdc_islands_preact/README.md)                                      | `preact` IslandRenderer plugin, Canvas code component SSR, SWR/`useFetch()`, Astro loaders |
| [`sdc_islands_lit`](modules/sdc_islands_lit/README.md)                                            | `lit` IslandRenderer plugin: Lit custom elements with Declarative Shadow DOM               |
| [`sdc_islands_defer`](modules/sdc_islands_defer/README.md)                                        | Astro's `server:defer` on core htmx                                                        |
| [`sdc_islands_cli_ssr`](modules/sdc_islands_cli_ssr/README.md)                                    | `cli` SsrTransport plugin: one process per render                                          |
| [`sdc_islands_bun`](modules/sdc_islands_bun/README.md)                                            | `bun` SsrRuntime plugin                                                                    |
| [`sdc_islands_virtual_template`](modules/sdc_islands_virtual_template/README.md)                  | Components without `NAME.twig` (synthesized `{{ island() }}`)                              |
| [`sdc_islands_demo`](modules/sdc_islands_demo/README.md)                                          | Shared part of the demos: index page, demo styles, page frame; not for production          |
| [`sdc_islands_preact_demo`](modules/sdc_islands_preact/modules/sdc_islands_preact_demo/README.md) | Preact demo page, example components and Canvas fixtures; not for production               |
| [`sdc_islands_lit_demo`](modules/sdc_islands_lit/modules/sdc_islands_lit_demo/README.md)          | Lit demo page and example element; not for production                                      |
| [`sdc_islands_benchmark`](modules/sdc_islands_benchmark/README.md)                                | `drush sdc-islands:ssr-benchmark`; not for production                                      |

`sdc_islands` depends on `asset_pipeline` (compiling, see [its README](../asset_pipeline/README.md); minifiers, Tailwind and the FrankenPHP extension live there too) and `importmap_polyfill`. It has no npm dependencies; framework packages live in the `package.json` of each renderer module. Without any renderer module the status report warns, and `island()` prints only the `fallback` slot.

## Summary

### What it does

| Request                      | Who does what                                                                                                                                                                                                                 |
| ---------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Page renders                 | Drupal renders the page with Twig as usual. Components backed by JS (SDCs with a `.tsx`/`.ts` file, Canvas code components) are sent to a local Node.js or Bun process, the SSR sidecar, which returns their HTML.            |
| Component needs data         | The sidecar reports which URLs the component asked for (JSON:API or plain same-origin `fetch()`/`useFetch()`, below an allow-list). Drupal fetches them in the visitor's session and the sidecar renders again with the data. |
| Browser loads the page       | One import map resolves all bare imports (`preact`, `lit`, `swr`…). Native ES modules load without a bundle, and each component hydrates the server HTML instead of rendering from scratch.                                   |
| Developer saves a `.ts` file | In dev mode (`$settings['asset_pipeline_dev']`) the next request rebuilds into content-hashed files; otherwise `drush asset-pipeline:build`. No watcher.                                                                      |

Status: proof of concept, verified in DDEV (curl as anonymous and admin, browser, a fresh install from the recipe). Not production-hardened; see "Before production" below.

### Building blocks

#### 1. Compiling: the asset_pipeline module

Compiling moved to the `asset_pipeline` module (see its README): `drush asset-pipeline:build` bundles every TS/TSX/JSX entry once with the configured transpiler (esbuild by default, Bun optional) flat into `assets://js/` and `assets://css/`, where unchanged files keep their URLs across builds and core's aggregate clean-up removes stale ones, and pages only look the compiled URLs up in its manifest. A dev mode (`$settings['asset_pipeline_dev']`) rebuilds when sources change.

This module tells the build which sources it needs through `hook_asset_pipeline_entries_alter()` (`Hook\AssetPipelineHooks`): the component modules that `Component\ComponentSource` finds (`NAME.<extension of a renderer>` next to `component.yml`) and `js/directives.ts`. Library assets are entries anyway; renderer modules add their import-map-only modules (`sdc_islands_preact`: `js/fetch.ts`, `js/swr.ts`); `sdc_islands_demo` and `sdc_islands_benchmark` add their fixtures through the same hook. The Twig bridge, the demo and the SSR benchmark get URLs from `asset_pipeline.asset_url_resolver` and add its cache tag.

#### 2. One import map

Bare specifiers resolve through a single `<script type="importmap">`. It holds the `importmap` entries of library definitions, which `importmap_polyfill` emits in the format of core issue #3398525, plus what renderer modules add in `hook_sdc_islands_import_map_alter()` (`sdc_islands_preact`: Canvas' map with Preact, `react` → `preact/compat`, `swr`, `drupal-canvas`…). This module's `directives` library maps `@sdc-islands/directives` to the compiled `js/directives.ts` (`ImportMapHooks`). `sdc_islands_preact`'s `preact_signals` library and `sdc_islands_lit`'s `lit` point into the providing module's `node_modules`; `PackageVendorHooks` copies those npm packages into public files and maps them to versioned URLs without a query string, so a package's own relative imports and its bare specifier load one module instance. Islands attach `ImportMap::get()` for their own renderer as `#attached['import_maps']` (the hook receives the renderer ID, so Canvas' map only comes with Preact islands); `AttachedImportMapProcessor` merges it into the one map.

**Every full HTML page gets the entries of all renderers**, also a page without islands: `AttachedImportMapProcessor` starts from `ImportMap::get()` without a renderer (the hook receives `NULL`, an implementation adds every renderer's entries then) and lays the attached entries over it. A page's map cannot change, so islands that htmx or BigPipe swap in later (their `import_maps` attachments are dropped, as those responses have no head placeholder) must find every specifier already there. The attached per-renderer map stays for elements rendered outside a page response (previews). A map that comes out empty is not emitted: an empty object is no import map.

`ImportMap` caches each map in `cache.data`, per active theme and renderer (`sdc_islands:import_map:THEME:RENDERER`, `*` for all), with the tags of `ImportMap::getCacheableMetadata()`:

- `library_info`: the page map is aggregated from the library definitions (`importmap_polyfill` caches it under the same tag), and `ImportMapHooks` rewrites an entry that depends on a build.
- `asset_pipeline:manifest`: the compiled URLs in the entries change with every asset build.

A changed set of `hook_sdc_islands_import_map_alter()` implementations is covered by the cache rebuild every module install or update brings. The alter hook therefore must not vary by request. An empty map is never cached (maintenance mode, no build yet): no tag would invalidate it when the site recovers. `AttachedImportMapProcessor` adds the same metadata to every full-page response, so the page cache drops pages whose map changed; the per-request memo in `ImportMap::get()` stays because in FrankenPHP worker mode the service outlives the request.

Trap: a renderer module that adds an entry whose specifier another renderer maps differently makes `get()` without a renderer ambiguous; the first wins by hook order. Give such specifiers a scope, or keep the renderers' specifiers disjoint.

#### htmx swaps

Islands that htmx inserts hydrate on their own: Canvas' `canvas-island` extends `astro-island`, whose `connectedCallback` starts hydration. Removing them is the gap. Astro unmounts a removed island on its next `astro:after-swap` (a view transition), which a Drupal page never fires, and the framework roots (`sdc_islands_react`: `root.unmount()`) listen for `astro:unmount` only. The library `sdc_islands/htmx_unmount` (`js/htmx-unmount.ts`, attached with every island by `IslandRendererBase::libraries()`) listens on the document for `htmx:beforeCleanupElement`, which htmx fires once per removed element and descendant (`cleanUpElement()` in `htmx.js`), and calls the island's own `unmount()` once the swap has finished; that sends `astro:unmount` only if the island is no longer connected, so an island that was moved or kept (`hx-disable` also triggers the cleanup event) keeps its root. `htmx:drupal:unload` is not an option: it is an alias of `htmx:beforeSwap` and fires for the swap target only. The script needs no htmx global, so it works when `core/drupal.htmx` loads later. The test is `js/htmx-unmount.test.mjs` (a fake document; no real htmx or browser).

Pros:

- **Web standard.** Bare imports work in the browser without a bundler. The same map drives module resolution in the SSR sidecar.
- **One Preact for everything.** SDC islands, Canvas code components and signals share Canvas' Preact instance, so hooks and context work across them.
- **Scopes for targeted overrides.** `swr` resolves to a small wrapper only for code components and our islands; Canvas itself is unaffected.
- **The YAML format is core's** (MR !16912, via `importmap_polyfill`), so the definitions stay as they are when core ships the API.

Cons:

- **Core support isn't merged yet** (#3398525). `importmap_polyfill` stands in for it, and `AttachedImportMapProcessor` takes Canvas' map away from Canvas' own processor, so Canvas updates in that area need checking.
- **Inline script.** A strict Content Security Policy needs a nonce or hash for the map.
- **Preloads come from a scan.** A page preloads the static imports of the modules its islands start (component module and renderer client: Canvas' `canvas-client.js`, or its plain Preact client for SDC islands that need no Canvas runtime, see `sdc_islands_preact`), found by a regular expression over the built files and resolved through the page's map (`ModuleGraph`, cached per entries and map); a match in a string or comment costs an extra preload. Dynamic imports load on demand. Library entries are preloaded only where their library is attached.
- **Exactly one map per page.** Firefox still gates multiple import maps, so everything must merge into one.
- **No Subresource Integrity** for the vendored files.

#### 3. Server rendering in a sidecar

A long-running JS process (`ssr/server.mjs`, a web-standard `fetch(Request)` handler) imports the compiled modules and renders them with the server module (`ssr/renderers/*.mjs`) of the component's renderer: `preact-render-to-string` from Canvas (`sdc_islands_preact`) or `@lit-labs/ssr` (`sdc_islands_lit`). Its main thread only answers HTTP; renders run in a small pool of worker threads (`ssr/pool.mjs`, `ssr/worker.mjs`) that keep their modules warm across requests. It runs on Node.js or Bun, and can also be started per render; see "Transports and runtimes" below.

Pros:

- **Real HTML first.** Content is visible before JavaScript runs, which helps search engines, slow devices, no-JS visitors and Largest Contentful Paint.
- **Hydration, not re-rendering.** The browser reuses the server DOM (verified: same nodes before and after).
- **Fast once warm.** About 2 ms per component; results are cached by payload, and pages go through Drupal's normal caching (anonymous page cache hits took about 8 ms).
- **Fails gracefully.** If the sidecar is down or a component throws, the page still renders and the component renders in the browser instead. A render that runs out of time (HTTP 504), a sidecar without a free thread (503) or one that rejects Drupal's secret (403) counts as a sidecar failure; a component's own error (500) only affects that island. A component's own error is cached like a render (it would fail the same way again), so the page stays in the page cache; only a missing answer (no sidecar, timeout, 403/503/504, spent budget) is a transient fallback, cached for 60 seconds at most (cache tag `sdc_islands_ssr_fallback`; `SsrFallbackExpiry` sets the `Expires` header of such a page to that max-age, so the page cache drops it in time), and a circuit breaker shared by all requests skips a runtime that failed in several requests in a row until `breaker_ttl` has passed; when it answers again, the tag is invalidated and pages render with server markup again, without a cache rebuild. A per-page time budget (`page_budget`) bounds the total SSR time of one page.
- **Sandboxed:**
  - read-only access to modules, themes, public files and `node_modules` only (not `settings.php`),
  - no child processes, no file writes, empty environment, localhost only,
  - `fetch()` is disabled outside a render and replayed through Drupal's allow-list inside one; `node:` builtins are blocked for component code: imports of them are refused, and the render threads delete `process.getBuiltinModule()`. both are conventions inside the runtime; the enforced boundary is Node's permission model (Bun has none),
  - module paths are confined to the docroot,
  - a render that does not finish within `SDC_SSR_TIMEOUT` (an infinite loop in a component) gets a timeout error, and its worker thread is terminated and replaced; other requests keep being answered,
  - with a shared secret (see "Sidecar environment"), only Drupal can make the sidecar render.

Cons:

- **An extra service to run.** It needs supervision (systemd, container or DDEV daemon) and a restart on deploy, because its module cache keeps old versions.
- **First render is slower.** A cold demo page took about 160 ms with SSR; the data fetching page took about 0.8–1.2 s on its first uncached render in DDEV (compiling, sub-requests and two to three sidecar calls). Cached renders are unaffected.
- **Server-side code execution.** Rendering Canvas code components on the server runs editor-written code there. That's a higher trust level than browser JavaScript. The sandbox reduces the risk. Node 26's permission model can block the network, but the sidecar needs `--allow-net` to listen, and that flag is all-or-nothing.
- **Shared module state.** Module-level variables (like a signals store) live across requests and users in each worker thread of the sidecar. The runtime keeps per-request data out of them: `fetch()` replay and `Drupal.t()` translations are scoped to the render with `AsyncLocalStorage`, and every renderer creates its app, head and SWR store per render. Component code must not write module state, globals or SWR's cache (`mutate`) during render, must not call `Drupal.t()` or `fetch()` at module top level, and must not leave timers running; worker recycling only bounds how long a mistake lives. Details: [LIMITATIONS.md](LIMITATIONS.md#server-side-module-state). Modules that patch a framework when they load are per thread too: `drupal-canvas/react` loads `preact/compat`, whose hooks then normalize `className` in that thread, so the attribute order of the same markup can differ between a thread that has rendered a Canvas data component and one that has not (no visible difference, hydration is unaffected).
- **Lit SSR is still "labs"**, and server-side redefinition after edits relies on internals of `@lit-labs/ssr-dom-shim`.

##### Transports and runtimes

The transport and the runtime are two independent plugin selections (`SsrTransport` and `SsrRuntime` plugins, `sdc_islands.ssr:transport` / `:runtime`), both configuration rather than code; a missing or unavailable plugin falls back to `sidecar` / `node`, and uninstalling the module of the selected plugin resets the selection. `sidecar` and `node` ship with this module; the `cli` transport is the sub-module `sdc_islands_cli_ssr`, the `bun` runtime the sub-module `sdc_islands_bun`. The component output is the same in all four combinations; only how the render gets there changes.

| `transport`         | `runtime`        | How it runs                                                               | Intended for                      |
| ------------------- | ---------------- | ------------------------------------------------------------------------- | --------------------------------- |
| `sidecar` (default) | `node` (default) | One long-running Node.js process, HTTP on `http://127.0.0.1:3101`         | Production, sandboxed             |
| `sidecar`           | `bun`            | The same server via `Bun.serve`, HTTP on `http://127.0.0.1:3102`          | Comparing runtimes, not sandboxed |
| `cli`               | `node`           | `node …/cli.mjs` per render, payload JSON on stdin, result JSON on stdout | Measurement and one-off work      |
| `cli`               | `bun`            | The same, `bun --no-install --preload=…/resolve.bun.mjs …/cli.mjs`        | Measurement, not sandboxed        |

Switch it in `sdc_islands.ssr` (form: `/admin/config/development/sdc-islands`, permission `administer site configuration`; or `drush config:set sdc_islands.ssr transport cli`, then `drush cr`). Each runtime keeps its executable and sidecar endpoint in its own config object (`sdc_islands.ssr_runtime.node`, `sdc_islands_bun.settings`). Deployment values override the configuration:

```php
// settings.php, all optional
$settings['sdc_islands_ssr_endpoint'] = 'http://127.0.0.1:3101';     // all runtimes; FALSE disables SSR
$settings['sdc_islands_ssr_endpoint_bun'] = 'http://127.0.0.1:3102'; // one runtime: sdc_islands_ssr_endpoint_<id>
$settings['sdc_islands_ssr_timeout'] = 2;
```

An endpoint can instead be `unix:///absolute/path/to.sock`. Drupal then sends
HTTP to a synthetic `http://localhost` origin through cURL's Unix-socket option,
with proxies disabled; `/render`, `/health`, the secret and timeout behavior are
unchanged. The daemon must separately be started with `SDC_SSR_SOCKET` set to
the same absolute path. PHP needs ext-curl with Unix-socket support; without it,
renders safely fall back to client-only and the status report names the missing
cURL support. Drupal's default Guzzle client uses cURL whenever ext-curl is
present, so no extra handler configuration is needed; a site that replaces
`http_client` with a handler ignoring raw cURL options cannot use Unix
endpoints. Use per-runtime endpoint overrides for sockets, never one shared
socket path for Node and Bun. Malformed values (no absolute path, a query or a
fragment) are rejected by the settings form; a malformed value in `settings.php`
counts as an unavailable sidecar and makes no TCP request.

Trade-offs:

- **The CLI pays process start-up and module loading per render** (about 39–62 ms per island instead of about 1 ms through a warm sidecar). See `modules/sdc_islands_cli_ssr/README.md`.
- **Bun has no sandbox and needs its own resolver and the web image.** See `modules/sdc_islands_bun/README.md`.

The sub-module `sdc_islands_benchmark` measures every combination (`drush sdc-islands:ssr-benchmark`); see its README for the numbers.

#### 4. SDC integration

An SDC stays a normal SDC (schema, slots, placeable in Canvas). Its `NAME.twig` contains only `{{ island() }}`: the function picks the `IslandRenderer` plugin whose extension matches the sibling source file (`.tsx`/`.jsx`: Preact with `sdc_islands_preact`, `.ts`: Lit with `sdc_islands_lit`, tag `sdc-{name}` or `thirdPartySettings.sdc_islands.tag`), resolves props, slots and the client directive, and lets the renderer build the render array; `hook_sdc_islands_island_alter()` can replace it (that is how `server:defer` works). A component without `NAME.twig` needs the opt-in sub-module `sdc_islands_virtual_template`, which synthesizes `{{ island() }}` for it. Without that module core's own SDC plugin manager runs unchanged, and such a component fails with core's error when it renders; every other page keeps working.

Islands use Astro's directive syntax: `client:load`, `client:idle`, `client:visible` and `client:only` (`sdc_islands.client_directives.yml`: `defers_hydration`, `server_render`). What a directive means in the browser is the renderer's business (`IslandRendererInterface::libraries()`): for Preact see `modules/sdc_islands_preact/README.md`, for Lit `modules/sdc_islands_lit/README.md`. **No directive means HTML only.**

Set the directive where the component is placed, or as the component's own default in `component.yml`. The placement wins:

```php
'#type' => 'component',
'#component' => 'sdc_islands_preact_demo:counter',
'#attributes' => ['client:visible' => TRUE],
```

```yaml
thirdPartySettings:
  sdc_islands:
    client: visible
```

A `TRUE` value renders as the bare `client:visible` attribute, which is the spelling the component's attribute bag carries; any truthy value works as well. An unknown value logs a warning and is ignored, so the placement falls through to the component default and that falls through to HTML only.

Lit elements (`{{ island() }}` next to `NAME.ts`, with the `sdc_islands_lit` sub-module) take the same directives, but there the directive decides when the server-rendered Declarative Shadow DOM upgrades, not whether it renders; see `modules/sdc_islands_lit/README.md`.

`server:defer` (Astro's server islands: the HTML arrives with a second request) is the `sdc_islands_defer` sub-module; see `modules/sdc_islands_defer/README.md`. Without it, a `server:defer` placement renders inline.

- Renderer modules schedule `idle` and `visible` with the shared `@sdc-islands/directives` (`js/directives.ts`, library `sdc_islands/directives`), so all frameworks wait for the same moment.

Pros:

- **Nothing new to learn for site builders.** Props and slots come from `component.yml`; Canvas lists the component like any other SDC.
- **Drupal renders the slots.** Twig output goes into the component as HTML, so mixing Twig and JS components works.
- **SSR at component level.** Pages, forms, Views and fields stay Twig. Replacing the whole theme or using a theme engine would mean re-implementing every core template.

Cons:

- **Relies on core SDC internals.** The template name comes from a subclass of `ComponentPluginManager::alterDefinition()` and the source from a decorated Twig `ComponentLoader`. A core change to either can break it, and a real `.twig` file is the fallback.
- **Lit props travel as attributes**, so complex values are serialized as JSON.

#### 5. Canvas code components and data fetching

Canvas code components are Preact islands: their server rendering, `canvasData`, SWR, `useFetch()` and the replay of plain `fetch()` live in `sdc_islands_preact` (see [its README](modules/sdc_islands_preact/README.md)). This module provides the protocol underneath: a renderer's server module reports the URLs a component requested, `DataFetcher` answers them as sub-requests in the visitor's session (plain URLs only if `FetchPolicy` allows them), cacheability bubbles into the island, and the renderer renders again with the responses (at most three rounds).

#### 6. Renderer modules

Each framework is a module with an `IslandRenderer` plugin, its server module in `ssr/renderers/`, its browser libraries and its own `package.json`: `sdc_islands_preact` and `sdc_islands_lit`.

**Selection.** A renderer that needs its own compiler names an `asset_pipeline` `SourceCompiler` plugin in its attribute (`compiler: 'solid'`). `ComponentSource::findInDirectory()` is the only place that decides: a source file `NAME.<extension>` counts for a renderer only when `SourceCompilerPluginManager::compilerFor()` picks that renderer's `compiler` for the file; `compiler: NULL` (the default) takes only files no compiler claims, i.e. plain esbuild/Bun transpiling like Preact's `.tsx`. So `NAME.tsx` goes to Preact or Solid depending on the nearest tsconfig's `jsxImportSource`, and `NAME.solid.tsx` never to Preact. `sdc_islands_virtual_template` delegates to the same method.

**Building an island.** Renderers of Canvas' `#type astro_island` call `IslandRendererBase::astroIsland()` from `build()` instead of copying build logic (`PreactRenderer` does). It wires in the module preloads (only with a client directive), the source's styles library, the import map, the cacheability of the build, and `#sdc_ssr_module`, the separate server build of a `SourceCompiler` source when it differs from the browser module. Canvas' Astro bundle only ships the `load` and `only` loaders; `libraries()` of an `astro_island` renderer attaches `sdc_islands/astro_directives` (`js/astro-directives.ts`) for `idle` and `visible`.

**`#sdc_static_attached`.** An HTML-only island (no client directive) is flattened by `IslandSsr::postRender()` to its SSR markup, which drops the island's `#attached` (runtime, import map, preloads). Only `#sdc_static_attached` becomes the `#attached` of that markup: `astroIsland()` puts the styles library there, `IslandSsr` the head tags.

**CSS.** CSS a source imports (and Vue/Svelte `<style>`) is built by `asset_pipeline` into a dynamic library `asset_pipeline/styles.<hash>` per entry; `astroIsland()` and the Lit renderer attach it. As a library it also reaches `sdc_islands_defer` fragments and BigPipe placeholders.

**Head tags.** A renderer's server module may return `{html, head}`, with `head` a list of `{tag, attributes, content}` (comments as `{tag: '#comment', content}`). `ssr/head.mjs` turns frameworks' output into that shape: `splitHead()` reads a flat tag string (Svelte's `head`) or tags in front of markup (React 19's hoisted `<title>`/`<meta>`/`<link>`), `headFromObjects()` maps unhead and `@solidjs/meta` objects. `SsrResult` filters the list with `Ssr\HeadTags` (allowlists: `title`; `meta` with `name`/`property`/`charset`, never `http-equiv`; `link` with `rel` from canonical, alternate, preload, modulepreload, stylesheet, icon and a root-relative or http(s) `href`; `script` only as `application/ld+json`, re-encoded so it cannot close its element; comments without `--`; no `on*` or other attributes). `IslandSsr` attaches the tags as `html_head`, keyed by a hash of the tag so two islands print the same tag once. Comments are printed through an `inline_template` with the filtered text, because core turns every `html_head` item without a `#type` into an `html_tag`, which cannot print a comment.

**Page title (opt-in).** A `<title>` from an island only becomes the page title for components that opt in:

```yaml
thirdPartySettings:
  sdc_islands:
    title: true
```

Without it the title is dropped, so a stray `<title>` in a component never overrides the title metatag sets. The opted-in title travels as an `html_head` item under the key `sdc_islands_title` that prints nothing (`TitleAttachmentsProcessor::attachment()`), not as an attachment type of its own: core renders placeholders inside its attachments processor and only then refuses unknown attachment types, so a custom type from an island in a placeholder would throw. `Render\TitleAttachmentsProcessor` decorates `html_response.attachments_processor` (priority -250, outside core's and BigPipe's processors that render placeholders, independent of the import map decorators at -300 and -200). After they ran, on full pages with a head placeholder, it replaces the text of the first `<title>` in the head with the last island title, escaped.

Limits:

- Islands in placeholders (lazy builders, `#create_placeholder`, single flush) work: `AttachedImportMapProcessor` renders the response's placeholders itself (the way core's processor does) before it consumes `import_maps` and `sdc_islands_modules`; without that, what a placeholdered island attaches reached core's `HtmlResponseAttachmentsProcessor` after the decorator had run and made it throw "You are not allowed to use import_maps, sdc_islands_modules in #attached". The island's import map entries land in the page's one map and its modules are preloaded like any other island's (`ImportMapTest::testIslandInPlaceholder`).
- Head tags and the title are lost for `sdc_islands_defer` fragments and for islands in BigPipe placeholders: those responses have no head placeholder (core's `HtmxRenderer` document only has CSS/JS placeholders). CSS is not lost, it travels as a library. The fragment's own `<title>` (the route title) never reaches the page either, because the deferred swap carries `ignoreTitle:true` (see `modules/sdc_islands_defer/README.md`).
- Preact has no head API; its renderer returns no `head`.

#### 7. Rendering engines

|                                    | Preact / TSX                          | Lit                                                           | Vue                                         |
| ---------------------------------- | ------------------------------------- | ------------------------------------------------------------- | ------------------------------------------- |
| Shared with Canvas code components | Yes, one runtime                      | No                                                            | No                                          |
| Web standards                      | Light DOM, framework components       | Custom elements, Shadow DOM, Declarative Shadow DOM, `<slot>` | Framework components                        |
| Without JavaScript                 | Server HTML, not interactive          | Server HTML incl. shadow DOM, not interactive                 | —                                           |
| Compiles in Drupal                 | Yes (JSX)                             | Yes (TS decorators)                                           | Only render functions/JSX, not `.vue` files |
| SSR maturity                       | Stable                                | `@lit-labs/ssr` (labs)                                        | Stable, not built here                      |
| Built here                         | Counter, signals, all code components | Greeting                                                      | —                                           |

Recommendation: **Preact/TSX** if SDCs and Canvas code components should share code. **Lit** if encapsulation and framework independence matter more; it costs a second renderer. **Not Vue**, because `.vue` files need a JS build step.

#### 8. TypeScript and editor support

`tsconfig.json` holds the framework-agnostic options and the `@sdc-islands/directives` path; renderer modules extend it (`sdc_islands_preact`: JSX and the types of everything Canvas' import map points to, see its README).

#### 9. Reproducing the demo (recipe)

`recipes/sdc_islands_demo` installs `sdc_islands_preact`, `sdc_islands_lit`, `sdc_islands_defer` and their demo modules and contains the code components and pages, verified on a fresh install. See `modules/sdc_islands_preact/modules/sdc_islands_preact_demo/README.md`.

- **Pro:** one command after a site install.
- **Con:** re-exporting needs manual cleanup (see its README), and the recipe applies only once per site.

### Overall assessment

The approach works end to end without a bundler. Drupal stays in charge of compiling, routing, access and caching, and JavaScript components arrive as real HTML. Most of the complexity sits in three places: the SSR sidecar as an extra service, the reliance on Canvas internals, and the missing core import map API. The first is an operations decision; the other two shrink as Canvas and core mature.

It fits sites that want interactive components inside a Drupal-rendered site, where editors work in Canvas and SEO or first paint matter. It does not fit fully decoupled frontends (use Canvas' headless SDKs), or teams that want a conventional bundled build.

### Before production

- Run the sidecar as a supervised service, restart it on deploy, and decide on network isolation (Deno permissions or a container without network).
- Add a CSP nonce or hash for the import map.
- Run type checking in CI (`tsc -p web/modules/custom/sdc_islands/modules/sdc_islands_preact/tsconfig.json --noEmit`).
- Re-test after every Canvas update (island template, `swr` build, import map processor).
- Don't install the demo modules `sdc_islands_demo`, `sdc_islands_preact_demo` and `sdc_islands_lit_demo` (public routes `/sdc-islands/demo`, `/sdc-islands/preact` and `/sdc-islands/lit`), `sdc_islands_benchmark` or `asset_pipeline_benchmark`.
- Install the binaries of the chosen CSS stage in every environment (`lightningcss-cli`, `tailwindcss` via `pnpm install`); the performance form disables a minifier whose binary is missing and the status report warns.
- Deployment, infrastructure and production configuration changes need human sign-off.

## Code structure

One namespace per domain under `src/`:

- **Plugin types** (`SsrTransport\`, `SsrRuntime\`, `IslandRenderer\`, `ClientDirective\`; attributes in `Attribute\`):

  | Plugin type      | Manager service                               | Plugins here (`src/Plugin/`)                                            | In sub-modules                                             | Selection                            |
  | ---------------- | --------------------------------------------- | ----------------------------------------------------------------------- | ---------------------------------------------------------- | ------------------------------------ |
  | `SsrTransport`   | `plugin.manager.sdc_islands.ssr_transport`    | `sidecar` (default)                                                     | `cli` (`sdc_islands_cli_ssr`)                              | `sdc_islands.ssr:transport`          |
  | `SsrRuntime`     | `plugin.manager.sdc_islands.ssr_runtime`      | `node` (default)                                                        | `bun` (`sdc_islands_bun`)                                  | `sdc_islands.ssr:runtime`            |
  | `IslandRenderer` | `plugin.manager.sdc_islands.island_renderer`  | none                                                                    | `preact` (`sdc_islands_preact`), `lit` (`sdc_islands_lit`) | first by `weight` with a source file |
  | client directive | `plugin.manager.sdc_islands.client_directive` | `load`, `idle`, `visible`, `only` (`sdc_islands.client_directives.yml`) | —                                                          | per placement or component default   |

  `IslandRenderer` attribute keys: `extensions`, `ssr_module`, `library`, `weight`, `compiler`, `preserve_markup` (see [Renderer modules](#6-renderer-modules)). Hooks in `sdc_islands.api.php`, among them `hook_sdc_islands_import_map_alter()`.

- **`Component\`**: `ComponentSource` (`sdc_islands.component_source`) finds a component's source file and renderer, for rendering and as a build entry of the asset pipeline; `ClientDirective` (`sdc_islands.client_directive`).
- **`ImportMap\`**: `ImportMap` (`sdc_islands.import_map`) gives the page map plus the entries of `hook_sdc_islands_import_map_alter()`, for attachments and for SSR; `AttachedImportMapProcessor` merges `#attached['import_maps']` into `importmap_polyfill`'s one `<script type="importmap">` and preloads the static module graph (`ModuleGraph`) of the modules in `#attached['sdc_islands_modules']`, which `IslandModules` attaches for every client-side `astro_island` (and `CustomElementSsr` for Lit elements). npm packages are vendored by `asset_pipeline`.
- **`Ssr\`**: `SsrClient` (service `sdc_islands.ssr_client`, decorated by `PayloadCache`) renders through the active transport and runtime plugins; `CircuitBreaker` skips a failing target, for the rest of a request and, after repeated failures, across requests; `SsrBudget` caps the SSR time per page; `SsrFallback` gives a failed render its short-lived cacheability, and `PageCache\SsrFallbackExpiry` makes pages with such a fallback expire from the page cache with its max-age; `DataFetcher` resolves JSON:API requests as sub-requests and refuses routes with the option `_sdc_islands_no_ssr_fetch`; `FetchPolicy` decides which plain `fetch()` URLs it may replay. `HeadTags` filters the head tags of a render result.
- **`Render\`**: `TitleAttachmentsProcessor` sets the page `<title>` from an opted-in island.
- **`Hook\`**: one class per domain: `AssetPipelineHooks` (build entries), `ImportMapHooks` (`@sdc-islands/directives`), `SsrHooks` (plugin reset on uninstall), `RequirementsHooks` (renderers, SSR selection).
- **`Form\`**: `SettingsForm`; renderer modules add their settings in a form alter.
- **`Twig\`**: the SDC bridge (`island()`, altered by `hook_sdc_islands_island_alter()`).
- **`ssr/`**: the JS side: `server.mjs` (sidecar), `pool.mjs`/`worker.mjs` (render threads), `handler.mjs`, `resolve.mjs` (module resolution through the import map), `fetch-scope.mjs`, `head.mjs` (head tags of frameworks to `{tag, attributes, content}`); renderer server modules live in the renderer modules.
- **`js/`**: `directives.ts`, the idle/visible scheduling of all renderers.

## Setup (DDEV)

```sh
pnpm install                       # esbuild for asset_pipeline; Preact/Canvas types for sdc_islands_preact; lit + @lit-labs/ssr for sdc_islands_lit (workspace packages)
ddev drush en sdc_islands sdc_islands_preact sdc_islands_lit sdc_islands_defer -y   # optional: sdc_islands_bun sdc_islands_cli_ssr sdc_islands_virtual_template
ddev drush en sdc_islands_preact_demo sdc_islands_lit_demo -y  # demo pages (and sdc_islands_demo), not for production
ddev restart                       # builds the Bun image, starts the Node and Bun SSR daemons
ddev exec supervisorctl status     # webextradaemons:sdc-islands-ssr[-bun] RUNNING
```

With the demo modules, open `/sdc-islands/demo`: an index that links the installed demo pages. `/sdc-islands/preact` (`sdc_islands_preact_demo`) shows the Preact SDCs, the hydration group and a Canvas-style code component; `/sdc-islands/lit` (`sdc_islands_lit_demo`) shows the Lit custom elements with their upgrade group. Every framework module ships without components; its demo module holds the examples.

To start the Node sidecar manually, without a restart (for the Bun sidecar see [sdc_islands_bun's README](modules/sdc_islands_bun/README.md)):

```sh
ddev exec 'nohup env -i PATH=/usr/local/n/bin:/usr/local/bin:/usr/bin:/bin node --permission --allow-net --allow-worker --allow-fs-read=/var/www/html/web/modules --allow-fs-read=/var/www/html/web/themes --allow-fs-read=/var/www/html/web/sites/default/files --allow-fs-read=/var/www/html/node_modules web/modules/custom/sdc_islands/ssr/server.mjs > /tmp/sdc-ssr.log 2>&1 &'
```

Settings (`settings.php`, all optional):

```php
// Shared secret, sent to the sidecar in the X-SDC-Islands-Secret header. Must
// match the sidecar's SDC_ISLANDS_SSR_SECRET; see "Sidecar environment".
$settings['sdc_islands_ssr_secret'] = getenv('SDC_ISLANDS_SSR_SECRET') ?: NULL;
$settings['sdc_islands_ssr_endpoint'] = 'http://127.0.0.1:3101'; // FALSE disables SSR
$settings['sdc_islands_ssr_endpoint_bun'] = 'http://127.0.0.1:3102'; // per runtime
// Unix sockets instead of TCP: a different absolute path for each runtime.
// $settings['sdc_islands_ssr_endpoint_node'] = 'unix:///tmp/sdc-islands-node.sock';
// $settings['sdc_islands_ssr_endpoint_bun'] = 'unix:///tmp/sdc-islands-bun.sock';
$settings['sdc_islands_ssr_timeout'] = 2;
// Seconds an SSR result stays in the cache bin sdc_islands_ssr. Only the first
// render round is cached, never one carrying prefetched sub-request responses.
$settings['sdc_islands_ssr_payload_cache_ttl'] = 3600;
// esbuild path, ES target, dev mode, minifiers: see asset_pipeline's README.
```

### Sidecar environment

`ssr/server.mjs` reads these environment variables (the DDEV daemons start with an empty environment, so `.ddev/config.sdc-islands-ssr.yaml` passes them explicitly):

- `SDC_ISLANDS_SSR_SECRET`: shared secret. Set, `/render` answers 403 unless the request carries it in `X-SDC-Islands-Secret` (compared in constant time), and the variable is removed from the environment before the render threads start. Unset, any local process can make the sidecar import and run modules from the docroot; it logs a warning at start-up and the status report shows one.
- `SDC_SSR_WORKERS` (default: CPUs − 1, at least 1, at most 4): render threads. Each holds its own module cache (roughly 40 MB with the demo components).
- `SDC_SSR_WORKER_MAX_RENDERS` (default `1000`) and `SDC_SSR_WORKER_MAX_AGE` (seconds, default `600`): a thread is recycled after this many renders or this age, whichever comes first. Every edited component adds a content-hashed module that is never unloaded, and module state a component left behind lives as long as its thread, so both bound that. Each thread's limits are up to 20 % lower, so threads started together are not recycled together. A recycled thread keeps rendering until its successor has started, then finishes its current render and exits: no render fails and capacity does not drop, but the successor imports the renderer and component modules again on its first renders, like a cold start. The sidecar logs `SSR worker N recycled after … renders and …s`. Ten minutes keeps that cost negligible while low-traffic sites, which take days for 1000 renders, still get fresh threads.
- `SDC_SSR_TIMEOUT` (default `1500`): milliseconds per request, waiting for a free thread included. Keep it below `timeout` in `sdc_islands.ssr`.
- `SDC_SSR_HOST`, `SDC_SSR_PORT`: where the default TCP listener binds (localhost, port `3101`; DDEV sets Bun to `3102`).
- `SDC_SSR_SOCKET` (default empty): an absolute Unix-domain-socket path. Any nonempty value selects that listener instead of host/port. A starting daemon refuses to replace a non-socket file or a socket answered by a live daemon, removes a stale socket left by a crash, and removes its own socket on SIGINT/SIGTERM. Node's `--allow-net` remains necessary; under `--permission`, also grant `--allow-fs-read` and `--allow-fs-write` for exactly the socket path (the former is for `lstat`, the latter for bind/unlink), not for all of `/tmp`. Its parent directory must already exist and be writable.
- `SDC_SSR_MAX_BODY`: request body limit for either listener.

To use a secret in DDEV, put it into the git-ignored `.ddev/.env`, which DDEV loads into the web container's environment, and read it in `settings.php` (or `settings.local.php`) as shown above; then `ddev restart`:

```sh
echo "SDC_ISLANDS_SSR_SECRET=$(openssl rand -hex 32)" >> .ddev/.env
```

For Unix sockets in DDEV, add these separate opt-in variables to `.ddev/.env`
and run `ddev restart`:

```sh
SDC_SSR_NODE_SOCKET=/tmp/sdc-islands-node.sock
SDC_SSR_BUN_SOCKET=/tmp/sdc-islands-bun.sock
```

The daemon commands expand these values in a shell, so use paths without
spaces or shell metacharacters.

`.ddev/config.sdc-islands-ssr.yaml` passes each to its own daemon as
`SDC_SSR_SOCKET`; the Node command grants filesystem access only to its
selected socket file. Use the matching per-runtime settings shown above
(`unix:///tmp/sdc-islands-node.sock` and `unix:///tmp/sdc-islands-bun.sock`).
Omit either variable to keep that runtime on its default TCP port. Changing the
admin endpoint alone cannot make an existing TCP daemon listen on a socket.
Both sides run inside DDEV's web container, but PHP still needs ext-curl: the
included PHP CLI currently has no cURL extension, so these DDEV daemon settings
are ready for a PHP image with that capability, not a workaround for its absence.

Set both sides or neither: a sidecar with a secret rejects a Drupal without one, and every component then renders client-only. On other environments, give the sidecar's service (systemd unit, container) the variable and Drupal the same value, from the environment or a secrets store, never in exported config.

`ddev exec node web/modules/custom/sdc_islands/tests/ssr/check-sidecar.mjs` (add `--bun` for Bun) starts its own sidecars on a spare TCP port and a Unix socket with a random secret and checks them with the fixtures in `tests/ssr/fixtures/`, rendered by the Preact renderer of `sdc_islands_preact` (it needs the files, not the module enabled; renderers below a `tests/` or `fixtures/` directory are refused): concurrent renders with different import maps resolve through their own map, 20 TCP renders all succeed while the threads are recycled (it runs with `SDC_SSR_WORKER_MAX_RENDERS=3`), requests without or with a wrong secret get 403, real HTTP health and render calls over the Unix socket succeed, a socket answered by a live daemon is left untouched, a stale socket left by a crashed daemon is recovered, and graceful shutdown removes the socket file. It does not use the running daemons: their render threads would keep modules linked with the check's minimal import map until they are recycled.

Config `sdc_islands.ssr`:

- `transport` (default `sidecar`) and `runtime` (default `node`): plugin IDs, see "Transports and runtimes".
- `timeout` (default `2`): seconds per island; a slower render falls back to client-only.
- `page_budget` (default `6`): seconds one page may spend in server rendering in total; once used up, the remaining islands render client-only.
- `breaker_ttl` (default `30`): seconds a runtime that failed in three requests in a row is skipped before one request tries it again.
- `fetch_replay`, `fetch_prefixes`: which plain `fetch()` URLs `DataFetcher` may prefetch; see `sdc_islands_preact`'s README ("Data fetching").

The Canvas code component toggle is `sdc_islands_preact.settings:code_components`.

Config `sdc_islands.ssr_runtime.node` (and `sdc_islands_bun.settings`): `executable` (a name looked up in `PATH` or an absolute path, run by the CLI transport) and `sidecar_endpoint` (defaults `http://127.0.0.1:3101` / `:3102`; an absolute Unix socket uses `unix:///absolute/path/to.sock` as described above).

With `drush cset`, pass booleans as YAML (`ddev drush cset --input-format=yaml sdc_islands.ssr fetch_replay false`); a plain `false` reaches the config as the string `"false"`, which the boolean schema casts to `true` on save.

German UI strings live in `translations/de.po`. Locale imports it once through the `interface translation` keys in `sdc_islands.info.yml` (`ddev drush locale:check && ddev drush locale:update`); `locale:update` skips it afterwards, so re-import changes with `ddev drush locale:import de modules/custom/sdc_islands/translations/de.po --type=not-customized --override=not-customized && ddev drush cr`.

## Writing components

A component is an SDC whose `NAME.twig` calls `{{ island() }}` next to a source file of a renderer module: Preact (`NAME.tsx`/`NAME.jsx`) see `modules/sdc_islands_preact/README.md`, Lit (`NAME.ts`) see `modules/sdc_islands_lit/README.md`.

npm packages for the browser are declared with an `importmap` key on a library in `MODULE.libraries.yml` (core's format, via `importmap_polyfill`), pointing into the module's `node_modules`; `asset_pipeline` vendors them into public files. See the `preact_signals` library of `sdc_islands_preact`.

### Translations

Island code translates with the **global** `Drupal.t()` and `Drupal.formatPlural()`, exactly like Drupal's own JavaScript, in every framework and both on the server and in the browser. The counters of the demo modules show it:

```tsx
<button>{Drupal.t('Add one')}</button>
<output>{Drupal.formatPlural(count, 'Clicked once', 'Clicked @count times')}</output>
```

- **Literal strings only.** Locale finds strings with a regex over the source (`_locale_parse_js_file()`): the arguments must be single- or double-quoted literals (concatenated with `+` is fine), context as `{ context: 'literal' }`. Template literals, variables, `const { t } = Drupal` or a wrapper function are not found and stay English. German goes into the module's `translations/de.po` (`msgid`, plural entries with `msgid_plural`/`msgstr[0]`/`msgstr[1]`), imported as described in Setup.
- **Templates.** Vue templates, Svelte markup, JSX and Lit templates can call them directly. For Vue, `sdc_islands_vue`'s `build/transform.mjs` makes `Drupal` a `<script setup>` binding (see its README).
- **Render time only.** Call them while rendering, not at module top level: a server worker evaluates a module once and keeps it, and outside a render there are no translations: a top-level call prints the English source string on the server, the translation in the browser, and hydration mismatches.
- **How strings are found.** After every build, `AssetPipelineHooks::assetPipelineBuild()` (`hook_asset_pipeline_build()`) runs locale's parser over every JS/TS/JSX/TSX/Vue/Svelte source the build read (not `node_modules`), so the strings get `javascript` locations under their source paths, and invalidates locale's JavaScript translation files. Library JavaScript needs none of this: locale parses it from `hook_js_alter()` by its source path, before `asset_pipeline` swaps in the compiled file, so minification never matters.
- **Browser.** Locale's translation file (`window.drupalTranslations`) is a dependency of `core/drupal`, which the island runtimes already pull in (`canvas/astro.hydration`, `sdc_islands_lit/lit_upgrade`, `sdc_islands_defer/markup`). It is a classic script and runs before any island module, so `Drupal.t()` is translated at hydration.
- **Server.** `ssr/drupal.mjs` installs a `Drupal` global in each SSR thread (a port of core's `t`, `formatPlural`, `formatString`, `checkPlain`). `IslandSsr` and Lit's `CustomElementSsr` add `translations` to the payload: `IslandTranslations` looks up the strings located in the island's sources (the source and its static imports, `AssetUrlResolver::sources()`) in the interface language, plus the plural formula and `locale_custom_strings_*` overrides, in the shape of `window.drupalTranslations`. `handler.mjs` renders inside that scope (AsyncLocalStorage, like `fetch-scope.mjs`). The island varies by `languages:language_interface` and carries the `locale` cache tag.
- **Limits.** Strings only reached through dynamic `import()` are not in the server payload (they are in the browser file). Islands without `#sdc_source` (Canvas code components) get no server translations. `drupalSettings` is not available in components; pass what they need as props.

## Removal

1. Uninstall the sub-modules first: `sdc_islands_preact_demo`, `sdc_islands_lit_demo`, `sdc_islands_demo`, `sdc_islands_benchmark`, `sdc_islands_preact`, `sdc_islands_lit`, `sdc_islands_defer`, `sdc_islands_cli_ssr`, `sdc_islands_bun`, `sdc_islands_virtual_template`. Uninstalling the module of the selected transport or runtime resets `sdc_islands.ssr` to `sidecar` / `node` (`SsrHooks::modulesUninstalled()`).
2. Replace or remove components whose `NAME.twig` calls `{{ island() }}`: without this module the Twig function does not exist.
3. Uninstall `sdc_islands`. Its config (`sdc_islands.ssr`, `sdc_islands.ssr_runtime.node`) and the cache bin `sdc_islands_ssr` go with it.
4. Stop and remove the SSR daemons (`.ddev/config.sdc-islands-ssr.yaml`, `.ddev/web-build/Dockerfile.bun`) and the `sdc_islands_ssr_*` keys in `settings.php`.

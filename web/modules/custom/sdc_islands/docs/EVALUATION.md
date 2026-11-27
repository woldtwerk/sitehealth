# Frontend without a bundler: evaluation and PoC

> **Historical:** written during the proof of concept; the current structure is described in [../README.md](../README.md). Names below describe the state at the time; the fixture paths point to where the files are now.

Status: proof of concept, 2026-11-13. Drupal 11.4.12, Canvas 1.12.0, PHP 8.5, FrankenPHP, Node 24 (DDEV web container).

## Recommendation in short

| Question                        | Answer                                                                                                                                                                                                      |
| ------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Who compiles?                   | Drupal. It runs the **esbuild** binary (a static Go executable, no Node at compile time) at render time, one source file → one ES module, with content-hashed URLs.                                         |
| How are modules resolved?       | **One import map** per page, built from `*.importmap.yml` files (shaped like the draft core change record), merged with Canvas' map.                                                                        |
| SSR scope                       | **Per SDC (component level)**, not the whole theme. Twig stays responsible for the page, regions, fields, forms and cacheability.                                                                           |
| Theme engine?                   | **No, not now.** Core 11.4 makes a hybrid Twig/TSX engine technically possible (see below), but it would mean SSR calls for every template and serialising render arrays.                                   |
| SSR for Canvas code components? | **Yes, it works in the PoC.** A pre_render around Canvas' `astro_island` renders server-side; Canvas' unchanged Astro client then hydrates instead of rendering.                                            |
| Engine                          | **Preact/TSX** if SDCs and Canvas code components should share code (one runtime, one SSR path). **Lit** if web-standard encapsulation (custom elements, Declarative Shadow DOM) matters more. **Vue: no.** |
| SSR runtime                     | **Node sidecar** with a web-standard `fetch(Request)` handler for now. For hardening or production, consider **Deno** (native import maps, network permissions).                                            |

## What the PoC does

```
SDC  counter/ (component.yml, counter.tsx, format.ts → one-line Twig synthesized)
SDC  greeting/ (component.yml, greeting.ts → one-line Twig synthesized)
Canvas code component → #type astro_island (fixture: modules/sdc_islands_preact/modules/sdc_islands_preact_demo/fixtures/code-component.jsx)

            ┌────────────── Drupal (PHP) ──────────────┐
 .ts/.tsx → │ Compiler: esbuild stdin→stdout, per file │ → public://sdc_islands/js/name.<hash>.js
            │ ImportMap: *.importmap.yml + Canvas map  │ → <script type="importmap"> (exactly one)
            │ IslandSsr / CustomElement pre_render ────┼─ HTTP → ssr/server.mjs (Node, localhost)
            └──────────────────────────────────────────┘      resolves modules via the same import map
Browser: Canvas/Astro island hydrate() (Preact) · lit-element-hydrate-support (Lit, DSD)
```

Verified (see README for commands):

- Anonymous `curl` returns server markup for all three components. Preact renders light DOM inside `<canvas-island client="load">`; Lit renders `<template shadowrootmode="open">`.
- There is exactly one import map, placed first in `<head>` before any modulepreload or module script.
- Browser: all three hydrate and reuse the server DOM nodes (identity checked). Clicks update state and the console shows no errors or warnings.
- Changing only the imported `format.ts` gives `counter.tsx` a new URL and new server output. Reverting brings back the old, identical URL (content addressing).
- With the sidecar stopped, the page still returns 200. Islands fall back to Canvas' original `client="only"` and the Lit element to plain host plus light DOM, then upgrade client-side.
- Performance: a warm SSR call takes about 2 ms per component (direct). Demo page uncached by SSR: about 160 ms; with SSR results cached: about 60 ms.

Real Canvas code component (`modules/sdc_islands_preact/modules/sdc_islands_preact_demo/fixtures/canvas/create-demo.php`): it creates the `js_component` `sdc_ssr_teaser`, compiled with the editor's swc settings, and a published Canvas page with two instances.

- Anonymous HTML has the server markup in `<canvas-island client="load">`. Both instances hydrate the same DOM nodes, and there are no console messages.
- Re-saving the component with changed JSX produces a new `assets://astro-island/<hash>.js`, and the page immediately shows the new server output (Canvas' cache tags invalidate it).
- In the Canvas editor (`/canvas/editor/canvas_page/2`) the preview islands stay `client="only"` with `data-canvas-preview`, so SSR is skipped as intended, and no console errors occurred.

## 1. Compiling inside Drupal

| Option                             | Verdict                                                                                                                                                                                                   |
| ---------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **esbuild** (chosen)               | Single static binary, stdin/stdout transform, ts/tsx/jsx, decorators, minify, sourcemaps, about 1 ms per file. Already in the pnpm catalog. Cannot do type checking (use `tsc --noEmit` in CI or editor). |
| tsgo (reference `asset_optimizer`) | Correct TS semantics, but no minify. In the reference it needed temp files in the source tree, one process per file, and it ignored `jsx`.                                                                |
| swc / oxc                          | Comparable to esbuild, but no stable single-binary CLI transform with the same ergonomics. Could replace esbuild behind the same `Compiler` class.                                                        |
| Bun / Deno transpiler              | Would make the JS runtime a compile-time dependency too. Fine if Deno becomes the SSR runtime anyway.                                                                                                     |
| Pure PHP                           | No viable TS/JSX transformer.                                                                                                                                                                             |

Defects of the reference module (`/tmp/drupal/asset_optimizer`) that the PoC fixes:

1. **Stale transitive imports.** The reference named files by the source's own path and mtime, so `a.ts` kept pointing at the old `b.ts`. The PoC hashes the _rewritten output_ bottom-up and stores content fingerprints of all transitive dependencies. mtime alone was also not enough in testing: two saves within one second went unnoticed.
2. **Raw TypeScript fallback.** On compile errors the reference served the uncompiled source. The PoC drops the asset and logs the error.
3. **Site-wide preprocessing.** The reference turned on aggregation for _every_ JS file with attributes, which would break Canvas' `type: module` libraries. The PoC touches only `.ts/.tsx/.jsx/.mts`.
4. **Temp files.** The reference wrote them into module and theme directories at request time. The PoC uses no temp files.
5. **Staleness through the asset resolver cache.** `hook_js_alter` results are cached, so compiling there goes stale until `drush cr`. The PoC compiles in a decorator of `asset.js.collection_renderer`, at render time.
6. **Module identity.** Compiled modules are emitted as `external` assets, so core appends no `?v=` query. The query-less URL is the one every import uses, so each module is evaluated once.

Constraints:

- Per-file modules, no bundling. The browser loads the native module graph (HTTP/2 or 3 plus modulepreload). Import cycles between local files are rejected, because content hashes cannot be self-referential.
- JSX runtime: `react/jsx-runtime` (automatic) is the same as Canvas' swc setup. Canvas' import map maps it to Preact, so SDC islands and code components share one Preact instance.

## 2. Import maps

- Core: issue #3398525 is still _Needs work_ (status as of Nov 2026). Change record 3413613 is a draft (`MODULE.importmap.yml` with `imports`/`scopes`/`path`).
- Canvas already ships its own processor (`ImportMapResponseAttachmentsProcessor`) and the `#attached['import_maps']` shape. A second map is not an option: one map is required for module identity, and Firefox still gates multiple maps behind a flag.
- PoC: `ImportMapAttachmentsProcessor` decorates outside Canvas' processor. It consumes the same attachment key and emits **one** map as the first element in `<head>`, so Canvas islands and our components merge. It skips trailing-slash (prefix) entries for modulepreload. Canvas would preload them, which is not possible for directories. This becomes obsolete once core's API lands; Canvas has the same `@todo`.
- npm packages: `package:` entries copy the ESM package from the extension's `node_modules` to `public://sdc_islands/vendor/<pkg>@<version>/`, comparable to `importmap-rails` pins. Prefix entries (`lit/`) cover subpaths.
- Open points:
  - Canvas' map preloads all of its approximately 20 dist files on every page with an island. Solved here: only the static imports of the modules islands start are preloaded (`ModuleGraph`).
  - The map is inline, so a strict CSP needs a nonce or hash.
  - The map is only attached on pages that render our components. A global page attachment would preload everything everywhere.

## 3. SSR scope: SDC vs. whole theme vs. theme engine

**SDC level (recommended, implemented).** The SDC remains a normal SDC: `component.yml` schema, slots, Canvas-placeable, Twig fallback. For a component with a `.tsx`/`.ts` sibling, its one-line delegation (`{{ sdc_island() }}` or `{{ sdc_custom_element('tag') }}`) is synthesized in memory, because SDC requires a Twig template (`Component.php:52`); no `.twig` file is shipped, and a real `.twig` file still wins. Slots are rendered by Drupal first and passed as HTML (Astro's `<astro-slot>` convention or Lit light DOM). Cacheability bubbles through Drupal's normal render pipeline, and SSR results are cached by payload. Every SDC placed through Canvas' SDC source gets SSR for free.

**Whole theme.** You would have to re-implement or delegate _every_ template, including module and core templates (forms, views, fields, status messages), and lose the Twig helpers (`attach_library`, `|t`, `url()`, `{{ content|without }}`, `create_attribute`). There is no gain over SDC islands for pages that are mostly server-rendered content.

**Theme engine.** Core 11.4 introduced service-based engines (`ThemeEngineInterface::theme()/renderTemplate()`, tag `theme_engine`; see `TwigThemeEngine`). A hybrid engine could render `*.html.tsx` where it exists and delegate everything else to Twig. That is about one class, but:

- every TSX template becomes an SSR round trip,
- `$variables` (render arrays, `Attribute`, `Url`, `Markup`) must be pre-rendered and serialised,
- there is no hydration story at template level (server-only output),
- theme debug and suggestions behave differently.

Conclusion: worth revisiting only for "server-only TSX templates" once the SDC approach has matured. It is not needed for the requirements.

## 4. Canvas code components

How they work today:

- JSX is written in the Canvas editor and compiled in the browser with `@swc/wasm-web` (TSX, React automatic runtime, ESM, es2015). The compiled JS is stored in the `js_component` config entity and served from `assets://astro-island/<hmac>.js`.
- Runtime: Preact plus `preact/compat` aliased as `react`, delivered through Canvas' import map.
- Rendering: `#type astro_island` → `<canvas-island client="only">`. This is client-only, and `#markup` is empty.
- Canvas is already moving towards SSR-capable components: ADR 0021, the headless React or Astro frontends, `useJsonApiClient()`, and SWR fallback data.

SSR in the PoC (`IslandSsr`, via `hook_element_info_alter`):

1. A pre_render runs before `AstroIsland::preRenderIsland()`. It renders slots to HTML once, builds the import map (page map plus Canvas global and scoped imports plus the server-only `preact-render-to-string`), calls the sidecar, and injects the markup through a Twig context variable (never into template source).
2. A post_render runs after it and sets `client="load"`. Canvas' bundled Astro Preact client then calls `hydrate()` instead of `render()`. The render-blocking scripts inside the island are dropped, because with server markup there is nothing left to block.
3. The renderer mirrors Canvas' `client.js` slot handling (`<astro-slot>`), so hydration matches.

What was reused from Canvas and Astro, as suggested:

- the `astro_island` element and `canvas-island`/Astro hydration,
- Canvas' Preact build and `preact-render-to-string` (both from `packages/astro-hydration/dist`, so server and browser execute the _same_ Preact file),
- the `import_maps` attachment shape,
- Astro's renderer contract (`renderToStaticMarkup`).

Not reused: `dist/astro/server.js`. It is not self-contained (it needs zod, html-escaper and other externals) and is not needed.

Risks:

- Components that touch `window` or `document` while rendering or loading the module fail SSR. They fall back to client-only automatically, but every editor-authored component is now a candidate.
- Data fetched with `useJsonApiClient()` + `useSWR` or with `useFetch()` is in the server markup: Drupal fetches it with the user's access rights and passes it as SWR fallback data (see the README, "Data fetching"). A plain `fetch()` is replayed during the render, but only for same-origin `GET`/`HEAD` requests below the configured prefixes (`src/Ssr/FetchPolicy.php`); everything else, and every `useEffect` fetch, still loads in the browser only. Non-JSON:API prefetches add the `user` cache context, so a page rendered for one role is not served to another.
- **Security:** SSR of editor-written code means _server-side_ code execution by anyone with permission to edit code components. That is a higher trust level than browser XSS.
  - The sidecar runs with `node --permission` and `env -i`. It can only read `web/modules`, `web/themes`, the public files directory and `node_modules/`. In testing, reading `settings.php`, file writes and `child_process` were all denied.
  - Module loading is confined to the docroot, and import map targets must be root-relative (no `data:`, `file:` or remote URLs).
  - It listens on 127.0.0.1 only, without authentication.
  - Global `fetch()` is disabled in the sidecar outside a render. Inside a render it is replaced by a per-render replayer (`AsyncLocalStorage`), which answers only URLs Drupal prefetched and records the rest for the next round; the policy above decides what Drupal may fetch. Code under the docroot cannot import `node:` builtins, so component code has no direct network or file access from Node APIs. Node 26's permission model can restrict the network, but `--allow-net` (needed to listen) is all-or-nothing, and other modules' source files remain readable.
  - For production: Deno (`--allow-read=<docroot> --allow-net=127.0.0.1`), or a container without network access, or SSR only for code components from trusted roles.

## 5. Rendering engines

|                        | Preact / TSX                                           | Lit                                                                                                                                                                                                         | Vue                                                                                                                                 |
| ---------------------- | ------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| Compile in Drupal      | esbuild (JSX)                                          | esbuild (TS decorators); no compile needed for plain JS                                                                                                                                                     | `.vue` SFCs need `@vue/compiler-sfc` (a JS runtime at compile time). esbuild cannot do it. Only render functions or JSX would work. |
| Runtime in browser     | Canvas' Preact (~4 kB), already on Canvas pages        | Lit (~6 kB) vendored via import map                                                                                                                                                                         | Vue (~35 kB), plus the runtime compiler if templates are strings (needs CSP `unsafe-eval`)                                          |
| SSR                    | `preact-render-to-string`: pure JS, sync, any runtime  | `@lit-labs/ssr` (still "labs"), needs a DOM shim and Node conditions; produces DSD                                                                                                                          | `@vue/server-renderer`: any runtime                                                                                                 |
| Hydration              | Canvas/Astro island, unchanged                         | `lit-element-hydrate-support` loaded before Lit; per element, no island wrapper                                                                                                                             | own island client needed                                                                                                            |
| Web standards          | Light DOM, framework component model                   | Custom elements, Shadow DOM, DSD, `<slot>`, works without JS                                                                                                                                                | Framework component model                                                                                                           |
| Twig slots             | HTML strings as `<astro-slot>`                         | Light DOM into `<slot>`, the most natural fit                                                                                                                                                               | `v-html` or a wrapper                                                                                                               |
| Canvas code components | **same engine**                                        | no (Canvas compiles JSX to Preact)                                                                                                                                                                          | no                                                                                                                                  |
| PoC findings           | Worked first time; shares module instances with Canvas | Props must be attributes (property bindings are not hydrated). The long-running SSR process needs tag re-activation after edits (handled). DSD and light DOM work, and the element also renders without JS. | not built                                                                                                                           |

**Decision hinge:** should SDCs and Canvas code components share components or code?

- Yes: use Preact/TSX for everything. There is one runtime, one SSR renderer, one hydration path, and an SDC can import a code component's helper and vice versa.
- No, and web-standard encapsulation, progressive enhancement and framework independence matter more: use Lit for SDCs and accept two renderers. Canvas code components stay Preact. Both coexist in the PoC with one import map.

## 6. SSR runtime options

| Option                                                                       | Pros                                                                                                                  | Cons                                                                                                                             |
| ---------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| **Node sidecar** (PoC)                                                       | Already in DDEV; supports all engines; `module.registerHooks` resolves through the page's import map; about 2 ms warm | Extra daemon (DDEV `web_extra_daemons`; systemd or a container in production); permission model has no network restriction on 24 |
| Deno sidecar                                                                 | Native import maps, TS, web standards, fine-grained permissions incl. net                                             | Not installed in the container; Lit SSR needs Node-compatible conditions (Deno supports npm:)                                    |
| Bun sidecar                                                                  | Fast, `Bun.serve` with fetch handler                                                                                  | Weaker isolation story                                                                                                           |
| Process per request                                                          | No daemon                                                                                                             | 30–50 ms startup per call; only tolerable with aggressive caching                                                                |
| PHP FFI + QuickJS                                                            | In-process, FFI is enabled here                                                                                       | Module loader glue in C callbacks, ZTS and FrankenPHP threading risks, about 20–50× slower than V8, Lit SSR impractical          |
| FrankenPHP Go extension (esbuild Go API plus a JS engine via wazero/QuickJS) | In-process compile and SSR, no daemon                                                                                 | You build and ship your own FrankenPHP binary; immature                                                                          |

The server (`ssr/server.mjs`) answers with a plain `fetch(Request): Response` handler, which Bun and `deno serve` accept directly, and renders `ssr/handler.mjs`'s `render()` in `worker_threads`. Only `resolve.mjs` (the Node module hook) is Node-specific.

## 7. Before production

- Run the sidecar as a supervised service. The page degrades gracefully when it is down: a circuit breaker shared across requests, a per-page SSR time budget and a 0.2 s connect timeout; the client-only fallback of a missing answer is cached for 60 s at most (a component's own error is cached like a render).
- Purge old `public://sdc_islands/js/*` files and restart the sidecar on deploy, so its module cache does not grow.
- Use CSP nonces for the inline import map.
- Pre-compile on deploy, for example with a Drush command that renders all SDCs, so the first visitor doesn't pay for compiling.
- Add type checking in CI (`tsc --noEmit`). Preact types are not installed yet: `counter.tsx` is excluded from the root `tsconfig` include pattern (`*.{js,ts}`).
- Any deployment or change to production infrastructure (daemon, CSP, purge jobs) needs human approval.

## Licenses (not legal advice; have qualified people review)

- esbuild: MIT.
- Lit, `@lit-labs/*`: BSD-3-Clause.
- Preact, preact-render-to-string, Astro: MIT.
- Drupal Canvas: GPL-2.0-or-later.

The PoC _loads_ Canvas' dist files rather than copying them. The vendored Lit files are copied into public files together with their license headers.

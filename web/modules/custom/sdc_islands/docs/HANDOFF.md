# Handoff: sdc_islands (state of 2026-11-16)

> **Historical:** written during the proof of concept; the current structure is described in [../README.md](../README.md). Names and paths below describe the state at the time, except for runnable commands, which were updated to the current module layout.

Handoff from a Claude Code session to opencode. Read this first, then `README.md` and `docs/EVALUATION.md` in this module.

> **Step 2a-2 of the split (2026-11-18):** the minifiers, the performance form, the browserslist handling and Tailwind moved to `asset_pipeline` (Minifier and CssPreprocessor plugin types; sub-modules `asset_pipeline_lightningcss` and `asset_pipeline_tailwind`); `workspace_tailwindcss_cli` was deleted, `frankenphp/benchmark.php` became `asset_pipeline/modules/asset_pipeline_benchmark/scripts/minifier-benchmark.php` and `frankenphp/compare.php` moved to `asset_pipeline/modules/asset_pipeline_frankenphp/frankenphp/`. The minifier notes below are history; `asset_pipeline/README.md` is current.

## 1. Where things stand

- **Branch:** `feat/frankenphp-esbuild-extension`, last commit `37c6250 feat: :sparkles: compile with esbuild in-process via a FrankenPHP extension` (pushed). It builds on `docs/sdc-islands-summary` (`44fb0c3`), which builds on `main` (`a69bf63`).
- **Everything below is uncommitted** (working tree only, by the user's choice). `git status` shows it all, plus `AGENTS.md`, which the DDEV post-start hook changes. Never commit `AGENTS.md`.
- **The last step (CSS processor choice, section 6) was stopped mid-way.** It is finished now: benchmark, site verification, docs and the remaining code fixes are done. See section 6.

## 2. Rules for continuing

These come from the project `CLAUDE.md`/`AGENTS.md` and the user's own instructions:

- **Runner:** DDEV (`ddev drush`, `ddev composer`, `ddev exec …`). Never `cd` to reach a file; use absolute paths or `ddev exec -d`.
- **Language:** code, comments and `t()` source strings in English. German UI text goes in `translations/de.po`.
- **Domain-driven code:** the user prefers it. Propose larger splits before doing them.
- **Commits:** only when the user asks.
  - In Willi Woldt's name, with his git config (`woldtwerk <woldt.willi@gmail.com>`), and in English.
  - Message style like the git log: `feat: :sparkles: …`, `docs: :memo: …`.
  - **No AI co-author line.**
  - The pre-commit hook runs `vp check --fix`.
  - On the default branch, create a branch first.
- **Snapshots:** take a DB snapshot (`ddev snapshot --name <feature>`) before changing config or data.
- **Booleans with `drush cset`** need `--input-format=yaml`. A plain `false` is saved as TRUE.
- **Tests:** few, risk-based, unit where possible. No UI tests.
- **Human approval required** for production-critical actions (deployments, DB migrations/updates on prod, deletions). Update hooks 11001–11003 must run on every environment (`drush updb`).

## 3. Environment

- **Stack:** Drupal 11.4.12, Canvas 1.12, Mercury front-end theme, Gin admin theme. PHP 8.5 ZTS on FrankenPHP 1.13.5.
- **Custom FrankenPHP build** with the Go extension `sdc_islands_esbuild` (now `asset_pipeline/modules/asset_pipeline_frankenphp/frankenphp/sdc_islands_esbuild.go`), built by `ddev frankenphp-build`.
  - The wrapper `/usr/local/bin/frankenphp` prefers `.ddev/frankenphp-sdc/frankenphp`; delete that directory to go back to the packaged binary.
  - Drush runs outside FrankenPHP and always uses the esbuild binary (fallback). Run scripts that need the extension like this: `ddev exec frankenphp php-cli vendor/bin/drush.php php:script <file>`.
- **SSR sidecar:** Node 26 (`ssr/server.mjs`), started as a DDEV daemon (`.ddev/config.sdc-islands-ssr.yaml`, `--permission` with `--allow-net` and `--allow-worker`; renders run in a worker pool, optionally authenticated with `SDC_ISLANDS_SSR_SECRET`).
- **Local site state:**
  - JSON:API is on.
  - Front page is `/demos`. Revert with `ddev drush cset system.site page.front /home`.
  - JS/CSS aggregation is on.
  - `workspace_tailwindcss_cli` is **enabled**.
  - `sdc_islands.settings`: `esbuild_js_optimizer: true`, `css_minifier: lightningcss`, `ssr_code_components: true`.
- `sdc_islands.settings:css_browserslist` is empty, so Lightning CSS minifies with its own `defaults` targets (the largest output; see section 7). Set targets in the "Browser targets" textarea on the performance page, or ship a `.browserslistrc`, which then wins and makes the textarea read-only.
- **DB snapshots**, oldest first (restore with `ddev snapshot restore <name>`):
  - `before-sdc-recipe-test`
  - `sdc-esbuild-js-optimizer`
  - `sdc-ssr-css-settings`
  - `sdc-islands-settings`
  - `sdc-islands-de`
  - `sdc-css-processors` (taken right before the CSS processor step)
- **PHPUnit:** `drupal/core-dev` cannot be installed, because every 11.4 version requires `drupal/coder ^8.3`, while the project has `^9.0`. Instead, the test subset was added to require-dev: `phpunit/phpunit ^11.5.50`, `phpspec/prophecy(-phpunit)`, `mikey179/vfsstream`, `behat/mink`.
  - `sebastian/diff` moved from 7.0.1 to 6.0.2.
  - All added packages are MIT or BSD-3.
  - **Open:** switch to core-dev with a coder downgrade? That's the user's decision.

## 4. Module structure (after the domain split)

Compiling (transpiler plugins, esbuild incl. the FrankenPHP extension, `StdioProcess`, `TsconfigReader`, the build step and manifest, npm package vendoring) moved to `asset_pipeline` in step 2a-1; see its README.

| Namespace                                                 | Responsibility                                                                                                                                                                                       |
| --------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ImportMap\`                                              | `ImportMap` (Canvas' map for attachments, the full map for SSR), `CanvasImportMapProcessor` (merges Canvas' map into `importmap_polyfill`'s one `<script type="importmap">`).                        |
| `Ssr\`                                                    | `SsrClient` (sidecar), `DataFetcher` (JSON:API sub-requests with the user's access), `IslandSsr` (pre/post render of Canvas `astro_island`).                                                         |
| `Optimizer\Js\EsbuildJsOptimizer`                         | Replaces core's JS minifier (Peast) for marked assets; falls back to core.                                                                                                                           |
| `Optimizer\Css\`                                          | `CssOptimizer` (extends core `CssOptimizer`, decorates `asset.css.optimizer`, outer decorator), `CssMinifierInterface`, `EsbuildCssMinifier`, `LightningCssMinifier`, `Browserslist`. See section 6. |
| `Hook\`                                                   | `AssetHooks` (js_alter/css_alter markers, library_info_build), `ImportMapHooks`, `AssetPipelineHooks` (build entries), `SsrHooks`, `PerformanceFormHooks`, `RequirementsHooks`.                      |
| `Form\SettingsForm`, `EventSubscriber\SettingsSubscriber` | Settings page `/admin/config/development/sdc-islands`. The subscriber invalidates `library_info`/`rendered` when a setting changes, whether through a form, `drush cset` or a config import.         |
| `Twig\`, `Element\`, `Controller\`                        | `sdc_island()` / `sdc_custom_element()`, the Lit render element, the demo routes `/sdc-islands/demo` (index), `/sdc-islands/preact` and `/sdc-islands/lit`.                                          |

Service IDs were kept through the split (`sdc_islands.import_map`, …), except the compiler services, which are asset_pipeline's now. New services: `sdc_islands.component_source`, `sdc_islands.js_optimizer`, `sdc_islands.css_optimizer`, `sdc_islands.css_minifier.(esbuild|lightningcss)` (tag `sdc_islands.css_minifier`), `sdc_islands.browserslist`, `sdc_islands.settings_subscriber`.

## 5. Finished and verified features

1. **Esbuild split + `format` option.**
   - TS output is byte-identical in both paths; compiled URLs are unchanged.
   - `compare.php`: TS 24/24, classic scripts (`core/misc/*.js`, Format::Preserve) 32/32, stylesheets 847/847.
2. **esbuild as core's JS minifier.**
   - Toggle on the performance page ("JavaScript mit esbuild minifizieren").
   - **Stale-aggregate fix:** core names aggregates by a hash over the asset arrays (`AssetGroupSetHashTrait`), not over the optimizer, and `deleteAll()` only removes files older than 45 days. `AssetHooks::jsAlter` therefore sets the marker `sdc_minifier => esbuild`, which gives esbuild aggregates their own URLs. Switching back gives the old URLs and byte-identical files.
   - The optimizer minifies only marked assets. On any `RuntimeException` (incl. a binary timeout) it falls back to core. Assets with a BOM or `charset` go to core.
   - Checked in the browser with aggregation on: front end, node form with CKEditor 5, menu tabledrag, Canvas editor; no console errors.
3. **Settings + subscriber.** Update hooks 11001 (create the config), 11002 (new keys), 11003 (`esbuild_css_optimizer` bool → `css_minifier` string). Switching takes effect without `drush cr`, through the form, `drush cset` or a config import.
4. **SSR toggle for Canvas code components** (`ssr_code_components`, settings page).
   - Detection: `isset($element['#machine_name'])`. Only Canvas `JsComponent::build()` sets it; `sdc_island()` does not.
   - OFF: the element stays exactly as Canvas builds it (`client="only"`, no sidecar call). SDC islands stay server-rendered either way.
   - The config is a cacheable dependency of every code component island.
5. **German translations:** `translations/de.po`, 39 strings (`msgfmt --check` clean).
   - First import: `ddev drush locale:check && ddev drush locale:update`.
   - Re-import: `ddev drush locale:import de modules/custom/sdc_islands/translations/de.po --type=not-customized --override=not-customized && ddev drush cr`. The path is relative to `web/`.
   - On, Off and "Drupal core" are deliberately not in the .po, because core already translates them.
6. **Domain split (section 4)**, verified as behaviour-neutral: pages, import map md5, compiled and aggregate URLs, SSR markup and the status report are identical; phpstan 269 → 269; phpcs 29 → 28.
7. **Demo split into three pages** (uncommitted, for review):
   - `/sdc-islands/demo` is now an index (lead plus a navigation, no component), `/sdc-islands/preact` carries the Preact specimens, the `clients` group and the code component, `/sdc-islands/lit` the greeting and the `lit_clients` group.
   - `DemoController` keeps one page builder and the `specimen()` helper, so the specimen definitions exist once.
   - Verified: all three routes 200; Preact 9 `canvas-island` (1 only, 6 load, 1 idle, 1 visible), Lit 5 `shadowrootmode` and 5 `data-sdc-upgrade` (one `only`); one import map per component page, none on the index; no Lit markup on the Preact page and no island markup on the Lit page; `ddev exec -s viteplus vp run typecheck` unchanged (only the pre-existing `js/swr.ts` error).

## 6. Unfinished: CSS processor choice (stopped mid-way)

**Decisions approved by the user:**

- **Two stages:**
  1. Tailwind sources (`@import "tailwindcss"`, `@reference`, `@tailwindcss-placeholder`; see `TailwindSourceHasher::needsCompilation`) always go through the Tailwind CLI when `workspace_tailwindcss_cli` is installed. Its output is already minified.
  2. For all other CSS, a choice of `core` | `esbuild` | `lightningcss`.
- **Chaining:** both modules stay separate.
  - `workspace_tailwindcss_cli` delegates non-Tailwind assets and every fallback to `@.inner`.
  - sdc_islands's `CssOptimizer` is the **outer** decorator (`decoration_priority: -10`; lower = applied later = outer). It passes Tailwind sources untouched to `@.inner`, detected through the optional `@?workspace_tailwindcss_cli.tailwind_source_hasher`.
- **Lightning CSS:** the npm `lightningcss-cli` binary via Symfony Process.
  - CSS on stdin, `--minify --targets <browserslist query>`, never `--bundle` (core already inlines `@import`).
  - Targets: `.browserslistrc` or `package.json` "browserslist" at the project root, fallback `defaults`. `$settings['sdc_islands_browserslist']` overrides them; `$settings['sdc_islands_lightningcss']` overrides the binary path.
  - The idea comes from the user's old drupal.org module `lightningcss` (GPL-2.0+, maintained by the user). Its bugs were not taken over: `exec()` truncating output, broken arch mapping, no escaping.

**Done and verified (continuation of the session):**

- `Optimizer/Css/*` (CssOptimizer, CssMinifierInterface, EsbuildCssMinifier, LightningCssMinifier, Browserslist); `Optimizer/Js/EsbuildJsOptimizer` (moved).
- services.yml: tagged iterator `sdc_islands.css_minifier`, optional hasher, `decoration_priority: -10`.
- `sdc_islands_update_11003()` has run; config now has `css_minifier: lightningcss`.
- `lightningcss-cli` **1.33.0** in `package.json` `dependencies` (runtime use). `pnpm-workspace.yaml` got `lightningcss-cli: true` (allowed build scripts). `pnpm-lock.yaml` changed. License MPL-2.0: unmodified use of the binary; mentioned in the README; not legal advice.
- `workspace_tailwindcss_cli`: `TailwindCSSCliOptimizer` chains to `@.inner`, and its tests were updated. The module is enabled. Stream-wrapper assets (`assets://…`, Canvas) now go to `@.inner` unread and unlogged (`StreamWrapperManager::getScheme()`); one unit test covers it. Watchdog wid 283 was the old error; no new occurrences.
- Performance form: radios "CSS-Minifizierung" (core/esbuild/Lightning CSS, with a description per option; disabled when the binary is missing). Status report line incl. the Tailwind stage. de.po has all new strings (msgfmt --check clean).
- Tailwind demo fixture: `css/tailwind-demo.css` in the `demo` library (`sdc_islands.libraries.yml`).
- **Benchmark finished and run** (numbers in section 7): `benchmark.php css` now times core, esbuild (in-process and binary) and Lightning CSS, checks `url()` targets/counts, `@import` counts and parses every output with the esbuild binary, and times the Tailwind stage separately.
- **Verified through the real performance form** (`/admin/config/development/performance`, no `drush cr`): switching core → esbuild → Lightning CSS changes the CSS aggregate URLs on `/`, `/sdc-islands/demo` and `/user/login`, all answer 200, JS aggregates keep their URLs, and the setting is saved. Aggregate names change again when the browserslist targets change (tested with a temporary `.browserslistrc`: `last 2 Chrome versions` → different name; removing it and `drush cr` restores the old name — a browserslist change needs `drush cr`, a minifier change does not).
- `tailwind-demo.css` is compiled in all three modes: the demo aggregate contains the Tailwind MIT license header and no `@import "tailwindcss"`.
- Lightning CSS falls back to core for 3 of 364 files (it emits a parse warning and `--error-recovery` would drop rules): `admin-toolbar-control-bar.css` (core's own `var(-admin-toolbar-space-64)`, a missing `--`), `yoast_seo.css`, `rtseo.min.css` — all logged as warnings.

**Findings and remaining points:**

1. **Decision taken: Lightning CSS, targets editable in the UI.** New config key `css_browserslist`, edited in the "Browser targets" textarea on the performance page (one query per line or comma-separated, `#` comments, parsed like a `.browserslistrc`) and validated against the CLI on submit (`LightningCssMinifier::check()`; an invalid query shows a form error and is not saved). Precedence: `$settings['sdc_islands_browserslist']` (settings.php) → project-root `.browserslistrc` (its `[production]` query) → the textarea → project-root `package.json` → `defaults`. While settings.php or a file provides the query, the textarea is read-only and shows that text. The query is part of the aggregate name: saving it invalidates the caches without `drush cr`; changing `.browserslistrc` still needs `drush cr`.
   - The key is currently **empty → `defaults`**: 364-file set 1458.1 KiB raw / 180.3 gzip / 128.4 brotli, Gin on `/user/login` 211,255 B and 403,117 B. With the `last 2 …` targets that were tried first: 1186.2 / 171.8 / 123.7 KiB, Gin 187,684 B and 251,725 B. `defaults` includes browsers without `oklch()`, so it lowers every `oklch()` colour and costs about 23 % (raw) against a modern query. Both variants are in section 7; the user knows the trade-off and chose the UI + defaults.
2. **Cost:** Lightning CSS is one process per file (16.8 ms, ~6.1 s for all 364), against core's 14.5 ms for the whole set. The size win is ~3 % raw / 1.5 % gzip, so it is a deliberate size-over-speed choice, not a free one. esbuild is never the best option here.
3. **PHPUnit, phpstan, phpcs:** unit tests 9 passed (2 CssOptimizer, 2 EsbuildJsOptimizer, 4 TailwindCSSCliOptimizer, 1 TailwindSourceHasher); phpstan 268 (baseline 269, the install-hook annotation fix removed one); phpcs 28 errors + 8 warnings in both modules, the same 28 as before the CSS step (all in files from earlier steps). `compare.php` still reports byte-identical output.
4. **Human check:** the user will do the browser pass for `css_minifier: lightningcss` with the `.browserslistrc` targets (front end, Gin admin, Canvas editor). Everything checked so far was curl, the benchmark's parse checks and `url()` target probes.

## 7. Benchmarks

All benchmarks measure the **one-time cost of building aggregates after a cache clear**, not a per-request cost. Each figure is the median of 5 passes after 1 warm-up, run in FrankenPHP via `frankenphp/benchmark.php [js|css]` (now `ddev exec frankenphp php-cli vendor/bin/drush.php php:script web/modules/custom/asset_pipeline/modules/asset_pipeline_benchmark/scripts/minifier-benchmark.php [js|css]`).

### Compiling a TS file (compare.php, `counter.tsx`, 50 runs)

| Path                                      | ms per file                        |
| ----------------------------------------- | ---------------------------------- |
| esbuild in-process (FrankenPHP extension) | 0.54–0.96                          |
| esbuild binary (Process)                  | 10.7–18.0 (includes process start) |

### JS minification: Peast (core) vs esbuild

| Set                                         | Files | Peast    | esbuild in-process | esbuild binary |
| ------------------------------------------- | ----- | -------- | ------------------ | -------------- |
| Front end (what `/` aggregates)             | 4     | 21.2 ms  | **3.7 ms**         | 46.2 ms        |
| All aggregatable JS of installed extensions | 181   | 928.8 ms | **146.3 ms**       | 2110.8 ms      |

A second run gave front end 5 files: Peast 26.6 ms vs. in-process 4.7 ms; all files: 1006.1 vs. 155.2 ms.

| Size (181 files) | Input      | Peast     | esbuild               |
| ---------------- | ---------- | --------- | --------------------- |
| raw              | 1117.1 KiB | 499.5 KiB | **369.7 KiB**         |
| gzip             | 269.3 KiB  | 124.1 KiB | **107.5 KiB** (−13 %) |
| brotli           | 207.8 KiB  | 101.8 KiB | **89.7 KiB**          |

- Largest files (ms, Peast / in-process / binary): `ajax.js` 41.4 / 2.3 / 12.3; `tabledrag.js` 49.5 / 2.2 / 12.0; `jquery.form.js` 50.1 / 3.1 / 11.6.
- **Correctness:** esbuild never fell back and was never larger than Peast. Binary output equals in-process output for 181/181 files. `node --check` failed for no file except `canvas-client.js`, an ES module that fails as a classic script as input too. Peast fails to parse that same file.
- **Live aggregates** (bytes, core → esbuild): 11310 → 9574, 91228 → 85392, 582 → 538.
- **Conclusion:** use esbuild for JS **only with the FrankenPHP extension**. Starting the binary costs a flat 11–12 ms per file, which makes it slower than Peast.

### CSS minification: core (regex) vs esbuild vs Lightning CSS

Two runs: one with Lightning CSS's `defaults` (the current state, empty textarea) and one with `last 2` Chrome/Safari targets entered in the textarea. Sizes differ only for Lightning CSS; timings vary by about 12 % between runs.

| Set                  | Files | core             | esbuild in-process | esbuild binary | Lightning CSS  |
| -------------------- | ----- | ---------------- | ------------------ | -------------- | -------------- |
| Front end            | 10    | **0.2 ms**       | 4.7–5.3 ms         | 120.4–130.9 ms | 131.1–143.6 ms |
| All aggregatable CSS | 364   | **12.9–14.5 ms** | 219.5–250.8 ms     | 5039–5636 ms   | 5443–6124 ms   |

| Size (364 files) | Input      | core       | esbuild    | Lightning CSS (`defaults`) | Lightning CSS (`last 2 …`) |
| ---------------- | ---------- | ---------- | ---------- | -------------------------- | -------------------------- |
| raw              | 1436.7 KiB | 1221.7 KiB | 1224.1 KiB | 1458.1 KiB                 | **1186.2 KiB**             |
| gzip             | 213.7 KiB  | 174.4 KiB  | 175.0 KiB  | 180.3 KiB                  | **171.8 KiB**              |
| brotli           | 153.0 KiB  | 125.1 KiB  | 125.5 KiB  | 128.4 KiB                  | **123.7 KiB**              |

- esbuild output is larger than core's for 129 files (kept legal comments, custom property spaces).
- Live Gin aggregates (`/user/login`, raw bytes): delta-1 193,103 (core) → 197,575 (esbuild) → 211,255 (`defaults`) → 187,684 (`last 2 …`); delta-2 261,349 → 258,316 → 403,117 → 251,725.
- `url()` targets are identical for all three minifiers. esbuild keeps core's `url()` counts (582); Lightning CSS writes 497 with a modern query and 847 with `defaults` (it merges rules or repeats `url()`s in prefixed fallbacks).
- esbuild binary output equals in-process output for 364/364 files; Lightning CSS fell back to core for 3 files (parse warnings, see section 6).
- **Why the targets matter:** `defaults` includes browsers without `oklch()`, so Lightning CSS lowers every `oklch()` colour and nested rule. `gin.css` (274,022 B input) is 397,462 B with `defaults` and 250,858 B with a modern query.
- **Conclusion:** core is by far the fastest; Lightning CSS with a modern query is ~3 % raw / ~1.5 % gzip smaller than core, with `defaults` about 19 % larger. esbuild is neither.

### CSS: the Tailwind stage

Tailwind sources are compiled by the Tailwind CLI in `workspace_tailwindcss_cli`, independent of the minifier. One source (`css/tailwind-demo.css`): **about 147–149 ms**, 1.0 KiB raw, 0.5 KiB gzip, 0.4 KiB brotli; compiled in all three minifier modes (the aggregate keeps only the MIT license header).

## 8. Other open points

- **PHPUnit:** `drupal/core-dev` vs. `drupal/coder ^9`; see section 3.
- **PHP 8.5 deprecation in core:** `ContentEntityBase::hasTranslation()` shows "Using null as an array offset is deprecated" on `/admin/content`. It is not from this module.
- **Demo recipe not in git:** `recipes/sdc_islands_demo` is excluded by `/recipes` in `.gitignore`. Offer `!/recipes/sdc_islands_demo/` or a force-add.
- **Keep esbuild versions in sync:** `frankenphp/go.mod` and the pnpm catalog must use the same esbuild version (0.28.2), or the two paths produce different output (`compare.php` catches this).
- **Production** needs the same custom FrankenPHP build (e.g. a container image), `drush updb` (11001–11003) and `pnpm install` for `lightningcss-cli`. All of this needs human approval.
- **File watching:** the custom FrankenPHP is built with `nowatcher`, so it has no file watching.
- **Not built:** step 2 of the evaluation, an embedded JS engine for SSR instead of the Node sidecar.

## 9. Verification commands

```sh
# Commands updated to the current layout (asset_pipeline and its sub-modules).

# Byte-identity of both esbuild paths (TS, classic JS, CSS)
ddev exec frankenphp php-cli vendor/bin/drush.php php:script web/modules/custom/asset_pipeline/modules/asset_pipeline_frankenphp/frankenphp/compare.php

# Minifier benchmark (js, css or both; needs asset_pipeline_benchmark)
ddev exec frankenphp php-cli vendor/bin/drush.php php:script web/modules/custom/asset_pipeline/modules/asset_pipeline_benchmark/scripts/minifier-benchmark.php css

# Unit tests of the minifier and Tailwind code
ddev exec -d /var/www/html/web php core/scripts/run-tests.sh --sqlite /tmp/rt.sqlite --dburl mysql://db:db@db/db --url http://localhost --suppress-deprecations --non-html --concurrency 4 --file modules/custom/asset_pipeline/tests/src/Unit/OptimizerTest.php,modules/custom/asset_pipeline/modules/asset_pipeline_lightningcss/tests/src/Unit/BrowserslistTest.php,modules/custom/asset_pipeline/modules/asset_pipeline_tailwind/tests/src/Unit/TailwindSourcesTest.php

# Switch the minifiers without drush cr
ddev drush cset asset_pipeline.settings minifier.css esbuild -y
ddev drush cset asset_pipeline.settings minifier.js core -y

# Which browserslist query Lightning CSS uses
ddev drush php:eval 'echo \Drupal::service("asset_pipeline_lightningcss.browserslist")->query(), PHP_EOL;'

# Aggregate URLs of a page
curl -sk https://woldtwerk.de.localhost/ | grep -o '/sites/default/files/(css|js)/[^"]*' -E

# Static checks
ddev composer phpstan -- web/modules/custom/sdc_islands web/modules/custom/asset_pipeline
ddev composer phpcs -- web/modules/custom/sdc_islands web/modules/custom/asset_pipeline

# Rebuild FrankenPHP after Go changes (restarts the web server)
ddev frankenphp-build
```

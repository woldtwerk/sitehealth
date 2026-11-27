# React islands with shadcn/ui (sdc_islands + Canvas + FrankenPHP)

This document describes how the `sitehealth` theme renders shadcn/ui
components as server-rendered React 19 islands, which modules and services
that needs, the rules that keep it working, and how it was set up. The code
was copied from the woldtwerk project (`asset_pipeline`, `importmap_polyfill`,
`sdc_islands` and the `woldtwerk_shadcn` theme, renamed to `sitehealth`).

## Architecture

```
            drush asset-pipeline:build (or dev mode)
  .react.tsx ──────────────────────────────────────► assets://js/*.js   (browser build)
  tailwind.css ─ asset_pipeline_tailwind ─────────►  assets://js/ssr-*.js (server build)
                                                     assets://css/*.css
  Page request (FrankenPHP)
    Twig / SDC  ─ {{ island() }} ─ sdc_islands ─ ReactRenderer ─ Canvas #type astro_island
                                        │
                                        └─ HTTP 127.0.0.1:3101 ─► Node SSR sidecar
                                                                 (ssr/server.mjs, worker threads)
    Browser: <canvas-island ssr> + import map + js/client.react.tsx → hydrateRoot()
```

- **SDC**: every component is a normal single-directory component
  (`component.yml`, props, slots, placeable in Canvas). The source is
  `NAME.react.tsx`; `sdc_islands_virtual_template` synthesizes the
  `{{ island() }}` template when there is no real one.
- **sdc_islands** resolves props, slots and the client directive, asks the
  SSR sidecar for markup and builds the island render array.
- **sdc_islands_react** is the React 19 renderer. It wraps the island in
  Canvas' `#type astro_island` (`<canvas-island>` + Astro runtime), so the
  browser side is Canvas' island element with `js/client.react.tsx` as the
  renderer.
- **Node SSR sidecar** (`sdc_islands/ssr/server.mjs`) is a long-running Node
  process run as a DDEV `web_extra_daemon`, sandboxed with Node's permission
  model, listening on `127.0.0.1:3101`, protected with a shared secret.
- **asset_pipeline** compiles TS/TSX with esbuild (from `pnpm install`) into
  content-hashed files and a manifest. Pages only look files up.
  `asset_pipeline_frankenphp` runs single-file esbuild transforms in-process
  through a FrankenPHP Go extension when the custom FrankenPHP binary is built
  (`ddev frankenphp-build`), otherwise the esbuild binary.
- **Tailwind 4** via `asset_pipeline_tailwind`: `css/tailwind.css` of the
  theme is compiled with the Tailwind CLI during the asset build.
- **FrankenPHP** replaces nginx/php-fpm in DDEV (`webserver_type: generic`,
  the `ddev/ddev-frankenphp` add-on, php-zts packages).

## Modules and why

| Module                           | Why                                                                                          |
| -------------------------------- | -------------------------------------------------------------------------------------------- |
| `canvas` (contrib, `^1.13`)      | `#type astro_island`, the `<canvas-island>` element and its Astro hydration runtime           |
| `asset_pipeline`                 | Build step, manifest, esbuild transpiler, npm package vendoring                               |
| `asset_pipeline_tailwind`        | Compiles the theme's Tailwind source with the Tailwind CLI                                    |
| `asset_pipeline_frankenphp`      | In-process esbuild transforms through the FrankenPHP Go extension (falls back to the binary)  |
| `importmap_polyfill`             | One `<script type="importmap">` (core issue #3398525 format)                                  |
| `sdc_islands`                    | `{{ island() }}`, SSR client (sidecar transport, node runtime), client directives            |
| `sdc_islands_react`              | React 19 IslandRenderer + `react` SourceCompiler (`build/transform.mjs`)                     |
| `sdc_islands_virtual_template`   | Components without `NAME.twig` get a synthesized `{{ island() }}`                             |
| theme `sitehealth` (default)     | shadcn/ui primitives, six starter components, Tailwind tokens, page layout                   |

Not copied: the Preact/Lit/Vue/Svelte/Solid renderers, `sdc_islands_defer`,
`sdc_islands_bun`, `sdc_islands_cli_ssr`, the benchmark and demo modules,
`asset_pipeline_lightningcss`, `asset_pipeline_bun`, `asset_pipeline_benchmark`
and the demo module `workspace_shadcn_demo`. Their READMEs may still mention
them.

## Hard constraints

1. **One React.** The theme's `tsconfig.json` extends
   `sdc_islands_react/tsconfig.json` and sets only `include`/`exclude`, no
   `compilerOptions`. Different compiler options would put the islands into a
   separate esbuild run with a second React, and every hook breaks. So there is
   **no `@/` path alias**: use relative imports (`../../ui/button`).
2. **Pinned React.** `react`/`react-dom` in the theme's `package.json` are
   pinned to exactly the version in `sdc_islands_react/package.json`
   (`19.3.1`), so pnpm resolves one store copy.
3. **shadcn primitives live in `ui/` and `lib/`**, outside `components/`
   (every directory under `components/` with a `component.yml` is an SDC).
   The `"use client"` directives are stripped. The MIT notice is in
   `ui/LICENSE-shadcn.txt`.
4. **The `bundle` list** in `sdc_islands_react/build/transform.mjs` must
   contain the full transitive closure of every package a React island
   imports. A missing entry shows as an SSR error `Cannot find package 'NAME'`
   and as a bare `import … from "NAME"` in the browser build. Get the closure
   with `ddev exec pnpm --filter @workspace/sitehealth list --prod --depth Infinity`.
5. **Tailwind `@source`** must cover every file that contains classes,
   including PHP render arrays of modules that build markup with Tailwind
   classes.
6. **Tokens on `:root`/`.dark`**, never on an island: Radix renders dialogs,
   menus, popovers and tooltips in portals at the end of `<body>`, outside
   every island.
7. **Providers inside the island.** A `Toaster` or context provider must be in
   the same island as its consumers; islands are separate React roots.
8. **Closed Radix accordion items aren't server-rendered** (their content is
   not in the SSR markup).
9. **Radix bundle size.** The `radix-ui` umbrella import becomes one shared
   chunk of about 56 KB gzipped. Importing per primitive (`radix-ui/<name>` or
   `@radix-ui/react-<name>`) is a future optimisation.

## Island modes (client directives)

| Directive          | Result                                                            |
| ------------------ | ----------------------------------------------------------------- |
| none               | HTML only: server markup, no JavaScript, no island script         |
| `client:load`      | Server markup, hydrated immediately                               |
| `client:idle`      | Server markup, hydrated on `requestIdleCallback`                  |
| `client:visible`   | Server markup, hydrated when it scrolls into view                 |
| `client:only`      | No server markup, rendered in the browser only                    |

Set it per placement (`'#attributes' => ['client:visible' => TRUE]`) or as the
component default in `component.yml`:

```yaml
thirdPartySettings:
  sdc_islands:
    client: visible
```

## Setup (what was done)

1. Copy the modules into `web/modules/custom/` and the theme into
   `web/themes/custom/sitehealth/`; root `tsconfig.json`, `jsconfig.json`,
   `globals.d.ts` for the tsconfig chain that `asset_pipeline`'s
   `TsconfigReader` follows.
2. `ddev composer require drupal/canvas:^1.13`.
3. DDEV:
   - FrankenPHP add-on files (`config.frankenphp.yaml`,
     `docker-compose.frankenphp.yaml`, `web-build/Caddyfile.frankenphp`,
     `web-build/Dockerfile.frankenphp`, `web-build/pre.Dockerfile.frankenphp`,
     `addon-metadata/frankenphp`), plus `docker-compose.frankenphp_extra.yaml`
     (cache headers), `web-build/Dockerfile.sdc-frankenphp-ext` +
     `web-build/frankenphp-sdc-wrapper` (Go/xcaddy toolchain and the wrapper
     that prefers the custom binary) and `commands/web/frankenphp-build`.
   - `post-restore-snapshot` hook in `config.yaml` that starts FrankenPHP again.
   - `config.sdc-islands-ssr.yaml`: the Node sidecar daemon (no Bun) and
     `php-zts-curl`.
   - Node version: `.node-version` (26) via `config.versions.yml`.
   - Shared secret in the git-ignored `.ddev/.env`:
     `echo "SDC_ISLANDS_SSR_SECRET=$(openssl rand -hex 32)" >> .ddev/.env`,
     read in `settings.php` with
     `$settings['sdc_islands_ssr_secret'] = getenv('SDC_ISLANDS_SSR_SECRET') ?: NULL;`.
   - Mercure hub (part of FrankenPHP): `config.mercure.yaml` imports
     `frankenphp/mercure.caddyfile` into both site blocks (one named hub,
     modern mode, Drupal as issuer). Keys `MERCURE_PUBLISHER_JWT_KEY` and
     `MERCURE_SUBSCRIBER_JWT_KEY` in `.ddev/.env` (`/.ddev/.env` is in the root
     `.gitignore`).
   - `ddev restart`.
4. `pnpm-workspace.yaml`: `web/modules/custom/*/modules/*` package glob,
   `allowBuilds: esbuild`, catalog `esbuild`; `ddev exec pnpm install`.
5. `ddev drush site:install standard`, enable the modules, enable `sitehealth`
   and make it the default theme, `ddev drush asset-pipeline:build`,
   `ddev drush cr`.
6. Optional: `ddev frankenphp-build` builds `.ddev/frankenphp-sdc/frankenphp`
   with the esbuild Go extension (keep the esbuild version of
   `asset_pipeline_frankenphp/frankenphp/go.mod` in sync with the pnpm
   catalog). Delete `.ddev/frankenphp-sdc/` to go back to the packaged binary.

## Operating it

- Daemons: `ddev exec supervisorctl status` shows
  `webextradaemons:frankenphp` and `webextradaemons:sdc-islands-ssr`.
- Restart the sidecar after changing SSR code or after a deploy (its module
  cache keeps old versions):
  `ddev exec supervisorctl restart webextradaemons:sdc-islands-ssr`.
- Restart FrankenPHP: `ddev exec supervisorctl restart webextradaemons:frankenphp`.
- **502 Bad Gateway** (e.g. after `ddev snapshot restore`): FrankenPHP is not
  running. The `post-restore-snapshot` hook starts it; if it still answers 502,
  run `ddev exec supervisorctl start webextradaemons:frankenphp`.
- After changing a `.react.tsx`, `tailwind.css` or a template with classes:
  `ddev drush asset-pipeline:build` (or `$settings['asset_pipeline_dev'] = TRUE;`
  locally, which rebuilds on the next request).

## Adding a component

1. `web/themes/custom/sitehealth/components/NAME/NAME.component.yml` (props,
   slots, optional `thirdPartySettings.sdc_islands.client`).
2. `NAME.react.tsx` with a default export. Import primitives relatively from
   `../../ui/…` and `../../lib/utils`. No `"use client"`.
3. Optional `NAME.twig` containing only `{{ island() }}` (without it,
   `sdc_islands_virtual_template` synthesizes it).
4. `ddev drush asset-pipeline:build && ddev drush cr`.

## Adding an npm package

1. Add it to the theme's `package.json` with an exact version and run
   `ddev exec pnpm install` (respect `minimumReleaseAge`; never add to
   `minimumReleaseAgeExclude`, pin an older version instead).
2. Add the package **and its whole transitive production closure** to
   `bundle` in `sdc_islands_react/build/transform.mjs`.
3. If it depends on React, make sure it resolves to the same store copy
   (`readlink -f node_modules/react` from the theme and from the package).
4. Rebuild and check the browser build for bare imports.

## Checklist

- [ ] Step 0: this document
- [ ] Step 1: copy modules, theme, root tsconfig files; rename theme; grep for leftovers
- [ ] Step 2a: DDEV FrankenPHP + sidecar + esbuild extension toolchain; secret; settings.php; `ddev restart`; daemons up
- [ ] Step 2b: `composer require drupal/canvas`
- [ ] Step 2c: pnpm workspace + `pnpm install`; one React store copy
- [ ] Step 3: site install, modules, default theme, asset build, cache rebuild, config export
- [ ] Step 3b: `ddev frankenphp-build` (optional extension)
- [ ] Step 4: verification (build, SSR of 6 components, Tailwind, front page via FrankenPHP, secret visible to FrankenPHP workers, lint)

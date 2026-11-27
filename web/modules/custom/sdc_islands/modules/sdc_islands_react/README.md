# SDC islands: React

A `react` IslandRenderer plugin for `sdc_islands`: a component with a
`NAME.react.tsx` (or `NAME.react.jsx`) next to its `component.yml` is a React 19
island. It is server-rendered with `react-dom` and hydrated in the browser at
the moment the client directive names, through Canvas' `#type astro_island`.

Depends on `sdc_islands`, `asset_pipeline` and `canvas` (the island element and
its Astro runtime). `react` and `react-dom` are dependencies in this module's
`package.json`. Plugins `Plugin\SourceCompiler\ReactCompiler` and
`Plugin\IslandRenderer\ReactRenderer`, server renderer `ssr/renderers/react.mjs`,
browser client `js/client.react.tsx` (a build entry through
`Hook\AssetPipelineHooks`). It ships no components: the example components
and their page live in the sub-module `sdc_islands_react_demo`
([README](modules/sdc_islands_react_demo/README.md)).

## Why the `.react.tsx` suffix

Canvas' import map points `react` at Preact, and a plain `.tsx` with
`jsxImportSource: react` is a Preact island. Only the suffix marks a React
source; the `react` SourceCompiler claims it, and the renderer (`weight: -10`,
`compiler: react`) only takes files that compiler built.

## One React, never Canvas' mapping

`build/transform.mjs` bundles `react`, `react-dom` and `scheduler` into both
passes of `asset_pipeline`'s `node/compile.mjs`, so nothing ever imports
`react` through the import map:

- **Browser:** every React island and `js/client.react.tsx` are built in one
  esbuild run, so they share one React chunk. That only holds while they have
  the same compiler options: islands must get their tsconfig settings from this
  module's `tsconfig.json` (extend it, add no compiler options). A second React
  would break every hook.
- **Server:** React is inside the islands' server build. The renderer module
  is loaded uncompiled by the SSR runtime and imports no React itself: the
  server build of each `.react.tsx` re-exports `renderToString` (from
  `react-dom/server.edge`) and `createElement` of the bundled instance, and the
  renderer uses those. So Preact and React islands render side by side in one
  sidecar process. No `ssrNative` packages.

Bare imports are bundled from the island's own directory, so React islands must
live where `react` resolves (this module or a package that depends on it).

## Bundled packages

`asset_pipeline`'s `node/compile.mjs` keeps every package import external
that is not in the compiler's `bundle` list, also imports inside
`node_modules`. For React islands no package may stay external: the browser
has no import map entry for it (and Canvas' entries would hand a React
library Preact as `react`), and the SSR runtime cannot resolve it. So
`build/transform.mjs` lists, besides React, every package a React island
imports, with its full transitive closure (today: shadcn/ui's dependencies
for the `sitehealth` theme). An entry matches the package and its
subpaths; a scope such as `@radix-ui` matches every package in it.

A missing entry shows up as an SSR error "Cannot find package 'NAME'" and as
a bare `import … from "NAME"` in the island's browser build. When a React
island gets a new dependency, add it and its dependencies, e.g. from
`pnpm --filter PACKAGE list --prod --depth Infinity`. Bundling more packages
costs nothing for islands that don't import them.

## Client directives

The island's `renderer-url` is `js/client.react.tsx` (Canvas' default is its
Preact client). With server markup it calls `hydrateRoot()`, with
`client:only` `createRoot()`; both unmount on `astro:unmount`. Slots arrive as
`<astro-slot>` elements, named slots as props, the default slot as `children`,
the same on server and client. Every island is a React root of its own, so it
gets a random `prefix` attribute (Astro's name) that the client passes as
`identifierPrefix`: `useId()` values stay unique on the page. The server
renders with a fixed placeholder prefix, which `ReactRenderer` replaces with
the island's prefix in the markup and the hoisted head tags, so the payload
stays the same and `PayloadCache` serves React islands too. The prefix is
cached with the island's SSR markup. `idle` and `visible` use
`sdc_islands/astro_directives`. Without a directive the island ships as HTML
only.

## Head tags and the title

React 19 hoists `<title>`, `<meta>` and `<link>`. Without an `<html>` shell
`renderToString` prints them in front of the markup; the renderer wraps the
island in an `<sdc-react-root>` element to cut them off exactly and returns
them as `head` (`ssr/head.mjs`). The wrapper has a single child, so `useId()`
values match the client, which renders without it. Drupal filters the tags
(`HeadTags`) and prints them in `<head>`; a `<title>` only becomes the page
title for components that opt in (see the `sdc_islands` README).

When it hydrates, React adopts matching tags in `<head>` instead of adding new
ones. It does not dedupe across instances, though: each hydrated instance that
renders a `<title>` or `<meta>` adds its own. Render head tags from one
placement per page.

Limits: as for every renderer, head tags and the title are lost for
`sdc_islands_defer` fragments and BigPipe placeholders; CSS (an `import
'./x.css'`) travels as a library and is not.

## Module state and SSR

State shared by several islands goes into a module-level store in the
`.react.tsx` file, read with `useSyncExternalStore(subscribe, getSnapshot,
getServerSnapshot)` (`sdc_islands_react_demo`'s `shared-counter`). In the
browser every instance imports the module from the same URL, so it is
evaluated once and the instances share the store. In the sidecar, the module
scope lives as long as the process, across requests and users, so the server
render must only read: `getServerSnapshot` returns the initial value, never
the store's current one, and nothing writes during render. That also keeps
SSR and hydration in agreement: an island that hydrates after the store
changed (`client:visible`) renders the initial value while hydrating, then
React re-renders it with the current snapshot, without a hydration mismatch.

## TypeScript

React 19 ships no type declarations, and `@types/react` is not a dependency
yet, so editors and `vp lint` report type errors for `react` imports and JSX in
`.react.tsx` files. The build is not affected.

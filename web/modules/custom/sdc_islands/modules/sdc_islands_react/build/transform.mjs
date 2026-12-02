// The transform module of the "react" SourceCompiler (see asset_pipeline's
// node/compile.mjs for the contract). React needs no compiler of its own:
// esbuild's JSX loader with the automatic runtime from "react" does it.
//
// Canvas' import map points "react" at Preact, so React islands never import
// React through it: react, react-dom and scheduler are bundled into both
// passes. In the browser all React islands and js/client.react.tsx are built
// in one esbuild run and share one React chunk; on the server React is inside
// the islands' server build, and the SSR runtime's resolver is never asked
// for "react".
//
// The server renderer (ssr/renderers/react.mjs) must use that same React
// instance, so the server build of every .react.tsx/.react.jsx re-exports
// what it needs. react-dom/server.edge, not react-dom/server: esbuild's node
// platform would pick server.node.js, whose require() of Node builtins does
// not survive bundling into ESM. Not server.browser either: its streaming
// half opens a MessageChannel on import, which keeps a one-shot SSR process
// (sdc_islands_cli_ssr) from exiting. Both export the same renderToString.
import { createRequire } from 'node:module'

const require = createRequire(import.meta.url)

export const version = require('react/package.json').version

export const filter = /\.react\.[jt]sx$/

export const jsxImportSource = 'react'

// Every other package a React island imports must be bundled too, together
// with its full transitive closure: compile.mjs keeps any package that is not
// listed here external, also inside node_modules. In the browser a bare
// import has no import map entry (or would get Preact as "react"), and the
// SSR runtime cannot resolve it ("Cannot find package"). An entry matches the
// package and its subpaths; a scope ("@radix-ui") matches all its packages.
// The list below is the closure of sitehealth's dependencies (shadcn/ui:
// radix-ui, sonner, lucide-react and the class name helpers). See the README,
// "Bundled packages".
export const bundle = [
  'react',
  'react-dom',
  'scheduler',
  // radix-ui and its dependencies.
  'radix-ui',
  '@radix-ui',
  '@floating-ui',
  'aria-hidden',
  'detect-node-es',
  'get-nonce',
  'react-remove-scroll',
  'react-remove-scroll-bar',
  'react-style-singleton',
  'tslib',
  'use-callback-ref',
  'use-sidecar',
  // Other shadcn/ui dependencies.
  'class-variance-authority',
  'clsx',
  'lucide-react',
  'sonner',
  'tailwind-merge',
  // Entity form: react-hook-form, its Zod resolver (and @standard-schema/utils) and zod.
  '@hookform',
  '@standard-schema',
  'react-hook-form',
  'zod',
  // Trend chart: recharts 3.x and its production closure (the d3 modules
  // through victory-vendor, the Redux store and es-toolkit). Version 3
  // measures its container in an effect and renders an empty chart on the
  // server, which is why sitehealth:trend-chart is a client:visible island.
  // The packages are still bundled so the browser build has no bare import.
  'recharts',
  'victory-vendor',
  'd3-array',
  'd3-color',
  'd3-ease',
  'd3-format',
  'd3-interpolate',
  'd3-path',
  'd3-scale',
  'd3-shape',
  'd3-time',
  'd3-time-format',
  'd3-timer',
  'decimal.js-light',
  'es-toolkit',
  'eventemitter3',
  'immer',
  'internmap',
  'react-is',
  'react-redux',
  'redux',
  'redux-thunk',
  'reselect',
  'tiny-invariant',
  'use-sync-external-store',
  '@reduxjs/toolkit',
]

const SERVER_EXPORTS = `
export { renderToString as __sdcReactRenderToString } from "react-dom/server.edge";
export { createElement as __sdcReactCreateElement } from "react";
`

export function transform(code, { filename, ssr }) {
  return {
    code: ssr ? `${code}\n${SERVER_EXPORTS}` : code,
    loader: filename.endsWith('.jsx') ? 'jsx' : 'tsx',
  }
}

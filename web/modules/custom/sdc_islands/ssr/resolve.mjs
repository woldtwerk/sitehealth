import { existsSync, readFileSync } from 'node:fs'
// Resolves modules for SSR exactly like the browser does: bare specifiers via
// the page's import map (sent by Drupal), root-relative URLs to files in the
// Drupal docroot. Packages a renderer lists in the "ssrNative" key of its
// package.json resolve with Node's export conditions from that package's
// node_modules instead, so components and the renderer share one instance
// (see registerNativePackages()).
//
// The rules live here, once. Node installs them with module.registerHooks
// (below); other runtimes import these rules for their own hooks (Bun:
// sdc_islands_bun's resolve.bun.mjs, a Bun.plugin, because Bun has no
// registerHooks).
import * as nodeModule from 'node:module'
import { dirname, resolve, sep } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const { builtinModules } = nodeModule

const here = dirname(fileURLToPath(import.meta.url))
export const DOCROOT = process.env.SDC_SSR_DOCROOT ?? resolve(here, '../../../..')
export const DOCROOT_URL = pathToFileURL(DOCROOT + sep).href
// This module's ssr/ directory: the runtime itself, not component code. It is
// under the docroot like everything else, but it is ours: server.mjs needs
// node:http, and the rule below exists to keep *component* code out of Node.
const OWN_URL = pathToFileURL(here + sep).href

// Packages that resolve natively, by name: the directory of the package.json
// that listed them, which is where they are resolved from.
const nativePackages = new Map()

// The import map of the render in progress. Each thread renders one payload at
// a time (the worker pool hands a worker its next payload only after the
// previous one finished, the CLI renders once), so the map is replaced per
// render instead of merged: a render never resolves through entries of
// another request or site. Modules that were already linked keep the targets
// they were linked with, as in a browser tab; recycling workers bounds that.
let importMap = { imports: {}, scopes: {} }

// Only root-relative targets: everything SSR executes lives in the docroot
// (no data:, file: or remote modules, even if a request asks for them).
export function isRootRelative(value) {
  return typeof value === 'string' && value.startsWith('/') && !value.startsWith('//')
}
function sanitize(imports = {}) {
  return Object.fromEntries(Object.entries(imports).filter(([, target]) => isRootRelative(target)))
}

/** Makes map the import map that the next imports resolve through. */
export function setImportMap(map = {}) {
  const scopes = {}
  for (const [scope, imports] of Object.entries(map.scopes ?? {})) {
    scopes[scope] = sanitize(imports)
  }
  importMap = { imports: sanitize(map.imports), scopes }
}

/** Maps a root-relative URL to a file path, confined to the docroot. */
export function toFilePath(urlPath) {
  const path = resolve(DOCROOT, `.${decodeURIComponent(urlPath.split(/[?#]/)[0])}`)
  if (!path.startsWith(DOCROOT + sep))
    throw new Error(`Refusing to load ${urlPath}: outside the docroot`)
  return path
}

/** Maps a root-relative URL to a file URL, confined to the docroot. */
export function toFileUrl(urlPath) {
  return pathToFileURL(toFilePath(urlPath)).href
}

// A server renderer: an .mjs file in an ssr/renderers/ directory of a module,
// theme or profile (core's included), outside node_modules. Never below
// sites/, where uploaded files live: renderers run as runtime code, which may
// import Node built-ins, so a writable directory must not be able to supply one.
// Never below a tests/ or fixtures/ directory either: test renderers ship with
// modules but must not be reachable through the sidecar.
const RENDERER_PATH
  = /^(?:core\/)?(?:modules|themes|profiles)\/(?:[\w.-]+\/)*ssr\/renderers\/[\w.-]+\.mjs$/

/** Whether a docroot-relative path (no leading slash) is a renderer module. */
const EXCLUDED_SEGMENTS = new Set(['node_modules', 'tests', 'fixtures'])
function isRendererPath(relative) {
  return RENDERER_PATH.test(relative)
    && !relative.split('/').some(segment => EXCLUDED_SEGMENTS.has(segment))
}

/**
 * Maps the ssr_module of a payload to the file URL of a renderer module.
 *
 * @throws {Error} when the path is not a renderer module (see RENDERER_PATH).
 */
export function rendererModuleUrl(urlPath) {
  if (!isRootRelative(urlPath))
    throw new Error('ssr_module must be a root-relative path')
  const path = toFilePath(urlPath)
  if (
    !isRendererPath(
      path
        .slice(DOCROOT.length + 1)
        .split(sep)
        .join('/'),
    )
  ) {
    throw new Error(`Refusing to load ${urlPath}: not a renderer module (*/ssr/renderers/*.mjs)`)
  }
  return pathToFileURL(path).href
}

const isBare = s => !/^(?:\.{0,2}\/|[a-z][a-z0-9+.-]*:)/i.test(s)
export const isBareSpecifier = isBare
function packageName(s) {
  return s
    .split('/')
    .slice(0, s.startsWith('@') ? 2 : 1)
    .join('/')
}

/**
 * Registers the "ssrNative" packages of the package a renderer module belongs
 * to: the nearest package.json above the module, within the docroot.
 *
 * A renderer and the component modules it renders must share one instance of
 * the framework packages it names there, resolved from its own node_modules
 * with Node's export conditions rather than through the page's import map
 * (which points at the browser builds). So this runs before the renderer is
 * imported: the renderer's own imports already resolve that way.
 *
 * @param {string} rendererUrl the file URL from rendererModuleUrl().
 */
export function registerNativePackages(rendererUrl) {
  for (
    let dir = dirname(fileURLToPath(rendererUrl));
    dir.startsWith(DOCROOT + sep);
    dir = dirname(dir)
  ) {
    const file = resolve(dir, 'package.json')
    if (existsSync(file)) {
      for (const name of JSON.parse(readFileSync(file, 'utf8')).ssrNative?.packages ?? []) {
        nativePackages.set(name, dir)
      }
      return
    }
  }
}

/**
 * The directory a specifier's package resolves natively from, if a renderer
 * registered it (see registerNativePackages()).
 *
 * @returns {string|undefined} The directory, or undefined if none was registered.
 */
export const nativePackageBase = specifier => nativePackages.get(packageName(specifier))

/** Whether the specifier is a Node builtin, which component code may not use. */
export function isBuiltin(specifier) {
  return specifier.startsWith('node:') || builtinModules.includes(specifier)
}

/**
 * Whether the importing module is component code rather than the runtime.
 *
 * Component code is everything under the docroot except this module's own ssr/
 * directory and renderer modules of other extensions, and builtins are blocked
 * only there: server.mjs is a Node program and imports node:http and
 * node:module itself, and renderers may use Node APIs too
 * (a renderer that replays fetch() uses node:async_hooks).
 */
export function isComponentParent(parentURL) {
  return parentURL.startsWith(DOCROOT_URL)
    && !parentURL.startsWith(OWN_URL)
    && !isRendererPath(
      fileURLToPath(parentURL)
        .slice(DOCROOT.length + 1)
        .split(sep)
        .join('/'),
    )
}

function lookup(imports, specifier) {
  if (Object.hasOwn(imports, specifier))
    return imports[specifier]
  let best = ''
  for (const key of Object.keys(imports)) {
    if (key.endsWith('/') && specifier.startsWith(key) && key.length > best.length)
      best = key
  }
  return best ? imports[best] + specifier.slice(best.length) : null
}

/**
 * Resolves a specifier through the import map of the current render.
 *
 * Scopes apply to the importing file: the browser picks them by URL, so the
 * parent file URL (when it is a file:) decides which scope entries are in
 * effect.
 *
 * @returns {string|null} the root-relative target, or null when the import map
 *   has no entry (the runtime then resolves the specifier itself).
 */
export function resolveSpecifier(specifier, parentURL) {
  if (parentURL?.startsWith('file:')) {
    const parentPath = fileURLToPath(parentURL).slice(DOCROOT.length)
    const scopes = Object.keys(importMap.scopes)
      .filter(scope => parentPath.startsWith(scope))
      .sort((a, b) => b.length - a.length)
    for (const scope of scopes) {
      const hit = lookup(importMap.scopes[scope], specifier)
      if (hit)
        return hit
    }
  }
  return lookup(importMap.imports, specifier)
}

const hooks = {
  resolve(specifier, context, nextResolve) {
    const parent = context.parentURL ?? ''
    // Browser code has no business with Node builtins (node:net, node:fs…).
    if (isComponentParent(parent) && isBuiltin(specifier)) {
      throw new Error(`${specifier} is not available to components`)
    }
    if (parent.includes('/node_modules/'))
      return nextResolve(specifier, context)
    if (isRootRelative(specifier)) {
      return { url: toFileUrl(specifier), shortCircuit: true }
    }
    if (isBare(specifier)) {
      const base = nativePackageBase(specifier)
      if (base !== undefined) {
        return nextResolve(specifier, {
          ...context,
          parentURL: pathToFileURL(resolve(base, 'package.json')).href,
        })
      }
      const target = resolveSpecifier(specifier, parent)
      if (target)
        return { url: toFileUrl(target), shortCircuit: true }
    }
    return nextResolve(specifier, context)
  },
  // Everything under the docroot is loaded by browsers as <script type=module>
  // or via the import map, so it is ESM regardless of any package.json.
  load(url, context, nextLoad) {
    if (url.startsWith(DOCROOT_URL) && /\.m?js$/.test(new URL(url).pathname)) {
      return nextLoad(url, { ...context, format: 'module' })
    }
    return nextLoad(url, context)
  },
}

// Node only: other runtimes install their own hooks (Bun preloads
// sdc_islands_bun's resolve.bun.mjs), and importing this module there must
// stay side-effect free so both share one import map. Hooks registered this
// way run synchronously on the thread that registered them, so every worker
// thread imports this module (worker.mjs) and has its own map.
if (typeof Bun === 'undefined' && typeof nodeModule.registerHooks === 'function') {
  nodeModule.registerHooks(hooks)
}

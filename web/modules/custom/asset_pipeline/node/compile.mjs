// Builds the entries of one SourceCompiler plugin with the esbuild JS API: a
// JSON payload on stdin, the result JSON on stdout, nothing else.
//
// Usage: node node/compile.mjs < payload.json
//
// Build payload: {transform, entries, root, outdir, target, minify,
//   jsxImportSource, tsconfigRaw}
// Build result:  {browser: <metafile>, server: <metafile>}
// Version payload: {transform, version: true}
// Version result:  {version, esbuild, node}
// Failure: {error: "…"} and exit code 1.
//
// Two passes over the same entries into the same flat outdir, with the same
// naming as the esbuild transpiler ("[name]-[hash]" for entries and chunks):
// - browser: for the browser;
// - server: for SSR, prefixed "ssr-"; CSS is dropped (empty loader).
// One directory keeps relative imports between the files valid wherever
// they are published.
// In both, every package import stays external (the import map and the SSR
// resolver serve it) except the packages the transform module lists in
// `bundle`.
//
// The transform module (an ES module, see the asset_pipeline README) exports:
// - filter: RegExp of the files `transform` handles;
// - transform(code, {filename, ssr}) → {code, loader, css?} (optional;
//   without it esbuild's own loaders apply);
// - jsxImportSource (optional), overriding the tsconfig's;
// - bundle: string[] (optional), packages bundled instead of kept external;
// - version (optional), reported to the status report and the fingerprint.
//
// CSS a transform returns becomes a virtual CSS module imported by the file,
// so esbuild merges it into the entry's CSS bundle (metafile "cssBundle").

import { readFile } from 'node:fs/promises'
import { dirname, join, relative } from 'node:path'
import { pathToFileURL } from 'node:url'
import { build, version as esbuildVersion } from 'esbuild'

const CSS_PREFIX = 'asset-pipeline-css:'
const CSS_NAMESPACE = 'asset-pipeline-css'
// Import kinds of JS code; CSS @import and url() resolve as esbuild does.
const JS_KINDS = new Set(['import-statement', 'dynamic-import', 'require-call', 'require-resolve'])

async function readStdin() {
  const chunks = []
  for await (const chunk of process.stdin) chunks.push(chunk)
  return Buffer.concat(chunks).toString('utf8')
}

async function loadTransform(path) {
  if (typeof path !== 'string' || path === '') {
    throw new Error('invalid payload: no transform module')
  }
  const module = await import(pathToFileURL(path).href)
  if (module.transform !== undefined && typeof module.transform !== 'function') {
    throw new Error(`${path}: "transform" must be a function`)
  }
  if (module.transform !== undefined && !(module.filter instanceof RegExp)) {
    throw new Error(`${path}: "filter" must be a RegExp`)
  }
  if (
    module.bundle !== undefined
    && !(Array.isArray(module.bundle) && module.bundle.every(name => typeof name === 'string'))
  ) {
    throw new Error(`${path}: "bundle" must be a list of package names`)
  }
  return module
}

// Marks package imports external, except the bundled packages and their
// subpaths ("react-dom" also bundles "react-dom/client"). Subpath imports
// ("#client/constants", package.json "imports") are private to the importing
// package and always resolve.
function externals(bundle) {
  return {
    name: 'asset-pipeline-externals',
    setup(build) {
      build.onResolve({ filter: /^[^./#]/ }, (args) => {
        if (!JS_KINDS.has(args.kind))
          return undefined
        const bundled = bundle.some(
          name => args.path === name || args.path.startsWith(`${name}/`),
        )
        return bundled ? undefined : { path: args.path, external: true }
      })
    },
  }
}

// Runs the transform module over the files its filter matches. The CSS it
// returns is kept in `styles` and imported through the virtual namespace,
// keyed by the path relative to the root (an absolute path would end up in
// source maps).
function transformer(module, root, ssr) {
  return {
    name: 'asset-pipeline-transform',
    setup(build) {
      const styles = new Map()
      build.onResolve({ filter: /^asset-pipeline-css:/ }, args => ({
        path: args.path.slice(CSS_PREFIX.length),
        namespace: CSS_NAMESPACE,
      }))
      build.onLoad({ filter: /.*/, namespace: CSS_NAMESPACE }, args => ({
        contents: styles.get(args.path) ?? '',
        loader: ssr ? 'empty' : 'css',
        resolveDir: join(root, dirname(args.path)),
      }))
      if (module.transform === undefined)
        return
      build.onLoad({ filter: module.filter, namespace: 'file' }, async (args) => {
        const result = await module.transform(await readFile(args.path, 'utf8'), {
          filename: args.path,
          ssr,
        })
        if (typeof result?.code !== 'string') {
          throw new TypeError(`the transform returned no code for ${relative(root, args.path)}`)
        }
        let contents = result.code
        if (typeof result.css === 'string' && result.css !== '') {
          const key = `${relative(root, args.path)}.css`
          styles.set(key, result.css)
          contents += `\nimport ${JSON.stringify(CSS_PREFIX + key)};\n`
        }
        return { contents, loader: result.loader ?? 'js', resolveDir: dirname(args.path) }
      })
    },
  }
}

// The tsconfig's jsxImportSource wins over esbuild's option of the same
// name, so the transform module's goes into the tsconfig.
function tsconfigRaw(payload, module) {
  const tsconfig = JSON.parse(payload.tsconfigRaw || '{}')
  const jsxImportSource = module.jsxImportSource ?? payload.jsxImportSource
  return { ...tsconfig, compilerOptions: { ...tsconfig.compilerOptions, jsxImportSource } }
}

async function pass(payload, module, ssr) {
  const bundle = module.bundle ?? []
  const tsconfig = tsconfigRaw(payload, module)
  const result = await build({
    absWorkingDir: payload.root,
    entryPoints: payload.entries,
    outdir: payload.outdir,
    outbase: '.',
    entryNames: ssr ? 'ssr-[name]-[hash]' : '[name]-[hash]',
    chunkNames: ssr ? 'ssr-[name]-[hash]' : '[name]-[hash]',
    bundle: true,
    splitting: true,
    format: 'esm',
    platform: ssr ? 'node' : 'browser',
    target: payload.target,
    charset: 'utf8',
    minify: Boolean(payload.minify),
    // Libraries bundled into the output (React, in the server bundle too)
    // pick their production build by it.
    define: {
      'process.env.NODE_ENV': JSON.stringify(payload.minify ? 'production' : 'development'),
    },
    sourcemap: payload.minify ? false : 'inline',
    jsx: 'automatic',
    jsxImportSource: tsconfig.compilerOptions.jsxImportSource,
    tsconfigRaw: tsconfig,
    loader: ssr ? { '.css': 'empty' } : {},
    metafile: true,
    write: true,
    logLevel: 'silent',
    plugins: [transformer(module, payload.root, ssr), externals(bundle)],
  })
  return result.metafile
}

function formatError(error) {
  if (Array.isArray(error?.errors) && error.errors.length > 0) {
    return error.errors
      .map((message) => {
        const location = message.location
        const where = location ? `${location.file}:${location.line}:${location.column}: ` : ''
        return where + message.text
      })
      .join('\n')
  }
  return String(error?.message ?? error)
}

async function main() {
  let payload
  try {
    payload = JSON.parse(await readStdin())
  }
  catch (error) {
    throw new Error(`invalid payload: ${error?.message ?? error}`)
  }
  const module = await loadTransform(payload?.transform)
  if (payload.version === true) {
    process.stdout.write(
      JSON.stringify({
        version: String(module.version ?? ''),
        esbuild: esbuildVersion,
        node: process.versions.node,
      }),
    )
    return
  }
  if (
    !Array.isArray(payload.entries)
    || typeof payload.root !== 'string'
    || typeof payload.outdir !== 'string'
  ) {
    throw new TypeError('invalid payload: expected {transform, entries, root, outdir, …}')
  }
  const browser = await pass(payload, module, false)
  const server = await pass(payload, module, true)
  process.stdout.write(JSON.stringify({ browser, server }))
}

try {
  await main()
}
catch (error) {
  process.stderr.write(`${String(error?.stack ?? error)}\n`)
  process.stdout.write(JSON.stringify({ error: formatError(error) }))
  process.exitCode = 1
}

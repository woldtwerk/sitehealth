// Installs globalThis.Drupal before any renderer or component module loads.
import { runWithTranslations } from './drupal.mjs'
// Renders one payload: { renderer, ssr_module, module, export?, tag?, props?,
// attributes?, slots?, importMap, translations? }.
//
// Runs where component code may run: in a worker of the sidecar's pool
// (worker.mjs) or in the one-shot CLI process. Both import resolve.mjs (the
// module hooks) and fetch-scope.mjs first; the sidecar's main thread
// (server.mjs) never imports this module.
import { registerNativePackages, rendererModuleUrl, setImportMap, toFileUrl } from './resolve.mjs'

const renderers = new Map()

/**
 * Loads the server renderer a payload names (an IslandRenderer plugin's
 * ssr_module). Renderers are runtime code, so only files in an
 * ssr/renderers/ directory of a module, theme or profile are accepted; see
 * rendererModuleUrl().
 */
function loadRenderer(payload) {
  const url = rendererModuleUrl(payload.ssr_module)
  let pending = renderers.get(url)
  if (!pending) {
    // Before the import: the renderer's own imports of its ssrNative
    // packages resolve natively already.
    registerNativePackages(url)
    // A renderer that cannot be imported (e.g. a broken node_modules after a
    // deploy) is the setup's fault, not the component's: 503, which Drupal
    // does not cache as a failure of the component. A renderer that loads but
    // exports no renderToStaticMarkup() stays a plain (permanent) error.
    pending = import(url)
      .catch((error) => {
        throw Object.assign(error instanceof Error ? error : new Error(String(error)), {
          status: 503,
        })
      })
      .then((mod) => {
        if (typeof mod.renderToStaticMarkup !== 'function') {
          throw new TypeError(`Renderer "${payload.renderer}" exports no renderToStaticMarkup()`)
        }
        return mod
      })
    // A failed import is not cached: the next request tries again.
    pending.catch(() => renderers.delete(url))
    renderers.set(url, pending)
  }
  return pending
}

/**
 * Renders one payload to HTML.
 *
 * Errors carry an HTTP-like "status" when they are not the component's
 * fault: 503 for a renderer that cannot be loaded. Any other error is the
 * component's own (500). The sidecar answers with it, the CLI reports it as
 * transient.
 *
 * Exported because every transport uses it: the sidecar's workers
 * (worker.mjs) and entry scripts of other transports (the one-shot CLI of
 * sdc_islands_cli_ssr). Keeping one function means a payload renders the same
 * whatever the process model is. The caller renders one payload at a time
 * per thread: the import map is replaced, not merged (see setImportMap()).
 *
 * The renderer's result goes back unchanged: { html } or a string, plus
 * optional "head" (a list of { tag, attributes, content }, see head.mjs),
 * "requests" and "fallback". Drupal validates it (SsrResult.php).
 */
export async function render(payload) {
  if (typeof payload.module !== 'string' || !payload.module.startsWith('/')) {
    throw new Error('module must be a root-relative URL')
  }
  // First: renderers import framework packages through the page's import map
  // (e.g. a framework and its render-to-string package).
  setImportMap(payload.importMap)
  const renderer = await loadRenderer(payload)
  const mod = await import(toFileUrl(payload.module))
  // The island's Drupal.t() strings (see drupal.mjs).
  const result = await runWithTranslations(payload.translations, () =>
    renderer.renderToStaticMarkup(mod, payload))
  return typeof result === 'string' ? { html: result } : result
}

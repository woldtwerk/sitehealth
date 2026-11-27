// The only owner of globalThis.fetch in an SSR thread.
//
// SSR never needs the network: data comes from Drupal (see DataFetcher and
// the renderers that replay its responses). Importing this module replaces fetch() with a
// dispatcher that rejects, so component code cannot make requests from the
// server (no session, and a server-side request forgery vector otherwise).
// A renderer that replays what Drupal fetched runs the render inside
// runWithFetch(): only code in that async scope sees its fetch, everything
// else in the thread keeps getting the rejecting default.
//
// Entry scripts (worker.mjs, sdc_islands_cli_ssr's cli.mjs) import it before
// any renderer or component module.
import { AsyncLocalStorage } from 'node:async_hooks'

const scope = new AsyncLocalStorage()

globalThis.fetch = (input, init) => {
  const scoped = scope.getStore()
  return scoped
    ? scoped(input, init)
    : Promise.reject(new TypeError('fetch() is disabled during SSR; use useJsonApiClient()'))
}

/**
 * Runs fn with fetchImpl as the fetch() of everything it calls, also across
 * awaits.
 *
 * @template T
 * @param {(input: RequestInfo | URL, init?: RequestInit) => Promise<Response>} fetchImpl
 * @param {() => T} fn
 * @returns {T} The result of fn.
 */
export const runWithFetch = (fetchImpl, fn) => scope.run(fetchImpl, fn)

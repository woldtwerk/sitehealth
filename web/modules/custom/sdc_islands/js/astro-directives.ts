/**
 * `idle` and `visible` client directives for Canvas islands.
 *
 * Canvas' Astro bundle only ships `only` and `load`, and Canvas always builds
 * islands with client="only"; IslandSsr switches islands that have server
 * markup to "load", so all of them hydrate immediately. These two directives
 * defer hydration until the browser is idle or the island scrolls into view,
 * for markup that does not have to be interactive right away.
 *
 * `media` is not implemented. Its query would have to come from the directive
 * options, and Canvas puts the framework name there (`opts` is
 * `{name: <component name>, value: <framework>}`, see Canvas'
 * AstroIsland::preRenderIsland()), so a media query would be read as a
 * framework. For the same reason `rootMargin` (visible) and `timeout` (idle)
 * are not configurable; both use Astro's defaults.
 *
 * After registering, each directive dispatches its `astro:<name>` event.
 * Canvas' hydration.js is a classic header script, so islands upgrade and call
 * start() while this module (a module script, hence deferred) has not run yet.
 * start() finds `Astro[client]` undefined and parks on such an event; the
 * dispatch re-enters it, which then runs this directive. That re-entry does
 * not hydrate eagerly: the directive only schedules it.
 */

import { onIdle, onVisible } from '@sdc-islands/directives'

type Hydrate = () => void | Promise<void>
type LoadHydrator = () => Promise<Hydrate>

/** The directive options Astro passes: Canvas' `opts` attribute as parsed. */
interface DirectiveOptions {
  name?: string
  value?: unknown
}

type Directive = (load: LoadHydrator, options: DirectiveOptions, el: HTMLElement) => void

declare global {
  interface Window {
    Astro?: Record<string, Directive>
  }
}

async function run(load: LoadHydrator): Promise<void> {
  const hydrate = await load()
  await hydrate()
}

const idle: Directive = (load) => {
  onIdle(() => void run(load))
}

// The island itself, unless it has no box: Canvas' hydration.css gives islands
// display: contents, which an IntersectionObserver never reports as
// intersecting. Then its first child with a box stands in, the root of the
// server markup, not a <script> (Astro's own loader observes the children for
// the same reason).
const visible: Directive = (load, _options, el) => {
  const target
    = getComputedStyle(el).display === 'contents'
      ? ([...el.children].find(child => child.getClientRects().length > 0) ?? el)
      : el
  onVisible(target, () => void run(load))
}

const astro = (window.Astro ??= {})
// ??= so a future Canvas that ships the real loaders wins.
astro.idle ??= idle
window.dispatchEvent(new Event('astro:idle'))
astro.visible ??= visible
window.dispatchEvent(new Event('astro:visible'))

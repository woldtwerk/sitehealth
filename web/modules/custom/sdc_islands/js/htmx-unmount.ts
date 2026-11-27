/**
 * Unmounts the islands that htmx removes from the page.
 *
 * Astro unmounts a removed island on its next `astro:after-swap` event, which
 * a Drupal page never fires, and until then keeps a document listener that
 * references the island. The framework roots (React's, Preact's, …) listen for
 * `astro:unmount` only, so every swapped-out island would leak its root.
 *
 * htmx fires `htmx:beforeCleanupElement` once for each element it removes,
 * the swap target's children and all their descendants alike (cleanUpElement()
 * in htmx.js), so listening on the document finds islands at any depth.
 * `htmx:drupal:unload` is not used: it is an alias of `htmx:beforeSwap` and
 * fires for the swap target only. The event also fires for elements that stay
 * (hx-disable), and an island may only be moved; Astro's own unmount() sends
 * `astro:unmount` only for an island that is no longer connected, so it runs
 * once the swap has finished.
 *
 * Islands that htmx inserts hydrate by themselves: the custom element starts
 * in connectedCallback, so nothing is needed for them.
 */

type Island = HTMLElement & { unmount?: () => void }

document.addEventListener('htmx:beforeCleanupElement', ({ target }) => {
  const island = target as Island | null
  if (!island?.localName?.endsWith('-island') || typeof island.unmount !== 'function') {
    return
  }
  const { unmount } = island
  queueMicrotask(() => {
    // Astro registered it for the next view transition, which never comes.
    document.removeEventListener('astro:after-swap', unmount)
    unmount.call(island)
  })
})

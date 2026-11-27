/**
 * The scheduling half of the `idle` and `visible` client directives.
 *
 * Shared by the browser libraries of all renderer modules, which import it as
 * "@sdc-islands/directives" (library sdc_islands/directives), so all
 * frameworks wait for the same moment.
 * `rootMargin` (visible) and `timeout` (idle) use Astro's defaults.
 */

/**
 * Runs the callback when the browser is idle.
 *
 * Safari before 18 has no requestIdleCallback; a timeout is the same trade-off
 * with a fixed delay instead of an idle period.
 */
export function onIdle(callback: () => void): void {
  if ('requestIdleCallback' in window) {
    window.requestIdleCallback(callback)
  }
  else {
    setTimeout(callback, 200)
  }
}

/**
 * Runs the callback once the element scrolls into view.
 *
 * Without IntersectionObserver there is no cheaper moment than now.
 */
export function onVisible(element: Element, callback: () => void): void {
  if (!('IntersectionObserver' in window)) {
    callback()
    return
  }
  const observer = new IntersectionObserver((entries) => {
    for (const entry of entries) {
      if (entry.isIntersecting) {
        observer.disconnect()
        callback()
        return
      }
    }
  })
  observer.observe(element)
}

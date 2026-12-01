/**
 * Live scan status through the Mercure hub of FrankenPHP.
 *
 * One EventSource per page, opened while the dashboard wrapper
 * `[data-sitehealth-live]` is in the document and closed when it is gone or its
 * URL changed. A progress event refreshes the region #sitehealth-dashboard at
 * most every two seconds, leading and trailing, so the last event is never
 * dropped; a completion refreshes at once. htmx's own `throttle` would drop
 * events, so the throttle is here.
 *
 * The dashboard library is attached only while the hub is configured. A
 * main-content htmx response loads it once; the listeners below then follow
 * every swap and history restore, so the stream is reopened for the new
 * project without a reload.
 */

interface HtmxEventDetail {
  target?: Element | null
  elt?: Element | null
  path?: string
  successful?: boolean
}

interface HtmxGlobal {
  trigger: (element: Element, event: string) => void
}

declare global {
  interface Window {
    htmx?: HtmxGlobal
  }
}

const WRAPPER = '[data-sitehealth-live]'
const REGION_ID = 'sitehealth-dashboard'
const TRIGGER = '[data-sitehealth-live-trigger]'
const REFRESH_EVENT = 'sitehealth:refresh'
const REFRESH_INTERVAL = 2000
const BANNER_DELAY = 5000

const wrapper = (): HTMLElement | null => document.querySelector<HTMLElement>(WRAPPER)
const trigger = (): HTMLElement | null => wrapper()?.querySelector<HTMLElement>(TRIGGER) ?? null
const banner = (): HTMLElement | null => wrapper()?.querySelector<HTMLElement>('[data-sitehealth-live-error]') ?? null
const detailOf = (event: Event): HtmxEventDetail => (event as CustomEvent<HtmxEventDetail>).detail
const isRegion = (element: unknown): boolean => element instanceof Element && element.id === REGION_ID
const isTrigger = (element: unknown): boolean => element instanceof Element && element.matches(TRIGGER)
const isActive = (): boolean => wrapper()?.getAttribute('data-sitehealth-live-active') === '1'

let source: EventSource | null = null
let url: string | null = null
/** Whether the current stream has opened before (a reconnect is coming). */
let opened = false
/** The one renewal after a refused token; reset by a successful open. */
let renewed = false
/** Reopen after the refresh request settled, never in a loop. */
let pendingReopen = false
let bannerTimer: number | null = null
let refreshTimer: number | null = null
let lastRefresh = 0

function clearBannerTimer(): void {
  if (bannerTimer !== null) {
    window.clearTimeout(bannerTimer)
    bannerTimer = null
  }
}

function showBanner(): void {
  clearBannerTimer()
  banner()?.removeAttribute('hidden')
}

function hideBanner(): void {
  banner()?.setAttribute('hidden', '')
}

/** Refreshes the region through the trigger element it declares. */
function refresh(): void {
  const element = trigger()
  if (!element) {
    return
  }
  if (window.htmx) {
    window.htmx.trigger(element, REFRESH_EVENT)
  }
  else {
    element.dispatchEvent(new CustomEvent(REFRESH_EVENT, { bubbles: true }))
  }
}

function runRefresh(): void {
  if (refreshTimer !== null) {
    window.clearTimeout(refreshTimer)
    refreshTimer = null
  }
  lastRefresh = Date.now()
  refresh()
}

/**
 * Leading and trailing throttle: the first event refreshes, a burst ends with
 * one more refresh and no event falls between two of them.
 */
function refreshSoon(): void {
  const wait = REFRESH_INTERVAL - (Date.now() - lastRefresh)
  if (wait <= 0) {
    runRefresh()
    return
  }
  if (refreshTimer === null) {
    refreshTimer = window.setTimeout(runRefresh, wait)
  }
}

function close(): void {
  source?.close()
  source = null
  url = null
  opened = false
  renewed = false
  pendingReopen = false
  clearBannerTimer()
  if (refreshTimer !== null) {
    window.clearTimeout(refreshTimer)
    refreshTimer = null
  }
  lastRefresh = 0
  hideBanner()
}

function open(next: string): void {
  source?.close()
  const stream = new EventSource(next)
  source = stream
  url = next
  opened = false
  stream.addEventListener('scan-progress', () => refreshSoon())
  stream.addEventListener('scan-completed', () => runRefresh())
  stream.onopen = () => {
    clearBannerTimer()
    hideBanner()
    // A reconnect may have missed events; an active run changes while the
    // stream connects.
    if (opened || isActive()) {
      runRefresh()
    }
    opened = true
    renewed = false
  }
  stream.onerror = () => {
    if (stream.readyState === EventSource.CLOSED) {
      // The hub refuses the token, e.g. after it ran out. One renewal: the
      // refresh sets a new cookie, then the stream is reopened.
      if (renewed) {
        pendingReopen = false
        showBanner()
        return
      }
      renewed = true
      pendingReopen = true
      refresh()
      return
    }
    // EventSource reconnects by itself; only report a stream that stays down.
    clearBannerTimer()
    bannerTimer = window.setTimeout(() => {
      bannerTimer = null
      if (source?.readyState !== EventSource.OPEN) {
        showBanner()
      }
    }, BANNER_DELAY)
  }
}

/** Opens the stream of the wrapper, or closes the one of a page without it. */
function sync(): void {
  const element = wrapper()
  const next = element?.getAttribute('data-sitehealth-live') ?? null
  if (!element || !next) {
    if (source) {
      close()
    }
    return
  }
  if (source && url === next) {
    return
  }
  open(next)
}

/** The banner's button: refresh, then reopen the stream. */
function reload(): void {
  renewed = false
  pendingReopen = true
  hideBanner()
  refresh()
}

document.addEventListener('htmx:configRequest', (event) => {
  const detail = detailOf(event)
  if (!isTrigger(detail.elt) || typeof detail.path !== 'string') {
    return
  }
  const target = new URL(detail.path, window.location.href)
  if (target.origin === window.location.origin) {
    target.searchParams.set('_wrapper_format', 'drupal_htmx')
    detail.path = target.toString()
  }
})

// A failed region request: the banner offers the manual refresh.
function requestFailed(event: Event): void {
  if (!isTrigger(event.target)) {
    return
  }
  pendingReopen = false
  showBanner()
}
document.addEventListener('htmx:responseError', requestFailed)
document.addEventListener('htmx:sendError', requestFailed)
document.addEventListener('htmx:timeout', requestFailed)
document.addEventListener('htmx:afterRequest', (event) => {
  if (isTrigger(event.target) && detailOf(event).successful === false) {
    requestFailed(event)
  }
})

// A completed swap of the region is also the end of a token renewal. The event
// is dispatched on the new region element; detail.target still points at the
// one the outerHTML swap removed.
document.addEventListener('htmx:afterSettle', (event) => {
  if (pendingReopen) {
    pendingReopen = false
    hideBanner()
    const next = wrapper()?.getAttribute('data-sitehealth-live') ?? null
    if (next) {
      open(next)
    }
    return
  }
  if (isRegion(event.target)) {
    hideBanner()
  }
  sync()
})

document.addEventListener('htmx:historyRestore', sync)
window.addEventListener('pageshow', sync)
window.addEventListener('pagehide', close)

document.addEventListener('click', (event) => {
  if ((event.target as Element | null)?.closest('[data-sitehealth-live-reload]')) {
    reload()
  }
})

sync()

export {}

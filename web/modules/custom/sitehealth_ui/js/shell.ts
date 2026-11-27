/**
 * Navigation glue of the app shell: htmx (core/drupal.htmx) boosts the links
 * of #app-shell into <main id="main">, and the header button controls the
 * sidebar. The markup is in the theme's page.html.twig.
 *
 * Nothing here needs the sidebar island: it reads the same
 * `data-sidebar-state` attribute and the URL itself.
 */

type HtmxEventDetail = Record<string, any>

interface HtmxGlobal {
  config: Record<string, unknown>
  trigger: (element: Element, event: string) => void
  ajax: (verb: string, path: string, context: Record<string, unknown>) => Promise<void>
}

interface DrupalGlobal {
  htmx?: { addAssets: (data: unknown[]) => Promise<unknown> }
  detachBehaviors: (context: Element, settings: unknown, trigger: string) => void
}

declare global {
  interface Window {
    htmx?: HtmxGlobal
    Drupal?: DrupalGlobal
    drupalSettings?: {
      path?: { baseUrl?: string, pathPrefix?: string, currentQuery?: Record<string, string> }
      sitehealthUi?: { titleSuffix?: string }
    }
  }
}

const SIDEBAR_COOKIE = 'sidebar_state'
// Same breakpoint as the `md:` classes in page.html.twig.
const desktop = window.matchMedia('(min-width: 768px)')

const main = (): HTMLElement | null => document.getElementById('main')
/** The header slot of the admin menu, see below. */
const adminSlot = (): HTMLElement | null => document.getElementById('admin-menu-slot')
const progressBar = (): HTMLElement | null => document.getElementById('nav-progress')
const detailOf = (event: Event): HtmxEventDetail => (event as CustomEvent<HtmxEventDetail>).detail
const isMain = (element: unknown): boolean => (element as Element | undefined)?.id === 'main'

/** The path below the base path and the language prefix, without leading slash. */
function relativePath(pathname: string): string {
  const base = window.drupalSettings?.path?.baseUrl ?? '/'
  const prefix = window.drupalSettings?.path?.pathPrefix ?? ''
  let path = pathname.startsWith(base) ? pathname.slice(base.length) : pathname.replace(/^\//, '')
  if (prefix && path.startsWith(prefix)) {
    path = path.slice(prefix.length)
  }
  return path
}

/** Administrative routes are the ones below /admin (Drupal's `_admin_route`). */
function isAdminPath(pathname: string): boolean {
  const path = relativePath(pathname)
  return path === 'admin' || path.startsWith('admin/')
}

/**
 * Core's active-link.js marks links by `drupalSettings.path` (currentPath and
 * currentQuery). The settings of a swapped response are merged by core, but
 * the server computes currentQuery from the htmx request itself, whose query
 * carries ajax_page_state[...] and _wrapper_format, so no link would match.
 * The query the visitor sees is the URL without those parameters; none at
 * all means the key is absent, as on a normal page load.
 */
function fixCurrentQuery(url: string): void {
  const path = window.drupalSettings?.path
  if (!path) {
    return
  }
  const query = new URL(url, window.location.href).searchParams
  const visible: Record<string, string> = {}
  query.forEach((value, key) => {
    if (!key.startsWith('ajax_page_state') && key !== '_wrapper_format' && key !== '_triggering_element_name') {
      visible[key] = value
    }
  })
  if (Object.keys(visible).length > 0) {
    path.currentQuery = visible
  }
  else {
    delete path.currentQuery
  }
}

/**
 * Paths that must never be swapped into #main: they end the session, run a
 * batch or the updater, or answer with something that is not a page.
 */
const NO_BOOST_PATH
  = /^(?:user\/logout|batch(?:\/|$)|update\.php|core\/|cron\/|system\/(?:files|temporary)\/|sites\/[^/]+\/files\/)|\.(?:pdf|zip|gz|tgz|tar|csv|xlsx?|docx?|pptx?|txt|json|xml|po|pot|png|jpe?g|gif|svg|webp|ico|mp[34]|webm)$/i

/**
 * Whether an element of the shell must keep its normal browser behavior.
 *
 * - Forms: htmx would boost every form, POST included. Forms keep their normal
 *   submit (admin forms, forms with files or Ajax), except those that opted in
 *   with their own hx-* attributes: sitehealth_ui's FormHooks sets `hx-post`
 *   on the forms of app routes, and those are left alone here.
 * - Links that Drupal's ajax.js handles (`use-ajax`: dialogs, ajax links):
 *   a boosted listener would run next to ajax.js and navigate as well.
 * - Links with a target other than _self, downloads, external links, logout,
 *   batch, update.php and file URLs.
 */
function mustNotBoost(element: Element): boolean {
  if (element instanceof HTMLFormElement) {
    return !Array.from(element.attributes).some(attribute => attribute.name.startsWith('hx-') && attribute.name !== 'hx-boost')
  }
  if (!(element instanceof HTMLAnchorElement)) {
    return false
  }
  if (
    element.classList.contains('use-ajax')
    || element.hasAttribute('download')
    || element.hasAttribute('data-dialog-type')
    || (element.target && element.target !== '_self')
    || /\bexternal\b/.test(element.rel)
  ) {
    return true
  }
  return NO_BOOST_PATH.test(relativePath(element.pathname))
}

/**
 * Marks what must not be boosted before htmx decides. htmx fires this event
 * per element before it looks at `hx-boost`, for the page and for every swap;
 * cancelling the request later would leave a link htmx already called
 * preventDefault() for dead.
 */
document.addEventListener('htmx:beforeProcessNode', (event) => {
  const element = event.target
  if (element instanceof Element && mustNotBoost(element) && element.getAttribute('hx-boost') !== 'false') {
    element.setAttribute('hx-boost', 'false')
  }
})

// Back/forward refetch the page from the server instead of restoring a
// snapshot that could show stale scores. htmx swaps only #main then, because
// of hx-history-elt on it.
if (window.htmx) {
  window.htmx.config.historyCacheSize = 0
}

/**
 * Asks Drupal for the main content only (HtmxRenderer: messages and the
 * controller's output, plus the assets that are new to the page).
 *
 * core's htmx-assets.js does this for elements with
 * `data-hx-drupal-only-main-content`, but the attribute is not inherited and
 * on a boosted request the element is the <a>, so the rule is "every request
 * that swaps into #main".
 */
document.addEventListener('htmx:configRequest', (event) => {
  const detail = detailOf(event)
  if (!isMain(detail.target)) {
    return
  }
  const url = new URL(detail.path, window.location.href)
  // Admin pages need the page's blocks (title, local tasks and actions), which
  // a main-content-only response lacks: they are fetched as full pages and
  // #main is taken from the response (htmx:beforeSwap below).
  if (url.origin === window.location.origin && !isAdminPath(url.pathname)) {
    url.searchParams.set('_wrapper_format', 'drupal_htmx')
    detail.path = url.toString()
  }
  // The header slot already holds the (hydrated) admin menu: the server need
  // not render it again (ShellBuilder::adminMenu() answers with nothing).
  if (adminSlot()?.firstElementChild) {
    detail.headers['X-Sitehealth-Admin-Menu'] = '1'
  }
})

/**
 * A response that is a full page, not main content only (a redirect drops the
 * query parameter): take #main out of it.
 *
 * Core's htmx-assets.js already stripped the assets from detail.serverResponse
 * (and runs first: this library depends on it).
 */
document.addEventListener('htmx:beforeSwap', (event) => {
  const detail = detailOf(event)
  if (!isMain(detail.target) || typeof detail.serverResponse !== 'string') {
    return
  }
  // A form post that ends in 403/404/500: htmx swaps no error response, and
  // there is no link to hand to the browser (a POST cannot be repeated by a
  // reload). Show Drupal's error page in #main instead.
  if (detail.requestConfig?.verb === 'post' && detail.xhr?.status >= 400) {
    detail.shouldSwap = true
    detail.isError = false
  }
  if (/<main\b[^>]*\sid="main"/.test(detail.serverResponse)) {
    if (!detail.serverResponse.includes('id="app-shell"')) {
      // A full page without the shell (the login page after a redirect, a
      // plain-layout route): swapping its <main> into ours would leave a
      // half page. Let the browser load it.
      detail.shouldSwap = false
      window.location.assign(detail.pathInfo?.responsePath ?? detail.pathInfo?.requestPath ?? window.location.href)
      return
    }
    detail.selectOverride = '#main'
    detail.swapOverride = 'outerHTML transition:true'
  }
  // Core's htmx:drupal:unload fires on the element that issued the request, a
  // link that may live outside #main: detach the behaviors of the old content.
  const element = main()
  if (detail.shouldSwap !== false) {
    fixCurrentQuery(detail.pathInfo?.responsePath ?? detail.pathInfo?.requestPath ?? window.location.href)
  }
  if (detail.shouldSwap !== false && element) {
    window.Drupal?.detachBehaviors(element, window.drupalSettings, 'unload')
  }
})

/**
 * Core attaches behaviors on `htmx:drupal:load`, which it triggers on the
 * parent of the element that issued the request: for a link inside #main
 * that element is gone after the swap (the event never reaches the document),
 * for a sidebar link it is the wrong context. So #main gets its own event
 * after settle, and only once the new CSS/JS is loaded: core starts loading
 * the assets but does not wait for them. Wrapping addAssets() is how the
 * promise is reached.
 */
let assetsLoaded: Promise<unknown> = Promise.resolve()
const drupalHtmx = window.Drupal?.htmx
if (drupalHtmx) {
  const addAssets = drupalHtmx.addAssets.bind(drupalHtmx)
  drupalHtmx.addAssets = (data) => {
    assetsLoaded = addAssets(data)
    return assetsLoaded
  }
}

/**
 * htmx swaps no 4xx/5xx response and a network error swaps nothing: let the
 * browser load the link, which shows Drupal's real error page.
 */
function loadWithBrowser(event: Event): void {
  const { elt, target } = detailOf(event)
  if (isMain(target) && elt instanceof HTMLAnchorElement) {
    window.location.assign(elt.href)
  }
}
document.addEventListener('htmx:responseError', loadWithBrowser)
document.addEventListener('htmx:sendError', loadWithBrowser)
document.addEventListener('htmx:timeout', loadWithBrowser)

/**
 * The admin menu lives in the header slot #admin-menu-slot, outside #main, and
 * is only for admin pages. Entering the admin area from an app page: the
 * full-page response carries the slot as an out-of-band element, which htmx
 * swaps in. Once there, the island stays (moving between admin pages does not
 * re-hydrate it, an open menu is not torn down; leaving the area only hides
 * the slot), so back/forward need no request either. A restore of an admin
 * page whose slot never got the menu (the page was loaded as an app page and
 * the admin page comes from the history of an earlier visit) reloads it.
 */
function syncAdminMenu(pathname: string): void {
  adminSlot()?.classList.toggle('hidden', !isAdminPath(pathname))
}

document.addEventListener('htmx:oobBeforeSwap', (event) => {
  const target = detailOf(event).target as HTMLElement | undefined
  if (target?.id === 'admin-menu-slot' && target.firstElementChild) {
    event.preventDefault()
  }
})

document.addEventListener('htmx:pushedIntoHistory', (event) => {
  const path = detailOf(event).path
  if (typeof path === 'string') {
    syncAdminMenu(new URL(path, window.location.href).pathname)
  }
})

document.addEventListener('htmx:historyRestore', () => {
  syncAdminMenu(window.location.pathname)
  const slot = adminSlot()
  if (slot && isAdminPath(window.location.pathname) && !slot.firstElementChild) {
    window.location.reload()
  }
})

// Slim progress bar and aria-busy while a navigation request runs.
function startProgress(): void {
  const bar = progressBar()
  if (!bar) {
    return
  }
  bar.style.transition = 'none'
  bar.style.width = '0'
  bar.style.opacity = '1'
  // Commit the reset before the transition starts.
  void bar.offsetWidth
  bar.style.transition = 'width 8s cubic-bezier(0.1, 0.8, 0.2, 1)'
  bar.style.width = '85%'
}

function finishProgress(): void {
  const bar = progressBar()
  if (!bar) {
    return
  }
  bar.style.transition = 'width 150ms ease-out, opacity 300ms ease 150ms'
  bar.style.width = '100%'
  bar.style.opacity = '0'
}

document.addEventListener('htmx:beforeRequest', (event) => {
  if (isMain(detailOf(event).target)) {
    main()?.setAttribute('aria-busy', 'true')
    startProgress()
  }
})

// afterRequest does not reach the document when the swap removed the link
// that started the request (it is dispatched on that element), so the swap
// events end a successful navigation and afterRequest a failed one.
function endNavigation(): void {
  main()?.removeAttribute('aria-busy')
  finishProgress()
}
document.addEventListener('htmx:afterRequest', (event) => {
  if (isMain(detailOf(event).target)) {
    endNavigation()
  }
})

document.addEventListener('htmx:afterSettle', (event) => {
  if (!isMain(event.target)) {
    return
  }
  endNavigation()

  // Attach the behaviors of the new content (ajax.js, tabledrag, details,
  // vertical tabs, machine names, autocomplete, ...).
  void assetsLoaded.catch(() => {}).then(() => {
    const element = main()
    if (element && window.htmx) {
      window.htmx.trigger(element, 'htmx:drupal:load')
    }
  })

  // The title of a main-content-only response lacks the site name.
  const suffix = window.drupalSettings?.sitehealthUi?.titleSuffix
  if (suffix && !document.title.endsWith(suffix)) {
    document.title += suffix
  }

  // A form that came back with validation errors: focus the first invalid
  // field (Drupal marks them aria-invalid and with the class `error`).
  // Otherwise focus the new heading so assistive technology announces the page.
  const invalid = document.querySelector<HTMLElement>(
    '#main [aria-invalid="true"], #main input.error, #main select.error, #main textarea.error',
  )
  if (invalid) {
    invalid.focus()
    return
  }
  const heading = document.querySelector<HTMLElement>('#main h1')
  const focusTarget = heading ?? main()
  if (focusTarget) {
    focusTarget.setAttribute('tabindex', '-1')
    focusTarget.focus({ preventScroll: true })
  }
})

/**
 * The sidebar island is outside #main and not re-rendered by navigation, so
 * its project switcher and project navigation are stale after a project was
 * created, renamed or deleted. The response of that form post carries the
 * `HX-Trigger` event below (HtmxRedirectSubscriber); once the new page is in
 * #main, the sidebar panel is fetched from a full page response and swapped.
 */
let refreshSidebar = false
document.addEventListener('sitehealth:projects-changed', () => {
  refreshSidebar = true
})
document.addEventListener('htmx:afterSettle', (event) => {
  if (!refreshSidebar || !isMain(event.target) || !window.htmx) {
    return
  }
  refreshSidebar = false
  void window.htmx.ajax('GET', window.location.href, {
    target: '#app-sidebar-panel',
    select: '#app-sidebar-panel',
    swap: 'outerHTML',
  })
})

// A restored page needs its Drupal behaviors like any swapped content.
document.addEventListener('htmx:historyRestore', () => {
  const element = main()
  if (element && window.htmx) {
    window.htmx.trigger(element, 'htmx:drupal:load')
  }
})

/**
 * Toggles the sidebar. The state is the `data-sidebar-state` attribute of
 * #app-shell (the sidebar island and the column width follow it) and the
 * shadcn cookie `sidebar_state` ("true" is expanded), which the server reads to
 * render the right state on the next page load. Below `md` the panel is a
 * Sheet owned by the island: it gets an event.
 */
function toggleSidebar(): void {
  if (!desktop.matches) {
    document.dispatchEvent(new CustomEvent('sitehealth:sidebar-toggle-mobile'))
    return
  }
  const shell = document.getElementById('app-shell')
  if (!shell) {
    return
  }
  const collapsed = shell.dataset.sidebarState !== 'collapsed'
  shell.dataset.sidebarState = collapsed ? 'collapsed' : 'expanded'
  const secure = window.location.protocol === 'https:' ? '; Secure' : ''
  document.cookie = `${SIDEBAR_COOKIE}=${collapsed ? 'false' : 'true'}; path=/; max-age=31536000; SameSite=Lax${secure}`
}

// Delegated, so the button needs no re-binding.
document.addEventListener('click', (event) => {
  if ((event.target as Element | null)?.closest('[data-sidebar-toggle]')) {
    toggleSidebar()
  }
})

document.addEventListener('keydown', (event) => {
  if (event.key.toLowerCase() === 'b' && (event.metaKey || event.ctrlKey) && !event.altKey) {
    event.preventDefault()
    toggleSidebar()
  }
})

export {}

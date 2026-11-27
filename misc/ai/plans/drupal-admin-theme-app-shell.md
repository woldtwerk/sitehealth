# Plan: Drupal admin UI inside a shadcn/htmx app shell

Replayable plan for turning a Drupal 11 site with `sdc_islands` (React islands,
SSR) + shadcn + Tailwind 4 into one app where the **Drupal admin pages render
inside the app shell** and navigation never hard-reloads. Written from the
Sitehealth build (Nov 2026). Each step names a verifiable result.

## Target

- One theme for app and admin (no Claro/admin theme). `/admin/*` renders in
  the shell: sidebar, header, `<main id="main">`.
- Navigation via **Drupal core htmx** (`core/drupal.htmx`): boosted links swap
  `#main` only. Back/forward, title, focus and active links keep working.
- Header shows the **Drupal admin menu** (menu `admin`) as a shadcn
  **NavigationMenu**, only on admin pages, fetched from the core **linkset**
  endpoint.
- The **user menu** (sidebar footer) has an "Administration" entry with an icon
  linking to `/admin`, shown only with access.
- Core admin JS (behaviors, Ajax, tabledrag, vertical tabs, machine name,
  autocomplete, dialogs) keeps working after swaps.

## Prerequisites (verify first)

| Check | How | Expected |
|---|---|---|
| Canvas installed | `ddev drush pml --status=enabled \| grep canvas` | `sdc_islands` needs `#type astro_island` + `canvas/astro.hydration` |
| SSR sidecar running with secret | `ddev drush status-report` (SSR line) | no error; `$settings['sdc_islands_ssr_secret']` = `SDC_ISLANDS_SSR_SECRET` |
| Full import map on every page | `sdc_islands` `AttachedImportMapProcessor` | fragments never need new specifiers |
| Islands unmount on htmx cleanup | `sdc_islands/js/htmx-unmount.ts` | no leaked React roots |
| One React copy | `readlink -f node_modules/react` from theme + `sdc_islands_react` | same store path |
| No admin theme | `ddev drush cget system.theme admin` | `''` |

## Key decisions and why

1. **Shell only on opted-in routes.** A route option (`_sitehealth_ui_app`)
   plus admin routes (`_admin_route`) get the shell via a preprocess/route
   subscriber. Never hack core templates or routes.
2. **`#main` is never inside a React root.** htmx replaces it; a React root
   owning it would break. Consequence: shadcn's `SidebarProvider`/`SidebarInset`
   (one React tree) can't be used as-is. Sidebar state lives on a static
   wrapper (`#app-shell[data-sidebar-state]`), stored in the `sidebar_state`
   cookie, read server-side for the initial render (cache context
   `cookies:sidebar_state`). The island only reads the attribute
   (`useSyncExternalStore` + `MutationObserver`). The toggle button is static
   HTML handled by a small TS file (click + Ctrl/Cmd+B).
3. **Main-content-only responses.** Core's `HtmxRenderer`
   (`_wrapper_format=drupal_htmx`) returns title + messages + main content, but
   **no `#main` wrapper**. So: swap `innerHTML` into `#main`, no `hx-select`.
   Core only adds the wrapper format for elements with
   `data-hx-drupal-only-main-content`; boosted `<a>` don't have it, so a request
   hook must add `_wrapper_format=drupal_htmx` to every request targeting
   `#main`. If a full page comes back (redirect dropped the param), select
   `#main` from it in `htmx:beforeSwap`.
4. **History:** `htmx.config.historyCacheSize = 0` + `hx-history-elt` on
   `#main`. DOM snapshots of hydrated islands restore dead islands; refetching
   is correct and cheap.
5. **Title:** the fragment `<title>` is only the route title; append the site
   name from `drupalSettings`.
6. **Errors:** 4xx/5xx/network errors fall back to a normal browser load.
7. **Admin menu via linkset**, not server props: enable
   `system.feature_flags:linkset_endpoint: true`, fetch
   `/system/menu/admin/linkset` (RFC 9264, attributes
   `drupal-menu-hierarchy`, `drupal-menu-machine-name`) in the island during SSR
   and on the client. The linkset response is access-filtered per user.
   Project-scoped menus (with route params from the current page) can't use
   linkset — the linkset request has its own route; build those server-side.
8. **Admin menu only on admin pages.** The header is outside `#main`, so it
   must update on app↔admin navigation (OOB swap of a header slot or make the
   admin menu part of the swapped region). Vary by `route`.
9. **Active links:** core `core/drupal.active-link` sets `is-active` from
   `drupalSettings.path` + `data-drupal-link-system-path`. After a swap,
   `drupalSettings.path` must describe the new page, and stale `is-active`
   outside `#main` must be removed. Islands keep their own `aria-current`.
10. **Core `.hidden` vs Tailwind:** `system/base`'s `hidden.module.css` is
    unlayered and beats Tailwind utilities (`hidden dark:block` never shows).
    Override it in the theme `libraries-override` (`system/base: css: component:
    css/components/hidden.module.css: false`) and re-add **only**
    `.visually-hidden` (+ `.focusable:active/:focus-within`) inside a CSS layer.
    Tailwind already provides `hidden`/`invisible`.
11. **shadcn primitives in `ui/`, compositions as SDCs in `components/`.**
    Every SDC is its own React root; Radix compound parts share context and
    can't be split into separate SDCs. Static markup in many places (tables)
    = one HTML-only island per table, not one per button.

## Findings from the build (read before replaying)

- **Admin pages are fetched as full pages**, not main-content-only: the
  `drupal_htmx` response loses page title, local tasks and local actions
  (blocks). Select `#main` from the full response. A full page without
  `#app-shell` (login, other layouts) is loaded by the browser instead.
- **Core admin controllers print no `<h1>`**: keep the page title block on
  admin routes; wrap admin content in `.drupal-admin`.
- **Local tasks/actions/page title come from block placements**; ship them in
  the theme's `config/install` (`block.block.<theme>_{page_title,local_tasks,
  local_actions}.yml`) for fresh installs.
- **Core's `menu-local-task` template ignores `is_active`**: override it in the
  theme so the active tab is marked server-side (needed for view transitions).
- **Boost exclusions belong in `htmx:beforeProcessNode`** (set
  `hx-boost="false"` before htmx binds); cancelling in `htmx:beforeRequest`
  leaves dead links. Exclude forms without own `hx-*`, `.use-ajax`,
  `[data-dialog-type]`, `target`, `download`, `rel=external`, `/user/logout`,
  `/batch`, `update.php`, `/core/`, `/cron/`, file URLs.
- **`htmx:drupal:load` fires on the parent of the requesting element**, which
  is gone for links inside `#main`. Trigger it on `#main` after settle, after
  new assets have loaded (wrap `Drupal.htmx.addAssets`; core doesn't wait).
  Detach behaviors of the old content before the swap.
- **`drupalSettings.path.currentQuery`** must be reset to the visible URL
  query after a swap; the htmx request's `ajax_page_state` otherwise makes
  `active-link.js` match nothing.
- **SSR fetch from a React island is not replayed** (`sdc_islands_react` has no
  fetch replay; that lived in `sdc_islands_preact`). Instead, PHP calls
  `sdc_islands`' `DataFetcher` (internal sub-request with the visitor's
  session) for `/system/menu/admin/linkset` and passes the body as a prop; the
  island renders from it and revalidates once on the client. `/system/menu/` is
  in `fetch_prefixes` by default. `PayloadCache` stores only round 0, so no
  per-user data leaks. Cache metadata: `user`, `user.permissions`, `route`,
  `languages:language_interface`, `config:system.menu.admin`, access result of
  `system.admin`.
- **Header admin menu across htmx navigation**: header slot
  `#admin-menu-slot` is an OOB target, filled only when empty (keeps an open,
  hydrated menu across admin→admin), hidden by JS outside `/admin`.
- **NavigationMenu bugs:** the shadcn viewport variant centers dropdowns under
  the whole list → use `viewport={false}`. Hover timers make open/close flaky →
  click-only.
- **Radix menus + htmx boost:** htmx `preventDefault`s the boosted click, so
  Radix skips its own close and the menu stays open or reopens after load.
  Make menus with links controlled and close them from the link; suppress
  focus return to the trigger only after a navigation, never after Escape.
  Portal links must be boosted explicitly.
- **Progress bar + view transitions:** the bar's snapshot got stretched to
  ~20px. Give it its own `view-transition-name`, fix the group height, hide its
  old/new images. Sidebar and header get their own names without animation.
- **Admin CSS is unlayered and scoped by `.drupal-admin`** because core CSS is
  unlayered; Tailwind utilities inside admin content lose against it.
- **`linkset_endpoint`** is set in the UI module's `hook_install` + an update
  hook while there is no exported config.
- Rough edges: vertical-tabs border faint in dark mode; wide tables overflow
  `#main`.

### Caching / lazy builders (findings)

- **Core never serves `_admin_route` pages from Dynamic Page Cache**
  (`dynamic_page_cache_deny_admin_routes`: `UNCACHEABLE (response policy)`);
  forms add `max-age 0` (`poor cacheability`). Only app pages can be a HIT.
  Placeholders still keep the shell parts cheap on admin pages (render cache).
- **`user` anywhere in the page = per-user page entries / uncacheable.** Move
  everything per user behind `#lazy_builder` + `#create_placeholder` with
  `#cache keys + contexts` on the placeholder element: contexts of a
  placeholder key the render cache but do not bubble into the page's DPC
  entry. Same-permission users then share one page entry (verified: HIT for the
  second user, each sees only their own name).
- **Contexts on a lazy builder's result are not enough for the render cache:**
  keys and contexts must be on the placeholder element (the cid is computed
  before the callback runs).
- **The user menu lives in the sidebar's React root** (collapse state via
  context, the mobile Sheet renders the footer too): lazy-build the whole
  sidebar island, do not split it.
- **Preprocess variables do not bubble cache metadata.** What the template
  structure depends on (route, authenticated, cookie) goes on `page.content`;
  library/drupalSettings in `hook_page_attachments`, not on a lazy island.
- **`CacheableMetadata::merge()` returns a new object.** A discarded result
  silently drops contexts/tags (seen twice).
- **Islands in placeholders threw a 500** ("You are not allowed to use
  import_maps, sdc_islands_modules in #attached"): decorators of
  `html_response.attachments_processor` consume those keys before core
  renders placeholders. Render the placeholders first in the decorator that
  consumes them (shared module fix), do not strip attachments per callback.
- **No BigPipe needed**: single flush replaces placeholders before sending,
  islands keep their SSR markup and hydrate.
- **CSRF routes** (`user.logout`) must not be in render-cached markup (token
  per session): link to the confirm route (`_csrf_confirm_form_route`).
- **Skip work the client discards:** the header slot is filled once; send
  `X-Sitehealth-Admin-Menu: 1` from `htmx:configRequest` when it holds the
  island, the builder returns nothing and the header is a cache context of the
  placeholder (about 95 -> 74 ms on a warm admin page, minus the SSR call and
  the linkset sub-request on a cold one).

### Menus (findings)

- **The sidebar island outlives htmx navigation**: hrefs must not contain the
  current slug (placeholder, swapped client-side), the project group must be
  built on every route and hidden client-side, active state is computed in the
  island. A menu-link subclass can fill `{project}` from the route for URL
  generation and access checks, but the props use the placeholder.
- **Core's active trail does not match links with route parameters** that are
  not stored with the link (`menu_tree.route_param_key` is empty).
- **Link tree access:** `checkAccess` replaces links with
  `InaccessibleMenuLink` instead of removing them; skip them by
  `$element->access`, and keep the access cacheability. `system.admin` needs an
  accessible child link besides the permission.
- **Menu link titles share the interface-translation msgid space with shipped
  config** ("Pages", "Administration"): use `title_context` (msgctxt).
- **Config labels of menus stay untranslated** in de.po (shared msgids would be
  written back into config by `locale:import`).
- Icons: lucide names in `metadata.icon`; keep the name-to-component map in a
  module the theme tests can check against the YAML.

### htmx forms (findings)

- **Core already has htmx form support** (`FormBuilder`): for any request with `HX-Request` it calls `$form_state->disableRedirect()`, so the form is **rebuilt, not redirected**; a redirect subscriber alone never sees a form redirect. Re-enable it in a last submit handler. Handlers of a pressed button replace the form-level ones, so add the handler to the form and to every element with `#submit` (an `#after_build` is too early: `FormBuilder` sets the triggering element's handlers after it).
- **`#action` is a placeholder** (`form_action_p_…`, replaced when the response is sent). Use the placeholder as the value of `hx-post`; it is replaced together with `action`. The real action keeps the query, drops `_wrapper_format`.
- **Core adds an OOB swap of the new `form_build_id`** (`data-hx-swap-oob`) when `HX-Target` does not end in `-form`. With `hx-target="#main"` htmx pulls the input out of the response and the swapped form has none: remove the attribute.
- **Core's Htmx helper writes `data-hx-*` attributes**; a check for `hx-*` attributes (boost exclusion) must cover both.
- **Elements default into a form after `hook_form_alter()`** and only where the key is unset: setting `#pre_render` or `#after_build` in the alter replaces the defaults (`preRenderForm()` writes method and action; the form had no `action`). Merge with `ElementInfoManager::getInfoProperty('form', …)`.
- **Decide on `hx-*` after the build:** `enctype=multipart` and `#ajax` are known only then (`#after_build`).
- **Core's `_wrapper_format` for POST:** `HtmxRenderer` is chosen by the query parameter, so the POST needs it in the URL (the request hook adds it for every `#main` target); the form action must not carry it.
- **`/batch` is an `_admin_route`:** "is it a shell route?" is not enough to send a redirect as `HX-Location`; keep the no-swap path list in PHP and JS in sync. Redirects to other hosts must be `HX-Redirect` (an XHR cannot follow them).
- **Entity `_entity_access` and Dynamic Page Cache:** an access result with the `user` context makes the response `UNCACHEABLE (poor cacheability)`. `orIf()` merges the cacheability of both sides, so an administrator's allowed result carried the member check's `user`: return the administrator's result alone.
- **Entity routes and placeholders:** core adds `\d+` for serial IDs; URL generation with a placeholder then throws. A `_entity_access` route also cannot be access-checked with a placeholder (the menu tree's check upcasts): use a real ID for the check and replace it in the props.
- **Stale islands outside `#main`:** the sidebar does not know a new project. A response header `HX-Trigger` plus a client-side fetch of the panel from a full page response fixes it without a reload.
- **Headers in Mink:** `setRequestHeader()` only applies to the driver's own requests; a raw `BrowserKit` client needs `setServerParameter('HTTP_HX_REQUEST', …)`.
- **Errors:** htmx does not swap 4xx/5xx; for a form POST swap them (Drupal's error page), there is no link to hand to the browser.

### Admin CSS pitfalls (core `system.admin.css` and friends)

- **Core hardcodes text colors for white** (`.system-modules label #1d1d1d`,
  `details #5c5c5b`, `.admin-requirements #666`): invisible in dark mode.
  Override with a higher-specificity selector (`#main .drupal-admin ...`).
- **`.visually-hidden` lives in a layer, unlayered `th` rules win**: a hidden
  `<th>` got height/padding/border. Re-assert hiding unlayered under
  `.drupal-admin` (`!important` is the only way to beat the element rules).
- **Core's `details` in table cells** zeroes padding and border by
  `.system-modules td details summary`; restyle with the same specificity
  plus `#main`. Summary and content need the same inline padding; content
  without `.details-wrapper` gets a margin; descriptions and `code` need
  `overflow-wrap: anywhere`.
- **Native checkboxes/radios ignore the theme**: set `color-scheme` per mode
  and draw them (`appearance: none`); the unchecked border needs 3:1
  (`--muted-foreground`, not `--input`).
- **Form checkbox rows**: make `.form-type-checkbox` a flex row; labels are
  `display: block` in tables otherwise and sit above the box. Do not reset
  `margin` on the input after setting its `margin-top`.
- stylelint: Tailwind 4 at-rules (`@theme`, `@source`, `@custom-variant`,
  `@utility`, ...) need `ignoreAtRules`; `--fix` reorders properties
  (rewrite your own edits against the fixed file).

## Steps

### 1. Admin routes get the shell
- Treat routes with `_admin_route` like app routes in the shell preprocess.
  Hide the project-scoped sidebar group on admin pages.
- Render local tasks (tabs) and local actions in `#main` on admin pages
  (block placement in theme `config/install`, or render in the page template).
  Avoid duplicate breadcrumbs (the shell has one) and duplicate page titles.
- **Verify:** `/admin/people`, `/admin/config/system/site-information`,
  `/admin/modules`, `/admin/reports/dblog`, `/admin/structure` → 200, shell
  present, tabs present.

### 2. Boost exclusions
Exclude from `hx-boost` (`hx-boost="false"` or a request filter):
logout, `/batch`, `update.php`, file downloads / non-HTML routes, links with
`target`, and Drupal dialog links (`use-ajax`, `data-dialog-type`), since
Drupal's Ajax already handles them (avoid double handling). Admin **form
submits** do a normal POST until an htmx form integration exists (redirect →
`HX-Location` subscriber).
- **Verify:** clicking a `use-ajax` operation opens the dialog once; logout
  works; tabs/pager/operations links are boosted.

### 3. Core admin JS after swaps
Core's htmx glue fires `htmx:drupal:load` → `Drupal.attachBehaviors` and loads
only new assets (via `ajax_page_state`). Check after a boosted navigation:
tabledrag, vertical tabs, machine name, entity autocomplete, dialogs,
dropbuttons, `states`.
- **Verify** in a real browser on `/admin/structure/types/manage/*/fields`,
  `/admin/config/…` forms, `/admin/structure/menu/manage/*` (tabledrag).

### 4. Admin markup styling (Tailwind layer)
One `@layer components` (or base) block in the theme for Drupal admin markup,
styled like shadcn: form items, labels, descriptions, errors, inputs, selects,
textarea, checkbox/radio, `.button`, `.button--primary`, `.button--danger`,
details/fieldsets, vertical tabs, tables (sticky header, tabledrag handles),
local tasks (`ul.tabs`, active = shadcn Tabs active trigger), local actions,
pager, status messages, dropbutton/operations, `/admin/config` block lists.
Make sure Tailwind `@source` covers templates/PHP that contain classes.

### 5. Admin menu (header NavigationMenu)
- Add shadcn `navigation-menu` primitive to `ui/` (radix-ui; relative imports,
  no "use client").
- Linkset parser as a small typed TS helper + unit test.
- SSR fetch: allow `/system/menu/` in the sidecar fetch allow-list
  (`sdc_islands.ssr` `fetch_prefixes`). **Check that SSR fetches run as the
  current user** (cookie forwarding) and that neither Drupal's render/page
  caches nor `sdc_islands`' SSR `PayloadCache` serve one user's menu to
  another. If unsafe: client-only fetch with a fixed-height skeleton.
- Hide when the linkset is empty. Render only on admin routes.
- **Pitfalls seen:** dropdown overlays mispositioned (check ancestors with
  `overflow-hidden`, `transform`, `z-index`, sticky header, sidebar offset; or
  use the `viewport={false}` variant) and flaky open/close (double hydration,
  island re-mounted by OOB swap while open, hover-vs-click, SSR/client data
  mismatch, focus loss on `htmx.process`). Keyboard: Tab/arrows, Escape,
  focus returns to trigger.

### 6. User menu entry
"Administration" + icon in the user menu dropdown → `system.admin`, only if
`Url::access()`; pass as prop with cache metadata. Portal (Radix) links must be
boosted explicitly (they render outside the boosted container) and close the
dropdown on navigation.

### 7. Active links
Attach `core/drupal.active-link`; ensure tabs/menu links carry
`data-drupal-link-system-path`; update `drupalSettings.path` from each htmx
response before behaviors attach; clear stale `is-active` outside `#main`.
- **Verify:** `/admin/people` ↔ `/admin/people/permissions` switches the
  active tab without reload.

### 7b. View transitions for tabs
- htmx 2: `transition:true` on the boosted `#main` swap (not on small
  fragment swaps); off under `prefers-reduced-motion: reduce`.
- Active tab carries `view-transition-name: active-tab` (unique per page);
  style `::view-transition-group(active-tab)` (~200ms ease-out).
- The active state must be **in the server-rendered response** (local-task
  template `is_active`), because the swap happens inside
  `startViewTransition()`. `active-link.js` runs after settle, which is too late.
- Sidebar/header outside `#main` must not animate.
- **Verify:** `/admin/people` ↔ `/permissions` ↔ `/roles`, back/forward, focus
  on h1, islands hydrate after the transition.

### 8. Caching
- App/admin pages must not be `UNCACHEABLE` in Dynamic Page Cache: put
  per-user parts (user menu, per-user menus) behind **lazy builders**
  (`#lazy_builder` + `#create_placeholder`).
- Sidebar: cache contexts `route`, `user.permissions`, `cookies:sidebar_state`.
- **Verify:** `X-Drupal-Dynamic-Cache: HIT` on second load as the same user.

### 9. Translations
English source strings; German in the UI module's `translations/de.po`
(informal du); island texts passed as translated props from PHP.
`msgfmt --check`, then `ddev drush locale:update`.

### 10. Tests and checks
- Kernel/Functional: admin route gets shell; non-admin user gets no admin menu
  markup; linkset flag on; routes 403/200.
- TS unit test for the linkset parser (vite-plus).
- phpstan + phpcs on changed PHP; eslint on TS/TSX (TS linting needs the
  antfu `typescript`/`react` options and `typescript` installed at the root).
- Real-browser check: app→admin→app, back/forward, dialogs, tabledrag, menus.

## Known limitations / follow-ups

- No real-browser automated test of the htmx island lifecycle yet.
- Some core admin screens (Views UI, Field UI, layout builder) look rough
  without Claro styling.
- Admin form submits reload; the htmx form integration is for app routes only.

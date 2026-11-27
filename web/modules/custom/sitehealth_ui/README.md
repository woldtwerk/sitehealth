# Sitehealth UI

Owns the app shell of Sitehealth: routes, placeholder pages, the sidebar menu, the project switcher data and the htmx navigation glue. The markup of the shell lives in the `sitehealth` theme (`page.html.twig`, the `app-sidebar` island); real screens, entities and permissions belong to other modules (no dependency on `sitehealth` yet).

## Functionality

- Routes `/projects` and `/projects/{project}/…` (`dashboard`, `pages`, `accessibility`, `links`, `scans`, `settings`; `/projects/{project}` is an alias of the dashboard, not a redirect). `{project}` is a plain slug.
- Every page is a `sitehealth:page-header` (breadcrumb and the `<h1>`) plus an `sitehealth:empty-state` card.
- The sidebar items are Drupal menus (`sitehealth-project`, `sitehealth`, plus core's `account` for the user menu), turned into island props by `MenuBuilder`; `ProjectProviderInterface` provides the projects.
- `js/shell.ts` connects core htmx to the shell and toggles the sidebar.
- Logged-in users are redirected from `/` to `/projects`.
- Admin routes (`/admin/*`, `_admin_route`) render inside the shell too, with the admin menu in the header (see "Admin pages").

## Routes and access

All routes share one requirement through the YAML anchor `app_access` at the top of `sitehealth_ui.routing.yml` (`_user_is_logged_in`). Replace that block with the real permission once it exists. The route option `_sitehealth_ui_app` makes the theme render the shell, and so do administrative routes (`AdminContext::isAdminRoute()`, i.e. `_admin_route`, everything below `/admin`). Other pages (login, user forms) keep the plain layout and normal reloads.

Why a request subscriber for `/` and not `system.site:page.front`: with `/projects` as front page anonymous users would get "access denied" instead of the login form.

## Projects

`ProjectProviderInterface` is the one place the shell gets projects from; `DemoProjectProvider` returns two static projects. Swap the service alias for an implementation backed by Project entities and return its real cacheability from `getCacheability()`.

## Menus (sidebar and user menu)

- **Menus.** `sitehealth-project` (Dashboard, Pages, Accessibility, Broken links, Scan history, Settings) and `sitehealth` (Projects) are menus in `config/install/system.menu.*.yml` (`sitehealth_ui_update_11002()` creates them on existing sites); the links are in `sitehealth_ui.links.menu.yml`. The user menu is core's `account` menu (My account, Log out) plus the link `sitehealth_ui.menu.administration` (`system.admin`), so Administration is access-checked by the menu tree like every other link.
- **Icons** are lucide names in the link's `metadata.icon` (`metadata.aliases` lists routes that also mark a link active). Core's account links have none: `MenuBuilder::ICONS` maps `user.page`, `user.logout`, `system.admin`. The island maps names to components in `lib/nav-icons.ts` (unknown name: circle); a theme test checks every name the server sends is known.
- **`{project}`.** The project links use `ProjectMenuLink` (`class:` in links.menu.yml): `getRouteParameters()` reads the project from the current route match (cache context `route`) and falls back to `ProjectMenuLink::PLACEHOLDER` outside a project, so the link always has a URL and an access check.
- **Props.** `MenuBuilder::items()` loads the tree with `menu.link_tree`, runs `checkAccess` and `generateIndexAndSort` and returns plain arrays (`id`, `label`, `icon`, `href`, `aliases`, `boost`); inaccessible links are skipped but their access cacheability is kept. The island gets `groups` (`project`, `main`, each with `projectScoped`) and `user.items`.
- **Deviations from a plain menu render, on purpose.** (1) Hrefs of project links carry the placeholder, not the slug, and the group is always built: the sidebar island sits outside `#main`, survives htmx navigation and hides project-scoped groups / swaps the slug on the client, so a project switch or entering a project needs no server render. "Hidden without a project" is therefore client-side. (2) Active state is computed in the island (pathname), not from core's active trail: the island is not re-rendered by htmx, and core's trail would not match anyway (stored route parameters of the links are empty). (3) A route with `_csrf_confirm_form_route` (`user.logout`) links to its confirm route: a CSRF token would sit in markup that is render-cached beyond the session. Links to non-shell pages (account form, logout) get `boost: false`.
- Access is checked for the current project only; if section access ever depends on the project, the sidebar needs a refresh after a project switch.
- **Translations.** Link titles carry `title_context: 'Sitehealth sidebar'` (`msgctxt` in de.po): "Pages" and "Administration" are msgids of shipped configuration, which an import without context would overwrite. Menu labels and descriptions are config and are not translated.

## Caching and lazy builders

App pages are served from Dynamic Page Cache (measured: MISS, then HIT; same-permission users share the entry). The page itself varies by `route`, `user.roles:authenticated`, `cookies:sidebar_state`, `languages:language_interface` only; everything per user is behind placeholders (`ShellBuilder`, a `TrustedCallbackInterface` service used as `sitehealth_ui.shell_builder:method`):

- `sidebar()`: the sidebar island with navigation, project switcher and user menu (one React root: shared sidebar state, the mobile sheet renders both). Placeholder contexts `user`, `url.path`, `route`, `cookies:sidebar_state`, `languages:language_interface`; the render cache keeps the result (and so the SSR call) per those.
- `adminMenu()`: the header slot content, admin routes only. Empty outside admin routes, without access to `system.admin`, and when the request has the header `X-Sitehealth-Admin-Menu: 1` (see below). Contexts `user`, `route`, `headers:X-Sitehealth-Admin-Menu`.

The contexts of a placeholder's `#cache` do not bubble into the page's Dynamic Page Cache entry (they only key the render cache), the contexts of what a callback renders end up on the response afterwards. BigPipe is not enabled (not needed: without it the placeholders are replaced before the response is sent, so islands keep their server-rendered markup and hydrate as before). The shell library and `drupalSettings` are attached in `hook_page_attachments` (`ShellHooks::pageAttachments()`), not by the island. The `#cache` metadata of the template's structure (route, authenticated, cookie) sits on `page.content` in `preprocessPage()`, because preprocess variables themselves do not bubble.

- **Admin pages are never served from Dynamic Page Cache**: core's `dynamic_page_cache_deny_admin_routes` policy denies every `_admin_route` (`UNCACHEABLE (response policy)`), and many admin forms are `max-age: 0` anyway. The placeholders still make the shell parts render-cached per user.
- **Islands in placeholders** need `sdc_islands`' `AttachedImportMapProcessor` to render placeholders before it consumes `import_maps` / `sdc_islands_modules` (otherwise core throws "You are not allowed to use import_maps, sdc_islands_modules in #attached"); see the sdc_islands README.
- **Admin menu slot optimization.** The header slot survives admin-to-admin navigation (an `htmx:oobBeforeSwap` guard drops the response's slot when it is filled), so rendering it was one SSR call plus one linkset sub-request thrown away per navigation. `shell.ts` now sends `X-Sitehealth-Admin-Menu: 1` when the slot holds the island; `adminMenu()` answers with nothing. History restores are plain XHRs without the header and get the full render.
- Do not call `->merge()` on `CacheableMetadata` without using the result: it returns a new object.

## Shell, layout and htmx

`ShellHooks::preprocessPage()` sets `sitehealth_shell` for app routes (sidebar island, status messages, translated labels) and removes the page title block: the page content renders its own `<h1>`, which a main-content-only response needs. Strings for the island are translated in PHP and passed as props.

- `<main id="main">` is never inside a React root. The sidebar state is the `data-sidebar-state` attribute of `#app-shell`; `js/shell.ts` writes it and the shadcn cookie `sidebar_state` (`false` is collapsed), `ShellHooks` reads the cookie so the first paint is right.
- Boosted requests that swap into `#main` get `_wrapper_format=drupal_htmx` added by `shell.ts`: core only does that for elements carrying `data-hx-drupal-only-main-content` itself, which a boosted `<a>` inside the shell does not. `HtmxRenderer` returns messages plus the controller's output, with no `#main`, so the swap is `innerHTML` into `#main` without `hx-select`. A full-page response (a redirect drops the query parameter) is detected in `htmx:beforeSwap` and `#main` is taken from it.
- Not handled by `shell.ts`: back/forward (htmx fetches the full page with a raw XHR and swaps `#main` because of `hx-history-elt`), error responses (the browser loads the link instead).
- The `<title>` of a main-content-only response is only the route title; the site name suffix is added from `drupalSettings.sitehealthUi.titleSuffix`.

## Admin pages (`/admin/*`) in the shell

`ShellHooks::preprocessPage()` treats admin routes like app routes (`$isAdmin`): sidebar, header, status messages. Differences: the page title block stays (core admin controllers print no `<h1>`), so do the local tasks/actions blocks in the content region; the project group stays hidden (the island shows it only below `/projects/{slug}`); the content is wrapped in `.drupal-admin`, which scopes `css/drupal-admin.css` of the theme. The theme ships block placements for page title, local tasks and local actions in `config/install` (existing sites already have them).

**Navigation.** `shell.ts` asks for the main content only (`_wrapper_format=drupal_htmx`) for app pages. Admin pages are fetched as full pages (the blocks are not in a main-content response) and `#main` is selected from the response (`htmx:beforeSwap`). A full page without `#app-shell` (login, plain layout) makes the browser load it instead.

**What is not boosted** (`htmx:beforeProcessNode` sets `hx-boost="false"` before htmx looks at the element, cancelling a request later would leave a dead link): all forms without own `hx-*` attributes (they submit normally for now), `.use-ajax` and `[data-dialog-type]` links (Drupal's ajax.js owns them: dialogs open without a navigation), `target`, `download`, `rel=external`, `/user/logout`, `/batch`, `update.php`, `/core/`, `/cron/`, file URLs (`/system/files`, `sites/*/files`, common file extensions).

**Behaviors after a swap.** Core triggers `htmx:drupal:load` on the parent of the element that issued the request, which for a link inside `#main` is gone after the swap. `shell.ts` therefore triggers it on `#main` itself after settle, once the new assets are loaded (it wraps `Drupal.htmx.addAssets()` to reach core's promise, which core does not wait for), and detaches behaviors of the old content on `beforeSwap`. `drupalSettings.path.currentQuery` is reset to the visible query: the server computes it from the htmx request, whose `ajax_page_state[...]` would make active-link.js match no link.

**Active links.** Local tasks are marked server-side (`menu-local-task.html.twig` of the theme: core's template ignores `is_active`), active-link.js adds `is-active` for the rest. Local tabs animate with a view transition (`active-tab`).

## Admin menu (header)

The Drupal `admin` menu is a shadcn NavigationMenu (island `sitehealth:admin-menu`) in the header slot `#admin-menu-slot`, only on admin routes and only for users who may access `system.admin`. It reads the access-filtered core linkset `/system/menu/admin/linkset` (feature flag `system.feature_flags:linkset_endpoint`, set by `hook_install()` and `sitehealth_ui_update_11001()`; elsewhere `ddev drush cset --input-format=yaml system.feature_flags linkset_endpoint true`).

- **SSR fetch.** The React renderer of `sdc_islands_react` has no fetch replay (that lived in `sdc_islands_preact`), so an island's own `fetch()` cannot be server-rendered. `ShellBuilder::adminMenu()` calls sdc_islands' `DataFetcher` instead: an internal sub-request in the visitor's session (cookies and session are taken over, so the response is the current user's), allowed by `sdc_islands.ssr:fetch_prefixes` (`/system/menu/` is in the default). The body is the island's `linkset` prop; the island renders from it and revalidates once in the browser (`useLinkset()`, SWR-like: same value, no layout shift; without a server value a fixed-size skeleton shows).
- **Cache safety.** The sub-response's cacheability (`languages:language_interface`, `user.permissions`, `config:system.menu.admin`) plus the `user` context `DataFetcher` adds for non-JSON:API fetches go into the (render-cached) island together with the access result of `system.admin`; the placeholder adds `route`. `PayloadCache` only caches round 0 (without responses), so a rendered menu is never stored per payload. The linkset response is `Cache-Control: private`.
- **Header slot.** The header is outside `#main`: a full admin response carries the slot as `hx-swap-oob` content (swapped in only when the slot is empty, so an open menu or its hydration survives moving between admin pages); `shell.ts` hides the slot outside `/admin`. A history restore of an admin page whose slot is empty reloads the page. Not rendered on app pages at load.
- **Menu shape.** Level 2 as list; where level 3 exists (Configuration) it is a three-column grouped grid on `xl`, a single column below. Deeper levels are not shown. Click-only (hover timers of Radix made it flaky), `viewport={false}` so each content sits under its trigger. Below `md` a DropdownMenu with submenus.
- The user menu (sidebar footer) has an "Administration" entry (`/admin`) for users with access to `system.admin`.

## Translations

English literals in PHP, German in `translations/de.po` (informal "du"), no entries for strings core translates, except the menu link titles (with `msgctxt`, see Menus). The project has no `locale:import-modules` script; `ddev drush locale:update` imports the file.

## Tests

`tests/src/Kernel/MenuBuilderTest.php` (menu items, access, icons, `{project}` fill, account menu with Administration only with access, logout without token), `tests/src/Kernel/ShellBuilderTest.php` (sidebar props, admin menu skipped without fetching), `tests/src/Functional/AppPagesTest.php` (routes, htmx fragment, redirect, cookie, linkset flag, admin route in the shell, header slot, linkset access, Dynamic Page Cache HIT). The Kernel tests register a synthetic `DataFetcher` so the container compiles without Canvas. A test site renders no islands (no asset build, no sidecar), so the admin menu content is checked by hand. The linkset parser's test is in the theme (`ddev exec pnpm --filter @workspace/sitehealth test`). The functional test installs the theme in `setUp()` because the test base installs the default theme before the modules. Without a built SSR sidecar an HTML-only island such as the empty-state card renders nothing, so the test does not assert its text.

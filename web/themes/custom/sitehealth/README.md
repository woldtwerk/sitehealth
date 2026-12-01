# Sitehealth

The default theme of this site: shadcn/ui components (React 19, Radix,
Tailwind 4) as server-rendered React SDC islands of `sdc_islands_react`. The
six components below are starter components. Setup and rules for the whole
stack: [docs/islands-shadcn.md](../../../../docs/islands-shadcn.md).

```sh
ddev drush theme:enable sitehealth
ddev drush config:set system.theme default sitehealth -y
ddev drush asset-pipeline:build
```

## Layout

- `components/NAME/` holds the SDCs: `NAME.component.yml`, `NAME.react.tsx`
  and `NAME.twig` (`{{ island() }}`): `feature-card` (server-only HTML),
  `signup-dialog`, `actions-menu`, `content-tabs`, `settings-form` and
  `color-mode-toggle`.
- `ui/*.tsx` are the shadcn/ui primitives, copied from shadcn/ui's
  `new-york-v4` registry (MIT, see `ui/LICENSE-shadcn.txt`). Changes: no
  `"use client"`, relative imports, `sonner.tsx` follows the `dark` class on
  `<html>` instead of `next-themes`.
- `lib/utils.ts` has `cn()`, `lib/color-mode.ts` the dark-mode toggle logic.
- `css/tailwind.css` is the global library `sitehealth/global`; it imports `css/drupal-admin.css`.
- `lib/linkset.ts` parses the menu linkset (RFC 9264 JSON) into a tree (tested with `ddev exec pnpm --filter @workspace/sitehealth test`, vite-plus), `lib/nav-link.tsx` is the htmx-boosted link of the islands.
- `components/admin-menu` is the header admin menu (`ui/navigation-menu.tsx`); see sitehealth_ui's README.

## App shell

`templates/layout/page.html.twig` renders the app shell when
`sitehealth_shell` is set (by `sitehealth_ui`, for its app routes) and the plain
layout otherwise. Components: `app-sidebar` (island: brand, project switcher ("Add project" / "No projects" when empty),
navigation, user menu, mobile Sheet; groups and user links are Drupal menus passed as props, icons are lucide names mapped in `lib/nav-icons.ts`; rendered through a lazy builder of `sitehealth_ui`), `page-header` (Twig only: breadcrumb and
`<h1>`) and `empty-state` (server-rendered card). `ui/sidebar.tsx` is a reduced
shadcn sidebar without provider, `ui/sheet.tsx` and `ui/avatar.tsx` are plain
copies.

- **`#main` outside React.** htmx replaces the content of `<main id="main">`
  on every navigation, so it must never be inside an island. shadcn's
  `SidebarProvider`/`SidebarInset` need one React tree and are therefore not
  used. The state is the `data-sidebar-state` attribute of the static
  `#app-shell`: CSS sets the column width and the island reads it
  (`useSyncExternalStore` + `MutationObserver`). The header button is static
  HTML; `sitehealth_ui/js/shell.ts` toggles the attribute and, below `md`,
  sends the event `sitehealth:sidebar-toggle-mobile` that opens the Sheet.
- **Sidebar cookie.** `sidebar_state` (shadcn's name; `false` is collapsed) is
  written by `shell.ts` and read by PHP, which renders the attribute and the
  island's `collapsed` prop: no layout shift.
- **htmx boost.** `#app-shell` has `hx-boost`, `hx-target="#main"`,
  `hx-swap="innerHTML"`. htmx does not delegate events: a link that React
  renders later (menus are portaled to `<body>`, outside the shell) must be
  processed with `htmx.process()` and carry its own `hx-*` attributes: use
  `NavLink` of `app-sidebar`. A `ref` passed through `asChild` must be kept
  when you add your own.
- **Active item.** The island follows `location.pathname` through
  `htmx:pushedIntoHistory`, `htmx:historyRestore` and `popstate`; the server
  only renders the initial state. Project hrefs contain `__project__`, filled
  in on the client. An item with `prefix` is also active for every path below
  its href (the page detail under Pages).
- **Toasts.** `components/toaster` (outside `<main>`) shows
  `[data-drupal-messages]` as sonner toasts, on load and whenever htmx or
  `Drupal.Message` adds some; `templates/misc/status-messages.html.twig` marks
  each message. Errors and warnings stay until closed or until their message
  leaves the page. The inline markup stays (hidden by `data-toaster` on
  `<html>`), so it shows without JavaScript and in the plain layout. Call
  `toast()` only inside that island: another build (`shell.ts`) would get its own
  sonner instance. `settings-form` has its own `Toaster`; on a shell page it
  would show every toast twice.
- **Strings.** Island texts arrive as props translated in PHP, never as
  English literals in TSX.
- **Core's `hidden.module.css` is removed** (`libraries-override` of
  `system/base` in `sitehealth.info.yml`): its unlayered `.hidden` would beat
  Tailwind's layered utilities (`hidden dark:block`, `hidden md:block`).
  Tailwind provides `.hidden` and `.invisible`; `.visually-hidden` (skip link,
  labels) and its `.focusable` variant are re-added in `@layer base` of
  `css/tailwind.css`. Caveat: Drupal JS that toggles the `hidden` class
  (states, details) now works through Tailwind's layered utility, which any
  unlayered rule setting `display` on that element overrides.

## Drupal admin markup

Admin routes render in the shell (`sitehealth_ui`); `page.html.twig` wraps their content in `.drupal-admin`. `css/drupal-admin.css` styles Drupal's markup there with the shadcn tokens (so dark mode follows): form items, inputs, selects, textareas, checkbox/radio, buttons (`.button`, `--primary`, `--danger`, `--small`), fieldsets, details, vertical tabs, tables (sticky header placed below the app header, tabledrag), local tasks (shadcn Tabs look) and actions, pager, status messages, dropbuttons, jQuery UI dialogs, views exposed forms and the `/admin/config` panels. **The rules are not in a CSS layer** on purpose: core's stylesheets are unlayered and would win against layered rules; the `.drupal-admin` prefix wins the specificity fight. Tailwind utilities inside admin content therefore lose against them. There is no breadcrumb block (the shell has none on admin pages). Templates overridden: `menu-local-tasks`, `menu-local-task` (server-side `is-active`), `block--local-actions-block`. `config/install` places the page title, local tasks and local actions blocks (fresh installs; the existing site has them).

## View transitions

`#main` swaps run in a view transition (`hx-swap="innerHTML transition:true"` on `#app-shell`, the same for the admin full-page swap in `shell.ts` and `NavLink`). The root fades quickly (120 ms); sidebar, header and progress bar have their own names without animation, so only the content changes. The active primary tab's pill (`ul.tabs.primary li.is-active > a::before`) has `view-transition-name: active-tab` and morphs (200 ms ease-out); the server renders the active class. `prefers-reduced-motion: reduce` switches all of it off. Browsers without `document.startViewTransition` (Firefox before 144, older Safari) swap instantly; htmx falls back on its own. Back/forward restores are not animated.

## Rules

- **One React.** React islands and `sdc_islands_react`'s
  `js/client.react.tsx` must be built in the same esbuild run, which only
  happens with the same compiler options. `tsconfig.json` therefore extends
  `sdc_islands_react`'s and sets only `include`/`exclude`, never
  `compilerOptions`. `react` and `react-dom` are pinned to the exact versions of
  `sdc_islands_react`, so pnpm links one store copy for the theme, Radix and
  sonner.
- **No `@/` alias**: an alias would be a compiler option. Import with relative
  paths (`../../ui/button`). Don't use the shadcn CLI or `components.json`.
- **`.react.tsx` suffix** for island entry files: a plain `.tsx` is a Preact
  island (Canvas' import map points `react` at Preact).
- **`ui/` stays outside `components/`**: every `.tsx` below `components/`
  next to a `component.yml` is an island entry; the primitives are only
  imported.
- **Bare imports** resolve from the importing file's directory, so packages
  used by `ui/` and the islands are dependencies in this theme's
  `package.json`.
- **Preflight is included** (`@import "tailwindcss"`): shadcn/ui relies on it.
- **Tokens on `:root` and `.dark`**, never scoped to an island: Radix renders
  dialogs, menus, popovers, selects and tooltips in portals at the end of
  `<body>`.
- **Dark mode** is the `dark` class on `<html>`, set before the first paint
  by `templates/layout/html.html.twig`: from the choice `color-mode-toggle`
  stored in localStorage, else from `prefers-color-scheme`.

## Bundled packages

asset_pipeline keeps every package import external unless the compiler
bundles it, also inside `node_modules`. `sdc_islands_react`'s
`build/transform.mjs` therefore bundles this theme's runtime dependencies and
their full transitive closure (`radix-ui`, `@radix-ui/*`, `@floating-ui/*`,
`sonner`, `lucide-react`, `clsx`, `class-variance-authority`,
`tailwind-merge`, …; see "Bundled packages" in its README). A new dependency
of `ui/` or an island must be added there with its dependencies, or SSR fails
with "Cannot find package" and the browser build keeps a bare import.

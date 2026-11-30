# Handoff: Sitehealth (state 2026-11-30)

Internal UEBERBIT tool to scan websites (crawl, Lighthouse, axe, broken links)
with projects, scores and trends. Spec: `docs/sitehealth-spec.md`. Shell/admin
findings and pitfalls: `misc/ai/plans/drupal-admin-theme-app-shell.md`.

## Done

| Spec step | State | Commit |
|---|---|---|
| 1. Stack running | done | `bd63472`, `c316806`, `392ca0b` |
| 2. Data model + access | done | `fd87072` |
| 3. Worker API + crawl | done, see `misc/ai/plans/worker-api-crawl.md` | `feat: :sparkles: add the worker API and the crawl worker` |
| 4. Lighthouse/axe, aggregation, Mercure events | not started | – |
| 5. UI | shell, navigation, admin pages, projects list/forms, favicon, project form island and toasts done; dashboard (scan start and status only, see `misc/ai/plans/dashboard-scan.md`) and broken links done; pages, issues, history are placeholders | `7c59d51`, `75280b4`, `d50467f`, `f41e495`, `feat: :sparkles: start scans from the dashboard and list broken links` |
| 6. Retention cron | not started | – |

Other commits: `d160eac` (spec + plan), `9155002` (config export, 163 files).
All commits as `Willi Woldt <willi.woldt@ueberbit.de>`, gitmoji style.

### Stack
- Drupal 11.4.14, PHP 8.5, Node 26, MariaDB 11.8, ddev on **FrankenPHP**
  (`ddev/ddev-frankenphp` add-on) with the **Mercure** hub
  (`.ddev/config.mercure.yaml`, `.ddev/frankenphp/mercure.caddyfile`: one
  named hub, modern mode, issuer = `DDEV_PRIMARY_URL`).
- SSR sidecar as a web extra daemon (`.ddev/config.sdc-islands-ssr.yaml`),
  currently over a Unix socket (`SDC_SSR_NODE_SOCKET` in `.ddev/.env`).
- Secrets in git-ignored `.ddev/.env`: `SDC_ISLANDS_SSR_SECRET`,
  `MERCURE_PUBLISHER_JWT_KEY`, `MERCURE_SUBSCRIBER_JWT_KEY`.
- Canvas 1.13 installed only for `#type astro_island` + `canvas/astro.hydration`.
- Dev deps: `drupal/core-dev` (downgraded `drupal/coder` 9 → 8.3, phpcs 4 → 3),
  `web/phpunit.xml`.

### Modules and theme
- `sdc_islands` (shared with woldtwerk/borgwarner): full import map on every
  page (cached, tags `library_info` + `asset_pipeline:manifest`); unmount on
  `htmx:beforeCleanupElement` (`js/htmx-unmount.ts`); renders placeholders
  before stripping `import_maps`/`sdc_islands_modules` (fixes the LogicException
  with lazy-built islands; also ported to woldtwerk, uncommitted there).
- `sitehealth_core` (name because the theme owns `sitehealth`): Project and
  ScanRun entities, custom tables `sitehealth_page`, `sitehealth_page_result`,
  `sitehealth_issue`, `sitehealth_link`; access handlers; permissions
  `access sitehealth`, `administer sitehealth projects`;
  `ProjectAccess::accessibleProjectIds()`; delete cascade.
- `sitehealth_ui`: shell routes, Drupal menus `sitehealth-project` (custom
  `ProjectMenuLink` fills `{project}`) and `sitehealth`, user menu = core
  `account` + Administration link; lazy builders for sidebar and admin menu;
  htmx glue (`js/shell.ts`); admin pages in the shell; header admin
  NavigationMenu from `/system/menu/admin/linkset` (admin routes only);
  projects list, add/edit/delete forms; htmx form submission with
  redirect → `HX-Location` (`HtmxRedirectSubscriber`).
- Theme `sitehealth`: shadcn primitives in `ui/`, SDC islands in
  `components/`, `css/drupal-admin.css` for core admin markup, core
  `hidden.module.css` overridden (`.visually-hidden` re-added in a layer).

### Verified
- PHPUnit: `sitehealth_core` 45, `sitehealth_ui` 51, `sdc_islands` Unit/Kernel
  green. Theme + `sdc_islands` vite-plus tests green.
- `pnpm run lint:js` / `lint:css` exit 0 (TS/TSX linting enabled; see
  `eslint.config.mjs`). phpstan/phpcs clean on module `src`.
- Browser (Chrome): htmx navigation without reloads, project create (with a
  validation error) / edit / switch / delete, admin pages, tabs view
  transition, menus.

## Decisions that changed the spec
- **Admin pages render inside the app shell** (no Claro); admin form submits
  still reload. Admin pages are fetched as full pages, `#main` selected.
- Admin menu as header NavigationMenu, only on admin routes, click-only.
- Project URLs use the entity ID (`/projects/{id}/…`), no slug.
- Modules split: `sitehealth_core` (domain) / `sitehealth_ui` (UI).

## Open

### Waiting on Willi
- `web/sites/default/settings.php` and `settings.env.dev.php` were pushed in
  `f41e495` to the **public** repository (agents may not read them): check for
  secrets and rotate any real one. `settings.php` must contain
  `$settings['sdc_islands_ssr_secret'] = getenv('SDC_ISLANDS_SSR_SECRET') ?: NULL;`
  and
  `$settings['sitehealth_worker_token'] = getenv('SITEHEALTH_WORKER_TOKEN') ?: NULL;`.
- `.grok/` was committed: remove it and add it to `.gitignore`?
- Remove Canvas? Plan: own render element + vendored Astro island runtime
  (MIT) in `sdc_islands`, Canvas optional (woldtwerk still needs it), then
  uninstall `canvas`, `canvas_stark` and unused dependencies (confirm first).
- woldtwerk port of the placeholder fix: review, check BigPipe streaming with a
  lazy island, commit there.

### Next work (recommended order)
1. Spec step 4: Lighthouse + axe jobs, storage, aggregation, Mercure events
   (Drupal publishes; subscriber JWT cookie; client `EventSource` →
   `htmx.trigger`).
2. Spec step 5 screens: pages, issues, history (server-rendered tables, htmx);
   score cards and trend chart on the dashboard; cancel button and filters.
3. Spec step 6: retention cron.

### Worker (step 3)
- Start scans on the project dashboard or with
  `ddev drush sitehealth:scan <project_id>`; cancel them with
  `sitehealth:scan-cancel <run_id>`. No cancel button and no scheduler yet.
- The token is `SITEHEALTH_WORKER_TOKEN` in `.ddev/.env`.
- Step 4 needs its own SSRF protection for the browser (it resolves DNS
  itself), and a successful crawl must then queue page audits instead of
  completing the run.

### Known issues / tech debt
- Member pages are `UNCACHEABLE` in Dynamic Page Cache (`user` context from
  membership access). Option: custom cache context for the user's accessible
  project set. Admin routes are uncacheable by core policy (`DenyAdminRoutes`).
- No real-browser automated test of the htmx island lifecycle.
- Root `tsconfig.json` missing (`sdc_islands/tsconfig.json` extends it);
  type-aware linting off; `sdc_islands/vite.config.mjs` sets `tsconfig: false`.
- `sdc_islands/tests/ssr/check-sidecar.mjs` imports the missing
  `sdc_islands_preact` module; `sdc_islands` README still lists modules that
  aren't in this checkout.
- `phpstan.neon` `excludePaths` doesn't exclude `tests/` (errors in other
  modules' tests); `sdc_islands` has pre-existing phpstan/phpcs findings.
- CLAUDE.md names `ddev composer locale:import-modules`, which doesn't exist;
  `ddev drush locale:update` is used instead.
- Core htmx version mismatch (`core.libraries.yml` 2.0.4 vs vendored 2.0.10).
- Not browser-checked: `/admin/people`, `/admin/modules/uninstall`,
  `/admin/reports/dblog`, light mode on `/admin/modules`, htmx behaviour of
  excluded forms (file/#ajax), error pages after an htmx POST.
- Admins need `access user profiles` to pick project members.

## Working rules used
- Coding is delegated to Sonnet subagents; main session orchestrates, verifies,
  commits.
- Run php/drush/pnpm/node/phpunit via `ddev exec` / `ddev drush`.
- Strings: English source, German in the module's `translations/de.po`
  (informal du), `msgfmt --check`, `ddev drush locale:update`.
- Deployments, migrations and uninstalls need a human sign-off.

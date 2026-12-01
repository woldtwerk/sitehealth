# Handoff: Sitehealth (state 2026-12-01)

Internal UEBERBIT tool to scan websites (crawl, Lighthouse, axe, broken links)
with projects, scores and trends. Spec: `docs/sitehealth-spec.md`. Shell/admin
findings and pitfalls: `misc/ai/plans/drupal-admin-theme-app-shell.md`.

## Done

| Spec step | State | Commit |
|---|---|---|
| 1. Stack running | done | `bd63472`, `c316806`, `392ca0b` |
| 2. Data model + access | done | `fd87072` |
| 3. Worker API + crawl | done, see `misc/ai/plans/worker-api-crawl.md` | `feat: :sparkles: add the worker API and the crawl worker` |
| 4a. Lighthouse/axe, issues, aggregation | done, see `misc/ai/plans/audit-lighthouse-axe.md` | `feat: :sparkles: audit pages with Lighthouse and axe` |
| 4b. Live scan status through Mercure | done, see `misc/ai/plans/mercure-live-status.md` | `feat: :sparkles: update the dashboard live through Mercure` |
| 5. UI | shell, navigation, admin pages, projects list/forms, favicon, project form island and toasts done; dashboard (scan start, status, scores and counts, see `misc/ai/plans/dashboard-scan.md`) and broken links done; pages, issues, history are placeholders | `7c59d51`, `75280b4`, `d50467f`, `f41e495`, `feat: :sparkles: start scans from the dashboard and list broken links` |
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
  with lazy-built islands; also ported to woldtwerk, uncommitted there). Line
  wrapping from `style: :art: wrap long lines in the shared modules` is not
  ported.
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
- 2026-12-01: all PHPUnit tests under `modules/custom` pass (`run-tests.sh`
  exits 1 on doc-comment deprecations in older test classes). Worker: 75 tests
  and 17 browser tests, typecheck clean. Theme tests: 12 pass.
- `pnpm run lint:js` / `lint:css` exit 0 (TS/TSX linting enabled; see
  `eslint.config.mjs`). `lint:php` and `lint:phpstan` fail on findings listed
  under known issues; phpstan is clean on the PHP source changed in steps 4a
  and 4b.
- Real scan of `https://www.ueberbit.de` (1 page, mobile + desktop): completed
  in about 40 s with scores, issues and both reports.
- Live dashboard in headless Chromium (worker container) with real scans:
  queued → running → progress → completed without a reload; arriving by htmx
  navigation; leaving and returning; a refused token (one renewal) and a lasting
  refusal (banner, "Reload status"). Not tested: expiry after the real 15
  minutes, progress over several pages.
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
1. Spec step 5 screens: pages, issues, history (server-rendered tables, htmx);
   score cards and trend chart on the dashboard; cancel button and filters.
   Until the issues screen exists, issues are only counted on the dashboard.
2. Spec step 6: retention cron.

### Live status (step 4b)
- Needs `$settings['sitehealth_mercure']` (`url` = public base URL,
  `subscriber_key`) in `settings.php`; added locally. Production also needs the
  hub configured with the same key and issuer. Without the entry the dashboard
  has a manual refresh link.
- Events are published only from web requests: `sitehealth:scan-cancel` (drush)
  updates no open dashboard.
- The hub cookie is `__Secure-mercure_access_token`; a token that does not cover
  a topic connects but receives nothing.
- `js/live.ts` has no unit test (no DOM test runner without a new dependency).
- Low, open: the wrapper's "active" flag is not updated by a region refresh (one
  extra request per reconnect); a 200 response without the dashboard region would
  show no banner.

### Worker (steps 3 and 4a)
- Start scans on the project dashboard or with
  `ddev drush sitehealth:scan <project_id>`; cancel them with
  `sitehealth:scan-cancel <run_id>`. No cancel button and no scheduler yet.
- The token is `SITEHEALTH_WORKER_TOKEN` in `.ddev/.env`.
- Restart the worker after changing its code or dependencies (`ddev restart`
  when `.ddev/docker-compose.worker.yaml` changed). Browser tests only run in
  the worker container (command in `worker/README.md`).
- The browser reaches the network only through the worker's filtering proxy.
- Chromium's sandbox is off by default. Before production, enable it and
  restrict outbound network access (`worker/README.md`).
- At most 2 audits of a run are leased at once, and one worker runs one job at
  a time: 500 pages take roughly 5 hours (extrapolated from one page). No new
  scan of the project can start meanwhile.
- Raw reports are in `private://sitehealth/reports/` (here `/private/`, ignored
  by git); each page keeps those of its 5 newest runs.

### Known issues / tech debt
- Audit follow-up (low): report files stay behind if deleting them fails or
  PHP dies between write and transaction. A result Drupal rejects is retried
  like any failure.
- `worker/test/host-limiter.test.ts` has a timing assertion that fails now and
  then.
- A vitest cache in `worker/node_modules/.vitest-cache` breaks the browser tests
  (read-only mount): delete it.
- `lint:php` fails (47 findings): 37 long translatable strings and type
  annotations in `asset_pipeline`, `sdc_islands` and `importmap_polyfill`, 10 in
  `sitehealth_core` / `sitehealth_ui`.
- `lint:phpstan` fails (378 findings), including `mixed` type errors in
  `sitehealth_core` / `sitehealth_ui` tests, new ones among them.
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
- Parallel coders share one working tree (ddev mounts only this checkout): every
  prompt names the coder's files and forbids `git checkout`, `restore`, `reset`,
  `stash` and `clean`.
- Run php/drush/pnpm/node/phpunit via `ddev exec` / `ddev drush`.
- Strings: English source, German in the module's `translations/de.po`
  (informal du), `msgfmt --check`, `ddev drush locale:update`.
- Deployments, migrations and uninstalls need a human sign-off.

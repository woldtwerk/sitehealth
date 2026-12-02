# Handoff: Sitehealth (state 2026-12-02)

Internal UEBERBIT tool to scan websites (crawl, Lighthouse, axe, broken links)
with projects, scores and trends. Spec: `docs/sitehealth-spec.md`. Shell/admin
findings and pitfalls: `misc/ai/plans/drupal-admin-theme-app-shell.md`.

## Where things stand

- Committed: spec steps 1 to 6 and every screen. Step 5 is complete with the
  score cards, the trend chart and the cancel button. `main` is 8 commits ahead
  of `origin`; nothing pushed.
- The audit of the screens (1 medium, 5 low findings) is fixed and committed;
  the dashboard feature then went through its own audit and advisor review, and
  the two gaps they raised are closed (the stale cancel form is built like the
  start form, and the metric labels are shared with the scan history).
- An untracked `session-*.md` in the repository root is not part of the work; do
  not commit it.

## Done

| Spec step | State | Commit |
|---|---|---|
| 1. Stack running | done | `bd63472`, `c316806`, `392ca0b` |
| 2. Data model + access | done | `fd87072` |
| 3. Worker API + crawl | done, see `misc/ai/plans/worker-api-crawl.md` | `feat: :sparkles: add the worker API and the crawl worker` |
| 4a. Lighthouse/axe, issues, aggregation | done, see `misc/ai/plans/audit-lighthouse-axe.md` | `feat: :sparkles: audit pages with Lighthouse and axe` |
| 4b. Live scan status through Mercure | done, see `misc/ai/plans/mercure-live-status.md` | `feat: :sparkles: update the dashboard live through Mercure` |
| 5. UI: shell, navigation, admin pages, projects, favicon, project form island, toasts, dashboard (`dashboard-scan.md`), broken links | done | `7c59d51`, `75280b4`, `d50467f`, `f41e495`, `feat: :sparkles: start scans from the dashboard and list broken links` |
| 5. UI: accessibility issues, see `misc/ai/plans/issues-screen.md` | done | `feat: :sparkles: add the accessibility, pages and scan history screens` |
| 5. UI: pages, page detail, scan history, see `misc/ai/plans/pages-history.md` | done | same commit |
| 5. UI: dashboard score cards with deltas, trend chart, cancel button | done | `feat: :sparkles: add score cards, a trend chart and a cancel button to the dashboard` |
| 6. Retention cron, see `misc/ai/plans/retention-cron.md` | done | `feat: :sparkles: expire page results and reports after twelve months` |

Other commits: `d160eac` (spec + plan), `9155002` (config export, 163 files).
Gitmoji style, subject line only. Recent commits are authored as `woldtwerk`,
earlier notes named the UEBERBIT identity: confirm which one to use.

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
  `sitehealth_issue`, `sitehealth_link`, `sitehealth_job`; access handlers;
  permissions `access sitehealth`, `administer sitehealth projects`;
  `ProjectAccess::accessibleProjectIds()`; delete cascade; `ScanRepository` and
  `IssueRepository` for the screens; `LighthouseReport` (parses a stored report);
  `RetentionHooks` (cron).
- `sitehealth_ui`: shell routes, Drupal menus `sitehealth-project` (custom
  `ProjectMenuLink` fills `{project}`) and `sitehealth`, user menu = core
  `account` + Administration link; lazy builders for sidebar and admin menu;
  htmx glue (`js/shell.ts`); admin pages in the shell; header admin
  NavigationMenu from `/system/menu/admin/linkset` (admin routes only);
  projects list, add/edit/delete forms; htmx form submission with
  redirect → `HX-Location` (`HtmxRedirectSubscriber`); screens in
  `AppPageController` (projects, dashboard, accessibility, links),
  `PagesController` and `ScanHistoryController`.
- Theme `sitehealth`: shadcn primitives in `ui/`, SDC islands in
  `components/`, `css/drupal-admin.css` for core admin markup, core
  `hidden.module.css` overridden (`.visually-hidden` re-added in a layer).

### Verified
- 2026-12-02, dashboard widgets: `sitehealth_core` 178 tests / 2613 assertions,
  `sitehealth_ui` kernel+unit 40 / 629, `DashboardAndLinksTest` 7 / 172,
  `ScanHistoryTest` 4 / 82, theme vitest 17 / 17, phpstan clean on the changed
  sources, phpcs clean on every changed file, `msgfmt` clean, asset build with
  the browser and server island builds free of external imports. In a real
  browser (logged in as uid 1) the cards show the scores, the deltas and the
  rings, the chart draws four lines with axes and legend, and the console stays
  empty. The cancel flow was checked functionally: run cancelled, jobs gone,
  start form back; a stale cancel on a finished run reports instead of
  overwriting it.
- 2026-12-01, with the uncommitted work: all 63 PHPUnit classes under
  `modules/custom` pass (`run-tests.sh --concurrency 4`; it exits 1 on
  doc-comment deprecations in older test classes). phpcs is clean on the changed
  PHP files, phpstan on the 10 changed source files. `lint:js`, `lint:css` and
  `msgfmt` pass.
- 2026-12-01, before it: worker 75 tests and 17 browser tests, typecheck clean;
  theme tests 12 pass. Neither was changed since.
- Headless Chromium on the local site, new screens: issue filters, rule view,
  back, empty filter, dashboard link, pages list and sorting, page detail, scan
  history with deltas; no page, console or HTTP errors, no htmx parameters in
  links. The local project has one page, so pagers and sorting over several pages
  are covered by tests only. The page detail's Lighthouse audits section shows,
  but its content was not compared with a real report (agents may not read
  `private/`; tests use generated fixtures).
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
- Table filters and sorting are links, not GET forms. Accessibility issues are
  grouped by rule; a rule opens its affected elements.
- The pages list shows the newest **completed** run.
- The dashboard's cards and chart also follow the completed runs: the scan box
  keeps the newest run (which may be running), the widgets keep the newest
  completed one with the run before it for the delta.
- The trend chart is client-rendered (`client:visible`) because recharts 3
  measures its container in an effect and renders an empty chart on the server.
  No chart without JavaScript; the heading and the accessible summary stay.

## Open

### Waiting on Willi
- `web/sites/default/settings.php` and `settings.env.dev.php` were pushed in
  `f41e495` to the **public** repository (agents may not read them): check for
  secrets and rotate any real one. `settings.php` must contain
  `$settings['sdc_islands_ssr_secret'] = getenv('SDC_ISLANDS_SSR_SECRET') ?: NULL;`
  and
  `$settings['sitehealth_worker_token'] = getenv('SITEHEALTH_WORKER_TOKEN') ?: NULL;`.
- Retention: the spec only limits page results (12 months) and reports (5 per
  page). Rows in `sitehealth_link`, `sitehealth_issue`, `sitehealth_job` and
  `sitehealth_page` are never expired and links grow with every scan. Decide on a
  rule.
- Cron: `automated_cron` is not enabled, so the retention (and the favicon queue)
  needs a system cron calling `drush cron`, in production too.
- The local test project (ID 3) is limited to 1 page: raise it to try progress,
  pagers and sorting.
- `.grok/` was committed: remove it and add it to `.gitignore`?
- Remove Canvas? Plan: own render element + vendored Astro island runtime
  (MIT) in `sdc_islands`, Canvas optional (woldtwerk still needs it), then
  uninstall `canvas`, `canvas_stark` and unused dependencies (confirm first).
- woldtwerk port of the placeholder fix: review, check BigPipe streaming with a
  lazy island, commit there.

### Next work (recommended order)
1. Layout of the new tables: the scan history (12 columns) scrolls sideways on a
   1360 px window, long selectors wrap mid-word, table links are only underlined
   on hover.
2. Cheap follow-ups the reviews named: a composite index
   `sitehealth_scan_run (project, created)` for the three dashboard queries (the
   existing index covers page results, not runs), the missing root
   `tsconfig.json` the theme tsconfig extends, and the two >130-char lines in
   `FormIslandProps.php` that make `pnpm lint:php` red at HEAD.
3. The untested cancel re-check: nothing proves that a member removed between
   rendering the cancel form and submitting it gets a 403 (the code re-checks).

### Audit of the uncommitted work (2026-12-01)
No access, cross-project, XSS, cache, retention or translation problem found.
1. **Medium:** the page detail shows open issues only when the page has a stored
   result. After the retention removed a page's last result, its issues are
   still listed on the accessibility screen but hidden on the detail
   (`sitehealth-page.html.twig`, `PagesController::page()`).
2. Low: on the page detail no sidebar item is active (the Pages menu link lacks
   `aliases: [sitehealth_ui.page]`).
3. Low: `IssueRepository::rules()` needs row lookups, a temporary table and a
   filesort, over all history with `status=all`. A covering index
   `(project_id, rule_id, status, impact, page_id)` would help; it is a schema
   update (sign-off). Latency not measured.
4. Low: `LighthouseReport::fromUri()` checks the prefix without rejecting `..`,
   so a hand-edited row could read another file inside `private://`.
5. Low: a report just under the 20 MiB limit could exhaust memory in
   `json_decode()` (estimate; real reports are far smaller).
6. Low: a pager page out of range shows "no results" on the scan history
   instead of the pager; the pages list clamps via `PagerSelectExtender` and
   never showed the bug.
All six findings are fixed in the working tree; the two minor notes (page loaded
twice, retention log timezone) remain open.
- Minor: the page detail loads the page twice (title callback); the retention
  log line formats the date in PHP's time zone.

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
- `lint:phpstan` fails (424 findings), including `mixed` type errors in
  `sitehealth_core` / `sitehealth_ui` tests, new ones among them; none in
  Sitehealth source files.
- A module can implement `hook_theme()` only once: add screen templates to
  `ThemeHooks::theme()`.
- Run errors ("No page could be audited.") are stored and shown in English.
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
- Coding is delegated to coder agents (Claude subagents, or `opencode run` when
  switched on); the main session plans, verifies and commits.
- Parallel coders share one working tree (ddev mounts only this checkout): give
  every file one owner, and forbid `git checkout`, `restore`, `reset`, `stash`
  and `clean` in every prompt.
- Run php/drush/pnpm/node via `ddev exec` / `ddev drush`.
- PHP tests only with core's `run-tests.sh`, at most 4 CPUs in total (two test
  runs in parallel: `--concurrency 2` each). It takes one `--class` per run.
- Never read or edit `web/sites/default/settings*.php` or `.ddev/.env`; never
  read `private/`.
- Strings: English source, German in the module's `translations/de.po`
  (informal du), `msgfmt --check`, `ddev drush locale:update`.
- Deployments, migrations and uninstalls need a human sign-off.
- Commit and push only when asked.

# Sitehealth – MVP specification

Internal UEBERBIT tool to scan customer websites: crawl pages, run Lighthouse and
axe audits, find broken links and show scores and trends per project. Own name
and look; the layout idea (sidebar, project switcher, score cards) is inspired
by tools like Siteimprove, but no third-party branding or wording.

## Scope

**In:** projects, crawling, Lighthouse, axe, broken links, dashboard with trends.

**Out (later):** page groups, sites behind login/basic auth, notifications,
reports/PDF/CSV export, "fix this to reach X points" hints, global search,
analytics, policy, data privacy, an overall index score.

## Users and access

- **Admins** create and edit projects and manage members.
- **Project members** (members field on Project) view projects and start scans.
- Enforced by an access handler on Project and checked again in every route.
- No project management in `/admin`; project screens live under `/projects`.

## Modules

- `sitehealth_core`: entities, custom tables, access (the theme already uses
  the machine name `sitehealth`).
- `sitehealth_ui`: routes, controllers, shell, navigation, htmx glue.

## Stack

- Drupal 11 on **FrankenPHP** (incl. Mercure hub), locally via ddev.
- `sdc_islands` (React islands with SSR), shadcn, Tailwind 4.
- **Canvas** is installed as infrastructure only (needed for `astro_island` and
  `canvas/astro.hydration`); `canvas` is added as dependency of `sdc_islands`.
- Islands receive props built server-side by Drupal. JSON:API stays disabled.

## Navigation (core htmx, no hard reloads)

- `hx-boost` on the app shell, `hx-target`/`hx-select` = `#main`. A small JS
  hook adds `_wrapper_format=drupal_htmx` to boosted requests.
- Links are real `<a href>`; they work without JS, in new tabs and on middle-click.
- URL is pushed; `<title>` is taken from the response on page navigation only
  (`ignoreTitle: false`), not on fragment swaps.
- History snapshot cache disabled (`historyCacheSize: 0`); back/forward
  refetches from the server via htmx.
- Slim progress bar during requests, `aria-busy="true"` on `#main`, focus moves
  to the new `<h1>` after a swap.
- Admin pages (`/admin/*`) also render inside the app shell and are boosted.
  There is no separate admin theme. Admin form submissions reload until the
  htmx form integration exists. Links that must not be swapped (logout, batch,
  downloads, Drupal dialog links) are excluded from boost.
- The Drupal admin menu (`admin`) is a shadcn NavigationMenu in the header,
  fetched from the core linkset endpoint `/system/menu/admin/linkset`
  (`system.feature_flags:linkset_endpoint: true`) during SSR and on the client.
  It is hidden for users without admin links.

### Forms

- App-theme forms submit via `hx-post` into `#main`; validation errors come back
  as the re-rendered form.
- A response subscriber converts `RedirectResponse` into `HX-Location` for htmx
  requests.

### Tables

- Issues, pages, broken links: server-rendered tables. Filters, sorting and
  pagination are links/GET forms swapped by htmx; state lives in the URL query.
- React islands only for real widgets: score rings, trend chart, combobox, dialogs.

### sdc_islands changes

- Every page gets the **full** import map of all island modules, cached with
  cache tags.
- On `htmx:beforeCleanupElement`, dispatch `astro:unmount` to contained islands.
- Functional JS test: swap islands in and out; verify hydration, unmount, no leaks.
  If Canvas does not hydrate inserted `astro-island` elements, fix it there.

## Live scan status (Mercure SSE)

- Drupal is the only publisher, after a worker result is stored.
- Private updates on topic `/projects/{id}/scan`. Drupal issues a short-lived
  subscriber JWT scoped to the user's project topics as the
  `__Secure-mercure_access_token` cookie (HttpOnly, Secure, SameSite=Strict).
  Keys from environment variables.
- Payload: event type and counters only (e.g. `{"done":123,"total":500}`), no HTML.
- A small `EventSource` listener translates events into `htmx.trigger()`.
  Regions reload via `hx-get` with normal access checks, e.g.
  `hx-trigger="sse:scan-progress throttle:2s"`; score cards on `sse:scan-completed`.
  After a reconnect, trigger one refetch.
- No polling fallback; on disconnect show "Live updates disconnected – reload
  status" with a manual `hx-get`.

## Data model

Content entities:

- **Project**: name, base URL, members, page limit (default 500),
  include/exclude URL patterns, schedule (default weekly), desktop audit toggle.
- **ScanRun**: project, status (queued/running/completed/failed/cancelled),
  timestamps, aggregated scores per category, counts (pages ok/failed, issues).

Custom indexed tables (`hook_schema`, accessed through a repository service):

- `sitehealth_page`: project, URL, `path`, `active`.
- `sitehealth_page_result`: page × scan run; 4 Lighthouse scores, axe counts,
  status (`ok`/`failed` + reason), raw report URI.
- Issues: identified by hash of project + page + rule + selector; one row per
  issue with `first_seen_scan`, `last_seen_scan`, status `open`/`fixed`/`gone`.
- Broken links: source page, target URL, HTTP status, scan run.

Raw Lighthouse/axe reports: gzip in `private://`, last 5 per page.

### Scoring

- Category score per scan run = mean over **successful** pages; computed once on
  completion and stored on the ScanRun.
- Delta = difference to the previous **completed** scan run.
- Failed pages are excluded from the mean and shown as "X pages failed".
- Pages not found in a scan: `active=0`, history kept, open issues → `gone`.

## Scanning

### Worker

- TypeScript package in `/worker` (pnpm workspace), based on the official
  Playwright image. Locally a ddev service (`docker-compose.worker.yaml`),
  in production its own container with configurable replicas.
- **Pull model**: worker claims jobs with a lease (`POST /api/worker/claim`)
  and posts results back. Expired leases are released; max 2 retries.
- Auth: shared token from an environment variable on both sides, read via
  `getenv()` in `settings.php`, compared with `hash_equals()`. Worker routes only.
- The worker performs **all** outbound requests; PHP makes none. One exception:
  PHP fetches project favicons (`sitehealth_core`, `Favicon\FaviconFetcher`,
  with its own SSRF guard).

### Jobs

- **Crawl** (one per scan run): sitemap.xml first, then same-host link
  following; respects robots.txt, page limit and include/exclude patterns;
  records link status for the broken-links view.
- **Page audit** (one per URL): Lighthouse (mobile; desktop optional per
  project) and full axe with WCAG 2.2 AA tags, in one browser session.
  Lighthouse provides the four category scores, axe the detailed issue list.

### Politeness (global settings)

- Max 2 concurrent pages per host, 500 ms between requests, generic
  User-Agent without personal data.

### Triggering

- Manual or per-project schedule (default weekly).
- At most one active scan run per project; running scans can be cancelled
  (open jobs dropped, run marked `cancelled`).
- MVP scans public URLs only.

## Retention (daily cron)

- ScanRun aggregates: forever.
- Page results: 12 months.
- Raw reports: last 5 scans per page.

## Screens

1. Project list (admins: create project)
2. Project dashboard: 4 score cards with deltas, trend chart, scan status/start
3. Accessibility issues: filter by rule, severity, status; affected pages
4. Pages: 4 scores per page, sortable; page detail with Lighthouse audits and axe issues
5. Broken links: source page, target URL, status
6. Scan history

## Tests

- PHP Unit: score aggregation, issue de-duplication.
- PHP Kernel: repository tables, worker API (claim/lease/result), access
  control, redirect → `HX-Location` conversion.
- Functional JS: island swap lifecycle in `sdc_islands`.
- Worker: Vitest against a local fixture site with known a11y errors and
  broken links.
- No end-to-end tests in the MVP.

## Order of work

One MR per step, reviewed by a human:

1. Get the stack running: Canvas, pnpm catalog fix, theme enabled, SSR sidecar,
   ddev on FrankenPHP + Mercure, full import map, island unmount on swap.
2. Data model, Project/ScanRun entities, access.
3. Worker API in Drupal and Node worker: crawl only.
4. Lighthouse and axe jobs, result storage, aggregation, Mercure events.
5. UI: dashboard → pages → issues → broken links → history (htmx navigation,
   forms, tables).
6. Retention cron.

Production runs on UEBERBIT infrastructure; every deployment needs human approval.

## Licenses

Lighthouse (Apache-2.0), Playwright (Apache-2.0), axe-core (MPL-2.0: changes
to axe-core's own files must be published), htmx (0BSD). Have the license
situation reviewed before offering scans to customers.

## Separate tasks (not part of this project)

- htmx version mismatch in core (`core.libraries.yml` declares 2.0.4, vendored
  file says 2.0.10).
- `sdc_islands` README references a non-existent `sdc_islands_defer` module.
- Private keys under `.ddev/` (SSH keys, TLS key, possibly `auth.json`) must
  not be committed; rotate if they were ever shared.

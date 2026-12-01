# Spec step 4a: Lighthouse and axe audits, storage, aggregation

A successful crawl queues one audit job per page; the worker audits each page in
Chromium; Drupal stores results and issues and completes the run with its
aggregates. Spec: `docs/sitehealth-spec.md`. Builds on `worker-api-crawl.md`.
Part A is Drupal, part B is the worker; they share only the contract below.

Mercure live events (step 4b) are **not** part of this plan.

## Decisions

- One `audit` job per active page; it covers mobile, optionally desktop
  (`audit_desktop`), and one axe run (mobile viewport).
- All or nothing: a job is `completed` only when every requested audit worked.
  Anything else is `failed` and retried like a crawl job. After the third
  attempt the page gets one `mobile` result row with status `failed`.
- Run scores are the means over the `ok` **mobile** rows. A run with no `ok`
  page is `failed`. Deltas are computed when displayed (step 5), not stored.
- Issues come from axe violations only, one per (page, rule, selector).
  `incomplete` is only counted.
- Issue changes are stored per page result, so a cancelled run keeps what it
  already observed.
- At most 2 audit jobs of one run are leased at a time (politeness: concurrent
  pages per host). A worker audits one page at a time.
- All browser traffic goes through a filtering proxy inside the worker.

## Contract

Routes, authentication and status codes are unchanged.

### Claim

`job.type` is `crawl` or `audit`. An audit job has the same `project` object
plus:

```json
"page": { "url": "https://www.example.com/blog", "desktop": false }
```

### Result of an audit job

Failure: `{"leaseToken": "…", "status": "failed", "error": "…"}`.

Success:

```json
{
  "leaseToken": "…",
  "status": "completed",
  "audits": [
    {
      "formFactor": "mobile",
      "scores": { "performance": 87, "accessibility": 92.5, "bestPractices": 100, "seo": null },
      "report": "base64 of gzipped JSON"
    }
  ],
  "axe": {
    "violations": 3,
    "incomplete": 1,
    "issues": [
      {
        "rule": "image-alt",
        "impact": "critical",
        "selector": "main > img",
        "summary": "Images must have alternative text\nFix any of the following: …",
        "helpUrl": "https://dequeuniversity.com/rules/axe/4.14/image-alt"
      }
    ]
  }
}
```

Validation (`422`, nothing stored):

- `audits`: a list of 1 or 2; exactly one `mobile`, at most one `desktop`.
- `scores`: an object with the four keys; each `null` or a number 0–100.
- `report`: absent, `null`, or a base64 string of at most 5 MiB whose decoded
  bytes start with the gzip magic `1f 8b`.
- `axe.violations`, `axe.incomplete`: integers 0–1000000. `violations` counts
  violated rules.
- `axe.issues`: a list of at most 5000. `rule` 1–128 characters; `impact`
  `null`, `minor`, `moderate`, `serious` or `critical`; `selector` a string of
  at most 2000 characters; `summary` a string, truncated by Drupal to 2000;
  `helpUrl` `null` or an `http`/`https` URL of at most 512 characters.

The mobile report holds `{"lighthouse": …, "axe": …}`, the desktop report
`{"lighthouse": …}`.

## Part A: Drupal (`web/modules/custom/sitehealth_core`)

1. **Schema**: `sitehealth_job.page_id` (int unsigned, not null, default 0; 0
   for crawl jobs). Replace index `scan_run_id` with `scan_run_status`
   (`scan_run_id`, `status`). `sitehealth_core_update_11003()` with its own
   copy of the definitions. Update `SchemaTest`.
2. **`Scan\CrawlResultStore`**: after storing pages and links, insert one
   queued `audit` job per active page of the project with a single
   `INSERT … SELECT` (or one query of equal cost; no query per page). Set
   `pages_total`; the run stays `running`, no `finished`.
3. **`Scan\JobQueue::claim()`**:
   - add `->condition('lease_expires', 0)` to the queued select, so the
     `status_lease_expires` index gives the id order without a sort (queued jobs
     always have 0);
   - skip audit jobs of runs that already have 2 leased audit jobs (one grouped
     query for those run ids, then `NOT IN`; crawl jobs are unaffected). A
     small overshoot under concurrent claims is acceptable;
   - for audit jobs load the page URL and the project's `audit_desktop` into
     `page`. A job whose page is gone is deleted like one without a run; then,
     in its own transaction, lock the run and call `completeIfDone()`, or a run
     that lost its last open job stays `running` and blocks every later scan.
4. **`Scan\RunCompletion`** service:
   - `lock(int $run_id): void`: `SELECT … FOR UPDATE` on the run's row in
     `sitehealth_scan_run`. Must be called inside the transaction, directly
     after the conditional job update and before any plain read, so that the
     "any job left?" check sees what other workers committed.
   - `completeIfDone(int $run_id, int $now): void`: when the run is `running`
     and has no `queued` or `leased` job, aggregate in one query over its
     `mobile` page results (`AVG` of the four scores over `ok` rows, ok and
     failed counts) and count issues (`open` of the project; `first_seen_scan`
     = run; `fixed_scan` = run). Save scores (two decimals, `NULL` when there is
     no value), `pages_ok`, `pages_failed`, `issues_open`, `issues_new`,
     `issues_fixed`, `finished`, status `completed`, or `failed` with error
     "No page could be audited." when `pages_ok` is 0.
   - Lock order is always job row, then run row (as in claim and cancel).
5. **Final failure** (`JobQueue::resolveLease`, used for reported failures and
   expired leases): for an audit job that fails for good, do **not** fail the
   run; in the same transaction lock the run, insert a `mobile` page result with
   status `failed` and `error_reason`, and call `completeIfDone()`. A run that
   is no longer `running` gets no row. Crawl jobs behave as before.
6. **`Scan\AuditResultStore`**: validate everything first; then in one
   transaction: conditional update of the job to `done` (id, token, `leased`,
   type `audit`; no row → `409`), lock the run, reload it (not `running` →
   `409`), then
   - insert the page result rows (axe counts on the mobile row, 0 on desktop);
   - issues: hash = SHA-256 of project id, page id, rule and selector joined
     with `\n`; de-duplicate by hash. One query for existing
     `hash → first_seen_scan` of the page, one `upsert()` keyed on `hash` per
     chunk of 500 (status `open`, `last_seen_scan` = run, `first_seen_scan`
     preserved, `fixed_scan` `NULL`, impact/summary/help_url updated), then one
     `UPDATE` setting `fixed` and `fixed_scan` for the page's `open` or `gone`
     issues whose `last_seen_scan` is not this run;
   - `completeIfDone()`.
7. **Reports**: `Scan\ReportStore` writes
   `private://sitehealth/reports/{project}/{run}/{page}-{formFactor}.json.gz`.
   Files are written before the transaction and deleted again when it fails.
   When the private file system is not configured or a write fails, log it and
   store the result with `report_uri` `NULL`. After commit prune the page:
   keep the reports of its 5 newest scan runs, delete older files and set their
   `report_uri` to `NULL`. `CleanupHooks`: scan run delete removes the run's
   directory, project delete the project's directory.
8. **Dispatch**: the result route picks the store by the job's type; each store
   rejects a job of another type. A missing job stays `409`. `ScanManager`
   keeps working unchanged (cancel deletes audit jobs too).
9. **Docs**: README: audit jobs, completion rules, issue life cycle, reports and
   the settings line `$settings['file_private_path']`. Never read or edit
   `web/sites/default/settings*.php` or `.ddev/.env`.
10. **Broken links stay visible** (built after this plan was first written, see
    `dashboard-scan.md`): all links are stored in one transaction with the crawl
    result, but a run now stays `running` during the audits and becomes
    `failed` when none succeeds. Replace `ScanRepository::latestCompletedRun()`
    with `latestCrawledRun()` (newest run with `pages_total > 0`, any status; a
    failed crawl and a cancel before the crawl leave 0) for the links page and
    the dashboard's broken-links summary. Adjust the wording "completed scan"
    (strings and `de.po`), the tests, the READMEs and `dashboard-scan.md`, whose
    reason (links partial while running) is wrong.
11. **Dashboard** (`sitehealth_ui`): in the existing latest-run box, for a run
    whose aggregates exist (`completed`, or `failed` after the audits: `pages_ok`
    + `pages_failed` > 0), add the four scores ("—" when `NULL`), pages
    successful and failed, and open, new and fixed issues. Labels are the field
    labels of `ScanRun`. No score cards, chart or issue list. The update of the
    run already invalidates the page's cache tag. Cover it in
    `DashboardAndLinksTest`.
12. **Tests** (Kernel; Unit only for pure logic): crawl result queues audit jobs
    and keeps the run running; claim payload and the 2-per-run limit; result
    stores rows, issues and reports; issue de-duplication, reopen, fixed, gone
    page returning; each `422` case stores nothing; stale token and cancelled run
    `409`; wrong job type; completion aggregates (mean over ok mobile rows,
    failed pages excluded, all failed → run failed); final failure via report
    and via expiry; report pruning and cleanup on delete. Update existing tests
    that expect a crawl to complete the run.

## Part B: worker (`/worker`)

1. **Dependencies** (exact versions, `ddev exec pnpm …`, respect the minimum
   release age): `playwright` 1.65.1 (must equal the image tag in
   `.ddev/docker-compose.worker.yaml`), `lighthouse` 13.6.0,
   `@axe-core/playwright` 4.14.1.
2. **`proxy.ts`**: an HTTP forward proxy on `127.0.0.1`, random port. Absolute
   URL requests, `CONNECT` and upgrade (`ws://`) requests are all guarded with
   `makeLookup()` for names and `isBlockedAddress()` for IP literals, honouring
   the allow list; only `http`; no user info. Blocked → `403`. Never use an
   environment proxy. Strip hop-by-hop and `proxy-*` headers. Sockets are closed
   when the proxy closes.
3. **`browser.ts`**: one fresh Chromium per job from Playwright's bundled
   build, closed in `finally` and on abort. All traffic through the proxy,
   including loopback (`--proxy-bypass-list=<-loopback>`), for every context
   and for tabs opened by Lighthouse. Disable QUIC, non-proxied WebRTC UDP, DNS
   prefetch and background networking; verify that WebTransport cannot bypass
   the proxy and disable it if it can. A remote debugging port bound to
   `127.0.0.1` only, for Lighthouse. Pass the browser a minimal `env` without
   `SITEHEALTH_*` variables.
4. **`audit.ts`**:
   - preflight with `SiteFetcher` without following redirects: anything but a 2xx
     HTML answer fails the job with a short reason ("Page now redirects to …").
     This keeps excluded and robots-disallowed redirect targets unrequested;
   - Lighthouse for mobile (default config) and, if `page.desktop`, with the
     desktop preset; the four categories; scores × 100 rounded to two decimals,
     `null` if missing; a `runtimeError` fails the job; no full page screenshot
     and no screenshot audits in the report;
   - axe in the same browser, new context with a mobile viewport matching
     Lighthouse, service workers blocked, tags `wcag2a`, `wcag2aa`, `wcag21a`,
     `wcag21aa`, `wcag22aa`; a final URL on another host fails the job;
   - selectors: axe `target` flattened to one string (frames and shadow roots
     joined with a separator); apply the contract limits (truncate, at most 5000
     issues);
   - a report larger than the contract limit is omitted;
   - an overall timeout of 180 s per job.
5. **Loop**: dispatch by `job.type`; the unknown type posts `failed`.
   Heartbeat, abort and shutdown behaviour as for crawls.
6. **ddev**: add `shm_size: 1gb` and `init: true` to the worker service.
7. **Docs**: `worker/README.md`: audits, the proxy, limits, and that production
   should enable the Chromium sandbox and restrict container egress.
   Tests run in the worker container (no pnpm there, mounts are read-only):
   `ddev exec -s worker sh -c 'cd /worker && node node_modules/vitest/vitest.mjs run --configLoader runner --no-cache test/browser'`.
   If pnpm's minimum release age rejects `@axe-core/playwright` 4.14.1, use
   4.14.0; never bypass the check.
8. **Tests** (Vitest): unit tests for the proxy (blocked IPv4/IPv6 literals,
   names resolving to blocked addresses, HTTP, CONNECT, WebSocket, allow list),
   result shaping and the loop dispatch; they run in the web container without a
   browser. Browser tests in `test/browser/`, skipped when Chromium is missing
   and run in the worker container (`ddev exec -s worker …`): audit of the
   `a11y.html` fixture finds its known errors and returns scores; a page that
   requests a non-allow-listed loopback address by subresource, `fetch`,
   redirect, WebSocket, service worker, WebRTC and WebTransport reaches it with
   no TCP connection and no UDP packet.

## Verification (main session)

Restart ddev (ask the user first: `shm_size` and `init` need it), scan the
fixture site and a real public site, check that the run
completes with scores, issues and report files. One `audit` pass over the diff.

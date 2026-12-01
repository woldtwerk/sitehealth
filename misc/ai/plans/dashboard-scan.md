# Scan from the dashboard: start, status, broken links

A slice of spec step 5, built before step 4 so scans can be tested in the
browser. It uses only the data the crawl already produces. Spec:
`docs/sitehealth-spec.md`.

## Scope

**In:** "Start scan" button and latest scan status on the dashboard, broken
links table on `/projects/{project}/links`.

**Out:** cancel button (drush `sitehealth:scan-cancel` stays), score cards,
trend chart, filters and sorting, live updates (step 4b; the spec rejects
polling), the "Last scan" column of the project list, the other placeholders.

## sitehealth_core: `Scan\ScanRepository`

The one place the UI reads scan data from; no SQL on custom tables in
`sitehealth_ui`.

- `latestRun(Project $project): ?ScanRun`: newest run of any status (also used by the dashboard's latest-run box with its aggregates).
- `latestCrawledRun(Project $project): ?ScanRun`: newest run with `pages_total > 0`, any status (a failed crawl and a cancel before the crawl leave 0).
- `countBrokenLinks(ScanRun $run): int`: one `COUNT` on `sitehealth_link`, no
  join.
- `brokenLinks(ScanRun $run, int $limit): array`: one page through core's pager
  (`PagerSelectExtender` with the count query above), joined to
  `sitehealth_page` for the source URL and path, ordered by `http_status`, then
  `id` (index `scan_run_status`). Rows: source URL, source path, target URL,
  HTTP status (`null` without a response), error.

"Newest" is by `created`, then `id`, both descending. At most one run per
project is active and it is always the newest.

## sitehealth_ui

### Dashboard (`/projects/{project}` and `/dashboard`)

Server-rendered Twig, no island.

- Without a run: a short "no scan yet" text.
- Latest run: status label (the field's allowed values), trigger, who started
  it (if known), created, started and finished (short date format, only when
  set), pages found (`pages_total`), the `error` of a failed run.
- When a crawled run exists: number of broken links with a link to the links
  page, and the date of that run (it may be older than the latest run).
- While the latest run is `queued` or `running`: no start button, a note that a
  scan is active and a "Refresh status" link to the dashboard.
- Otherwise the start form.

### Start form (`Form\StartScanForm`)

A `FormBase` form taking the project, so `FormHooks` turns it into an htmx form
by itself.

- Built only with `scan` access on the project; checked again on submit. The
  access result's cacheability goes into the page.
- Submit calls `ScanManager::start($project, 'manual', current user)`, shows
  "Scan queued." and redirects to the dashboard. `ActiveScanException` becomes
  a translated error message, never a 500.

### Broken links page

- Links of the latest **crawled** run: a crawl stores all its links in one
  transaction, so they are complete even while the audits are still running or
  have all failed. A failed crawl, or a cancel before the crawl, has no links.
- Table: source page (path as text, linking to the URL), target URL, status code
  or error. 50 rows, core pager inside a `.drupal-admin` wrapper for its styles.
- External anchors: `target="_blank" rel="nofollow noopener noreferrer"`.
- Show the date of the scan. Empty states: no crawled scan; no broken links.
- URLs and errors come from scanned sites: Twig autoescaping only, no `|raw`.

### Caching

Admin pages are served from Dynamic Page Cache and the custom tables invalidate
nothing. Every write path saves the run entity, so dashboard, form and links
page carry the `sitehealth_scan_run_list` tag, plus the project's tags, the
`timezone` and language contexts, and `url.query_args.pagers:0` on the links
page.

## Strings

English in PHP, German in `sitehealth_ui/translations/de.po` (informal du).
Remove entries that become unused. No entry for a string core or
`sitehealth_core` already translates; use `msgctxt` for homonyms that could
occur in shipped configuration.

## Tests

- Kernel (`sitehealth_core`): latest / latest crawled run; links belong to the
  given run only, order, paging, count.
- Functional (`sitehealth_ui`): a member starts a scan (run and crawl job, with
  `triggered_by`); a simulated htmx submit answers with `HX-Location`; a
  non-member gets 403; a run started after the form was loaded leads to the
  message, not a second run; as administrator the dashboard shows the new status
  without a cache clear; the links table shows only the project's latest
  crawled run; pager; empty states.
- Update the tests that expect placeholders on dashboard and links.

## Docs

`sitehealth_ui/README.md` and `sitehealth_core/README.md`.

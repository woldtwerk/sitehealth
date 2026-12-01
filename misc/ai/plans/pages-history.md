# Plan: pages, page detail and scan history screens (spec step 5)

Spec: "Pages: 4 scores per page, sortable; page detail with Lighthouse audits
and axe issues", "Scan history", "Delta = difference to the previous completed
scan run". Server-rendered tables; sorting and pagination are links, state lives
in the URL query. Follow `AppPageController::links()` and
`sitehealth-links.html.twig`.

## Pages list: `/projects/{project}/pages`

- Shows the `mobile` results of the **newest completed run** (stable while a new
  scan is running); its date above the table. No completed run → empty state.
- Columns: path (link to the page detail), status (failed rows show the reason),
  performance, accessibility, best practices, SEO ("—" when `NULL`).
- Sorting by links in the header: `sort` = `path` (default) | `performance` |
  `accessibility` | `best_practices` | `seo`, `order` = `asc` (default) |
  `desc`. Unknown or array values fall back to the default; defaults are left out
  of the URL; sort links never carry `page`. `NULL` scores always sort last; ties
  by path, then page ID. `aria-sort` on the sorted header cell.
- Pager, 50 per page, with an explicit count query.

## Page detail: `/projects/{project}/pages/{page_id}`

- Route `sitehealth_ui.page`, same access as the other sections, `page_id: \d+`
  (not `page`: that is the pager's query argument). A page that does not exist or
  belongs to **another project** is a 404; every query is conditioned on the
  project.
- `<h1>` is the page path; breadcrumb Projects / project / Pages / path; the URL
  as an external link.
- Scores from the newest scan run that has a result for this page, mobile and (if
  present) desktop, with the run date; a failed result shows its reason. No
  result → empty state.
- Open axe issues of the page (index `page_id`): severity, help text (first line
  of `summary`), selector, rest of the summary with line breaks. Ordered by
  severity rank (critical first, `NULL` last; use `CASE`), rule, ID. Pager, 50.
- Lighthouse audits that did not pass, grouped by the four categories, from the
  mobile report of that result: title and `displayValue`.
  - New pure class `Scan\LighthouseReport` (static, no service): takes the gzipped
    bytes, returns the grouped audits or `NULL`. `gzdecode()` with a 20 MiB limit;
    invalid or unexpected JSON → `NULL`; at most 100 audits per category; titles
    and values truncated to 500 characters.
  - Report format: `{"lighthouse": lhr, "axe": …}` (see `worker/src/audit.ts`).
    Failed = referenced by `categories[<id>].auditRefs`, numeric `score` below
    0.9, `scoreDisplayMode` not `manual`, `informative` or `notApplicable`.
    Category IDs: `performance`, `accessibility`, `best-practices`, `seo`.
  - Read the file only when `report_uri` starts with
    `private://sitehealth/reports/`. Missing URI or unreadable file → "The
    Lighthouse report is not available." Hardened later (2026-12-01): a `..`
    path segment below that directory is rejected too, and a report that would
    not fit in the memory left before `memory_limit` is not decoded.
  - Test with generated fixtures only. Never open files under the site's
    `private/` directory.

## Scan history: `/projects/{project}/scans`

- All runs of the project, newest first (by ID), pager 25.
- Columns: created, status (failed runs show the error), trigger and who
  triggered it, pages successful / failed, the four scores, open / new / fixed
  issues. Scores and counts only for runs that have aggregates (same rule as the
  dashboard).
- A completed run shows each score's delta to the previous **completed** run,
  also when that one is on the next pager page (one extra query). The delta is
  text with a sign ("+3", "−2", "±0"), never colour alone; omitted when either
  score is `NULL`.
- Load runs and accounts with `loadMultiple`, no query per row.

## Structure

- New `Controller\PagesController` and `Controller\ScanHistoryController`; the
  header builder becomes `Controller\PageHeaderTrait` (a copy of
  `AppPageController::header()`; `AppPageController` is switched to it later).
- Route titles keep using `AppPageController::title`; headings and breadcrumbs of
  `/pages` and `/scans` stay as they are today.
- Theme hooks in a new class `Hook\ScreenThemeHooks`.
- Queries in `Scan\ScanRepository` (already registered).
- Cache: project, `sitehealth_scan_run_list`, the newest run
  (`latestRun()`, progress invalidates only its tag), shown runs and accounts;
  contexts `languages:language_interface`, `timezone`, `route`, and the query
  arguments each view reads.
- Untrusted data (URLs, paths, selectors, summaries, errors, report text): no
  `|raw`; external links with `rel="nofollow noopener noreferrer"`.
- Accessible tables: caption, `scope`, wrapping long text.

## Tests

Kernel: repository queries (sorting with `NULL`, project isolation, history
deltas across pager pages), `LighthouseReport` (unit test). Functional: both
lists and the detail, 403 for non-members, 404 for another project's page,
escaping, invalid sort values, clean pager and sort links on a simulated htmx
request.

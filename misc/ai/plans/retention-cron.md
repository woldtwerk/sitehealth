# Plan: retention cron (spec step 6)

Spec "Retention (daily cron)": scan run aggregates are kept forever, page results
12 months, raw reports for the last 5 scans per page. The report limit is already
enforced after every audit (`ReportStore::prunePage()`); the cron only expires
page results.

## Design (`sitehealth_core`)

1. New `Hook\RetentionHooks` with `#[Hook('cron')]`, autowired like
   `CleanupHooks` (no entry in `services.yml`).
2. At most once a day: the time of the last complete run is kept in state
   (`sitehealth_core.retention_last_run`); skip when it is less than 24 hours old.
3. Cut-off: 12 months before the request time. Delete `sitehealth_page_result`
   rows with `created` below it, in batches of 500 taken in `created` order (the
   `created` index serves the query): select `id`, `report_uri`; delete the rows
   by ID; then remove the report files with `ReportStore::discard()`.
4. At most 20 batches per cron run. When that budget is used up and rows may
   remain, do not write the state value, so the next cron run continues.
5. When rows were deleted, invalidate `sitehealth_scan_run_list` once (screens
   that show page results carry it).
6. Scan runs, pages, issues and links are not touched.
7. Log one line with the number of deleted results, only when it is above 0
   (`logger.channel.sitehealth`).

## Tests (Kernel)

Old rows deleted and young ones kept (boundary at the cut-off); their report
files removed and others kept; scan runs untouched; second run within 24 hours
does nothing; used-up batch budget continues on the next run; cache tag
invalidated only when something was deleted.

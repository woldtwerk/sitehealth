# Sitehealth core

Owns the data model of Sitehealth (the `sitehealth_project` and `sitehealth_scan_run` content entities, the custom tables) and who may see and start scans. It has no UI of its own; the app screens are in `sitehealth_ui`, which uses the link templates and handlers below. The module is not named `sitehealth` because the app theme has that machine name, and Drupal refuses a module and a theme with the same name.

## Functionality

- `Project`: name, base URL, members, page limit, include/exclude patterns, schedule, desktop audit, owner. Base fields only, no bundles, no revisions, no Field UI.
- `ScanRun`: project, status, trigger, timestamps, the four mean scores, page and issue counters, error.
- Tables `sitehealth_page`, `sitehealth_page_result`, `sitehealth_issue`, `sitehealth_link` and `sitehealth_job` in `hook_schema()`.
- Permissions, access handlers and `ProjectAccess` for listings.
- `Scan\ScanRepository`: the reads of runs, page results, page detail and history for the UI.
- `Scan\IssueRepository`: the reads of accessibility issues for the UI (one row per rule, the elements of one rule, or the open issues of one page).
- `Scan\LighthouseReport`: the failed audits of a stored raw report (pure and static, no service).
- Retention of old page results on cron.
- Link templates on `Project`: `add-form` `/projects/add`, `edit-form` `/projects/{sitehealth_project}/settings`, `delete-form` `/projects/{sitehealth_project}/delete` (routes from core's `DefaultHtmlRouteProvider`, made app pages by `sitehealth_ui`) and `collection` `/projects` (its route `entity.sitehealth_project.collection` is `sitehealth_ui`'s list page; core's delete form redirects there). No `canonical`: the dashboard is a `sitehealth_ui` route with `{project}`.
- Cleanup of everything that hangs off a deleted project or scan run.

## Access

| Permission                       | Allows                                                       |
| -------------------------------- | ------------------------------------------------------------ |
| `access sitehealth`              | View the projects you are a member of, start/cancel scans.   |
| `administer sitehealth projects` | Everything on every project, incl. members. Restricted.     |

`ProjectAccessControlHandler`: `view` and `scan` are allowed for an administrator, or for a member who also has `access sitehealth`; `update`, `delete` and create are for administrators only. Being a member without the permission grants nothing. `ScanRunAccessControlHandler` delegates `view` and `scan` to the project of the run; `update` and `delete` are administrator only; **create is always forbidden through the access API** and is done by code (storage `create()`), after the caller checked `scan` on the project.

Cacheability: an administrator's verdict is returned without the member check (its `user` context would make every project page uncacheable in Dynamic Page Cache); the membership verdict varies by `user` (membership is per user) and depends on the project entity (cache tag), the permission checks add `user.permissions`. A denied non-member keeps the `user` context so the denial is not reused for a member.

Trap: `EntityAccessControlHandler` remembers results per request. Code that changes the members and checks access again in the same request needs `getAccessControlHandler(...)->resetCache()`; a normal request does not.

### Listings: `ProjectAccess::accessibleProjectIds()`

A service method rather than an entity query access alter. It is one entity query that joins the members field table, which core indexes by target ID, so it is a single indexed lookup. An alter would also filter every internal query (worker, scheduler, cleanup), each of which then needs an opt-out, and it hides the rule from the reader. The method applies the same rule as the handler's `view`; if one changes, change both (the access test compares them). Whoever caches a listing built from it must vary by the `user` and `user.permissions` contexts and tag it `sitehealth_project_list`. Its query runs with `accessCheck(FALSE)` on purpose: it is where access is decided.

## Project fields

- `base_url`: constraint `SitehealthHttpUrl` (`HttpUrlConstraintValidator::isHttpUrl()`): absolute `http`/`https` URL, ASCII host (punycode) or bracketed IPv6, no user name or password (it would end up in logs and reports), no fragment, no whitespace or control characters. It does not block private or loopback addresses; the worker, which makes all outbound requests, has to decide that.
- `include_patterns` / `exclude_patterns`: plain text, one pattern per line. A pattern starts with `/` and is matched against the path and query of a URL on the base URL's host. Without wildcard it is a prefix (`/blog` matches `/blog` and `/blog/post`); `*` matches any characters including `/`, `?` exactly one. No regular expressions. Nothing validates the lines yet; the crawler must skip lines that do not start with `/`.
- `page_limit`: 1 to 10000, default 500. `schedule`: `none`, `daily`, `weekly` (default), `monthly`.

## Tables

No table has a foreign key (the Schema API has none); `CleanupHooks` deletes the rows. URLs are keyed by their SHA-256 (`url_hash`, 64 hex characters), because a 2048 character URL is no usable index. Raw data columns are not indexed beyond what a query needs.

| Table                   | Keys and why                                                                                                                                                                                         |
| ----------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `sitehealth_page`       | Unique `(project_id, url_hash)` for upserts by URL. `(project_id, active)` for the page list. `(project_id, path(191))` for page group filtering by path prefix.                                      |
| `sitehealth_page_result`| Unique `(page_id, scan_run_id, form_factor)`; its prefix also serves the history of one page. `(scan_run_id, form_factor)` for the pages of a run. `created` for the 12 month retention delete.    |
| `sitehealth_issue`      | Unique `hash` (identity: project, page, rule, selector). `(project_id, status)` for the status filter, `(project_id, rule_id, status, impact, page_id)` for the grouped rules query (filter, group by rule, count distinct pages, no row lookup), `page_id` for a page's issues. |
| `sitehealth_link`       | `(scan_run_id, http_status)` for the broken links of a run, `source_page_id` for a page, `project_id` for the project delete.                                                                        |
| `sitehealth_scan_run`   | `(project, status, created)` (`ScanRunStorageSchema`): latest run, active run and history of one project. Core's own single-column indexes stay.                                                      |
| `sitehealth_job`        | `(status, lease_expires)` for expired lease release, `(scan_run_id, status)` for a run's jobs, their completion check and their deletion with the run.                                                |

Scores are `numeric(5,2)` and nullable: a missing score is not 0. The scan run's scores are means over the successful pages and stay empty until the run completes. Decimals come back from the entity API as strings.

## Worker API and scans

A scan is started by `ScanManager::start()`, from `drush sitehealth:scan <project_id>` for now (a button and a scheduler come later). There is at most one `queued` or `running` run per project; the check and the insert of the run plus its single crawl job are locked with `sitehealth_scan:{project id}` and happen in one transaction. A second start throws `ActiveScanException`. `ScanManager::cancel()` deletes the jobs first and then marks a still active run `cancelled`, so a worker that is crawling cannot store a result afterwards. Access (`scan` on the project) is the caller's job. A run with no worker can be released with `drush sitehealth:scan-cancel <run_id>`; it drops the run's jobs and marks it `cancelled`.

The worker pulls jobs; PHP makes no outbound requests to scanned sites. Add the shared token to `settings.php` (never commit it):

```php
$settings['sitehealth_worker_token'] = getenv('SITEHEALTH_WORKER_TOKEN') ?: NULL;
```

All three routes are `POST`, take JSON, require `Authorization: Bearer <token>` and are uncacheable; without a configured token, or with a wrong or missing one, they answer `403`. The token is compared with `hash_equals()` and never logged.

| Route                              | Body                                        | Answers                                                       |
| ---------------------------------- | ------------------------------------------- | ------------------------------------------------------------- |
| `/api/worker/claim`                | `{}`                                        | `200` with one job, `204` when the queue is empty              |
| `/api/worker/jobs/{job}/heartbeat` | `{"leaseToken":"…"}`                        | `200` with `leaseSeconds`, `409` when the lease is lost        |
| `/api/worker/jobs/{job}/result`    | `{"leaseToken":"…","status":"completed",…}` | `204` stored, `400`, `409`, `413`, `422`                       |

A claim releases up to 50 expired leases first, then takes the oldest `queued` job with a conditional update. A lease is 120 seconds and a heartbeat extends it; the worker sends one every 30 seconds. A job may be leased three times: an expired lease or a reported failure requeues it while `attempts < 3`, otherwise the job and its run become `failed` with an error and a finish time. Jobs of a run that is no longer active are deleted when claimed.

A successful crawl result is checked before anything is written. Between 1 and `page_limit` distinct pages, each on the host and port of the project's base URL, plus at most 20000 broken links whose source is one of those pages; invalid content is `422` and stores nothing. Storing then runs in one transaction: the job becomes `done` only if its token still matches, the run must still be `running` (`409` otherwise), all pages of the project go inactive and the reported ones are re-activated or inserted in chunks of 500 with one `UPDATE` and one multi-row `INSERT` each, open issues of inactive pages become `gone`, the broken links are inserted in chunks with their source page IDs looked up by URL hash, and one queued `audit` job per active page is inserted with a single `INSERT … SELECT`. The run stays `running` with `pages_total` only: the audits complete it.

An `audit` job covers one page; its claim carries `page` (`url` and the project's `audit_desktop`). At most two audit jobs of one run are leased at a time. Its result holds one mobile audit and, when desktop is enabled, one desktop audit, plus the axe counts and violations. Results are validated before anything is written: one to two audits, four scores (each `null` or 0–100), an optional base64 report of at most 5 MiB starting with the gzip magic, counts up to 1000000 and at most 5000 issues. Then the job becomes `done` only if its type and token still match, the run must still be `running` (`409` otherwise), and its row is locked with `SELECT … FOR UPDATE` directly after the conditional job update. Page result rows go in with the axe counts on the mobile row and zero on desktop. Issues are identified by the SHA-256 of project ID, page ID, rule and selector joined with a newline: existing hashes keep their `first_seen_scan`, are upserted in chunks of 500 and reopened (`open`, `fixed_scan` `NULL`), and issues not seen in this run become `fixed`. Finally the run is completed.

Run completion locks the run inside the same transaction and aggregates when no `queued` or `leased` job remains: one query averages the four scores over the `ok` **mobile** rows and counts the pages; another counts the project's open, new and fixed issues. Scores are means rounded to two decimals (`NULL` without a value), `pages_ok`/`pages_failed` exclude nothing from the count, and a run whose pages all failed becomes `failed` with "No page could be audited." A job that fails for good is retried up to three times like a crawl job; an audit that fails for good records one `mobile` result with status `failed` and the reason, then completes the run without failing it. Cancel remains safe: deleting the jobs and marking the run `cancelled` share a transaction, and a store that finds a run no longer `running` answers `409`.

Raw reports are gzipped JSON at `private://sitehealth/reports/{project}/{run}/{page}-{formFactor}.json.gz`, written before the result transaction and deleted again if it fails. A file is never overwritten (a repeated or late upload gets a suffixed name and removes only that). Without a private file system that is logged and the result is stored with `report_uri` `NULL`. Keep the folder outside the web root and out of git (the local `/private/` is ignored). To enable reports, add a line to `settings.php` (never commit it):

```php
$settings['file_private_path'] = '/path/to/private/files';
```

After a successful commit the page keeps the reports of its five newest runs; older files are deleted and their `report_uri` is cleared. Deleting a run removes its report directory, deleting a project its project directory.

`ScanRepository` is the only reader of scan data for the UI. One indexed entity query gets the newest run by `created`, then `id`, optionally filtered by status (`latestCompletedRun()`) or `pages_total > 0` (`latestCrawledRun()`, for broken links). `pageResults()` is the page list: the mobile results of one run, paged, sorted by path or one of the four scores, with `NULL` scores last in both directions and ties by path, then page ID; its count query is the same join without the ordering. `page()` loads one page of a project, `latestPageResults()` the mobile and desktop results of the newest run that audited it. `runHistory()` pages a project's runs newest first and gives each completed run the scores of the completed run before it, also when that one sits on an earlier pager page (one extra query for the oldest completed run of the page). Callers cache with the project's tags, `sitehealth_scan_run_list`, which saving a run invalidates, and the latest run as a dependency: results and issues are stored while a run is still running, and progress invalidates only the run's tag. `countBrokenLinks()` is one COUNT on `sitehealth_link`, `brokenLinks()` one paged query joined to `sitehealth_page`, and `countOpenJobs()` one COUNT on the `scan_run_status` index for a run's queued and leased jobs. `runCount()` is one entity query COUNT of a project's runs: the history tells a page past the end (no rows, but runs exist) from a project without runs, and redirects to the last page instead of claiming an empty history. `scoreHistory()` is the chart and card data: one entity query for the newest 12 completed runs, loaded with `loadMultiple()` and returned oldest first with the four scores, so the dashboard never queries per point.

## Accessibility issues (`IssueRepository`)

`IssueRepository` serves the accessibility screen and the page detail. `rules()` is one grouped query on `sitehealth_issue` (project, optional status and impact): the severity rank is a `CASE` over `impact` (a string sort would be wrong), and `MAX()` of it plus `COUNT(DISTINCT page_id)` and `COUNT(*)` give severity, affected pages and elements. The covering index `(project_id, rule_id, status, impact, page_id)` serves that query: it covers the project, rule, status and impact filter, the grouping by rule and `COUNT(DISTINCT page_id)`. The final `ORDER BY` of the aggregated rows still sorts one row per rule (a handful), and `MIN(id)` stays index-only because InnoDB stores the primary key in every secondary index leaf. The text columns are not aggregated: a second query loads `summary` and `help_url` of the lowest issue ID per rule. `occurrences()` is one paged query joined to `sitehealth_page` for URL and path, ordered by path then issue ID, with a count query that does not join. `pageOccurrences()` reads the open issues of one page with the same severity rank (a missing impact last), then rule, then ID, paged, with its own count query. `NULL` status or impact means no condition; an `impact` of `NULL` never matches an impact filter.

`summary` is `<help text>\n<node detail>` (worker `shapeAxe`). The repository splits it in PHP: the first line is the rule's help text, the rest the problem of the element; a one-line summary is both. A rule without text is shown by its ID.

All queries stay inside the project. Callers cache with the project's tags, `sitehealth_scan_run_list` and the latest run: issues are stored while a run is still running, and a progress event invalidates only the run's tag, not the list tag.

## Raw reports (`LighthouseReport`)

`Scan\LighthouseReport` is pure and static: `fromUri()` reads a report file, `fromGzip()` the gzipped `{"lighthouse": lhr, "axe": …}` JSON the worker stores, and both return the audits that did not pass grouped by the four categories, or `NULL`. Only URIs below `private://sitehealth/reports/` are read, and a `..` segment below that directory is rejected: the URI comes from a database row, and a hand-edited row must not make a page read an arbitrary file. A file is read up to 20 MiB. `json_decode()` needs several times the JSON size in memory, so a report is rejected when the memory limit leaves less than sixteen times that size above the real usage; the factor is a deliberately pessimistic estimate, and a limit of `-1` (unlimited) skips the check. Both guards return `NULL`: the class stays pure and static, it does not log. A missing score or a `manual`, `informative` or `notApplicable` audit is no failure. Titles and display values come from a scanned site: they are returned as plain text, truncated to 500 characters, and the caller escapes them.

## Live scan status

`Scan\ScanEvents` announces the state of a run on the private Mercure topic
`/projects/{project id}/scan`:

- `scan-progress` while the run is queued or running,
- `scan-completed` when it completed, failed or was cancelled.

The payload is only `{"done":n,"total":n}`. `Hook\ScanEventHooks` publishes on
every insert and update of a run: the queued start, the running claim, the
crawl's page count, the completed or failed aggregates and a cancel. A finished
run reports `pages_ok + pages_failed` as `done`; the others report 0. While
audits are still open, `RunCompletion::completeIfDone()` publishes the progress
itself, `pages_total - open jobs`; it does not save the run, so `ScanEvents`
invalidates the run's cache tag before it publishes (a subscriber's refetch
must not come from a stale cache).

Publishing happens only after the outermost transaction committed: inside a
transaction `ScanEvents` registers a post-transaction callback, which does not
run on a rollback. `Scan\MercurePublisher` calls `mercure_publish()`, which
exists only in the FrankenPHP SAPI; from Drush or a test it does nothing. A
failed publish is logged and never fails the request.

The publisher needs no key (the hub trusts the SAPI) and the subscriber token
is issued by `sitehealth_ui`. Both values come from one settings entry that the
operator adds (never commit it):

```php
$settings['sitehealth_mercure'] = [
  'url' => getenv('DDEV_PRIMARY_URL') ?: NULL,
  'subscriber_key' => getenv('MERCURE_SUBSCRIBER_JWT_KEY') ?: NULL,
];
```

Without the entry the dashboard behaves as before.

## Cleanup (`Hook\CleanupHooks`)

- Deleting a scan run deletes its `sitehealth_job`, `sitehealth_page_result` and `sitehealth_link` rows.
- Deleting a project deletes its scan runs through the entity storage, 50 per chunk (so the run delete hook above applies and memory stays flat), then its page results (found through its pages), links, issues and pages with one `DELETE` per table. Issues and pages are not touched by a run delete: they belong to the project.
- The project delete is not one transaction. If it stops half-way, deleting the project again is not possible (it is gone); the leftovers are rows that no query reaches.

## Retention (`Hook\RetentionHooks`)

`hook_cron()` deletes `sitehealth_page_result` rows older than twelve months, together with their report files, at most once a day: the time of the last complete run is kept in the state `sitehealth_core.retention_last_run`. It selects and deletes in batches of 500 taken in `created` order (the `created` index serves the query), at most 20 batches per cron run; when the budget is used up and rows remain, the run is not recorded and the next cron run continues. Deleted results invalidate `sitehealth_scan_run_list` once. Scan runs, pages, issues and links are kept. The five-reports-per-page limit stays in `ReportStore::prunePage()`, which runs after every audit; this hook does not touch it.

## Translations

English literals in PHP, German in `translations/de.po` (informal *du*); core's own strings ("Created", "Changed") are left out. No msgid is also a config string. After editing: `ddev exec msgfmt --check -o /dev/null web/modules/custom/sitehealth_core/translations/de.po`.

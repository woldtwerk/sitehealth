# Spec step 3: worker API and crawl

Drupal hands out jobs, a TypeScript worker pulls them, crawls the site and posts
the result back. Spec: `docs/sitehealth-spec.md`. Part A is Drupal, part B is the
worker; they share only the contract below.

## Decisions

- The worker API lives in `sitehealth_core`.
- Starting a scan: a service plus `drush sitehealth:scan <project_id>`. No
  button yet (step 5), no scheduler.
- Crawling uses plain HTTP and an HTML parser, no browser. Links that only exist
  after JavaScript ran are not found. Playwright is used from step 4 on; the
  browser will then need its own SSRF protection (it resolves DNS itself).
- Only **broken** links are stored in `sitehealth_link`.
- A crawl is the only job type. A successful crawl result completes the scan run.
- Politeness settings are environment variables of the worker.
- PHP makes no outbound requests, except for project favicons.

## Contract

All routes: `POST`, JSON, header `Authorization: Bearer <token>`. Missing or
wrong token, or no token configured in Drupal: `403`.

### `POST /api/worker/claim`

Body `{}`. `204` when there is no job. Else `200`:

```json
{
  "job": {
    "id": 12,
    "type": "crawl",
    "leaseToken": "64 hex characters",
    "leaseSeconds": 120,
    "project": {
      "baseUrl": "https://www.example.com/",
      "pageLimit": 500,
      "includePatterns": ["/blog"],
      "excludePatterns": []
    }
  }
}
```

Patterns: trimmed lines of the project field that start with `/`.

### `POST /api/worker/jobs/{job}/heartbeat`

Body `{"leaseToken": "…"}`. `200` `{"leaseSeconds": 120}`: lease extended.
`409`: the lease is lost (cancelled, reassigned, finished); the worker aborts
the job and posts nothing. The worker sends it every `leaseSeconds / 4`.

### `POST /api/worker/jobs/{job}/result`

Success:

```json
{
  "leaseToken": "…",
  "status": "completed",
  "pages": ["https://www.example.com/"],
  "brokenLinks": [
    {
      "source": "https://www.example.com/",
      "target": "https://other.example/x",
      "httpStatus": 404,
      "error": ""
    }
  ]
}
```

Failure: `{"leaseToken": "…", "status": "failed", "error": "…"}`.

Responses: `204` stored; `400` not a JSON object or no lease token; `409` lease
lost; `413` body over 20 MB; `422` invalid content (nothing stored).

Validation (`422`):

- `pages`: 1 to the project's page limit entries (after removing duplicates).
  Each a string of at most 2048 characters, `http` or `https`, no fragment, no
  user info, no whitespace or control characters, on the host and port of the
  base URL (default ports of both schemes count as equal).
- `brokenLinks`: at most 20000. `source` is one of `pages`. `target` is an
  `http`/`https` URL of at most 2048 characters. `httpStatus` is `null` or an
  integer 100–999. `error` is a string; Drupal truncates it to 255 characters.

## Part A: Drupal (`web/modules/custom/sitehealth_core`)

1. **Table `sitehealth_job`** in `hook_schema()`: `id` serial; `scan_run_id`
   int; `type` varchar 16; `status` varchar 16 (`queued`, `leased`, `done`,
   `failed`); `attempts` tiny int default 0; `lease_token` varchar 64 default
   ''; `lease_expires` int default 0; `error` varchar 255 default ''; `created`,
   `changed` int. Indexes `(status, lease_expires)` and `(scan_run_id)`.
   `sitehealth_core_update_11002()` creates it, with its own copy of the
   definition. `CleanupHooks::scanRunDelete()` deletes its rows. Add it to
   `SitehealthKernelTestBase::TABLES` and cover it in `SchemaTest` and
   `CleanupTest`.
2. **`Scan\ScanManager`**:
   - `start(Project $project, string $trigger = 'manual', ?AccountInterface $account = NULL): ScanRun`.
     At most one `queued` or `running` run per project, guarded by the lock
     service (`sitehealth_scan:{project id}`); otherwise throw a dedicated
     exception. Creates the run and its crawl job in one transaction. Access
     (`scan` on the project) is the caller's job.
   - `cancel(ScanRun $run): void`. In one transaction: first delete the run's
     jobs, then reload the run and, if still `queued` or `running`, set
     `cancelled` and `finished`.
3. **`Scan\JobQueue`** (claim, heartbeat, lease handling):
   - Claim first releases expired leases (at most 50 per call): `attempts < 3`
     → `queued`, else job `failed` and its run `failed` with `error` and
     `finished`.
   - A claim is race free: select the oldest `queued` id, then
     `UPDATE … WHERE id = :id AND status = 'queued'` setting `leased`, a new
     `bin2hex(random_bytes(32))` token, expiry now + 120 and `attempts + 1`;
     if no row was affected try the next (bounded loop).
   - A job whose run is missing or not `queued`/`running` is deleted and
     skipped. The first claim sets the run to `running` with `started`.
   - Heartbeat: conditional update on id, token and `status = 'leased'`.
   - A reported failure is treated like an expired lease (requeue while
     `attempts < 3`, else fail job and run).
4. **`Scan\CrawlResultStore`**: validates, then in one transaction: first the
   conditional update of the job to `done` (id, token, `leased`; no row →
   `409`), reload the run (`loadUnchanged`), not `running` → roll back, `409`.
   Then:
   - set `active = 0` on all pages of the project;
   - per chunk of 500: select existing `url_hash`es, one `UPDATE`
     (`active = 1`, `last_seen`) for them, one multi-row insert for the new
     ones (`path` = path plus query, `first_seen`, `last_seen`). No query per
     URL. `url_hash` is the SHA-256 of the URL string;
   - set `open` issues on inactive pages of the project to `gone`;
   - insert the broken links with multi-row inserts, source page IDs from a
     chunked lookup;
   - run: `completed`, `finished`, `pages_total`. Do not set scores,
     `pages_ok` or `pages_failed`.
5. **Routes and access**: `sitehealth_core.routing.yml`, a controller, an access
   check service (`_sitehealth_worker_token`) that reads
   `Settings::get('sitehealth_worker_token')` and compares with `hash_equals()`.
   Unset, empty or non-string → forbidden. Results uncacheable
   (`setCacheMaxAge(0)`), routes `no_cache: TRUE`, `{job}` is `\d+`. No session,
   no CSRF token (token auth only). Never log the token.
6. **Drush** command `sitehealth:scan <project_id>`
   (`src/Drush/Commands/`), printing the run ID; clear errors for an unknown
   project or an already active run.
7. **Docs**: README section "Worker API and scans" (settings line, routes,
   lease and retry rules, the new table; remove "no worker API"). The settings
   line is
   `$settings['sitehealth_worker_token'] = getenv('SITEHEALTH_WORKER_TOKEN') ?: NULL;`.
   Never read or edit `web/sites/default/settings*.php` or `.ddev/.env`.
8. **Tests** (Kernel; set the token with `$this->setSetting()`): API requests
   through `http_kernel`: no/wrong/unset token; claim, empty claim, second claim
   gets nothing; heartbeat and lost lease; expiry → requeue → failed after the
   third attempt; reported failure; result stores pages, links, `gone` issues,
   deactivates and reactivates pages, completes the run; each `422` case stores
   nothing; stale token `409`; cancelled run `409`; one active run per project.
9. **Checks**: `ddev exec phpunit -c web/phpunit.xml web/modules/custom/sitehealth_core/tests/src`,
   phpstan and phpcs on the changed files, `ddev drush updb -y`, `ddev drush cr`,
   `ddev drush config:status`.

## Part B: worker (`/worker`)

1. **Package** `sitehealth-worker` (private, ESM). Add `worker` to
   `pnpm-workspace.yaml`. TypeScript run directly by Node (type stripping: `.ts`
   import extensions, erasable syntax only), no build step. Runtime
   dependencies: `undici`, `htmlparser2`, `robots-parser`; dev: `vite-plus`
   (`catalog:`, tests with `vp test`), `typescript`, `@types/node`. Install with
   `ddev exec pnpm …`; respect pnpm's minimum release age. Scripts `start`,
   `test`, `typecheck`.
2. **Configuration** (env): `SITEHEALTH_API_URL`, `SITEHEALTH_WORKER_TOKEN`,
   `WORKER_ALLOW_PRIVATE_HOSTS` (comma-separated exact host names, default
   empty, development only), `WORKER_USER_AGENT` (default `SitehealthBot/0.1`,
   no personal data), `WORKER_HOST_CONCURRENCY` (2), `WORKER_HOST_DELAY_MS`
   (500). Without a token the worker logs one warning and idles; it must not
   exit, or `ddev start` fails for people without a token.
3. **Loop**: claim; idle 5 s when there is none; back off on API errors (max
   60 s). Heartbeat while a job runs; `409` aborts it via `AbortSignal`. Post
   the result, retrying network errors and `5xx` a few times. An unexpected
   crawl error posts `failed` with a short message. `SIGTERM`/`SIGINT` abort and
   exit cleanly. API calls use the normal fetch (Drupal is on a private
   address); they never log the token.
4. **SSRF guard**, used for every request to a site:
   - only `http`/`https`, no user info;
   - blocked ranges ported from
     `sitehealth_core/src/Favicon/FaviconFetcher.php` (`BLOCKED_V4`,
     `BLOCKED_V6`, and its handling of non-public IPv6); a comment names that
     file as the list to keep in sync. Use `net.BlockList`;
   - check the address in the undici `Agent`'s `connect.lookup` (handle the
     `all: true` form), so the checked address is the connected one; reject if
     any resolved address is blocked;
   - IP literal hosts do not go through `lookup`: check them before the request;
   - redirects are followed manually (max 5), each hop checked;
   - allow-listed host names skip the address check;
   - no proxy from the environment.
5. **Fetching**: 20 s timeout per request, body caps after decompression (HTML
   5 MB, truncated; sitemap 10 MB, gzip files included with
   `maxOutputLength`; robots.txt 500 kB). Cancel unused bodies. Per host: at
   most N requests in flight and the delay between request starts.
6. **Crawl**:
   - Normalise URLs with `URL`: no fragment; skip non-http(s), user info and
     over 2048 characters. "Same host" = same host name and port, either scheme
     with its default port.
   - `robots.txt` of the origin: `4xx` allows all; `5xx` or no response fails
     the crawl.
   - Fetch the base URL first. A redirect to another host fails the crawl with
     "The base URL redirects to <url>. Set that as the base URL." So does a
     non-2xx or non-HTML answer, or robots disallowing it. After an
     `http`→`https` redirect use the new origin's robots.txt.
   - Queue order: base URL, then sitemap URLs (`Sitemap:` lines of robots.txt
     and `/sitemap.xml`; same host only; sitemap indexes up to depth 2, at most
     50 files, 50000 URLs), then links in discovery order.
   - A URL is crawled if it is on the host, allowed by robots.txt, matches an
     include pattern (or there are none) and no exclude pattern. The base URL is
     always fetched for discovery, but is a page only if it matches. Pattern
     semantics: see the doc comment of `Entity/Project.php`.
   - Excluded and robots-disallowed same-host URLs are **never requested**, not
     as redirect hops and not for link checks. A crawl redirect that leaves the
     host stops there.
   - A page is a final URL (after redirects) answering 2xx with HTML,
     deduplicated, at most `pageLimit`.
   - Links: `a[href]` and `area[href]`, resolved against `<base href>` if any.
   - Afterwards check the status of link targets not yet requested (external,
     outside include, beyond the limit; at most 10000 targets): `HEAD`, and
     `GET` to confirm when `HEAD` gives `>= 400` or fails; follow redirects.
   - Broken: status `>= 400` except `429`, or no response (including blocked
     addresses and redirect loops) with a short `error`. Report each
     (source page, target) once, at most 20000, matching the contract limits.
7. **ddev**: `.ddev/docker-compose.worker.yaml`, service `worker`, image
   `mcr.microsoft.com/playwright:v<current version>-noble`, the usual ddev
   labels and `container_name`, user `pwuser`, mounts only `../worker` and
   `../node_modules` read-only (never the repository root: it holds secrets),
   command `node src/main.ts`, `SITEHEALTH_API_URL=http://web` (verified to
   answer), token and the other settings passed through from the host
   environment / `.ddev/.env` with empty defaults. Check that pnpm's symlinks
   resolve inside the container. Do not restart ddev and never read
   `.ddev/.env`.
8. **Lint**: include `worker/**/*.ts` in `misc/lint.sh js` and `lint-staged`.
9. **Docs**: `worker/README.md` (configuration, running, token set-up, SSRF
   rules, limits).
10. **Tests** (Vitest) against a local fixture site on `127.0.0.1` (allow-listed
    in the test): sitemap, robots.txt, include/exclude, page limit, redirects
    (internal, off-host, to a blocked address), broken internal and external
    links, non-HTML, excluded URL never requested, address ranges, `lookup`
    rejection, host limiter, and the job loop against a fake API (lost lease
    aborts, failure is posted). The fixture contains a page with a few known
    accessibility errors for step 4.
11. **Checks**: `ddev exec pnpm --filter sitehealth-worker test`, `typecheck`,
    eslint on `worker/`.

## Verification (main session)

Restart ddev, queue a scan of the fixture site with `drush sitehealth:scan`, and
check that the run completes with the expected pages and broken links. Then one
`audit` pass over the diff.

## Changes after review

These replace or extend the text above.

- `robots.txt` is requested once per origin. An unreadable one (`5xx`, no
  response) on another origin of the same host disallows that origin; on the base
  URL's origin it still fails the crawl.
- IPv6 addresses are allowed only inside `2000::/3` (or when an embedded IPv4
  address is public). Deliberately stricter than the PHP favicon guard.
- The default ports of http and https count as the same host and port, in the
  worker and in Drupal.
- Worker API timeouts: 10 s for claim and heartbeat, 120 s for the result.
  Heartbeats continue while the result is posted.
- `drush sitehealth:scan-cancel <run_id>` cancels a queued or running scan.
- Sitemap fetches do not follow redirects off the host.


# Sitehealth worker

Pulls crawl jobs from the Drupal worker API and posts the results back. No build
step: Node runs the TypeScript files directly, so imports end in `.ts` and only
erasable TypeScript syntax may be used.

## Configuration

| Variable | Default | Meaning |
| --- | --- | --- |
| `SITEHEALTH_API_URL` | `http://web` | Base URL of the Drupal site. |
| `SITEHEALTH_WORKER_TOKEN` | empty | Shared bearer token. Without it the worker logs one warning and idles. |
| `WORKER_ALLOW_PRIVATE_HOSTS` | empty | Comma-separated exact host names that skip the address check. For local development only. |
| `WORKER_USER_AGENT` | `SitehealthBot/0.1` | User-Agent for requests to scanned sites; no personal data. |
| `WORKER_HOST_CONCURRENCY` | `2` | Most requests in flight per host and port. |
| `WORKER_HOST_DELAY_MS` | `500` | Minimum gap between request starts to one host and port. |

Set the same token on the Drupal side:

```php
$settings['sitehealth_worker_token'] = getenv('SITEHEALTH_WORKER_TOKEN') ?: NULL;
```

For local development, put `SITEHEALTH_WORKER_TOKEN` (and optionally the
`WORKER_*` overrides) in `.ddev/.env`; the worker service passes them through.
Never commit that file.

## Running

The ddev service starts with `ddev start`:

```sh
ddev exec curl -s -o /dev/null -w '%{http_code}\n' http://web
```

To run the worker directly in the ddev web container:

```sh
ddev exec pnpm --filter sitehealth-worker start
ddev exec pnpm --filter sitehealth-worker test
ddev exec pnpm --filter sitehealth-worker typecheck
```

The worker claims a job, renews its lease every quarter of the lease time, and
posts `completed` or `failed`. A lost lease (`409`) aborts the crawl and posts
nothing. With no job it idles for five seconds; API errors use exponential
backoff up to 60 seconds. `SIGTERM` and `SIGINT` abort and exit cleanly.

When Drupal rejects a completed result with a 4xx, the worker posts a failure
that quotes Drupal's reason (`Drupal rejected the result (<status>): <error>`,
token redacted, at most 255 characters). After exhausted 5xx or network errors
it keeps a generic text.

## Crawling

Requests use undici with a manual redirect limit of five hops. The SSRF guard
is applied to every hop:

- only `http` and `https`, no user info, URLs of at most 2048 characters;
- the blocked IPv4/IPv6 ranges are ported from
  `web/modules/custom/sitehealth_core/src/Favicon/FaviconFetcher.php` (keep both
  lists in sync), including embedded IPv4 in IPv6 addresses; IPv6 is
  deliberately stricter than the PHP guard and limited to global unicast
  (`2000::/3`) after that handling;
- the DNS check runs inside the Agent's `connect.lookup`, so the checked
  address is the one connected to; IP literals are checked before the request;
- redirect targets are checked before they are followed;
- allow-listed host names skip the address check;
- no proxy from the environment is used for site requests.

`robots.txt` is read from the origin (4xx allows everything, 5xx or no response
fails the crawl). Queue order is the base URL, sitemap URLs and then links in
discovery order. Same-host URLs that are excluded or disallowed by robots.txt
are never requested, including as redirect hops. Include/exclude patterns are
prefix matches on path and query, where `*` spans any characters and `?` is one
character.

Limits: 20 seconds per request; 5 MB of HTML (truncated), 10 MB per sitemap and
500 kB of robots.txt after decompression; 50 sitemap files and 50,000 sitemap
URLs; the project's page limit; 10,000 link status targets; 20,000 broken
links; at most two requests in flight per host with 500 ms between starts.

## Audits

Besides the `project`, an `audit` job has a `page` (`url` and optional `desktop`).
The worker first asks `SiteFetcher` for the page without following redirects:
anything but a 2xx HTML answer fails the job, so excluded and robots-disallowed
redirect targets are never requested. Then one fresh headless Chromium runs the
job: Lighthouse audits mobile (and desktop when requested) with the performance,
accessibility, best-practices and SEO categories, and axe scans the same page in
a separate mobile context with service workers blocked. A Lighthouse
`runtimeError`, an axe redirect to another host or any other error fails the
job; a failure is retried by Drupal like a crawl failure. The whole job is
capped at 180 seconds.

Scores are multiplied by 100 and rounded to two decimals; missing categories
become `null`. Reports are gzipped JSON (mobile: Lighthouse and axe; desktop:
Lighthouse only), base64-encoded, and omitted when the encoding exceeds 5 MiB.
Screenshot audits are skipped. Axe issues come from violations only, one per
rule and selector (frame and shadow-root targets are joined with ` >> `);
`incomplete` rules are counted but do not produce issues. Summary text is
truncated to 2,000 characters and at most 5,000 issues are posted.

## Browser proxy

Every browser request, including loopback, goes through a filtering HTTP proxy
on `127.0.0.1` (`--proxy-bypass-list=<-loopback>`), for the main contexts and
for tabs opened by Lighthouse. Absolute requests, CONNECT tunnels and WebSocket
upgrades use the same address check as `SiteFetcher`: DNS is resolved with
`makeLookup()`, IP literals go through `isBlockedAddress()`, the allow list is
`WORKER_ALLOW_PRIVATE_HOSTS`, and the address that was checked is the one the
proxy connects to. Other schemes, user info and proxy headers are rejected or
stripped. QUIC, DNS prefetch and background networking are off, WebRTC cannot
use non-proxied UDP, and Chromium gets a minimal `env` without `SITEHEALTH_*`
variables. Chromium chooses the remote debugging port itself
(`--remote-debugging-port=0`, read from `DevToolsActivePort`), bound to
`127.0.0.1`, so no other process can take a port the worker picked. Proxied
connections are destroyed after 60 seconds without activity (a clean `504`
when no response has started yet), and at most 128 are proxied at once; further
ones get `503`. The browser is closed in `finally` and when the job is aborted.
The browser tests include positive controls: a plain Chromium (and, for WebRTC,
one with the proxy but without the policy flag) must reach the blocked test
servers before the hardened browser is checked.

Production should enable the Chromium sandbox and restrict container egress to
the Drupal API and the sites being audited. The allow list is for local
development only.

## Tests

Unit tests run without a browser in the web container:

```sh
ddev exec pnpm --filter sitehealth-worker test
ddev exec pnpm --filter sitehealth-worker typecheck
```

Chromium exists only in the worker container and its mounts are read-only, so
the browser tests run there (no pnpm, no cache):

```sh
ddev exec -s worker sh -c 'cd /worker && node node_modules/vitest/vitest.mjs run --configLoader runner --no-cache test/browser'
```

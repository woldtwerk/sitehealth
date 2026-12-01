# Plan: live scan status through Mercure (spec step 4b)

Goal: the project dashboard updates by itself while a scan runs and when it
ends. Spec: "Live scan status (Mercure SSE)" in `docs/sitehealth-spec.md`.

## Hub contract (tested 2026-12-01 against the local hub, Mercure 1.1.6)

- Publish: `mercure_publish($topic, $json, TRUE, NULL, $type)`. It exists only
  in the FrankenPHP SAPI (web requests), not in CLI. No token needed. An update
  published through `http://web` reaches a subscriber on the public HTTPS URL.
- Subscribe: `GET /.well-known/mercure?match=<url-encoded topic>`, same origin.
  Named SSE events (`event: scan-progress`).
- Cookie name: `__Secure-mercure_access_token`, value is the bare JWT. The
  name `mercureAuthorization` in the spec gets 401, as does no cookie.
- A valid token that does not cover the requested topic gets **200 and no
  updates**, silently.
- Token that was accepted: header `{"alg":"HS256","typ":"at+jwt"}`; claims
  `iss` = public base URL (no trailing slash), `aud` = `<iss>/.well-known/mercure`,
  `sub`, `client_id` = `<iss>`, `iat`, `exp`, `jti`, and
  `authorization_details` =
  `[{"type":"https://mercure.rocks/authorization-detail","actions":["subscribe"],"topics":[{"match":"/projects/3/scan"}]}]`.
  Slashes may be escaped or not (JSON).
- The hub closes a stream at roughly 80-100 % of the token's remaining
  lifetime.

## Decisions

- Topic `/projects/{id}/scan`, always private. Event types `scan-progress`
  (run queued or running) and `scan-completed` (completed, failed, cancelled).
  Payload `{"done":n,"total":n}`, nothing else.
- Publishing happens **after the transaction committed**, never inside it. A
  publish failure is logged and never fails the request. Without
  `mercure_publish()` (drush, tests) publishing does nothing; a scan cancelled
  with drush therefore sends no event. No HTTP publishing.
- Configuration, one settings entry (the user adds it; never read or edit
  `web/sites/*/settings*.php`):

  ```php
  $settings['sitehealth_mercure'] = [
    'url' => getenv('DDEV_PRIMARY_URL') ?: NULL,
    'subscriber_key' => getenv('MERCURE_SUBSCRIBER_JWT_KEY') ?: NULL,
  ];
  ```

  Without both values the dashboard behaves as before (no cookie, no script, the
  manual refresh link).
- Token lifetime 15 minutes, signed with `hash_hmac` (no new dependency).
  Topics: the viewed project first, then the account's other accessible projects
  (`ProjectAccess::accessibleProjectIds()`), at most 50 in total. This keeps the
  cookie small and lets two tabs of different projects share it.
- Cookie: `Secure`, `HttpOnly`, `SameSite=Strict`, `Path=/.well-known/mercure`,
  expiry = token expiry. Set only on successful dashboard responses
  (`sitehealth_ui.project` and `sitehealth_ui.dashboard`), by a response
  subscriber with a priority below Dynamic Page Cache's (100), so it is never
  stored in a cache.
- One refreshed region holds the whole dashboard below the header. No separate
  score card region, no polling.

## Server: `sitehealth_core`

1. `Scan\ScanEventPublisherInterface` and `Scan\MercurePublisher`: wraps
   `mercure_publish()`, catches `\Throwable`, logs to `logger.channel.sitehealth`.
2. `Scan\ScanEvents`: `topic(int $project_id)`; `changed(ScanRun, int $done)`
   registers a callback that runs after the outermost transaction committed
   (immediately when there is none; not at all on rollback). Check the
   transaction manager API of the installed core. The callback invalidates the
   run's cache tag, then publishes.
3. Publish points:
   - `hook_sitehealth_scan_run_insert` / `_update`: covers queued, running,
     pages_total set by the crawl, completed, failed, cancelled. `done` is
     `pages_ok + pages_failed` for a finished run, else 0.
   - `RunCompletion::completeIfDone()` when jobs are still open: progress with
     `done = max(0, pages_total - open)`, reusing the open count it already
     queries. The run is not saved there, so `ScanEvents` must invalidate the
     run's tag, or the dashboard refetch is served stale from the cache.
4. `ScanRepository::countOpenJobs(ScanRun)`: queued + leased jobs, one query on
   the `scan_run_status` index.

## UI: `sitehealth_ui`

5. `Live\SubscriberToken` (configured check, token creation) and a response
   subscriber for the cookie (see Decisions).
6. Dashboard controller and template:
   - A wrapper with `data-sitehealth-live="/.well-known/mercure?match=…"` and a
     flag whether the shown run is active.
   - Inside it the region `#sitehealth-dashboard` (scan box, broken links line,
     active note, start form) with **no** `hx-*` attribute. Next to it, inside
     the wrapper, an empty trigger element (no children, `hidden`) carries
     `hx-get` = dashboard URL, `hx-trigger="sitehealth:refresh"`,
     `hx-target="#sitehealth-dashboard"`,
     `hx-select="#sitehealth-dashboard"`,
     `hx-swap="outerHTML ignoreTitle:true"`, `hx-sync="this:replace"`. htmx
     inherits its request attributes to descendants, so putting them on the
     region would make a boosted link (target `#main`) select the dashboard
     from a page without one, and the start form would inherit `hx-select` and
     share the sync queue. `#app-shell` boosts with its own target/select/swap:
     the trigger's attributes apply only to the trigger.
   - Outside the region a hidden banner "Live updates disconnected." with a
     "Reload status" button.
   - Running run with `pages_total > 0`: row "Audited pages: x of y" with
     `x = max(0, pages_total - ScanRepository::countOpenJobs())` (the ok/failed
     counters are only set when the run completes).
   - Live configured: the active note drops "This page does not update by
     itself." and the refresh link. Not configured: markup as today, no wrapper
     attributes.
   - German strings in `translations/de.po` (informal du).
7. `js/live.ts`, library `sitehealth_ui/live`, attached by the dashboard only
   when live is configured (it also arrives through htmx navigation, so it must
   sync on load):
   - One `EventSource` at most. Sync on load, after htmx settles and on history
     restore: open when a wrapper is in the document, close when it is gone or
     its URL changed. Close on `pagehide`, sync on `pageshow`.
   - `scan-progress`: refresh at most every 2 s, leading and trailing, so the
     last event is never dropped. `scan-completed`: refresh at once and drop a
     pending one. Refresh = trigger `sitehealth:refresh` on the empty trigger
     element. (htmx's `throttle` drops events, so do not use it.) In the
     installed htmx 2.0.4, `htmx:configRequest` carries the request element as
     `detail.elt` and the resolved target as `detail.target`;
     `htmx:afterSettle` is dispatched on the **new** element after an
     `outerHTML` swap and its `detail.target` still points at the removed one,
     so use `event.target` there. `htmx:afterRequest`/error events are
     dispatched on the request element (the trigger).
   - On open: refresh once if this is a reconnect or the shown run is active
     (events may have been missed).
   - On error: show the banner after a few seconds unless the stream is open
     again by then. If `readyState` is `CLOSED` (e.g. 401 after the token ran
     out), refresh once (renews the cookie) and reopen once; if that fails too,
     show the banner. No retry loop. "Reload status" refreshes and reopens.
   - Region requests get `_wrapper_format=drupal_htmx`, like the shell's #main
     requests. A failed region request shows the banner.
   - The start form must still work after a refresh: its action/`hx-post` URL
     must not carry `_wrapper_format` or `ajax_page_state`: the form sets its
     `#action` to the dashboard URL.

## Docs

8. Both module READMEs; cookie name in the spec line and, in
   `.ddev/frankenphp/mercure.caddyfile`, the comment only.

## Tests

- Kernel (core): a recording publisher replaces the service. Events, types,
  payloads and topic for start, claim, crawl result, audit progress, completion,
  final failure, cancel; nothing published on rollback; published only after
  commit; a throwing publisher does not fail a result; run tag invalidated on
  progress; `countOpenJobs`.
- Kernel/Functional (ui): token header, claims, signature, topic order and cap;
  cookie attributes on both dashboard routes, also on a cached response; none on
  other routes, on 403, or when unconfigured; markup in both modes.
- JS: unit tests for `live.ts` with a fake `EventSource`, if a runner with a DOM
  is available without new dependencies; otherwise say so.

## Verification (main session)

After the user added the settings entry: subscribe with a token made by the
service, run a real scan, see the events arrive in order. Visual check in a
browser by the user. One `audit` pass over the diff.

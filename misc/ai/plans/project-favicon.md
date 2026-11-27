# Project favicon in the sidebar

Show each project's own favicon in place of the globe in the sidebar project
switcher. The server fetches the icon once and serves a local copy, so the
browser never loads anything from the project's site.

## Decisions

- **Fetch on the server, through a queue.**
  - Inserting a project, or changing its `base_url`, enqueues an item in
    queue `sitehealth_favicon`.
  - `FaviconQueueWorker` (cron) processes it, so saving the form never
    waits on a remote site.
  - For a project that already exists, run
    `ddev drush queue:run sitehealth_favicon` after a manual enqueue, or add a
    post-update that enqueues all projects (see A6).
- **Storage.**
  - The file goes to
    `public://sitehealth/favicons/{project uuid}-{sha1(bytes) first 12}.{ext}`.
    The UUID and the content hash make the name unguessable, so nobody can
    probe which sites are monitored. nginx serves the file directly, with no
    Drupal bootstrap per icon.
  - The URI is stored in a new base field `favicon` (`string`, 255, no form
    display, no view display). The field is not in the form, so
    `FormIslandProps` never sees it.
  - When the icon changes or the project is deleted, the old file is removed.
- **Discovery.**
  1. GET `base_url` (HTML only, at most 1 MB). Parse
     `<link rel~="icon|shortcut icon|apple-touch-icon" href sizes type>` with
     `Html::load()` and resolve `href` against the final URL after redirects.
  2. Pick the best non-SVG candidate: png/ico/webp/gif/jpeg, preferring a
     declared size closest to 32×32 and at least 16.
  3. Fall back to `{scheme}://{host}/favicon.ico`.
  4. `data:` URLs: decode them if the type is allowed, otherwise skip.
- **Accepted files.**
  - Max 256 KB, sniffed by magic bytes (not only by `Content-Type`): ICO,
    PNG, GIF, JPEG, WebP.
  - **No SVG.** It's served from our origin under `public://`, so a crafted
    SVG opened directly would be stored XSS.
- **Fetch guards.** The `base_url` comes from administrators, but the fetcher
  still enforces these, because it is the app's first outbound fetch and the
  scanner will reuse it:
  - Only `http`/`https`.
  - Connect timeout 3 s, total 5 s.
  - At most 3 redirects, followed manually so each hop is re-checked.
  - Every hop's host is resolved and rejected if any address is private,
    loopback, link-local or reserved
    (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`, plus IPv6
    `::1`/`fc00::/7`/`fe80::/10`).
  - The body is streamed and aborted past the limit.
  - A descriptive User-Agent `SitehealthBot/1.0` (generic, no contact
    details).
  - Known limit: DNS rebinding between the check and the connect isn't
    pinned; the inputs are admin-only. Write this down in the class
    docblock.
- **Failure leaves the globe.**
  - Errors are logged to the `sitehealth` channel (no `t()`; placeholders
    only) and the item is dropped, never retried in a loop.
  - An existing icon is kept when a refetch fails.
- **Saving without side effects.**
  - The worker saves the project with `setSyncing(TRUE)`, so `changed` isn't
    bumped. Check that `ChangedItem::preSave` honours syncing in this core
    version; if it doesn't, write the field another way and say which.
  - Saving invalidates the project's cache tag, and `ShellBuilder` already
    adds every project as a cache dependency, so the sidebar updates by
    itself.
- **In the sidebar.**
  - The `projects` prop gets `icon: string | null`, a relative URL from
    `file_url_generator->generateString()`.
  - The island renders `<img src alt="" width="16" height="16" class="size-4 rounded-sm">`
    in place of `GlobeIcon` in the trigger and in each dropdown row. On
    `onError` it falls back to `GlobeIcon`.
  - `alt=""` because the project name sits right next to the icon.

## Todos (`coder`)

1. **Field.** `Project::baseFieldDefinitions()` gets `favicon` (string,
   max_length 255, not required, no display options) plus `getFaviconUri()`.
   Install it on existing sites in `sitehealth_core.install`
   (`hook_update_N` via
   `entityDefinitionUpdateManager()->installFieldStorageDefinition()`), and
   check that `SchemaTest` still passes.
2. **Fetcher.** `sitehealth_core/src/Favicon/FaviconFetcher.php`
   (a service that uses `http_client`, `file_system`, `logger.channel.sitehealth`
   or the existing channel):
   - `fetch(string $baseUrl): ?array{bytes: string, ext: string}`, following
     the discovery, accepted-file and guard rules above.
   - Host checks go through a small injectable resolver
     (`HostResolverInterface`), so tests can feed it addresses.
3. **Storage and queue.**
   - `sitehealth_core/src/Favicon/FaviconStore.php`:
     `store(ProjectInterface, bytes, ext): string` (writes with
     `FileSystemInterface::saveData`, `EXISTS_REPLACE`, and deletes the old
     file) and `delete(ProjectInterface)`.
   - `Plugin/QueueWorker/FaviconQueueWorker.php` (`cron: time: 30`): loads
     the project (skips it if gone), fetches, stores and saves with syncing.
4. **Hooks.**
   - In `sitehealth_core`, `sitehealth_project_insert`, and
     `sitehealth_project_update` when `base_url` changed (compare with
     `$entity->getOriginal()` or `->original`, whichever this core uses),
     enqueue `['id' => …]`.
   - `CleanupHooks::projectDelete` also removes the favicon file.
5. **Sidebar.**
   - `ShellBuilder::sidebar()` adds `'icon' => …` per project.
   - `app-sidebar.component.yml` adds `icon: { type: [string, 'null'] }` to
     the project items.
   - `app-sidebar.react.tsx` updates the props type, adds a
     `ProjectIcon({ src })` with the `onError` fallback, and uses it in the
     trigger (the current `GlobeIcon` at about :331) and the rows. The
     trigger shows the **selected** project's icon.
6. **Existing projects.** A `sitehealth_core.post_update.php` function
   enqueues every existing project.
7. **Tests.**
   - Kernel `FaviconFetcherTest`, using a Guzzle `MockHandler` plus a fake
     resolver:
     - The `<link rel=icon>` candidate is picked and a relative href is
       resolved.
     - The `apple-touch-icon` versus `sizes` preference.
     - The fallback to `/favicon.ico`.
     - SVG, a non-image body, an oversize body and a private IP (on the first
       hop and on a redirect hop) are all rejected.
     - More than 3 redirects is rejected.
     - ICO and PNG magic bytes give the right extension.
   - Kernel `FaviconQueueTest`:
     - Insert enqueues; a `base_url` change enqueues; a name-only change
       doesn't.
     - The worker stores the file and the field without bumping `changed`.
     - A refetch replaces the file and deletes the old one.
     - Delete removes the file.
     - A failed fetch keeps the existing icon.
   - `ShellBuilderTest`: `projects[*].icon` is null without a favicon and a
     relative URL with one.
   - Checks: those PHPUnit files plus `SchemaTest`, phpstan and phpcs on the
     changed PHP, the theme build (`ddev drush asset-pipeline:build && ddev drush cr`),
     and eslint on `app-sidebar.react.tsx`.
8. **Local data.** Run `ddev drush updb -y` and
   `ddev drush queue:run sitehealth_favicon`, then report whether project 3
   (`https://www.ueberbit.de`) got an icon and its URI.

## Out of scope

- Periodic refresh (later, with the scanner's schedule).
- Icons anywhere other than the sidebar switcher.
- SVG sanitising.
- CSP.

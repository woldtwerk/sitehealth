# Plan: accessibility issues screen (spec step 5)

`/projects/{project}/accessibility` replaces its placeholder. Spec: "filter by
rule, severity, status; affected pages", server-rendered table, state in the URL
query, swapped by htmx.

## Decisions

- One route, two views:
  - **Rules** (no `rule` in the query): one row per rule with severity, help text
    (linked to the rule view), number of affected pages and of elements, and the
    documentation link. No pager: axe has fewer than 100 rules.
  - **Elements** (`?rule=<id>`): one row per issue with page, element
    (selector), problem, severity and status. Pager, 50 per page. A link "All
    rules" goes back and keeps the other filters.
- Filters are plain **links** (two groups: status, severity), no form and no
  JavaScript. The shell boosts them; `rule` is set by following a rule link.
  - `status`: `open` (default), `fixed`, `gone`, `all`.
  - `severity`: `all` (default), `critical`, `serious`, `moderate`, `minor`.
  - Defaults are left out of the URL. Filter links never carry `page`.
  - A value that is not in the list falls back to the default. `rule` must match
    `^[a-z0-9][a-z0-9-]{0,127}$`, else it is ignored. Arrays (`rule[]=x`) are
    ignored too, without an error. A well-formed unknown rule shows the empty
    state.
- Severity of a rule is the highest impact of its filtered rows. Rank with
  `CASE impact WHEN 'critical' THEN 4 WHEN 'serious' THEN 3 WHEN 'moderate' THEN
  2 WHEN 'minor' THEN 1 ELSE 0 END` (string order would be wrong). `NULL` impact
  shows as "Unknown" and is only listed under severity `all`.
- Rules are sorted by severity (highest first), affected pages (most first), rule
  ID. Elements are sorted by page path, then issue ID.
- `summary` is `<help text>\n<node detail>` (worker `shapeAxe`). The help text is
  the first line, split in PHP (no `SUBSTRING_INDEX`). The problem column shows
  the rest with line breaks kept; when there is only one line, that line. A rule
  without any text shows its ID.
- The dashboard's open-issues count links to this screen.
- No schema change at the time; `project_status` and `project_rule` served the
  queries (`project_rule` → `project_rule_status_impact_page`, 2026-12-01).

## `sitehealth_core`

1. New `Scan\IssueRepository` (autowired, in `sitehealth_core.services.yml`),
   with public constants for the statuses and impacts. Every query is conditioned
   on the project ID.
   - `rules(Project, ?string $status, ?string $impact)`: one grouped query
     (`rule_id`, severity rank, `COUNT(DISTINCT page_id)`, `COUNT(*)`,
     `MIN(id)` as sample), then one query that loads `summary` and `help_url` of
     the sample IDs. Do not aggregate the text column.
   - `occurrences(Project, string $rule, ?string $status, ?string $impact, int
     $limit)`: paged with `PagerSelectExtender`, joined to `sitehealth_page` for
     URL and path, with an explicit count query without the join
     (see `ScanRepository::brokenLinks()`).
   - The rule view's heading (help text, documentation link) comes from the first
     row of the result; no extra query.
   - `NULL` as status or impact means no condition.

## `sitehealth_ui`

2. `AppPageController::accessibility(Project $project, Request $request)`;
   template `sitehealth-accessibility.html.twig`; theme hook in
   `ThemeHooks::theme()`. Follow `links()` and `sitehealth-links.html.twig`.
   - Cache: the project, `sitehealth_scan_run_list` and the latest run
     (`ScanRepository::latestRun()`) as dependencies, so issues stored during a
     running scan appear (progress invalidates only the run's tag). Contexts:
     `languages:language_interface`, `route`, `url.query_args:status`,
     `url.query_args:severity`, `url.query_args:rule`,
     `url.query_args.pagers:0`.
   - Empty states: no run at all → "No scan yet."; otherwise "No issues match
     these filters." The filters stay visible in the second case.
   - Selector, summary, URL and help URL are untrusted: no `|raw`. External links
     (page, documentation): `target="_blank"` and
     `rel="nofollow noopener noreferrer"`. Line breaks with
     `whitespace-pre-line`. Long selectors wrap.
   - Accessible markup: filter groups in a `<nav>` with a label, each list
     labelled, the active link marked with `aria-current="true"` and visibly
     different (not by colour alone); table `<caption class="sr-only">`,
     `scope` on header cells; one `<h2>` in the rule view.
   - The pager sits in `.drupal-admin` like on the links page.
3. Dashboard: link the open-issues count to `sitehealth_ui.accessibility`
   (internal link, keep the markup and its tests otherwise unchanged).
4. `translations/de.po`: German (informal du). Generic words (Status, Open, Fixed,
   All, Rule, Severity, Page, Problem, Element, …) get a `msgctxt` (context
   `Accessibility issues`) both in PHP and in the catalogue, so they cannot
   rewrite configuration. Wording: Schweregrad; Kritisch, Schwerwiegend, Mittel,
   Gering, Unbekannt; Offen, Behoben, Entfallen, Alle. Remove the placeholder's
   "will appear here" string.
5. READMEs of both modules (follow the structure rules in
   `.claude/skills/drupal/SKILL.md`).

## Tests

- Kernel (core), `IssueRepositoryTest`: grouping and both counts, severity order
  including `NULL`, status and impact filters, project isolation in both methods,
  element order and pager across two pages.
- Kernel (ui): the render array carries the tags above, and storing an audit
  result while the run is still running invalidates a cached entry (see
  `DashboardLiveTest::testAuditedPagesFollowOpenJobs()`).
- Functional (ui), `AccessibilityPageTest`: default view lists only open rules;
  filter links and their `href`s; rule view; invalid and array values; a selector
  and summary containing HTML are escaped; pager and filter links carry no
  `_wrapper_format` / `ajax_page_state` on a simulated htmx request; a
  non-member gets 403; the dashboard link.
- Update `AppPagesTest` for the replaced placeholder.

## Verification (main session)

Headless browser on the local site: filter by severity, open a rule, reload, go
back; the URL stays clean at each step. Then one review of the diff.

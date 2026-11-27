# Prototype: shadcn project form on top of Form API

Render the Project add form (`/projects/add`) as a React island built from
shadcn primitives, with Zod checking input in the browser. It posts the normal
Form API submission to the normal URL, so CSRF, validation, entity save, the
"Created project" message, the redirect and htmx (`HX-Location`) all stay
server-side and unchanged. The edit form (`/projects/{id}/settings`) uses the
same island, with a `delete` link (`{ url, label }`, NULL on add) to the
confirm page. The delete form stays as it is.

## Decisions

- **Form API builds the form and the island only renders it.** Nothing
  changes about the route, `ContentEntityForm` or the submit and redirect
  handlers.
- **The island is placed in a `#pre_render` on the form.** `FormHooks`
  attaches it for the Project `add` and `edit` operations. The callback walks the
  fully built form, turns it into props (see Contract), and returns the
  `sitehealth:entity-form` island in place of the Form API markup.
  - It keeps `#cache` and `#attached` and the `sitehealth_header` page header,
    so there is still exactly one `h1`.
  - `#pre_render` runs after `FormErrorHandler::setElementErrorsFromFormState()`
    (`core/lib/Drupal/Core/Form/FormErrorHandler.php:107-166`). That means each
    element's `#errors` and `#value` already hold the server's errors and the
    user's input when the form comes back after a failed submit.
- **Supported element types are listed explicitly:** `textfield`, `url`,
  `number`, `textarea`, `select`, `checkbox`, `entity_autocomplete` with
  `#tags`. Hidden and token elements are passed as `hidden`. Any other
  visible element type throws a `LogicException`, so a new widget fails loudly
  instead of disappearing.
- **The submit stays exactly as it is today.**
  - The island's `<form>` carries no `hx-*` attributes.
  - Once Zod passes, it calls
    `htmx.ajax('POST', action, { source: form, target, swap, values: { [submit.name]: submit.value } })`,
    with `target`/`swap` taken from the attributes `FormHooks::afterBuild` sets.
  - That gives the same request as today, so `HtmxRedirectSubscriber` and
    `shell.ts` work unchanged.
  - Why not hx-post on the form: htmx's submit listener on the element fires
    before React's root listener, so the request would go out even when Zod
    fails.
- **Server errors use the existing loop.** Drupal re-renders the form, htmx
  swaps `#main`, and the island remounts with `#errors` per field. There is no
  error mapping in JS.
- **`members`** uses the element's own `#autocomplete_route_name` and
  parameters (`system.entity_autocomplete`, protected by its
  `selection_settings_key`; query parameter `q`).
  - The island shows a tag combobox and submits one hidden input with the
    Drupal tags string (`Alice (3), "Doe, John (5)"`), exactly as the core
    widget does.
  - There are no new routes and no new permissions.
- **Text is rendered as text only.** Labels, descriptions, errors and
  autocomplete labels arrive as strings and are never passed through
  `dangerouslySetInnerHTML`.
- **No JavaScript means no form.** Submit is disabled until the island has
  hydrated, so an early click can't send a GET.

## Contract

The props of `sitehealth:entity-form` (`client:load`):

```json
{
  "action": "/projects/add",
  "target": "#main",
  "swap": "innerHTML transition:true",
  "hidden": [
    { "name": "form_build_id", "value": "form-…" },
    { "name": "form_token", "value": "…" },
    { "name": "form_id", "value": "sitehealth_project_add_form" }
  ],
  "submit": { "name": "op", "value": "Save" },
  "fields": [
    {
      "kind": "text",
      "name": "name[0][value]",
      "id": "edit-name-0-value",
      "label": "Name",
      "description": "",
      "required": true,
      "value": "",
      "errors": null,
      "maxLength": 255
    },
    { "kind": "url", "name": "base_url[0][uri]", "…": "…" },
    {
      "kind": "tags",
      "name": "members[target_id]",
      "value": "Alice (3)",
      "autocompleteUrl": "/entity_reference_autocomplete/user/default/…"
    },
    { "kind": "number", "name": "page_limit[0][value]", "min": 1, "max": 10000, "step": 1, "value": "500" },
    { "kind": "textarea", "name": "include_patterns[0][value]", "rows": 5 },
    { "kind": "textarea", "name": "exclude_patterns[0][value]", "rows": 5 },
    {
      "kind": "select",
      "name": "schedule",
      "value": "weekly",
      "options": [{ "value": "none", "label": "None" }, "…"]
    },
    { "kind": "checkbox", "name": "audit_desktop[value]", "value": true, "returnValue": "1" }
  ],
  "labels": {
    "required": "@label is required.",
    "tooLong": "@label can have at most @max characters.",
    "invalidUrl": "Enter a valid http or https URL.",
    "range": "@label must be between @min and @max.",
    "saving": "Saving…",
    "noResults": "No matches",
    "remove": "Remove @label"
  }
}
```

- Every field has `kind`, `name`, `id`, `label`, `description`, `required`,
  `value` and `errors` (`string | null`). The kind-specific keys are as shown.
- `name`, `id`, `value` and `options` come straight from the processed element
  (`#name`, `#id`, `#value`, `#options`).
- The names shown are what we expect. Test A3 asserts the actual names, and B
  only ever reads `name` from the props.
- The order is the order of the form (`Element::children` sorted by weight).
- `submit` is the form's primary action button (`actions.submit`).
- The `labels.*` strings are `t()` strings from `sitehealth_ui`; the island
  fills in `@label`/`@max`/`@min`.

## Todos

A and B only touch each other through the contract above, so they can run in
parallel. C comes last.

### A. Backend (`coder`)

1. `sitehealth_ui/src/Form/FormIslandProps.php`:
   - `fromForm(array $form): array` builds the props from the built form and
     follows the rules under Contract.
   - It walks children recursively and passes through containers, widget
     wrappers and `details`.
   - It reads `#errors` as `(string)` or null.
   - It builds `autocompleteUrl` with
     `Url::fromRoute($el['#autocomplete_route_name'], $el['#autocomplete_route_parameters'])`.
   - It reads `target`/`swap` from `$form['#attributes']['hx-target'|'hx-swap']`.
   - An unsupported visible element throws `LogicException`.
   - It is a service if it needs `t()`/the URL generator; otherwise it is
     static.
2. `FormHooks`:
   - In `formAlter`, for a Project entity form with operation `add`, add
     `#pre_render => [[static::class, 'renderIsland']]` and list it in
     `trustedCallbacks()`.
   - `renderIsland()` returns
     `['#type' => 'container', 'header' => $form['sitehealth_header'], 'island' => ['#type' => 'component', '#component' => 'sitehealth:entity-form', '#props' => …, '#attributes' => ['client:load' => TRUE]]]`.
   - It carries over the form's `#cache` and `#attached`.
   - Leave `afterBuild`, `afterSave` and `enableRedirect` untouched.
3. Tests:
   - Kernel `FormIslandPropsTest`, which builds the add form with
     `entity.form_builder`:
     - The field list, kinds, actual `name`s (write them down; B depends on
       them), the required and limit values, the `schedule` options, the
       defaults, and the hidden values.
     - `autocompleteUrl` points at `system.entity_autocomplete`.
     - After `formBuilder()->submitForm()` with an `ftp://` URL and an empty
       name, `errors` is set on exactly those two fields and `value` echoes
       the input.
     - An unsupported element type (a fake element in a test form) throws.
   - `ProjectScreensTest`:
     - The add page shows the shell, one `h1` "Add project" and the
       `sitehealth:entity-form` island.
     - Find out first whether the SSR sidecar runs in Functional tests.
       - If it does, `submitForm()` works against the SSR markup and the
         existing POST tests stay as they are.
       - If not, rewrite the add-route parts of `testFormsWithNormalPost`,
         `testFormSubmitThroughHtmx` and `testSamePostWithoutHtmxRedirects` as
         a direct POST using the `hidden` values from the props.
     - Keep the assertions on the server's behaviour (messages, `HX-Location`,
       303, 403 for members).
     - Also add: creating a project with `members` assigns the member.
   - Checks: those PHPUnit files only, plus phpstan and phpcs on the changed
     files.
4. Translations: the new `t()` strings go into
   `web/modules/custom/sitehealth_ui/translations/de.po` (informal *du*;
   create the file if missing).
   - Register the catalogue the same way `sdc_islands`/`asset_pipeline` do
     (look at their `.info.yml`).
   - Import with `ddev drush locale:update`; the `composer
     locale:import-modules` script in `CLAUDE.md` doesn't exist.
   - Check the file with `msgfmt --check`.

### B. Frontend (`coder`)

1. Add `zod`, `react-hook-form` and `@hookform/resolvers` to the
   `pnpm-workspace.yaml` catalog and the theme `package.json` (`catalog:`).
   Add their **full transitive closure, taken from `pnpm-lock.yaml`,** to the
   `bundle` list in `sdc_islands_react/build/transform.mjs`.
2. Copy `field.tsx` and `textarea.tsx` by hand from shadcn new-york-v4 into
   `web/themes/custom/sitehealth/ui/`: no CLI, relative imports, no
   `"use client"`. Don't use `cmdk`: build the tag combobox from the existing
   `popover`, `input` and `badge`.
3. `web/themes/custom/sitehealth/lib/entity-form.ts` (pure, no React):
   - `buildSchema(fields, labels)` maps each `kind` to Zod:
     - `url` allows only http/https.
     - `number` uses `z.coerce` with min/max.
     - `checkbox` is a boolean.
     - `tags` is a string.
   - `parseTags(string)` and `joinTags(items)` follow Drupal's `Tags` rules:
     values that contain a comma or quote are quoted, and `""` escapes a
     quote.
   - `fillLabel(template, vars)`.
4. `components/entity-form/` (`entity-form.component.yml`, a JSON Schema of
   the contract with nested `items`/`properties` like `app-sidebar`, plus
   `entity-form.react.tsx`):
   - It uses react-hook-form with `zodResolver(buildSchema(...))`.
   - The `<form method="post" action>` contains the `hidden` inputs and one
     shadcn Field per entry:
     - Label, control, description and error, with error text from Zod or
       `field.errors`.
     - `aria-invalid` and `aria-describedby` are set.
   - Native submission names, per kind:
     - `text`/`url`/`number`/`textarea` → Input or Textarea with `name`.
     - `select` → Radix Select with `name`; check that the hidden native
       select is submitted.
     - `checkbox` → Switch with `name` and `value=returnValue`; when off it is
       absent, which is what Drupal expects.
     - `tags` → a hidden input with `joinTags(selected)` plus the combobox.
   - The tag combobox:
     - It fetches `autocompleteUrl?q=` after a 250 ms debounce, aborting the
       previous request with `AbortController`, and expects
       `[{ value, label }]`.
     - It renders labels as text.
     - Accessibility: `role="combobox"`, `aria-expanded`, a listbox with
       `aria-activedescendant`. Arrow keys and Enter select, Backspace on an
       empty input removes the last chip, and each chip has a remove button
       labelled `labels.remove`.
   - Submit:
     - `handleSubmit(valid → htmx.ajax('POST', action, { source: formEl, target, swap, values: { [submit.name]: submit.value } }))`.
     - First check that `htmx.ajax` with `source` sends the form's fields
       (htmx 2). If it doesn't, build `values` from `new FormData(formEl)`.
     - While the request runs, show `labels.saving` and keep submit disabled.
     - Submit is disabled until hydrated.
5. `lib/entity-form.test.ts` (`vp test`):
   - Schema per kind: required, max length, http-only URL, number range,
     checkbox.
   - Tags round trip: plain, comma, quote, empty.
   - `fillLabel`.
6. Build and check: `ddev drush asset-pipeline:build && ddev drush cr`, the
   theme's `vp test run`, then eslint and tsc on the changed files.

### C. Verification (main session, after A + B)

In the browser at `https://sitehealth.localhost/projects/add` as admin:

1. The page renders with SSR, then hydrates; submit only enables after
   hydration.
2. An empty submit shows Zod errors and sends no request (check the network
   tab).
3. A server-side error: submit something that passes Zod but that
   `SitehealthHttpUrl` rejects (or temporarily loosen the Zod URL rule). The
   form comes back in `#main` with the error on Base URL and the input kept.
4. Members:
   - Autocomplete finds users.
   - Chips can be added and removed with mouse and keyboard.
   - A name with a comma survives a round trip.
5. A valid submit lands on the dashboard, with the "Created project X."
   message, the URL pushed, the sidebar listing the project, and the member
   saved.
6. Back/forward work.

Then one `audit` pass over the combined diff.

## Out of scope

- The delete form.
- Turning this on for other forms or for admin forms.
- JSON:API.

# Drupal status messages as shadcn (Sonner) toasts

State 2026-11-27: implemented, not committed. Differs from the todos below: no
`view-transition-name` for the toaster (sonner's list has no height; with a name
the toasts disappear during the transition).

Turn `[data-drupal-messages]` into toasts on the client only, from one island
that owns both the Toaster and the code that reads the messages. Server
rendering stays, so messages still work without JavaScript and in BrowserKit
tests.

## Todos

1. Theme override `templates/misc/status-messages.html.twig`: copy core's
   `system` template and add `data-drupal-message-type="{{ type }}"` to each
   group. Keep `data-drupal-messages`, roles and the visually-hidden heading.
   JS messages (`Drupal.theme.message`) already carry that attribute.
2. SDC `components/toaster/` (`toaster.component.yml`, `toaster.react.tsx`)
   rendering `ui/sonner`'s `Toaster`. In a `useEffect`:
   - Handle the messages already in the DOM, then watch `document.body`
     (`childList`, `subtree`) with a `MutationObserver`. Not `#main`: admin
     full-page swaps replace it.
   - One toast per message (per `li` in a group): status → `success`,
     warning → `warning`, error → `error`.
   - Mark handled nodes `data-toasted`, never remove them
     (`Drupal.Message.remove()` throws on a missing node).
   - Call `toast()` only inside this island: `shell.ts` is a separate build and
     would get another sonner instance.
   - Content: clone the message's child nodes with `replaceChildren()`; no
     `dangerouslySetInnerHTML`.
   - Errors and warnings: `duration: Infinity` and a close button. Status:
     sonner's default duration.
   - On mount set `data-toaster` on `<html>`; CSS
     `[data-toaster] [data-drupal-messages] { display: none }`.
3. `ShellHooks` adds `sitehealth_shell.toaster` (`client:load`, translated
   props). `page.html.twig` prints it inside `#app-shell`, outside `<main>`.
   `tailwind.css`: own `view-transition-name` without animation.
4. Container and close-button labels: `t()` in PHP, German in
   `sitehealth_ui/translations/de.po`. Check the prop names in sonner 2.0.8's
   `index.d.ts`.

## Scope

App and admin pages. The plain layout (login etc.) stays inline. The
`settings-form` starter island has its own `Toaster`: on a shell page it would
show every toast twice (not used on app routes).

## Checks

`msgfmt --check`, eslint and tsc on the new TSX, `AppPagesTest` and
`ShellBuilderTest` if they assert shell variables, asset build, then a browser
check.

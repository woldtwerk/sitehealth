# Asset pipeline: Tailwind CSS

A `tailwind` CssPreprocessor plugin for `asset_pipeline`: compiles the
Tailwind sources among the library stylesheets with the Tailwind CLI, in the
asset build (`drush asset-pipeline:build`). Pages never run the CLI; they get
the compiled file instead of the source. Depends on `asset_pipeline`; plugin
`Plugin\CssPreprocessor\TailwindPreprocessor`, service
`asset_pipeline_tailwind.sources` (`TailwindSources`). No config object: every
installed CSS preprocessor is active, there is nothing to select.

## Sources

A library stylesheet is a Tailwind source when it contains
`@import "tailwindcss…"`, a `@reference` rule or the
`@tailwindcss-placeholder` comment. Stream wrapper URIs (Canvas'
`assets://…`) are never sources.

## Build

- One CLI run per source: `tailwindcss --input <source> --cwd <extension
  root>`, without `--minify`: the CSS minifier selected on the performance
  page minifies the result like any stylesheet, with its own browser targets.
- The output goes to `assets://css/<name>-<hash>.css`
  and into the build manifest; `asset_pipeline` swaps the source for it in
  `hook_css_alter()`, with aggregation on or off.
- The manifest also records the inputs: the source, the CSS files it imports
  or references, the files below its `@source` rules (minus `@source not`) and
  the directories below them. In dev mode (`$settings['asset_pipeline_dev']`)
  a changed or added template rebuilds on the next request.
- A failed compile, or a missing CLI, is logged and shown in the status
  report; the source is left out of pages rather than shipped raw.

## Setup

`@tailwindcss/cli` is a runtime dependency in this module's `package.json`
(`pnpm install`). `$settings['asset_pipeline_tailwind']` overrides the binary
path; otherwise the module's `node_modules/.bin/tailwindcss` is used, then the
project root's. The process gets only `PATH` and `HOME` and the build timeout
of `asset_pipeline`.

## Removal

`sdc_islands_preact_demo` depends on this module; uninstall it first. Without this
module a Tailwind source is an ordinary stylesheet again and would ship
uncompiled, so remove Tailwind sources from libraries (or replace them with
compiled CSS) before uninstalling. Then run `drush asset-pipeline:build`.

## Tests

`tests/src/Unit/TailwindSourcesTest.php`: source detection and the recorded
inputs (dev-mode staleness).

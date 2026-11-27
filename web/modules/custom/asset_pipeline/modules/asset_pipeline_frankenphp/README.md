# Asset pipeline: FrankenPHP

Runs single-file esbuild transforms (the esbuild Minifier plugin, the
transpiler benchmark) in-process: a FrankenPHP Go extension exposes esbuild's
transform API to PHP, so no process starts per file. There is nothing to
select: the module decorates `asset_pipeline.esbuild` and uses the extension
whenever the PHP process has it.

## How it runs

- `Esbuild\InProcessEsbuild` decorates `asset_pipeline.esbuild` (the binary).
  It transforms in-process when the extension is loaded and
  `$settings['asset_pipeline_esbuild_extension']` is not `FALSE`; otherwise,
  and always for bundling, it hands over to the binary. The check runs per
  call, because drush (plain PHP CLI) and the FrankenPHP web server share one
  container.
- Without the extension, or with this module uninstalled, the binary
  transforms; the results are byte-identical for the same esbuild version.
- The status report shows "Asset pipeline: esbuild transforms" (in-process or
  the binary), always informational: drush never has the extension.
- Depends on `asset_pipeline`. No plugin, no config; service
  `asset_pipeline_frankenphp.esbuild`.

## Building the extension

The Go and C sources are in `frankenphp/`.

```sh
ddev restart              # once: web image with Go, xcaddy and PHP headers
ddev frankenphp-build     # builds .ddev/frankenphp-sdc/frankenphp
```

- The PHP function keeps its name `sdc_islands_esbuild_transform()`:
  renaming it needs a FrankenPHP rebuild.
- Keep the esbuild versions of `frankenphp/go.mod` and the pnpm catalog in
  sync.
- The DDEV web image (`.ddev/web-build/Dockerfile.sdc-frankenphp-ext`)
  installs a `frankenphp` wrapper that prefers `.ddev/frankenphp-sdc/frankenphp`
  and falls back to the packaged binary.

## Measuring

`frankenphp/compare.php` compares the extension and the binary on every build
entry, on core's classic scripts and on the stylesheets; every output must be
byte-identical, so content hashes do not depend on which path compiled a file:

```sh
ddev exec frankenphp php-cli vendor/bin/drush.php php:script web/modules/custom/asset_pipeline/modules/asset_pipeline_frankenphp/frankenphp/compare.php
```

## Removal

Uninstall the module: the binary transforms again, with identical output.
Delete `.ddev/frankenphp-sdc/` to go back to the packaged FrankenPHP.

## settings.php

| Key                                | Default | Meaning                                       |
| ---------------------------------- | ------- | --------------------------------------------- |
| `asset_pipeline_esbuild_extension` | `TRUE`  | `FALSE` uses the binary despite the extension |

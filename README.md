# README

[[_TOC_]]

## Config Files

## Installation

Review settings in `./web/sites/default/settings.local.php` and optionally change them to suit your environment.

**Install dependencies and build frontend**
```sh
bash misc/install.sh
```

**Method 1 - Use existing config**
```sh
drush site:install --existing-config
```

**Method 2 - Sync existing database**
```sh
# from preview
drush sql:sync @prev @self -y

# or from prod
drush sql:sync @prod @self -y
```

## Update
```sh
# update deps
bash misc/update.sh

# optionally build a fresh frontend
bash misc/frontend.sh
```

## Development

### Frontend

**Start frontend development server**
```sh
pnpm dev
# or `bash misc/frontend.sh --dev`
```

**Build frontend**
```sh
pnpm build
# or `bash misc/frontend.sh`
```

### Misc

**Setup git hooks**

This is strongly recommended. It's better to prevent commiting faulty code, than fixing it afterwards.

```sh
pnpm dlx simple-git-hooks
```

## Code style

The code style is checked via pre-commit and in the ci. The following presets are used:

Scripts: `@ueberbit/eslint-config`

Styles: `@ueberbit/stylelint-config`

PHP: `./phpcs.xml` (based on Drupal Coder Preset)

Static analysis: `./phpstan.neon` (PHPStan with `mglaman/phpstan-drupal`), run via `pnpm lint:phpstan`

The PHP tools are installed with `ueberbit/drupal-scaffold`. Their Composer plugins must be allowed in `composer.json`:

```json
"config": {
  "allow-plugins": {
    "dealerdirect/phpcodesniffer-composer-installer": true,
    "phpstan/extension-installer": true
  }
}
```

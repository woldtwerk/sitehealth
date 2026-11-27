/**
 * CKEditor 5 plugins in web/modules/custom run on the CKEditor DLL that Drupal
 * core ships, so they have to be built against the same version. This provides
 * the `ckeditor` catalog with core's version (web/core/package.json) for every
 * package the modules reference as `catalog:ckeditor`. CKEditor releases all
 * its packages in lockstep, so they all get core's `ckeditor5` range.
 *
 * After a Drupal core update run `pnpm install`; a frozen install fails until
 * the lockfile follows core.
 */
const { existsSync, readdirSync, readFileSync } = require('node:fs')
const { join } = require('node:path')

const root = __dirname
const modules = join(root, 'web/modules/custom')

function readJson (file) {
  return JSON.parse(readFileSync(file, 'utf8'))
}

// Core's CKEditor range, or the locked one if core is not installed yet (e.g.
// before `composer install`).
function ckeditorVersion () {
  const core = join(root, 'web/core/package.json')
  if (existsSync(core)) {
    const { dependencies = {}, devDependencies = {} } = readJson(core)
    const version = dependencies.ckeditor5 ?? devDependencies.ckeditor5
    if (version) {
      return version
    }
  }

  const lockfile = join(root, 'pnpm-lock.yaml')
  const locked = existsSync(lockfile)
    && readFileSync(lockfile, 'utf8').match(/^catalogs:\n(?:[ ].*\n)*? {2}ckeditor:\n(?: {4}.*\n)*? {4}ckeditor5:\n {6}specifier: (\S+)/m)
  if (locked) {
    return locked[1]
  }

  throw new Error('Cannot determine the CKEditor version: web/core/package.json is missing. Run `composer install` first.')
}

function catalogPackages () {
  const names = new Set()
  if (!existsSync(modules)) {
    return names
  }
  for (const dir of readdirSync(modules)) {
    const file = join(modules, dir, 'package.json')
    if (!existsSync(file)) {
      continue
    }
    const { dependencies = {}, devDependencies = {} } = readJson(file)
    for (const [name, spec] of Object.entries({ ...dependencies, ...devDependencies })) {
      if (spec === 'catalog:ckeditor') {
        names.add(name)
      }
    }
  }
  return names
}

module.exports = {
  hooks: {
    updateConfig (config) {
      const names = catalogPackages()
      if (names.size) {
        const version = ckeditorVersion()
        config.catalogs = {
          ...config.catalogs,
          ckeditor: Object.fromEntries([...names].map(name => [name, version])),
        }
      }
      return config
    },
  },
}

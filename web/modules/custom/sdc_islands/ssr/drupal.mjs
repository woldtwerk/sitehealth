// The Drupal global of an SSR thread: Drupal.t() and Drupal.formatPlural()
// with the helpers they use, ported from core/misc/drupal.js so a server
// render prints the same strings as the browser and hydration matches.
//
// The browser reads window.drupalTranslations, the file locale builds from
// every string it found in JavaScript. Here each payload carries the
// translations of its island's sources in the same shape ({ strings:
// { context: { source: translation } }, pluralFormula }, see
// IslandTranslations.php), and handler.mjs runs the render inside
// runWithTranslations(): only code in that async scope sees them. A call at
// module top level runs once per warm thread: in a module the handler imports
// before the render it gets the source string, but in Node a module first
// imported during a render (a dynamic import()) runs inside that render's
// scope and keeps its language for the thread's lifetime. Bun runs it outside.
//
// Importing this module installs globalThis.Drupal; handler.mjs imports it
// before any renderer or component module.
import { AsyncLocalStorage } from 'node:async_hooks'

const scope = new AsyncLocalStorage()

// PoItem::DELIMITER; the browser reads it from drupalSettings.pluralDelimiter.
const PLURAL_DELIMITER = '\x03'

const Drupal = {
  checkPlain(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;')
  },

  formatString(str, args) {
    const processedArgs = {}
    for (const key of Object.keys(args || {})) {
      switch (key.charAt(0)) {
        // Escaped only.
        case '@':
          processedArgs[key] = Drupal.checkPlain(args[key])
          break
        // Pass-through.
        case '!':
          processedArgs[key] = args[key]
          break
        // Escaped and placeholder.
        default:
          processedArgs[key] = Drupal.theme('placeholder', args[key])
          break
      }
    }
    return Drupal.stringReplace(str, processedArgs, null)
  },

  // The longest keys are tried first; a replaced substring is not searched
  // again.
  stringReplace(str, args, keys) {
    if (str.length === 0) {
      return str
    }
    if (!Array.isArray(keys)) {
      keys = Object.keys(args || {})
      keys.sort((a, b) => a.length - b.length)
    }
    if (keys.length === 0) {
      return str
    }
    const key = keys.pop()
    const fragments = str.split(key)
    if (keys.length) {
      for (let i = 0; i < fragments.length; i++) {
        fragments[i] = Drupal.stringReplace(fragments[i], args, keys.slice(0))
      }
    }
    return fragments.join(args[key])
  },

  t(str, args, options) {
    const context = options?.context || ''
    const translation = scope.getStore()?.strings?.[context]?.[str]
    if (translation) {
      str = translation
    }
    if (args) {
      str = Drupal.formatString(str, args)
    }
    return str
  },

  formatPlural(count, singular, plural, args, options) {
    args = { ...args, '@count': count }
    const forms = Drupal.t(singular + PLURAL_DELIMITER + plural, args, options).split(
      PLURAL_DELIMITER,
    )
    const formula = scope.getStore()?.pluralFormula
    let index = 0
    if (formula) {
      index = count in formula ? formula[count] : formula.default
    }
    else if (args['@count'] !== 1) {
      index = 1
    }
    return forms[index]
  },

  theme: (func, ...args) => {
    if (func in Drupal.theme) {
      return Drupal.theme[func](...args)
    }
  },
}

Drupal.theme.placeholder = str => `<em class="placeholder">${Drupal.checkPlain(str)}</em>`

globalThis.Drupal = Drupal

/**
 * Runs fn with translations as what Drupal.t() and Drupal.formatPlural() of
 * everything it calls translate with, also across awaits.
 *
 * @template T
 * @param {{ strings?: Record<string, Record<string, string>>, pluralFormula?: Record<string, number> } | undefined} translations
 * @param {() => T} fn
 * @returns {T} The result of fn.
 */
export const runWithTranslations = (translations, fn) => scope.run(translations, fn)

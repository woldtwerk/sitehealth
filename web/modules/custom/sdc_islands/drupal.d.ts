// Drupal's string API, which island code calls as the global Drupal, in the
// browser (core/misc/drupal.js) and during SSR (ssr/drupal.mjs). Call it with
// literal strings, Drupal.t('Add one'), so locale's parser finds them; see
// "Translations" in README.md.
//
// The members merge into the scaffolded globals.d.ts, which declares the
// whole global the same way; with identical signatures both files can be
// part of one program.
interface DrupalGlobal {
  checkPlain: (str: string) => string
  formatString: (str: string, args: Record<string, unknown>) => string
  t: (
    str: string,
    args?: Record<string, string | number>,
    options?: { context?: string },
  ) => string
  formatPlural: (
    count: number,
    singular: string,
    plural: string,
    args?: Record<string, unknown>,
    options?: { context?: string },
  ) => string
}

declare let Drupal: DrupalGlobal

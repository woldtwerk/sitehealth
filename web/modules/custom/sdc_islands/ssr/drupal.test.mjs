import { expect, test } from 'vite-plus/test'
import { runWithTranslations } from './drupal.mjs'

const { Drupal } = globalThis

test('translates like core\'s drupal.js inside the scope only', async () => {
  // The shape IslandTranslations sends: German, plural=(n != 1).
  const translations = {
    strings: {
      '': {
        'Add one': 'Eins hinzufügen',
        'Hello @name': 'Hallo @name',
        'Clicked once\x03Clicked @count times': 'Einmal geklickt\x03@count-mal geklickt',
      },
      'menu': { Open: 'Öffnen (Menü)' },
    },
    pluralFormula: { 1: 0, default: 1 },
  }

  await runWithTranslations(translations, async () => {
    // Survives an await, like a render that awaits data.
    await Promise.resolve()
    expect(Drupal.t('Add one')).toBe('Eins hinzufügen')
    expect(Drupal.t('Open', {}, { context: 'menu' })).toBe('Öffnen (Menü)')
    // @ escapes, % escapes and wraps, ! passes through.
    expect(Drupal.t('Hello @name', { '@name': '<b>Ann</b>' })).toBe('Hallo &lt;b&gt;Ann&lt;/b&gt;')
    expect(Drupal.t('Hi %name', { '%name': 'A&B' })).toBe(
      'Hi <em class="placeholder">A&amp;B</em>',
    )
    expect(Drupal.t('Hi !name', { '!name': '<i>x</i>' })).toBe('Hi <i>x</i>')
    // The formula picks the form; 0 is plural in German.
    expect(Drupal.formatPlural(1, 'Clicked once', 'Clicked @count times')).toBe('Einmal geklickt')
    expect(Drupal.formatPlural(0, 'Clicked once', 'Clicked @count times')).toBe('0-mal geklickt')
    expect(Drupal.formatPlural(5, 'Clicked once', 'Clicked @count times')).toBe('5-mal geklickt')
    // Untranslated: the source string, still with the formula's form.
    expect(Drupal.formatPlural(2, '1 item', '@count items')).toBe('2 items')
  })

  // Outside a render: source strings and English plural rules.
  expect(Drupal.t('Add one')).toBe('Add one')
  expect(Drupal.formatPlural(1, 'Clicked once', 'Clicked @count times')).toBe('Clicked once')
  expect(Drupal.formatPlural(3, 'Clicked once', 'Clicked @count times')).toBe('Clicked 3 times')
})

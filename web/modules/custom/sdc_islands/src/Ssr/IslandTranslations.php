<?php

declare(strict_types=1);

namespace Drupal\sdc_islands\Ssr;

use Drupal\asset_pipeline\Asset\AssetUrlResolver;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Site\Settings;
use Drupal\locale\PluralFormulaInterface;
use Drupal\locale\StringStorageInterface;
use Drupal\locale\TranslationString;

/**
 * The Drupal.t() translations of one island, for its server render.
 *
 * The browser translates with window.drupalTranslations, the file locale
 * builds from every translated string with a "javascript" location. Island
 * sources get those locations after each build (AssetPipelineHooks::build()
 * parses them with locale's parser). The SSR payload carries the same
 * strings, limited to the sources the island's module runs (the source and
 * its static imports, AssetUrlResolver::sources()), in the shape of
 * window.drupalTranslations, so ssr/drupal.mjs translates exactly like the
 * browser and hydration matches. A string locale did not find stays
 * untranslated on both sides.
 *
 * Without the locale module there is nothing to look up.
 */
final class IslandTranslations {

  /**
   * The lookups of this request, keyed by language and source.
   *
   * @var array<string, array{strings: object, pluralFormula?: object}|null>
   */
  private array $lookups = [];

  public function __construct(
    private readonly LanguageManagerInterface $languageManager,
    private readonly AssetUrlResolver $assetUrlResolver,
    private readonly ?StringStorageInterface $localeStorage = NULL,
    private readonly ?PluralFormulaInterface $pluralFormula = NULL,
  ) {}

  /**
   * The translations of an island's strings in the interface language.
   *
   * @param string $source
   *   The island's source file: absolute, or relative to the Drupal root.
   * @param \Drupal\Core\Render\BubbleableMetadata $cacheability
   *   Receives the language context and the locale and build cache tags.
   *
   * @return array{strings: object, pluralFormula?: object}|null
   *   The payload's "translations"; NULL when the island has no strings.
   */
  public function forSource(string $source, BubbleableMetadata $cacheability): ?array {
    if ($this->localeStorage === NULL) {
      return NULL;
    }
    // "locale" is invalidated whenever a translation changes; the sources of
    // the island change with the build.
    $cacheability->addCacheContexts(['languages:language_interface'])
      ->addCacheTags(['locale'])
      ->addCacheableDependency($this->assetUrlResolver->getCacheableMetadata());
    $langcode = $this->languageManager->getCurrentLanguage()->getId();
    $key = $langcode . ':' . $source;
    if (!\array_key_exists($key, $this->lookups)) {
      $this->lookups[$key] = $this->forSources($this->assetUrlResolver->sources($source), $langcode);
    }
    return $this->lookups[$key];
  }

  /**
   * Looks up the translations of the strings locale found in some sources.
   *
   * Not memoized and without cacheability: forSource() adds both.
   *
   * @param list<string> $sources
   *   Source paths relative to the Drupal root: the location names.
   * @param string $langcode
   *   The language.
   *
   * @return array{strings: object, pluralFormula?: object}|null
   *   The translations, NULL when the sources have no strings or locale is
   *   not installed.
   */
  public function forSources(array $sources, string $langcode): ?array {
    if ($sources === [] || $this->localeStorage === NULL) {
      return NULL;
    }
    // Untranslated strings too: the overrides in settings.php may translate
    // them, as they do in the browser's file (_locale_rebuild_js()).
    $rows = $this->localeStorage->getTranslations([
      'type' => 'javascript',
      'name' => $sources,
      'language' => $langcode,
    ]);
    if ($rows === []) {
      return NULL;
    }
    $custom = Settings::get('locale_custom_strings_' . $langcode, []);
    $strings = [];
    foreach ($rows as $row) {
      if (!$row instanceof TranslationString) {
        continue;
      }
      $context = (string) $row->context;
      $source = (string) $row->source;
      $overrides = \is_array($custom) ? ($custom[$context] ?? NULL) : NULL;
      $translation = \is_array($overrides) ? ($overrides[$source] ?? NULL) : NULL;
      // NULL when the string has no translation in this language.
      $translation ??= $row->translation;
      if (\is_string($translation) && $translation !== '') {
        $strings[$context][$source] = $translation;
      }
    }
    // Objects, so that JSON keeps them maps even for numeric keys.
    $translations = ['strings' => (object) array_map(static fn (array $list): object => (object) $list, $strings)];
    $formula = $this->pluralFormula?->getFormula($langcode);
    if (\is_array($formula) && $formula !== []) {
      $translations['pluralFormula'] = (object) $formula;
    }
    return $translations;
  }

}

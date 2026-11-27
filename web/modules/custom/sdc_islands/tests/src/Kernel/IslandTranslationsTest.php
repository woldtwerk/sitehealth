<?php

declare(strict_types=1);

namespace Drupal\Tests\sdc_islands\Kernel;

use Drupal\Component\Gettext\PoItem;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\sdc_islands\Ssr\IslandTranslations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The SSR payload gets exactly what the browser's translation file has.
 *
 * A string in the payload that the browser does not translate (another
 * island's source, another language, an untranslated string), or one missing
 * from it, makes the server render differ from the hydrated one.
 */
#[CoversClass(IslandTranslations::class)]
#[Group('sdc_islands')]
final class IslandTranslationsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'language',
    'locale',
    'asset_pipeline',
    'importmap_polyfill',
    'sdc_islands',
  ];

  /**
   * Location, language and context decide; overrides from settings count.
   */
  public function testLooksUpTheStringsOfTheSources(): void {
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    $this->installConfig(['language', 'locale']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->container->get('locale.plural.formula')->setPluralFormula('de', 2, [1 => 0, 'default' => 1]);
    $this->setSetting('locale_custom_strings_de', ['' => ['Untranslated' => 'Überschrieben']]);

    $plural = 'Clicked once' . PoItem::DELIMITER . 'Clicked @count times';
    $this->addString('island/counter.tsx', 'Add one', '', ['de' => 'Eins hinzufügen', 'fr' => 'Ajouter un']);
    $this->addString('island/format.ts', $plural, '', ['de' => 'Einmal geklickt' . PoItem::DELIMITER . '@count-mal geklickt']);
    $this->addString('island/format.ts', 'Open', 'menu', ['de' => 'Öffnen']);
    $this->addString('island/counter.tsx', 'Untranslated', '', []);
    $this->addString('island/counter.tsx', 'Still English', '', []);
    // Another island's source.
    $this->addString('other/panel.tsx', 'Close', '', ['de' => 'Schließen']);

    $translations = $this->container->get('sdc_islands.island_translations');
    $this->assertInstanceOf(IslandTranslations::class, $translations);
    $result = $translations->forSources(['island/counter.tsx', 'island/format.ts'], 'de');
    $this->assertEquals([
      'strings' => [
        '' => [
          'Add one' => 'Eins hinzufügen',
          $plural => 'Einmal geklickt' . PoItem::DELIMITER . '@count-mal geklickt',
          'Untranslated' => 'Überschrieben',
        ],
        'menu' => ['Open' => 'Öffnen'],
      ],
      'pluralFormula' => [1 => 0, 'default' => 1],
    ], json_decode((string) json_encode($result), TRUE));

    $this->assertNull($translations->forSources(['island/none.tsx'], 'de'), 'Sources without strings send nothing.');
  }

  /**
   * Adds a source string with a "javascript" location and its translations.
   *
   * @param string $file
   *   The location name.
   * @param string $source
   *   The source string.
   * @param string $context
   *   The context.
   * @param array<string, string> $translations
   *   Translations keyed by langcode.
   */
  private function addString(string $file, string $source, string $context, array $translations): void {
    $storage = $this->container->get('locale.storage');
    $string = $storage->findString(['source' => $source, 'context' => $context])
      ?? $storage->createString(['source' => $source, 'context' => $context])->save();
    $string->addLocation('javascript', $file)->save();
    foreach ($translations as $langcode => $translation) {
      $storage->createTranslation(['lid' => $string->getId(), 'language' => $langcode, 'translation' => $translation])->save();
    }
  }

}

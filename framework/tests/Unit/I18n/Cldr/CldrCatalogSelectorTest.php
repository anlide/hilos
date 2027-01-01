<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\Cldr;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\Cldr\CldrCatalogSelector;
use Hilos\I18n\Cldr\CldrFailureCode;
use Hilos\I18n\Cldr\CldrFailureKind;
use Hilos\I18n\Cldr\CldrPackage;
use Hilos\I18n\Cldr\CldrPackageManifest;
use Hilos\I18n\Cldr\CldrRegistryEndpoint;
use Hilos\I18n\Cldr\CldrReleaseBundle;
use Hilos\I18n\Exception\CldrReleaseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers catalog selection with local CLDR JSON and snapshots of eligible country codes. */
final class CldrCatalogSelectorTest extends TestCase
{
    private const string CLDR_VERSION = '48.2.0';
    private const string SINGLE_MEMBER_DOCUMENT = '{"supplemental":{"territoryContainment":{"UN":{"_contains":["DE"]}}}}';

    /** @return iterable<string, array{list<string>, int, int}> Known-language subsets and their expected pair counts */
    public static function referenceLanguageSubsets(): iterable
    {
        yield 'two languages' => [['en', 'ru'], 394, 2];
        yield 'one language' => [['en'], 197, 0];
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> Invalid selected names in the final language */
    public static function invalidSelectedNames(): iterable
    {
        yield 'country number' => [['DE' => 42], []];
        yield 'country null' => [['DE' => null], []];
        yield 'country empty string' => [['DE' => ''], []];
        yield 'language object' => [[], ['en' => ['name' => 'Английский']]];
        yield 'language null' => [[], ['en' => null]];
        yield 'language empty string' => [[], ['en' => '']];
        yield 'conflicting country case variants' => [['DE' => 'Германия', 'dE' => 'ФРГ'], []];
    }

    public function testSelectsReferenceCountrySet(): void
    {
        $snapshot = self::referenceCountryDocument();
        $document = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        $members = $document['supplemental']['territoryContainment']['UN']['_contains'];
        $expected = [...array_map(strtolower(...), $members), 'ps', 'va', 'hk', 'tw'];

        $codes = (new CldrCatalogSelector())->countryCodes(self::release($snapshot));

        self::assertCount(193, $members);
        self::assertCount(197, $codes);
        self::assertSame($codes, array_unique($codes));
        self::assertNotContains('gg', $codes);
        self::assertNotContains('aq', $codes);
        self::assertEqualsCanonicalizing($expected, $codes);
    }

    public function testNormalizesDeduplicatesAndSortsMembershipAndAdditions(): void
    {
        $release = self::release('{"supplemental":{"territoryContainment":{"UN":{"_contains":["uS","PS","gG","de","us","aQ","DE"]}}}}');

        self::assertSame(['uS', 'PS', 'gG', 'de', 'us', 'aQ', 'DE'], $release->territoryUnMemberCodes());
        self::assertSame(['aq', 'de', 'gg', 'hk', 'ps', 'tw', 'us', 'va'], (new CldrCatalogSelector())->countryCodes($release));
    }

    public function testNormalizesDeduplicatesAndSortsFlagCountryCodesFromSnapshot(): void
    {
        $eligibleCountryCodes = ['gG', 'US', 'de', 'gg', 'us'];

        self::assertSame(['de', 'gg', 'us'], (new CldrCatalogSelector())->flagCountryCodes($eligibleCountryCodes));
    }

    public function testReturnsNoFlagCountryCodesForEmptySnapshot(): void
    {
        self::assertSame([], (new CldrCatalogSelector())->flagCountryCodes([]));
    }

    public function testAcceptsSingleMemberInJsonArray(): void
    {
        $release = self::release(self::SINGLE_MEMBER_DOCUMENT);

        self::assertSame(['de', 'hk', 'ps', 'tw', 'va'], (new CldrCatalogSelector())->countryCodes($release));
    }

    /** @param string $document Malformed containment document */
    #[DataProvider('invalidMembershipDocuments')]
    public function testReportsInvalidUnMembershipAsCoreCorruption(string $document): void
    {
        try {
            (new CldrCatalogSelector())->countryCodes(self::release($document));
        } catch (CldrReleaseException $e) {
            self::assertSame(CldrFailureKind::Corrupt, $e->kind);
            self::assertSame(CldrFailureCode::InvalidJson, $e->failureCode);
            self::assertSame(CldrPackage::Core, $e->package);

            return;
        }

        self::fail('Expected corrupt CLDR release for invalid UN membership');
    }

    /** @return iterable<string, array{string}> Invalid JSON documents and invalid UN membership shapes */
    public static function invalidMembershipDocuments(): iterable
    {
        yield 'invalid JSON' => ['{'];
        yield 'root array' => ['[]'];
        yield 'missing supplemental' => ['{}'];
        yield 'supplemental array' => ['{"supplemental":[]}'];
        yield 'missing territory containment' => ['{"supplemental":{}}'];
        yield 'territory containment array' => ['{"supplemental":{"territoryContainment":[]}}'];
        yield 'missing UN' => ['{"supplemental":{"territoryContainment":{}}}'];
        yield 'UN array' => ['{"supplemental":{"territoryContainment":{"UN":[]}}}'];
        yield 'missing contains' => ['{"supplemental":{"territoryContainment":{"UN":{}}}}'];

        foreach ([
            'numeric object key' => '{"0":"DE"}',
            'scalar contains' => '"DE"',
            'empty list' => '[]',
            'non-string element' => '["DE",12]',
            'one-letter element' => '["D"]',
            'three-letter element' => '["DEU"]',
            'non-ASCII element' => '["DÉ"]',
            'digit in element' => '["D1"]',
            'line ending in element' => '["DE\n"]',
        ] as $name => $contains) {
            yield $name => ['{"supplemental":{"territoryContainment":{"UN":{"_contains":' . $contains . '}}}}'];
        }
    }

    public function testSelectsReferenceNameCoverage(): void
    {
        $languageCodes = array_column(iterator_to_array(BuiltInI18nCatalog::languages()), 'code');
        self::assertCount(50, $languageCodes);

        self::assertReferenceNames($languageCodes, 9850, 2450);
    }

    /**
     * @param list<string> $languageCodes Languages fetched into the release
     * @param int $countryPairCount Expected number of country names
     * @param int $languagePairCount Expected number of directed translations
     */
    #[DataProvider('referenceLanguageSubsets')]
    public function testSelectsNamesForOnlyTheFetchedLanguages(array $languageCodes, int $countryPairCount, int $languagePairCount): void
    {
        self::assertReferenceNames($languageCodes, $countryPairCount, $languagePairCount);
    }

    public function testCountsMissingBaseNamesAndSelectsRestoredPairsInSameVersion(): void
    {
        $territories = [
            'en' => ['DE' => 'Germany'],
            'de' => [],
            'ru' => ['DE-alt-short' => 'ФРГ', 'HK' => 'Гонконг', 'PS' => 'Палестина', 'TW' => 'Тайвань', 'VA' => 'Ватикан'],
        ];
        $languages = ['en' => [], 'de' => [], 'ru' => ['en-alt-short' => 'Англ.', 'DE' => 'Немецкий']];
        $selector = new CldrCatalogSelector();
        $original = self::release(self::SINGLE_MEMBER_DOCUMENT, $territories, $languages);
        $codes = $selector->countryCodes($original);
        $names = $selector->namesForLanguage($original, $codes, 'ru');

        self::assertSame(['hk' => 'Гонконг', 'ps' => 'Палестина', 'tw' => 'Тайвань', 'va' => 'Ватикан'], $names->countryNames);
        self::assertFalse(array_key_exists('de', $names->countryNames));
        self::assertFalse(array_key_exists('en', $names->languageNames));
        self::assertFalse(array_key_exists('de', $names->languageNames));
        self::assertSame(1, $names->missingCountryNameCount);
        self::assertSame(2, $names->missingLanguageNameCount);

        $territories['ru']['DE'] = 'Германия';
        $languages['ru']['en'] = 'Английский';
        $restored = self::release(self::SINGLE_MEMBER_DOCUMENT, $territories, $languages);
        self::assertSame($original->version, $restored->version);
        $names = $selector->namesForLanguage($restored, $selector->countryCodes($restored), 'ru');

        self::assertSame('Германия', $names->countryNames['de']);
        self::assertSame(['en' => 'Английский'], $names->languageNames);
        self::assertSame(0, $names->missingCountryNameCount);
        self::assertSame(1, $names->missingLanguageNameCount);
    }

    public function testNormalizesTerritoryKeysAndAcceptsMatchingCaseVariants(): void
    {
        $release = self::release(
            '{"supplemental":{"territoryContainment":{"UN":{"_contains":["uS","de","US","DE"]}}}}',
            ['en' => ['uS' => 'United States', 'de' => 'Germany', 'DE' => 'Germany', 150 => 'Europe']],
            ['en' => ['en' => 'English']],
        );
        $selector = new CldrCatalogSelector();
        $names = $selector->namesForLanguage($release, $selector->countryCodes($release), 'en');

        self::assertSame(['de' => 'Germany', 'us' => 'United States'], $names->countryNames);
        self::assertSame(4, $names->missingCountryNameCount);
        self::assertSame([], $names->languageNames);
        self::assertSame(0, $names->missingLanguageNameCount);
    }

    /**
     * @param array<string, mixed> $territories Territory dictionary of the final writing language
     * @param array<string, mixed> $languages Language dictionary of the final writing language
     */
    #[DataProvider('invalidSelectedNames')]
    public function testReportsInvalidSelectedNamesInALaterLanguageAsLocaleNamesCorruption(array $territories, array $languages): void
    {
        $release = self::release(
            self::SINGLE_MEMBER_DOCUMENT,
            ['en' => ['DE' => 'Germany'], 'ru' => $territories],
            ['en' => ['ru' => 'Russian'], 'ru' => $languages],
        );
        $selector = new CldrCatalogSelector();
        $codes = $selector->countryCodes($release);
        $earlierNames = $selector->namesForLanguage($release, $codes, 'en');
        self::assertSame(['de' => 'Germany'], $earlierNames->countryNames);
        self::assertSame(['ru' => 'Russian'], $earlierNames->languageNames);

        try {
            $selector->namesForLanguage($release, $codes, 'ru');
        } catch (CldrReleaseException $e) {
            self::assertSame(CldrFailureKind::Corrupt, $e->kind);
            self::assertSame(CldrFailureCode::InvalidJson, $e->failureCode);
            self::assertSame(CldrPackage::LocaleNames, $e->package);

            return;
        }

        self::fail('Expected corrupt CLDR release for an invalid selected name');
    }

    public function testRejectsWritingLanguageOutsideTheBundle(): void
    {
        $release = self::release(self::SINGLE_MEMBER_DOCUMENT, ['en' => []], ['en' => []]);
        $selector = new CldrCatalogSelector();
        $codes = $selector->countryCodes($release);

        $this->expectException(InvalidArgumentException::class);

        $selector->namesForLanguage($release, $codes, 'EN');
    }

    /**
     * @param list<string> $languageCodes Languages fetched into the release
     * @param int $countryPairCount Expected number of country names across all writing languages
     * @param int $languagePairCount Expected number of directed translations across all writing languages
     */
    private static function assertReferenceNames(array $languageCodes, int $countryPairCount, int $languagePairCount): void
    {
        $snapshot = self::referenceCountryDocument();
        $containment = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        $expectedCountryCodes = [...$containment['supplemental']['territoryContainment']['UN']['_contains'], 'PS', 'VA', 'HK', 'TW'];
        $allLanguageCodes = array_column(iterator_to_array(BuiltInI18nCatalog::languages()), 'code');

        $territories = [];
        $languages = [];
        $expectedCountryNames = [];
        $expectedLanguageNames = [];
        foreach ($languageCodes as $writingLanguage) {
            $baseNames = [];
            foreach ($expectedCountryCodes as $code) {
                $baseNames[$code] = "Country {$code} in {$writingLanguage}";
            }
            $expectedCountryNames[$writingLanguage] = array_change_key_case($baseNames, CASE_LOWER);
            $territories[$writingLanguage] = $baseNames + ['GG' => 'Guernsey', 'AQ' => 'Antarctica', 'KR-alt-short' => 'Korea'];

            $translations = [];
            foreach ($allLanguageCodes as $code) {
                $translations[$code] = "Language {$code} in {$writingLanguage}";
            }
            $languages[$writingLanguage] = $translations + ['en-alt-short' => 'Eng.', 'en-GB' => 'British English'];
            $expectedLanguageNames[$writingLanguage] = [];
            foreach (array_diff($languageCodes, [$writingLanguage]) as $namedLanguage) {
                $expectedLanguageNames[$writingLanguage][$namedLanguage] = "Language {$namedLanguage} in {$writingLanguage}";
            }
        }

        $selector = new CldrCatalogSelector();
        $release = self::release($snapshot, $territories, $languages);
        $codes = $selector->countryCodes($release);
        $countryNames = 0;
        $languageNames = 0;
        foreach ($languageCodes as $writingLanguage) {
            $names = $selector->namesForLanguage($release, $codes, $writingLanguage);

            self::assertSame($writingLanguage, $names->writingLanguageCode);
            self::assertEquals($expectedCountryNames[$writingLanguage], $names->countryNames);
            self::assertEquals($expectedLanguageNames[$writingLanguage], $names->languageNames);
            self::assertSame(0, $names->missingCountryNameCount);
            self::assertSame(0, $names->missingLanguageNameCount);
            $countryNames += count($names->countryNames);
            $languageNames += count($names->languageNames);
        }

        self::assertSame($countryPairCount, $countryNames);
        self::assertSame($languagePairCount, $languageNames);
    }

    /** @return string Raw UN snapshot from the reference release */
    private static function referenceCountryDocument(): string
    {
        $snapshot = file_get_contents(__DIR__ . '/Fixtures/cldr-core-48.2.0/territoryContainment-un.json');
        self::assertIsString($snapshot);

        return $snapshot;
    }

    /**
     * @param string $document Raw containment JSON under test
     * @param array<string, array<array-key, mixed>> $territories Territory dictionaries by writing language
     * @param array<string, array<string, mixed>> $languages Language dictionaries by writing language
     * @return CldrReleaseBundle Local bundle with the supplied containment and name documents
     */
    private static function release(string $document, array $territories = [], array $languages = []): CldrReleaseBundle
    {
        return new CldrReleaseBundle(
            version: self::CLDR_VERSION,
            source: CldrRegistryEndpoint::npm()->source(),
            license: CldrPackageManifest::REQUIRED_LICENSE,
            licenseNotices: array_fill_keys(array_column(CldrPackage::ordered(), 'value'), 'Synthetic test notice'),
            territoryContainmentJson: $document,
            currencyDataJson: '{}',
            englishCurrenciesJson: '{}',
            territoriesJsonByLanguage: self::nameDocuments('territories', $territories),
            languagesJsonByLanguage: self::nameDocuments('languages', $languages),
        );
    }

    /**
     * @param string $dictionaryKey CLDR localeDisplayNames dictionary key
     * @param array<string, array<array-key, mixed>> $dictionaries Name dictionaries by writing language
     * @return array<string, string> JSON documents by writing language
     */
    private static function nameDocuments(string $dictionaryKey, array $dictionaries): array
    {
        $documents = [];
        foreach ($dictionaries as $writingLanguage => $dictionary) {
            $documents[$writingLanguage] = json_encode([
                'main' => [$writingLanguage => ['localeDisplayNames' => [$dictionaryKey => (object) $dictionary]]],
            ], JSON_THROW_ON_ERROR);
        }

        return $documents;
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\Catalog;

use Hilos\Database\Entity\Item\CountryName;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\Catalog\CountryDefinition;
use Hilos\I18n\Catalog\CountryNameDefinition;
use Hilos\I18n\Catalog\DefaultLocaleDefinition;
use Hilos\I18n\Catalog\LanguageDefinition;
use Hilos\I18n\Catalog\LocaleDefinition;
use Hilos\I18n\LocaleTemplates;
use Hilos\I18n\MeasurementSystem;
use Hilos\I18n\Weekday;
use PHPUnit\Framework\TestCase;

/** Pins the content and typed read boundary of the framework's built-in catalog. */
final class BuiltInI18nCatalogTest extends TestCase
{
    public function testTheShippedCatalogHasItsPinnedContentDigest(): void
    {
        self::assertSame(
            'da06e2a9da07b32ef9186f5df530cb714cc9f79482158178f699c38492ee8d75',
            BuiltInI18nCatalog::fingerprint(),
        );
    }

    public function testLanguagesAndCountries(): void
    {
        $languages = iterator_to_array(BuiltInI18nCatalog::languages());
        $countries = iterator_to_array(BuiltInI18nCatalog::countries());

        self::assertCount(50, $languages);
        self::assertCount(51, $countries);
        self::assertEquals(new LanguageDefinition('en', 'English', false), BuiltInI18nCatalog::language('en'));
        self::assertEquals(new LanguageDefinition('ar', 'العربية', true), BuiltInI18nCatalog::language('ar'));
        self::assertEquals(new CountryDefinition('us', '$', 'USD'), BuiltInI18nCatalog::country('us'));
        self::assertEquals(new CountryDefinition('de', '€', 'EUR'), BuiltInI18nCatalog::country('de'));
        self::assertNull(BuiltInI18nCatalog::language('EN'));
        self::assertNull(BuiltInI18nCatalog::country('US'));
        self::assertNull(BuiltInI18nCatalog::language('missing'));
        self::assertNull(BuiltInI18nCatalog::country('missing'));

        foreach ($languages as $language) {
            self::assertInstanceOf(LanguageDefinition::class, $language);
            self::assertEquals($language, BuiltInI18nCatalog::language($language->code));
            self::assertSame(1, preg_match('/^[a-z]{2,3}$/D', $language->code));
            self::assertNotSame('', $language->nativeName);
        }
        foreach ($countries as $country) {
            self::assertInstanceOf(CountryDefinition::class, $country);
            self::assertEquals($country, BuiltInI18nCatalog::country($country->code));
            self::assertSame(1, preg_match('/^[a-z]{2}$/D', $country->code));
            self::assertNotSame('', $country->currencySymbol);
            self::assertSame(1, preg_match('/^[A-Z]{3}$/D', $country->currencyCode));
        }
    }

    public function testLocalesCarryCanonicalCodesFormatsAndFirstWeekday(): void
    {
        $locales = iterator_to_array(BuiltInI18nCatalog::locales());
        self::assertCount(128, $locales);
        self::assertEquals(
            new LocaleDefinition(
                'en-US', 'en', 'us', 'MM/DD/YYYY', 'hh:mm:ss a', '1,000.00',
                '+X (XXX) XXX-XXXX', 'House, Street, State, Index', 'imperial', 'und', 0,
            ),
            BuiltInI18nCatalog::locale('en-US'),
        );
        self::assertNull(BuiltInI18nCatalog::locale('en_US'));
        self::assertNull(BuiltInI18nCatalog::locale('EN-US'));
        self::assertNull(BuiltInI18nCatalog::locale('missing'));

        $countryless = 0;
        foreach ($locales as $locale) {
            self::assertInstanceOf(LocaleDefinition::class, $locale);
            self::assertEquals($locale, BuiltInI18nCatalog::locale($locale->code));
            self::assertSame(
                $locale->languageCode . ($locale->countryCode === null ? '' : '-' . strtoupper($locale->countryCode)),
                $locale->code,
            );
            self::assertNotNull(BuiltInI18nCatalog::language($locale->languageCode));
            self::assertContains($locale->measurementSystem, ['metric', 'imperial']);
            foreach ([
                $locale->dateFormat, $locale->timeFormat, $locale->numberFormat,
                $locale->phoneFormat, $locale->addressFormat,
                $locale->measurementSystem, $locale->collation,
            ] as $format) {
                self::assertNotSame('', $format);
            }
            self::assertSame('und', $locale->collation);
            self::assertNotNull(Weekday::tryFrom($locale->firstWeekday), $locale->code);
            if ($locale->countryCode === null) {
                self::assertSame(Weekday::MONDAY->value, $locale->firstWeekday, $locale->code);
            }
            $countryless += (int)($locale->countryCode === null);
        }
        self::assertSame(8, $countryless);
    }

    public function testFirstWeekdaysAreTheCountriesOfCldr(): void
    {
        foreach ([
            'en-US' => Weekday::SUNDAY,
            'en-GB' => Weekday::MONDAY,
            'ar-EG' => Weekday::SATURDAY,
            'he-IL' => Weekday::SUNDAY,
            'en' => Weekday::MONDAY,
            'zh' => Weekday::MONDAY,
            'es' => Weekday::MONDAY,
            'hi' => Weekday::MONDAY,
            'ar' => Weekday::MONDAY,
            'ru' => Weekday::MONDAY,
            'pt' => Weekday::MONDAY,
            'fr' => Weekday::MONDAY,
        ] as $code => $weekday) {
            self::assertSame($weekday->value, BuiltInI18nCatalog::locale($code)?->firstWeekday, $code);
        }
    }

    public function testFormatsAreTheLocalesOfCldr(): void
    {
        foreach ([
            'en-GB' => ['DD/MM/YYYY', 'HH:mm:ss', '1,000.00'],
            'ru-RU' => ['DD.MM.YYYY', 'HH:mm:ss', '1 000,00'],
            'sv-SE' => ['YYYY-MM-DD', 'HH:mm:ss', '1 000,00'],
            'pt-BR' => ['DD/MM/YYYY', 'HH:mm:ss', '1.000,00'],
            'fr-CA' => ['YYYY-MM-DD', 'HH:mm:ss', '1 000,00'],
            'es-MX' => ['DD/MM/YYYY', 'hh:mm:ss a', '1,000.00'],
            'de-CH' => ['DD.MM.YYYY', 'HH:mm:ss', '1 000.00'],
            'zh-TW' => ['YYYY/MM/DD', 'hh:mm:ss a', '1,000.00'],
            'hi-NP' => ['DD/MM/YYYY', 'hh:mm:ss a', '1,000.00'],
            'en-US' => ['MM/DD/YYYY', 'hh:mm:ss a', '1,000.00'],
            'en' => ['DD.MM.YYYY', 'HH:mm:ss', '1,000.00'],
        ] as $code => [$dateFormat, $timeFormat, $numberFormat]) {
            $locale = BuiltInI18nCatalog::locale($code);
            self::assertSame($dateFormat, $locale?->dateFormat, $code);
            self::assertSame($timeFormat, $locale?->timeFormat, $code);
            self::assertSame($numberFormat, $locale?->numberFormat, $code);
        }
    }

    public function testDefaultLocalesPreserveSourceHintsEvenWhenRowsAreAbsent(): void
    {
        $defaults = iterator_to_array(BuiltInI18nCatalog::defaultLocales());
        self::assertCount(87, $defaults);
        self::assertSame('ms-MY', BuiltInI18nCatalog::defaultLocale('my'));
        self::assertNull(BuiltInI18nCatalog::locale('ms-MY'));
        self::assertNull(BuiltInI18nCatalog::defaultLocale('MY'));
        self::assertNull(BuiltInI18nCatalog::defaultLocale('missing'));

        $knownCountries = 0;
        $missingLocales = 0;
        foreach ($defaults as $default) {
            self::assertInstanceOf(DefaultLocaleDefinition::class, $default);
            self::assertSame($default->localeCode, BuiltInI18nCatalog::defaultLocale($default->countryCode));
            self::assertSame(1, preg_match('/^[a-z]{2,3}(?:-[A-Z]{2})?$/D', $default->localeCode));
            $knownCountries += (int)(BuiltInI18nCatalog::country($default->countryCode) !== null);
            $missingLocales += (int)(BuiltInI18nCatalog::locale($default->localeCode) === null);
        }
        self::assertSame(49, $knownCountries);
        self::assertSame(38, count($defaults) - $knownCountries);
        self::assertSame(21, $missingLocales);
    }

    public function testCountryNamesCoverEveryCountryLanguagePair(): void
    {
        $names = iterator_to_array(BuiltInI18nCatalog::countryNames());
        self::assertCount(2550, $names);
        self::assertEquals(new CountryNameDefinition('us', 'en', 'United States'), $names[0]);
        self::assertSame('United States', BuiltInI18nCatalog::countryName('us', 'en'));
        self::assertNull(BuiltInI18nCatalog::countryName('US', 'en'));
        self::assertNull(BuiltInI18nCatalog::countryName('us', 'EN'));
        self::assertNull(BuiltInI18nCatalog::countryName('missing', 'en'));

        foreach (BuiltInI18nCatalog::countries() as $country) {
            foreach (BuiltInI18nCatalog::languages() as $language) {
                self::assertNotSame('', BuiltInI18nCatalog::countryName($country->code, $language->code));
            }
        }
        foreach ($names as $name) {
            self::assertInstanceOf(CountryNameDefinition::class, $name);
            self::assertSame($name->name, BuiltInI18nCatalog::countryName($name->countryCode, $name->languageCode));
        }
    }

    /**
     * The reflow writes catalog values through the same doors a person does, and a value the
     * door refuses would roll the whole reflow back on every start (HIL-1472). The limits are
     * the doors' own: CountryActions::update(), LanguageActions::update(), LocaleActions::update()
     * and CountryNameActions::refreshFromCatalog().
     */
    public function testEveryValueTheReflowWritesPassesItsWriteDoor(): void
    {
        foreach (BuiltInI18nCatalog::countries() as $country) {
            self::assertNotSame('', trim($country->currencySymbol), $country->code);
            self::assertLessThanOrEqual(8, mb_strlen($country->currencySymbol), $country->code);
            self::assertSame(1, preg_match('/^[A-Z]{3}$/', $country->currencyCode), $country->code);
        }
        foreach (BuiltInI18nCatalog::languages() as $language) {
            self::assertNotSame('', trim($language->nativeName), $language->code);
            self::assertLessThanOrEqual(64, mb_strlen($language->nativeName), $language->code);
        }
        foreach (BuiltInI18nCatalog::locales() as $locale) {
            foreach ([
                [$locale->dateFormat, LocaleTemplates::DATE],
                [$locale->timeFormat, LocaleTemplates::TIME],
                [$locale->numberFormat, LocaleTemplates::NUMBER],
                [$locale->phoneFormat, LocaleTemplates::PHONE],
                [$locale->addressFormat, LocaleTemplates::ADDRESS],
                [$locale->collation, LocaleTemplates::COLLATION],
            ] as [$format, $templates]) {
                self::assertContains($format, $templates, $locale->code);
            }
            self::assertNotNull(MeasurementSystem::tryFrom($locale->measurementSystem), $locale->code);
        }
        foreach (BuiltInI18nCatalog::countryNames() as $name) {
            self::assertLessThanOrEqual(
                CountryName::NAME_MAX_CHARS,
                mb_strlen($name->name),
                $name->countryCode . '/' . $name->languageCode,
            );
        }
    }
}

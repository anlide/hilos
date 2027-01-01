<?php

declare(strict_types=1);

namespace Hilos\I18n;

use Hilos\I18n\DTO\AvailableLanguageRow;
use Hilos\I18n\DTO\AvailableLanguagesSignalData;
use Hilos\I18n\DTO\AvailableLocaleRow;

/** Languages and locales on offer, common to every reader; a reader adds the country names and their order. */
final readonly class AvailableLanguagesComposition
{
    /**
     * @param list<AvailableLanguageRow> $languages Available languages in code order, countries not named yet
     * @param array<int, string> $countryCodes Codes of the countries in their locales, by country primary id
     */
    public function __construct(
        private array $languages,
        private array $countryCodes,
    ) {
    }

    /**
     * Two readers with equal labels see the same list.
     *
     * @param array<int, string> $names Nonempty names selected for the reader, by country primary id
     * @return array<string, string> Text shown for each country of the list, by country code
     */
    public function countryLabels(array $names): array
    {
        $labels = [];
        foreach ($this->countryCodes as $countryId => $code) {
            $labels[$code] = $names[$countryId] ?? strtoupper($code);
        }

        return $labels;
    }

    /**
     * @param array<string, string> $countryLabels Labels of this composition for one reader
     * @return AvailableLanguagesSignalData Full list, each language's countryless locale first, the rest by label
     */
    public function labeled(array $countryLabels): AvailableLanguagesSignalData
    {
        return new AvailableLanguagesSignalData(array_map(
            static function (AvailableLanguageRow $language) use ($countryLabels): AvailableLanguageRow {
                $locales = array_map(static fn (AvailableLocaleRow $locale): AvailableLocaleRow => new AvailableLocaleRow(
                    $locale->id,
                    $locale->code,
                    $locale->countryCode,
                    $locale->countryCode === null ? null : $countryLabels[$locale->countryCode],
                ), $language->locales);
                usort($locales, static function (AvailableLocaleRow $first, AvailableLocaleRow $second): int {
                    if ($first->countryName === null || $second->countryName === null) {
                        return ($first->countryName !== null) <=> ($second->countryName !== null) ?: strcmp($first->code, $second->code);
                    }

                    return strcasecmp($first->countryName, $second->countryName) ?: strcmp($first->code, $second->code);
                });

                return new AvailableLanguageRow($language->id, $language->code, $language->nativeName, $locales);
            },
            $this->languages,
        ));
    }
}

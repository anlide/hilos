<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\I18n\Exception\CldrReleaseException;

/** Selects catalog data from CLDR releases and snapshots of eligible country codes. */
final class CldrCatalogSelector
{
    private const array ADDITIONAL_COUNTRY_CODES = ['ps', 'va', 'hk', 'tw'];

    /**
     * Selects UN member countries and the four catalog additions.
     *
     * @param CldrReleaseBundle $release Release supplying the UN membership list
     * @return list<string> Unique lowercase country codes sorted by code
     * @throws CldrReleaseException When the release contains invalid UN membership data
     */
    public function countryCodes(CldrReleaseBundle $release): array
    {
        return self::normalizeCountryCodes(array_merge($release->territoryUnMemberCodes(), self::ADDITIONAL_COUNTRY_CODES));
    }

    /**
     * Selects flag codes from a snapshot of existing eligible countries.
     *
     * @param list<string> $existingEligibleCountryCodes Two-letter codes of countries the caller has deemed eligible
     * @return list<string> Unique lowercase country codes sorted by code
     */
    public function flagCountryCodes(array $existingEligibleCountryCodes): array
    {
        return self::normalizeCountryCodes($existingEligibleCountryCodes);
    }

    /**
     * Selects base names written in one language, with a separate missing count for each kind of name.
     *
     * @param CldrReleaseBundle $release Release supplying the names and eligible languages
     * @param list<string> $countryCodes Lowercase country codes selected from this release by countryCodes()
     * @param string $writingLanguageCode Exact language code from the release
     * @return CldrCatalogLanguageNames Selected countries and other bundle languages named in the writing language
     * @throws InvalidArgumentException When the writing language was not fetched in the release
     * @throws LogicException When a stored JSON document cannot be decoded as an object
     * @throws CldrReleaseException When a selected base name is invalid or country names disagree across key casings
     */
    public function namesForLanguage(
        CldrReleaseBundle $release,
        array $countryCodes,
        string $writingLanguageCode,
    ): CldrCatalogLanguageNames {
        $countryNames = self::selectCountryNames(
            $release->territoriesJson($writingLanguageCode)['main'][$writingLanguageCode]['localeDisplayNames']['territories'],
            $countryCodes,
            $writingLanguageCode,
        );

        $namedLanguages = array_fill_keys($release->languageCodes(), true);
        unset($namedLanguages[$writingLanguageCode]);
        $languages = $release->languagesJson($writingLanguageCode)['main'][$writingLanguageCode]['localeDisplayNames']['languages'];
        $languageNames = [];
        foreach (array_intersect_key($languages, $namedLanguages) as $code => $name) {
            $languageNames[$code] = self::requireName($name, "languages/{$code}", $writingLanguageCode);
        }

        return new CldrCatalogLanguageNames(
            writingLanguageCode: $writingLanguageCode,
            countryNames: $countryNames,
            languageNames: $languageNames,
            missingCountryNameCount: count($countryCodes) - count($countryNames),
            missingLanguageNameCount: count($namedLanguages) - count($languageNames),
        );
    }

    /**
     * @param list<string> $codes Two-letter country codes
     * @return list<string> Unique lowercase country codes sorted by code
     */
    private static function normalizeCountryCodes(array $codes): array
    {
        $normalizedCodes = array_unique(array_map(strtolower(...), $codes));
        sort($normalizedCodes, SORT_STRING);

        return $normalizedCodes;
    }

    /**
     * @param array<array-key, mixed> $territories Decoded CLDR territory names, including numeric region keys
     * @param list<string> $countryCodes Lowercase country codes selected from the same release
     * @param string $writingLanguageCode Language of the territory names
     * @return array<string, string> Selected names by lowercase country code
     * @throws CldrReleaseException When a selected country name is invalid or conflicts across key casings
     */
    private static function selectCountryNames(array $territories, array $countryCodes, string $writingLanguageCode): array
    {
        $selectedCountries = array_fill_keys($countryCodes, true);
        $names = [];
        foreach ($territories as $key => $value) {
            $code = strtolower((string) $key);
            if (!isset($selectedCountries[$code])) {
                continue;
            }

            $name = self::requireName($value, "territories/{$code}", $writingLanguageCode);
            if (isset($names[$code]) && $names[$code] !== $name) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::InvalidJson,
                    CldrPackage::LocaleNames,
                    "Conflicting base territory names for '{$code}' in '{$writingLanguageCode}'",
                );
            }

            $names[$code] = $name;
        }
        ksort($names, SORT_STRING);

        return $names;
    }

    /**
     * @param mixed $value Selected base name from a CLDR dictionary
     * @param string $namePath Dictionary and code of the selected name
     * @param string $writingLanguageCode Language of the dictionary
     * @return string Non-empty name from the dictionary
     * @throws CldrReleaseException When the selected value is not a non-empty string
     */
    private static function requireName(mixed $value, string $namePath, string $writingLanguageCode): string
    {
        if (!is_string($value) || $value === '') {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidJson,
                CldrPackage::LocaleNames,
                "Base name at '{$namePath}' in '{$writingLanguageCode}' must be a non-empty string",
            );
        }

        return $value;
    }
}

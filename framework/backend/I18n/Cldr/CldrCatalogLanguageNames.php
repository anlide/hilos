<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

/** Base country names and directed language translations in one CLDR language. */
final readonly class CldrCatalogLanguageNames
{
    /**
     * @param string $writingLanguageCode Language in which the names are written
     * @param array<string, string> $countryNames Names keyed by lowercase country code
     * @param array<string, string> $languageNames Translations keyed by the code of the named language
     * @param int $missingCountryNameCount Selected countries without a base name
     * @param int $missingLanguageNameCount Other bundle languages without a base translation
     */
    public function __construct(
        public string $writingLanguageCode,
        public array $countryNames,
        public array $languageNames,
        public int $missingCountryNameCount,
        public int $missingLanguageNameCount,
    ) {
    }
}

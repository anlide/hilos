<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use JsonException;

/**
 * Validated Unicode CLDR JSON release returned by a completed fetch attempt.
 *
 * Retains only the verified raw JSON strings of the requested documents and decodes one document
 * per call without caching expanded arrays.
 *
 * SCAFFOLD: no production consumer yet — HIL-2949, HIL-2950, and HIL-2962 will consume this
 * bundle once country/currency extraction and catalog update wiring land.
 */
final readonly class CldrReleaseBundle
{
    /**
     * @param string $version Agreed CLDR release version across all three packages
     * @param string $source Canonical registry source URL (origin plus base path)
     * @param string $license Verified SPDX license identifier ('Unicode-3.0')
     * @param array<string, string> $licenseNotices Full package/LICENSE texts keyed by CldrPackage::value
     * @param string $territoryContainmentJson Verified raw JSON of supplemental/territoryContainment.json
     * @param string $currencyDataJson Verified raw JSON of supplemental/currencyData.json
     * @param string $englishCurrenciesJson Verified raw JSON of main/en/currencies.json
     * @param array<string, string> $territoriesJsonByLanguage Verified raw JSON of main/<lang>/territories.json by language code
     * @param array<string, string> $languagesJsonByLanguage Verified raw JSON of main/<lang>/languages.json by language code
     * @throws InvalidArgumentException When metadata, license notices, or language document maps are inconsistent
     */
    public function __construct(
        public string $version,
        public string $source,
        public string $license,
        public array $licenseNotices,
        private string $territoryContainmentJson,
        private string $currencyDataJson,
        private string $englishCurrenciesJson,
        private array $territoriesJsonByLanguage,
        private array $languagesJsonByLanguage,
    ) {
        if ($version === '') {
            throw new InvalidArgumentException('CLDR release bundle version must not be empty');
        }
        if ($source === '') {
            throw new InvalidArgumentException('CLDR release bundle source must not be empty');
        }
        if ($license !== CldrPackageManifest::REQUIRED_LICENSE) {
            throw new InvalidArgumentException(
                "CLDR release bundle license must be '" . CldrPackageManifest::REQUIRED_LICENSE . "'",
            );
        }

        $expectedPackages = [];
        foreach (CldrPackage::ordered() as $package) {
            $expectedPackages[$package->value] = true;
            if (
                !array_key_exists($package->value, $licenseNotices)
                || !is_string($licenseNotices[$package->value])
                || $licenseNotices[$package->value] === ''
            ) {
                throw new InvalidArgumentException(
                    "CLDR release bundle is missing non-empty license notice for '{$package->value}'",
                );
            }
        }
        if (count($licenseNotices) !== count($expectedPackages)) {
            throw new InvalidArgumentException('CLDR release bundle licenseNotices must contain exactly the three CLDR packages');
        }

        self::validateLanguageDocumentMaps($territoriesJsonByLanguage, $languagesJsonByLanguage);
    }

    /**
     * Decodes and returns supplemental/territoryContainment.json without caching.
     *
     * @return array<string, mixed> Decoded territoryContainment JSON object
     * @throws LogicException When the stored JSON document cannot be decoded as an object
     */
    public function territoryContainment(): array
    {
        return self::decodeObject($this->territoryContainmentJson, 'supplemental/territoryContainment.json');
    }

    /**
     * Decodes and returns supplemental/currencyData.json without caching.
     *
     * @return array<string, mixed> Decoded currencyData JSON object
     * @throws LogicException When the stored JSON document cannot be decoded as an object
     */
    public function currencyData(): array
    {
        return self::decodeObject($this->currencyDataJson, 'supplemental/currencyData.json');
    }

    /**
     * Decodes and returns main/en/currencies.json without caching.
     *
     * @return array<string, mixed> Decoded English currencies JSON object
     * @throws LogicException When the stored JSON document cannot be decoded as an object
     */
    public function englishCurrencies(): array
    {
        return self::decodeObject($this->englishCurrenciesJson, 'main/en/currencies.json');
    }

    /**
     * Decodes and returns main/<languageCode>/territories.json without caching or fallback.
     *
     * @param string $languageCode Requested language code present in this bundle
     * @return array<string, mixed> Decoded territories JSON object for the requested language
     * @throws InvalidArgumentException When the language code was not fetched in this bundle
     * @throws LogicException When the stored JSON document cannot be decoded as an object
     */
    public function territoriesJson(string $languageCode): array
    {
        if (!array_key_exists($languageCode, $this->territoriesJsonByLanguage)) {
            throw new InvalidArgumentException(
                "CLDR release bundle does not include territories for language '{$languageCode}'",
            );
        }

        return self::decodeObject(
            $this->territoriesJsonByLanguage[$languageCode],
            "main/{$languageCode}/territories.json",
        );
    }

    /**
     * Decodes and returns main/<languageCode>/languages.json without caching or fallback.
     *
     * @param string $languageCode Requested language code present in this bundle
     * @return array<string, mixed> Decoded languages JSON object for the requested language
     * @throws InvalidArgumentException When the language code was not fetched in this bundle
     * @throws LogicException When the stored JSON document cannot be decoded as an object
     */
    public function languagesJson(string $languageCode): array
    {
        if (!array_key_exists($languageCode, $this->languagesJsonByLanguage)) {
            throw new InvalidArgumentException(
                "CLDR release bundle does not include languages for language '{$languageCode}'",
            );
        }

        return self::decodeObject(
            $this->languagesJsonByLanguage[$languageCode],
            "main/{$languageCode}/languages.json",
        );
    }

    /**
     * Returns the ordered list of language codes fetched into this bundle.
     *
     * @return list<string> Requested language codes
     */
    public function languageCodes(): array
    {
        return array_keys($this->territoriesJsonByLanguage);
    }

    /**
     * @param array<string, string> $territoriesJsonByLanguage Territories JSON map
     * @param array<string, string> $languagesJsonByLanguage Languages JSON map
     * @throws InvalidArgumentException When keys or value types do not match across both maps
     */
    private static function validateLanguageDocumentMaps(
        array $territoriesJsonByLanguage,
        array $languagesJsonByLanguage,
    ): void {
        if (count($territoriesJsonByLanguage) !== count($languagesJsonByLanguage)) {
            throw new InvalidArgumentException(
                'CLDR release bundle territories and languages maps must cover the same language codes',
            );
        }

        foreach ($territoriesJsonByLanguage as $code => $rawJson) {
            if (!is_string($code) || $code === '' || !is_string($rawJson)) {
                throw new InvalidArgumentException(
                    'CLDR release bundle territories map must use non-empty string language codes and JSON strings',
                );
            }
            if (!array_key_exists($code, $languagesJsonByLanguage) || !is_string($languagesJsonByLanguage[$code])) {
                throw new InvalidArgumentException(
                    "CLDR release bundle is missing languages JSON for language '{$code}'",
                );
            }
        }
    }

    /**
     * @param string $rawJson Stored raw JSON string
     * @param string $documentName Diagnostic document identifier
     * @return array<string, mixed> Decoded associative JSON object
     * @throws LogicException When the stored string is not a valid JSON object
     */
    private static function decodeObject(string $rawJson, string $documentName): array
    {
        if (!str_starts_with(ltrim($rawJson), '{')) {
            throw new LogicException("Stored CLDR bundle document '{$documentName}' must be a JSON object");
        }

        try {
            $decoded = json_decode($rawJson, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new LogicException("Stored CLDR bundle document '{$documentName}' is not valid JSON", 0, $e);
        }

        if (!is_array($decoded)) {
            throw new LogicException("Stored CLDR bundle document '{$documentName}' must decode to a JSON object");
        }

        return $decoded;
    }
}

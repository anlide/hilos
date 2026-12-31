<?php

declare(strict_types=1);

namespace Hilos\StandGateway;

use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use JsonException;
use RuntimeException;

/** Builds synthetic package contents and deterministic npm tarballs from a CLDR test declaration. */
final class CldrRelease
{
    public const string VERSION_OLD = '1.0.0';
    public const string VERSION_NEW = '2.0.0';

    /** Supported releases in descending order for manifest selection. */
    public const array VERSIONS = [self::VERSION_NEW, self::VERSION_OLD];

    private const string CORE = 'cldr-core';
    private const string LOCALENAMES = 'cldr-localenames-full';
    private const string NUMBERS = 'cldr-numbers-full';
    public const array PACKAGES = [self::CORE, self::LOCALENAMES, self::NUMBERS];

    public const string TERRITORIES = 'territories';
    public const string LANGUAGES = 'languages';

    private const array UN_MEMBERS = ['KR', 'IS', 'AE', 'PA'];
    private const array OTHER_TERRITORIES = ['PS', 'VA', 'HK', 'TW', 'GG', 'AQ'];

    private const string CURRENCY_START = '2000-01-01';
    private const array REGION_CURRENCIES = [
        'KR' => [['KRW' => ['_from' => self::CURRENCY_START]]],
        'IS' => [['ISK' => ['_from' => self::CURRENCY_START]], ['ISJ' => ['_from' => '1950-01-01', '_to' => self::CURRENCY_START]]],
        'AE' => [['AED' => ['_from' => self::CURRENCY_START]]],
        'PA' => [['PAB' => ['_from' => self::CURRENCY_START]], ['USD' => ['_from' => self::CURRENCY_START]]],
        'PS' => [['ILS' => ['_from' => self::CURRENCY_START]], ['JOD' => ['_from' => self::CURRENCY_START]]],
        'VA' => [['EUR' => ['_from' => self::CURRENCY_START]]],
        'HK' => [['HKD' => ['_from' => self::CURRENCY_START]]],
        'TW' => [['TWD' => ['_from' => self::CURRENCY_START]]],
        'GG' => [['GBP' => ['_from' => self::CURRENCY_START]]],
        'AQ' => [['XXX' => ['_from' => self::CURRENCY_START, '_tender' => 'false']]],
        'FJ' => [['FJD' => ['_from' => self::CURRENCY_START]]],
    ];

    /** Symbols that differ from their currency code. */
    private const array SYMBOLS = [
        'KRW' => '₩',
        'USD' => '$',
        'ILS' => '₪',
        'EUR' => '€',
        'HKD' => 'HK$',
        'TWD' => 'NT$',
        'GBP' => '£',
    ];

    private const array NARROW_SYMBOLS = [
        'KRW' => '₩',
        'USD' => '$',
        'ILS' => '₪',
        'EUR' => '€',
        'HKD' => '$',
        'TWD' => '$',
        'GBP' => '£',
        'FJD' => '$',
    ];

    private const int TAR_BLOCK_BYTES = 512;
    private const int TAR_CHECKSUM_OFFSET = 148;
    private const int TAR_END_BLOCKS = 2;

    /**
     * @param string $package Supported npm package
     * @param string $version Published version
     * @return array{name: string, version: string, license: string, peerDependencies?: array<string, string>} Base npm manifest fields
     */
    public static function packageMetadata(string $package, string $version): array
    {
        $metadata = ['name' => $package, 'version' => $version, 'license' => 'Unicode-3.0'];
        if ($package !== self::CORE) {
            $metadata['peerDependencies'] = [self::CORE => $version];
        }

        return $metadata;
    }

    /**
     * @param string $version Published release version
     * @return list<string> Territory codes with display names in that release
     */
    public static function territoryCodes(string $version): array
    {
        return [...self::unMembers($version), ...self::OTHER_TERRITORIES];
    }

    /** @return list<string> Language codes with display names in both releases */
    public static function languageCodes(): array
    {
        $codes = [];
        foreach (BuiltInI18nCatalog::languages() as $language) {
            $codes[] = $language->code;
        }

        return $codes;
    }

    /**
     * @param string $package Supported npm package
     * @param string $version Published version
     * @param list<array{list: string, locale: string, code: string}> $omit Names to leave out
     * @return array{bytes: string, fileCount: int, unpackedSize: int} Complete tarball and statistics of its files
     * @throws JsonException When fixture data cannot be encoded as JSON
     * @throws RuntimeException When gzip compression fails
     */
    public static function archive(string $package, string $version, array $omit): array
    {
        $files = [
            'package/package.json' => self::json(self::packageMetadata($package, $version) + ['cldrVersion' => $version]),
            'package/LICENSE' => "Synthetic stand data, separate from the Unicode CLDR distribution.\n",
        ] + match ($package) {
            self::CORE => self::coreFiles($version),
            self::LOCALENAMES => self::localeNameFiles($version, $omit),
            self::NUMBERS => self::numberFiles($version),
        };

        $tar = '';
        $unpackedSize = 0;
        foreach ($files as $path => $contents) {
            $size = strlen($contents);
            $tar .= self::tarHeader($path, $size) . $contents;
            $tar .= str_repeat("\0", (self::TAR_BLOCK_BYTES - $size % self::TAR_BLOCK_BYTES) % self::TAR_BLOCK_BYTES);
            $unpackedSize += $size;
        }
        $bytes = gzencode($tar . str_repeat("\0", self::TAR_END_BLOCKS * self::TAR_BLOCK_BYTES));
        if ($bytes === false) {
            throw new RuntimeException('Cannot compress the CLDR fixture archive');
        }

        return ['bytes' => $bytes, 'fileCount' => count($files), 'unpackedSize' => $unpackedSize];
    }

    /** @return list<string> Synthetic UN group in the specified release */
    private static function unMembers(string $version): array
    {
        return $version === self::VERSION_NEW ? [...self::UN_MEMBERS, 'FJ'] : self::UN_MEMBERS;
    }

    /** @return array<string, list<array<string, array<string, string>>>> Currency history by territory */
    private static function currencyRegions(string $version): array
    {
        return array_intersect_key(self::REGION_CURRENCIES, array_flip(self::territoryCodes($version)));
    }

    /**
     * @return array<string, string> Supplemental JSON files by archive path
     * @throws JsonException When fixture data cannot be encoded as JSON
     */
    private static function coreFiles(string $version): array
    {
        return [
            'package/supplemental/territoryContainment.json' => self::json([
                'supplemental' => ['territoryContainment' => ['UN' => ['_contains' => self::unMembers($version), '_grouping' => 'true']]],
            ]),
            'package/supplemental/currencyData.json' => self::json([
                'supplemental' => ['currencyData' => ['region' => self::currencyRegions($version)]],
            ]),
        ];
    }

    /**
     * @param list<array{list: string, locale: string, code: string}> $omit Names to leave out
     * @return array<string, string> Localized name lists by archive path
     * @throws JsonException When fixture data cannot be encoded as JSON
     */
    private static function localeNameFiles(string $version, array $omit): array
    {
        $languages = self::languageCodes();
        $territories = self::territoryCodes($version);
        $omitted = [];
        foreach ($omit as ['list' => $list, 'locale' => $locale, 'code' => $code]) {
            $omitted[$locale][$list][$code] = true;
        }

        $files = [];
        foreach ($languages as $locale) {
            foreach ([self::TERRITORIES => $territories, self::LANGUAGES => $languages] as $list => $codes) {
                $label = $list === self::TERRITORIES ? 'Country' : 'Language';
                $names = [];
                foreach ($codes as $code) {
                    if (!isset($omitted[$locale][$list][$code])) {
                        $names[$code] = "$label $code / $locale / $version";
                    }
                }
                $files["package/main/$locale/$list.json"] = self::json([
                    'main' => [$locale => ['localeDisplayNames' => [$list => (object)$names]]],
                ]);
            }
        }

        return $files;
    }

    /**
     * @return array<string, string> English currency names and symbols by archive path
     * @throws JsonException When fixture data cannot be encoded as JSON
     */
    private static function numberFiles(string $version): array
    {
        $narrowSymbols = self::NARROW_SYMBOLS + ['ISK' => $version === self::VERSION_NEW ? 'Íkr' : 'kr'];
        $currencies = [];
        foreach (self::currencyRegions($version) as $entries) {
            foreach ($entries as $entry) {
                $code = array_key_first($entry);
                $currencies[$code] = ['displayName' => "Currency $code / en / $version", 'symbol' => self::SYMBOLS[$code] ?? $code];
                if (isset($narrowSymbols[$code])) {
                    $currencies[$code]['symbol-alt-narrow'] = $narrowSymbols[$code];
                }
            }
        }

        return [
            'package/main/en/currencies.json' => self::json(['main' => ['en' => ['numbers' => ['currencies' => $currencies]]]]),
        ];
    }

    /**
     * Writes the ustar header of a regular file with mode 0644 and zero uid, gid and mtime.
     *
     * @param string $path File path in the archive
     * @param int $size File size in bytes
     * @return string One tar block with its checksum filled in
     */
    private static function tarHeader(string $path, int $size): string
    {
        $header = str_pad(pack(
            'a100a8a8a8a12a12a8a1a100a6a2',
            $path,
            '0000644',
            '0000000',
            '0000000',
            sprintf('%011o', $size),
            '00000000000',
            '        ',
            '0',
            '',
            "ustar\0",
            '00',
        ), self::TAR_BLOCK_BYTES, "\0");

        $checksum = sprintf("%06o\0 ", array_sum(unpack('C*', $header)));

        return substr_replace($header, $checksum, self::TAR_CHECKSUM_OFFSET, strlen($checksum));
    }

    /**
     * @param array<string, mixed> $data Synthetic package data
     * @return string JSON file contents
     * @throws JsonException When fixture data cannot be encoded as JSON
     */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}

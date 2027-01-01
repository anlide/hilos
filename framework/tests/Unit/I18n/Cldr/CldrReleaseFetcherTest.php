<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n\Cldr;

use Closure;
use Hilos\API\AsyncHttpClient;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\Exception\EnvInvalidValueException;
use Hilos\Hilos;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\Cldr\CldrFailureCode;
use Hilos\I18n\Cldr\CldrFailureKind;
use Hilos\I18n\Cldr\CldrFetchLimits;
use Hilos\I18n\Cldr\CldrFetchPhase;
use Hilos\I18n\Cldr\CldrPackage;
use Hilos\I18n\Cldr\CldrPackageManifest;
use Hilos\I18n\Cldr\CldrRegistryEndpoint;
use Hilos\I18n\Cldr\CldrReleaseFetcher;
use Hilos\I18n\Cldr\CldrTarExtractor;
use Hilos\I18n\Exception\CldrReleaseException;
use Hilos\I18n\Update\CatalogUpdateStep;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Unit tests for CldrReleaseFetcher, CldrPackageManifest, CldrTarExtractor, and CldrRegistryEndpoint.
 *
 * Uses local non-blocking Unix socket pairs with AsyncHttpClient, synthetic in-memory tarballs,
 * lowered test limits, and controlled clocks without external network access or sleeps.
 */
final class CldrReleaseFetcherTest extends TestCase
{
    private const int TAR_BLOCK_BYTES = 512;
    private const int TAR_CHECKSUM_OFFSET = 148;
    private const int TAR_END_ZERO_BLOCKS = 2;
    private const int MAX_DRIVE_STEPS = 4000;

    private const string SYNTHETIC_STAND_LICENSE = "Synthetic stand data, separate from the Unicode CLDR distribution.\n";

    private const string UNICODE_LICENSE_48_2_0 = <<<'TEXT'
UNICODE LICENSE V3

COPYRIGHT AND PERMISSION NOTICE

Copyright © 2015-2024 Unicode, Inc.

NOTICE TO USER: Carefully read the following legal agreement. BY
DOWNLOADING, INSTALLING, COPYING OR OTHERWISE USING DATA FILES, AND/OR
SOFTWARE, YOU UNEQUIVOCALLY ACCEPT, AND AGREE TO BE BOUND BY, ALL OF THE
TERMS AND CONDITIONS OF THIS AGREEMENT. IF YOU DO NOT AGREE, DO NOT
DOWNLOAD, INSTALL, COPY, DISTRIBUTE OR USE THE DATA FILES OR SOFTWARE.

Permission is hereby granted, free of charge, to any person obtaining a
copy of data files and any associated documentation (the "Data Files") or
software and any associated documentation (the "Software") to deal in the
Data Files or Software without restriction, including without limitation
the rights to use, copy, modify, merge, publish, distribute, and/or sell
copies of the Data Files or Software, and to permit persons to whom the
Data Files or Software are furnished to do so, provided that either (a)
this copyright and permission notice appear with all copies of the Data
Files or Software, or (b) this copyright and permission notice appear in
associated Documentation.

THE DATA FILES AND SOFTWARE ARE PROVIDED "AS IS", WITHOUT WARRANTY OF ANY
KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF
MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT OF
THIRD PARTY RIGHTS.

IN NO EVENT SHALL THE COPYRIGHT HOLDER OR HOLDERS INCLUDED IN THIS NOTICE
BE LIABLE FOR ANY CLAIM, OR ANY SPECIAL INDIRECT OR CONSEQUENTIAL DAMAGES,
OR ANY DAMAGES WHATSOEVER RESULTING FROM LOSS OF USE, DATA OR PROFITS,
WHETHER IN AN ACTION OF CONTRACT, NEGLIGENCE OR OTHER TORTIOUS ACTION,
ARISING OUT OF OR IN CONNECTION WITH THE USE OR PERFORMANCE OF THE DATA
FILES OR SOFTWARE.

Except as contained in this notice, the name of a copyright holder shall
not be used in advertising or otherwise to promote the sale, use or other
dealings in these Data Files or Software without prior written
authorization of the copyright holder.

SPDX-License-Identifier: Unicode-3.0
TEXT;

    private const string UNICODE_LICENSE_49_1_0_WITH_ADDITIONS = <<<'TEXT'
UNICODE LICENSE V3

COPYRIGHT AND PERMISSION NOTICE

Copyright © 1991-2026 Unicode, Inc.

NOTICE TO USER: Carefully read the following legal agreement. BY
DOWNLOADING, INSTALLING, COPYING OR OTHERWISE USING DATA FILES, AND/OR
SOFTWARE, YOU UNEQUIVOCALLY ACCEPT, AND AGREE TO BE BOUND BY, ALL OF THE
TERMS AND CONDITIONS OF THIS AGREEMENT. IF YOU DO NOT AGREE, DO NOT
DOWNLOAD, INSTALL, COPY, DISTRIBUTE OR USE THE DATA FILES OR SOFTWARE.

Permission is hereby granted, free of charge, to any person obtaining a
copy of data files and any associated documentation (the "Data Files") or
software and any associated documentation (the "Software") to deal in the
Data Files or Software without restriction, including without limitation
the rights to use, copy, modify, merge, publish, distribute, and/or sell
copies of the Data Files or Software, and to permit persons to whom the
Data Files or Software are furnished to do so, provided that either (a)
this copyright and permission notice appear with all copies of the Data
Files or Software, or (b) this copyright and permission notice appear in
associated Documentation.

THE DATA FILES AND SOFTWARE ARE PROVIDED "AS IS", WITHOUT WARRANTY OF ANY
KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF
MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT OF
THIRD PARTY RIGHTS.

IN NO EVENT SHALL THE COPYRIGHT HOLDER OR HOLDERS INCLUDED IN THIS NOTICE
BE LIABLE FOR ANY CLAIM, OR ANY SPECIAL INDIRECT OR CONSEQUENTIAL DAMAGES,
OR ANY DAMAGES WHATSOEVER RESULTING FROM LOSS OF USE, DATA OR PROFITS,
WHETHER IN AN ACTION OF CONTRACT, NEGLIGENCE OR OTHER TORTIOUS ACTION,
ARISING OUT OF OR IN CONNECTION WITH THE USE OR PERFORMANCE OF THE DATA
FILES OR SOFTWARE.

Except as contained in this notice, the name of a copyright holder shall
not be used in advertising or otherwise to promote the sale, use or other
dealings in these Data Files or Software without prior written
authorization of the copyright holder.

SPDX-License-Identifier: Unicode-3.0

Additional Licenses

Included third-party data files retain their original copyright notices
and redistribution terms alongside Unicode License v3.
TEXT;

    /** @var list<SocketPairCldrHttpClient> Clients opened during the current test for deterministic cleanup */
    private array $trackedClients = [];

    /**
     * (1) Verifies full bundle output, source, agreed version, all three license texts, language selection, and default catalog codes.
     */
    public function testFullFetchReturnsAgreedBundleMetadataLicensesAndRequestedLanguages(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();
        $coreLicense = self::UNICODE_LICENSE_48_2_0 . "\n";
        $localeLicense = str_replace('2015-2024', '2016-2024', self::UNICODE_LICENSE_48_2_0) . "\n";
        $numbersLicense = self::UNICODE_LICENSE_49_1_0_WITH_ADDITIONS . "\n";

        $release = $this->buildReleaseFixture($endpoint, '48.2.0', ['en', 'de', 'fr'], [
            'licenses' => [
                CldrPackage::Core->value => $coreLicense,
                CldrPackage::LocaleNames->value => $localeLicense,
                CldrPackage::Numbers->value => $numbersLicense,
            ],
            'extraFiles' => [
                CldrPackage::Core->value => ['package/README.md' => "Informational note\n"],
            ],
        ]);

        $requestedPaths = [];
        $fetcher = $this->createFetcher($endpoint, ['en', 'de'], $release['routes'], requestedPaths: $requestedPaths);
        $step = $this->driveToTerminal($fetcher, $release['routes']);

        $this->assertSame(CatalogUpdateStep::Succeeded, $step);
        $this->assertNull($fetcher->failure());
        $this->assertSame('48.2.0', $fetcher->selectedVersion());
        $this->assertSame([
            '/cldr-core/latest',
            '/cldr-localenames-full/latest',
            '/cldr-numbers-full/latest',
            '/cldr-core/-/cldr-core-48.2.0.tgz',
            '/cldr-localenames-full/-/cldr-localenames-full-48.2.0.tgz',
            '/cldr-numbers-full/-/cldr-numbers-full-48.2.0.tgz',
        ], $requestedPaths);

        $bundle = $fetcher->result();
        $this->assertSame('48.2.0', $bundle->version);
        $this->assertSame('https://registry.npmjs.org', $bundle->source);
        $this->assertSame(CldrPackageManifest::REQUIRED_LICENSE, $bundle->license);
        $this->assertSame([
            CldrPackage::Core->value => $coreLicense,
            CldrPackage::LocaleNames->value => $localeLicense,
            CldrPackage::Numbers->value => $numbersLicense,
        ], $bundle->licenseNotices);
        $this->assertSame(['en', 'de'], $bundle->languageCodes());

        $containment = $bundle->territoryContainment();
        $this->assertSame(['DE', 'US'], $containment['supplemental']['territoryContainment']['UN']['_contains']);

        $currencyData = $bundle->currencyData();
        $this->assertSame([['EUR' => ['_from' => '2002-01-01']]], $currencyData['supplemental']['currencyData']['region']['DE']);

        $englishCurrencies = $bundle->englishCurrencies();
        $this->assertSame('Euro', $englishCurrencies['main']['en']['numbers']['currencies']['EUR']['displayName']);

        $this->assertSame(
            'Germany (en/48.2.0)',
            $bundle->territoriesJson('en')['main']['en']['localeDisplayNames']['territories']['DE'],
        );
        $this->assertSame(
            'German (en/48.2.0)',
            $bundle->languagesJson('en')['main']['en']['localeDisplayNames']['languages']['de'],
        );
        $this->assertSame(
            'Germany (de/48.2.0)',
            $bundle->territoriesJson('de')['main']['de']['localeDisplayNames']['territories']['DE'],
        );
        $this->assertSame(
            'German (de/48.2.0)',
            $bundle->languagesJson('de')['main']['de']['localeDisplayNames']['languages']['de'],
        );

        foreach (['fr', 'en-US', 'zz'] as $unrequested) {
            $this->assertThrowsInvalidArgument(static fn() => $bundle->territoriesJson($unrequested));
            $this->assertThrowsInvalidArgument(static fn() => $bundle->languagesJson($unrequested));
        }

        $this->assertThrowsInvalidArgument(static fn() => new CldrReleaseFetcher($endpoint, []));
        $this->assertThrowsInvalidArgument(static fn() => new CldrReleaseFetcher($endpoint, ['en', 'unknown-lang']));

        $expectedBuiltInCodes = [];
        foreach (BuiltInI18nCatalog::languages() as $language) {
            $expectedBuiltInCodes[] = $language->code;
        }
        $this->assertCount(50, $expectedBuiltInCodes);

        $allLanguagesRelease = $this->buildReleaseFixture($endpoint, '48.2.0', $expectedBuiltInCodes);
        $defaultFetcher = $this->createFetcher($endpoint, null, $allLanguagesRelease['routes']);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($defaultFetcher, $allLanguagesRelease['routes']));

        $defaultBundle = $defaultFetcher->result();
        $this->assertSame($expectedBuiltInCodes, $defaultBundle->languageCodes());
        $this->assertSame(
            'Germany (en/48.2.0)',
            $defaultBundle->territoriesJson('en')['main']['en']['localeDisplayNames']['territories']['DE'],
        );
        $lastCode = $expectedBuiltInCodes[count($expectedBuiltInCodes) - 1];
        $this->assertSame(
            "German ({$lastCode}/48.2.0)",
            $defaultBundle->languagesJson($lastCode)['main'][$lastCode]['localeDisplayNames']['languages']['de'],
        );
    }

    /**
     * (2) Verifies external and internal version and peerDependencies mismatches fail while differing cldrVersion succeeds.
     */
    public function testVersionAndPeerDependencyMismatchesFailWhileDifferentCldrVersionSucceeds(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();

        $localeVersionDrift = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'manifestOverrides' => [
                CldrPackage::LocaleNames->value => [
                    'version' => '48.2.1',
                    'peerDependencies' => [CldrPackage::Core->value => '48.2.1'],
                    'dist' => ['tarball' => $endpoint->expectedTarballUrl(CldrPackage::LocaleNames, '48.2.1')],
                ],
            ],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $localeVersionDrift['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::VersionMismatch,
            CldrPackage::LocaleNames,
        );

        $numbersVersionDrift = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'manifestOverrides' => [
                CldrPackage::Numbers->value => [
                    'version' => '48.2.1',
                    'peerDependencies' => [CldrPackage::Core->value => '48.2.1'],
                    'dist' => ['tarball' => $endpoint->expectedTarballUrl(CldrPackage::Numbers, '48.2.1')],
                ],
            ],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $numbersVersionDrift['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::VersionMismatch,
            CldrPackage::Numbers,
        );

        foreach ([CldrPackage::LocaleNames, CldrPackage::Numbers] as $dependent) {
            $badExternalPeer = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
                'manifestOverrides' => [
                    $dependent->value => [
                        'peerDependencies' => [CldrPackage::Core->value => '48.1.0'],
                    ],
                ],
            ]);
            $this->assertReleaseFailure(
                $endpoint,
                ['en'],
                $badExternalPeer['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::VersionMismatch,
                $dependent,
            );

            $badInternalPeer = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
                'packageJsonOverrides' => [
                    $dependent->value => [
                        'peerDependencies' => [CldrPackage::Core->value => '48.1.0'],
                    ],
                ],
            ]);
            $this->assertReleaseFailure(
                $endpoint,
                ['en'],
                $badInternalPeer['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::VersionMismatch,
                $dependent,
            );
        }

        $badInternalVersion = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'packageJsonOverrides' => [
                CldrPackage::Core->value => ['version' => '48.1.0'],
            ],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $badInternalVersion['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::VersionMismatch,
            CldrPackage::Core,
        );

        $differentCldrVersion = $this->buildReleaseFixture($endpoint, '49.1.0', ['en'], [
            'cldrVersion' => '49',
        ]);
        $fetcher = $this->createFetcher($endpoint, ['en'], $differentCldrVersion['routes']);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($fetcher, $differentCldrVersion['routes']));
        $this->assertSame('49.1.0', $fetcher->result()->version);
    }

    /**
     * (3) Verifies tarball URL matching, manifest metadata checks, and optional unpackedSize/fileCount behavior.
     */
    public function testManifestTarballUrlMetadataAndOptionalCountersValidation(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();

        $badTarballUrls = [
            'https://mirror.example/cldr-core/-/cldr-core-48.2.0.tgz',
            'https://registry.npmjs.org/other-prefix/cldr-core/-/cldr-core-48.2.0.tgz',
            'https://registry.npmjs.org/cldr-core/-/cldr-core-48.1.0.tgz',
        ];
        foreach ($badTarballUrls as $badUrl) {
            $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
                'manifestOverrides' => [
                    CldrPackage::Core->value => ['dist' => ['tarball' => $badUrl]],
                ],
            ]);
            $this->assertReleaseFailure(
                $endpoint,
                ['en'],
                $fixture['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::UnexpectedTarballUrl,
                CldrPackage::Core,
            );
        }

        $invalidManifestMutations = [
            ['name' => 'other-package'],
            ['version' => 'v48.2.0'],
            ['version' => '48.2'],
            ['version' => '48.2.0+meta'],
            ['version' => '48.2.0-' . str_repeat('a', 26)],
            ['dist' => ['integrity' => 'sha256-' . base64_encode(str_repeat('x', 32))]],
            ['dist' => ['integrity' => 'sha512-invalid!base64']],
            ['dist' => ['integrity' => 'sha512-' . base64_encode('too-short')]],
            ['dist' => []],
            ['dist' => ['unpackedSize' => -1]],
            ['dist' => ['unpackedSize' => '100']],
            ['dist' => ['unpackedSize' => 12.5]],
            ['dist' => ['fileCount' => -1]],
            ['dist' => ['fileCount' => '4']],
            ['dist' => ['fileCount' => 3.5]],
        ];

        foreach ($invalidManifestMutations as $override) {
            $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
                'manifestOverrides' => [CldrPackage::Core->value => $override],
            ]);
            $this->assertReleaseFailure(
                $endpoint,
                ['en'],
                $fixture['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::InvalidManifest,
                CldrPackage::Core,
            );
        }

        $listRootFixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en']);
        $listRootFixture['routes'][$endpoint->manifestPath(CldrPackage::Core)] = $this->httpResponse(HttpConstants::HTTP_OK, '[]');
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $listRootFixture['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::InvalidManifest,
            CldrPackage::Core,
        );

        $listPeerFixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'manifestOverrides' => [
                CldrPackage::LocaleNames->value => ['peerDependencies' => []],
            ],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $listPeerFixture['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::InvalidManifest,
            CldrPackage::LocaleNames,
        );

        $tightLimits = new CldrFetchLimits(
            maxArchiveUnpackedBytes: 65_536,
            maxTotalUnpackedBytes: 262_144,
            maxArchiveEntries: 10,
        );

        $oversizedDeclaredUnpacked = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'manifestOverrides' => [
                CldrPackage::Core->value => ['dist' => ['unpackedSize' => 65_537]],
            ],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $oversizedDeclaredUnpacked['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::ArchiveLimitExceeded,
            CldrPackage::Core,
            $tightLimits,
        );

        $oversizedDeclaredEntries = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'manifestOverrides' => [
                CldrPackage::Core->value => ['dist' => ['fileCount' => 11]],
            ],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $oversizedDeclaredEntries['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::ArchiveLimitExceeded,
            CldrPackage::Core,
            $tightLimits,
        );

        $maxLengthVersion = '48.2.0-' . str_repeat('a', 25);
        $this->assertSame(CldrPackageManifest::MAX_VERSION_BYTES, strlen($maxLengthVersion));
        $omittedCounters = $this->buildReleaseFixture($endpoint, $maxLengthVersion, ['en'], [
            'omitManifestCounts' => true,
        ]);
        $fetcher = $this->createFetcher($endpoint, ['en'], $omittedCounters['routes']);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($fetcher, $omittedCounters['routes']));
        $this->assertSame($maxLengthVersion, $fetcher->result()->version);

        $actualLimitExceeded = new CldrFetchLimits(
            maxArchiveUnpackedBytes: $omittedCounters['packages'][CldrPackage::Core->value]['tarBytes'] - 1,
            maxTotalUnpackedBytes: 262_144,
        );
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $omittedCounters['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::ArchiveLimitExceeded,
            CldrPackage::Core,
            $actualLimitExceeded,
        );
    }

    /**
     * (4) Verifies license validation in manifests, 48.2.0 and 49.1.0 license texts, invalid texts, and stand-gateway boundary.
     */
    public function testLicenseValidationAcrossManifestsNoticeVariantsAndStandBoundary(): void
    {
        $npm = CldrRegistryEndpoint::npm();

        foreach (['Unicode-DFS-2016', 'MIT'] as $unsupportedLicense) {
            $badExternal = $this->buildReleaseFixture($npm, '48.2.0', ['en'], [
                'manifestOverrides' => [
                    CldrPackage::Core->value => ['license' => $unsupportedLicense],
                ],
            ]);
            $this->assertReleaseFailure(
                $npm,
                ['en'],
                $badExternal['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::UnsupportedLicense,
                CldrPackage::Core,
            );

            $badInternal = $this->buildReleaseFixture($npm, '48.2.0', ['en'], [
                'packageJsonOverrides' => [
                    CldrPackage::LocaleNames->value => ['license' => $unsupportedLicense],
                ],
            ]);
            $this->assertReleaseFailure(
                $npm,
                ['en'],
                $badInternal['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::UnsupportedLicense,
                CldrPackage::LocaleNames,
            );
        }

        $notice48 = self::UNICODE_LICENSE_48_2_0 . "\n";
        $fixture48 = $this->buildReleaseFixture($npm, '48.2.0', ['en'], [
            'defaultLicense' => $notice48,
        ]);
        $fetcher48 = $this->createFetcher($npm, ['en'], $fixture48['routes']);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($fetcher48, $fixture48['routes']));
        foreach (CldrPackage::ordered() as $package) {
            $this->assertSame($notice48, $fetcher48->result()->licenseNotices[$package->value]);
        }

        $notice49Crlf = str_replace("\n", "\r\n", self::UNICODE_LICENSE_49_1_0_WITH_ADDITIONS) . "\r\n";
        $fixture49 = $this->buildReleaseFixture($npm, '49.1.0', ['en'], [
            'cldrVersion' => '49',
            'defaultLicense' => $notice49Crlf,
        ]);
        $fetcher49 = $this->createFetcher($npm, ['en'], $fixture49['routes']);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($fetcher49, $fixture49['routes']));
        foreach (CldrPackage::ordered() as $package) {
            $this->assertSame($notice49Crlf, $fetcher49->result()->licenseNotices[$package->value]);
            $this->assertStringContainsString('Additional Licenses', $fetcher49->result()->licenseNotices[$package->value]);
        }

        $truncatedNotice = substr(self::UNICODE_LICENSE_48_2_0, 0, (int)(strlen(self::UNICODE_LICENSE_48_2_0) / 2));
        $wrongSpdxNotice = str_replace(
            'SPDX-License-Identifier: Unicode-3.0',
            'SPDX-License-Identifier: MIT',
            self::UNICODE_LICENSE_48_2_0,
        );
        $invalidLicenseTexts = [
            '',
            "MIT License\nPermission is hereby granted, free of charge.\n",
            $truncatedNotice,
            $wrongSpdxNotice,
        ];
        foreach ($invalidLicenseTexts as $invalidText) {
            $fixture = $this->buildReleaseFixture($npm, '48.2.0', ['en'], [
                'licenses' => [CldrPackage::Numbers->value => $invalidText],
            ]);
            $this->assertReleaseFailure(
                $npm,
                ['en'],
                $fixture['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::UnsupportedLicense,
                CldrPackage::Numbers,
            );
        }

        $syntheticOnNpm = $this->buildReleaseFixture($npm, '48.2.0', ['en'], [
            'defaultLicense' => self::SYNTHETIC_STAND_LICENSE,
        ]);
        $this->assertReleaseFailure(
            $npm,
            ['en'],
            $syntheticOnNpm['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::UnsupportedLicense,
            CldrPackage::Core,
        );

        $stand = CldrRegistryEndpoint::standGateway('license-check');
        $syntheticOnStand = $this->buildReleaseFixture($stand, '1.0.0', ['en'], [
            'defaultLicense' => self::SYNTHETIC_STAND_LICENSE,
        ]);
        $standFetcher = $this->createFetcher($stand, ['en'], $syntheticOnStand['routes']);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($standFetcher, $syntheticOnStand['routes']));
        $this->assertSame('https://stand-gateway:18000/cldr/license-check', $standFetcher->result()->source);
        foreach (CldrPackage::ordered() as $package) {
            $this->assertSame(self::SYNTHETIC_STAND_LICENSE, $standFetcher->result()->licenseNotices[$package->value]);
        }

        $alteredSyntheticOnStand = $this->buildReleaseFixture($stand, '1.0.0', ['en'], [
            'licenses' => [CldrPackage::Core->value => trim(self::SYNTHETIC_STAND_LICENSE)],
        ]);
        $this->assertReleaseFailure(
            $stand,
            ['en'],
            $alteredSyntheticOnStand['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::UnsupportedLicense,
            CldrPackage::Core,
        );
    }

    /**
     * (5) Verifies SHA-512 integrity mismatch fails before unpacking begins for each package separately.
     */
    public function testIntegrityMismatchFailsBeforeUnpackingForEachPackage(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();
        $wrongIntegrity = 'sha512-' . base64_encode(hash('sha512', 'different-archive-bytes', true));

        foreach (CldrPackage::ordered() as $targetPackage) {
            $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
                'manifestOverrides' => [
                    $targetPackage->value => ['dist' => ['integrity' => $wrongIntegrity]],
                ],
            ]);

            $expectedUnpackedBeforeTarget = 0;
            foreach (CldrPackage::ordered() as $priorPackage) {
                if ($priorPackage === $targetPackage) {
                    break;
                }
                $expectedUnpackedBeforeTarget += $fixture['packages'][$priorPackage->value]['tarBytes'];
            }

            $fetcher = $this->createFetcher($endpoint, ['en'], $fixture['routes']);
            $step = $this->driveToTerminal($fetcher, $fixture['routes']);

            $this->assertSame(CatalogUpdateStep::Failed, $step);
            $failure = $fetcher->failure();
            $this->assertNotNull($failure);
            $this->assertSame(CldrFailureKind::Corrupt, $failure->kind);
            $this->assertSame(CldrFailureCode::IntegrityMismatch, $failure->failureCode);
            $this->assertSame($targetPackage, $failure->package);
            $this->assertSame($expectedUnpackedBeforeTarget, $fetcher->unpackedBytes());
            if ($targetPackage === CldrPackage::Core) {
                $this->assertSame(0, $fetcher->unpackedBytes());
            }
            $this->assertSame('48.2.0', $fetcher->selectedVersion());
        }
    }

    /**
     * (6) Verifies gzip and tar format errors fail with MalformedArchive after matching SHA-512 verification.
     */
    public function testMalformedGzipAndTarFailAfterValidIntegrity(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();
        $validCore = $this->buildReleaseFixture($endpoint, '48.2.0', ['en']);
        $validTgz = $validCore['packages'][CldrPackage::Core->value]['tgz'];
        $validTar = $validCore['packages'][CldrPackage::Core->value]['tar'];

        $corruptGzipMid = $validTgz;
        $midIndex = (int)(strlen($corruptGzipMid) / 2);
        $corruptGzipMid[$midIndex] = chr(ord($corruptGzipMid[$midIndex]) ^ 0xFF);

        $badChecksumTar = $validTar;
        $badChecksumTar[0] = $badChecksumTar[0] === 'p' ? 'q' : 'p';

        $truncatedBodyHeader = $this->buildTarHeader('package/package.json', self::TAR_BLOCK_BYTES);
        $truncatedBodyTar = $truncatedBodyHeader . str_repeat('x', 100);

        $entriesWithoutEndBlocks = substr($validTar, 0, strlen($validTar) - (self::TAR_END_ZERO_BLOCKS * self::TAR_BLOCK_BYTES));
        $entriesWithSingleEndBlock = $entriesWithoutEndBlocks . str_repeat("\0", self::TAR_BLOCK_BYTES);

        $malformedArchives = [
            'non-gzip' => 'plain-text-not-gzip-stream',
            'corrupt-gzip-payload' => $corruptGzipMid,
            'truncated-gzip' => substr($validTgz, 0, strlen($validTgz) - 12),
            'trailing-gzip-bytes' => $validTgz . 'trailing',
            'bad-tar-checksum' => $this->gzipBytes($badChecksumTar),
            'truncated-tar-body' => $this->gzipBytes($truncatedBodyTar),
            'no-tar-end-blocks' => $this->gzipBytes($entriesWithoutEndBlocks),
            'single-tar-end-block' => $this->gzipBytes($entriesWithSingleEndBlock),
        ];

        foreach ($malformedArchives as $caseName => $archiveBytes) {
            $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
                'rawArchiveOverrides' => [CldrPackage::Core->value => $archiveBytes],
            ]);

            $fetcher = $this->createFetcher($endpoint, ['en'], $fixture['routes']);
            $step = $this->driveToTerminal($fetcher, $fixture['routes']);

            $this->assertSame(CatalogUpdateStep::Failed, $step, "Expected MalformedArchive for {$caseName}");
            $failure = $fetcher->failure();
            $this->assertNotNull($failure, "Expected failure object for {$caseName}");
            $this->assertSame(CldrFailureKind::Corrupt, $failure->kind, $caseName);
            $this->assertSame(CldrFailureCode::MalformedArchive, $failure->failureCode, $caseName);
            $this->assertSame(CldrPackage::Core, $failure->package, $caseName);
            $this->assertSame(strlen($archiveBytes), $fetcher->hashedBytes(), $caseName);
        }
    }

    /**
     * (7) Verifies honest packaging mistakes fail with UnsafeArchiveEntry while valid ustar prefix+name and PAX x/g succeed.
     */
    public function testPackagingMistakesFailWhileValidUstarAndPaxSucceed(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();
        $base = $this->buildReleaseFixture($endpoint, '48.2.0', ['en']);
        $coreFiles = $base['packages'][CldrPackage::Core->value]['files'];

        $wrongRootFiles = [];
        foreach ($coreFiles as $path => $content) {
            $wrongRootFiles['bundle/' . substr($path, strlen('package/'))] = $content;
        }
        $wrongRootArchive = $this->gzipBytes($this->buildTarFromEntries($this->regularEntries($wrongRootFiles)));
        $wrongRootFixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'rawArchiveOverrides' => [CldrPackage::Core->value => $wrongRootArchive],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $wrongRootFixture['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::UnsafeArchiveEntry,
            CldrPackage::Core,
        );

        $symlinkEntries = $this->regularEntries($coreFiles);
        $symlinkEntries[] = [
            'name' => 'package/README.md',
            'prefix' => '',
            'typeflag' => '2',
            'linkname' => 'LICENSE',
            'body' => '',
        ];
        $symlinkArchive = $this->gzipBytes($this->buildTarFromEntries($symlinkEntries));
        $symlinkFixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'rawArchiveOverrides' => [CldrPackage::Core->value => $symlinkArchive],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $symlinkFixture['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::UnsafeArchiveEntry,
            CldrPackage::Core,
        );

        $duplicateEntries = $this->regularEntries($coreFiles);
        $duplicateEntries[] = [
            'name' => 'package/package.json',
            'prefix' => '',
            'typeflag' => '0',
            'linkname' => '',
            'body' => $coreFiles['package/package.json'],
        ];
        $duplicateArchive = $this->gzipBytes($this->buildTarFromEntries($duplicateEntries));
        $duplicateFixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'rawArchiveOverrides' => [CldrPackage::Core->value => $duplicateArchive],
        ]);
        $this->assertReleaseFailure(
            $endpoint,
            ['en'],
            $duplicateFixture['routes'],
            CldrFailureKind::Corrupt,
            CldrFailureCode::UnsafeArchiveEntry,
            CldrPackage::Core,
        );

        $localeFiles = $base['packages'][CldrPackage::LocaleNames->value]['files'];
        $territoriesJson = $localeFiles['package/main/en/territories.json'];
        $languagesJson = $localeFiles['package/main/en/languages.json'];

        $paxGlobalBody = $this->paxRecord('comment', 'cldr-release')
            . $this->paxRecord('path', 'package/global-metadata.txt');
        $paxNextBody = $this->paxRecord('path', 'package/main/en/languages.json')
            . $this->paxRecord('size', (string)strlen($languagesJson));

        $ustarAndPaxEntries = [
            [
                'name' => 'package/package.json',
                'prefix' => '',
                'typeflag' => '0',
                'linkname' => '',
                'body' => $localeFiles['package/package.json'],
            ],
            [
                'name' => 'package/LICENSE',
                'prefix' => '',
                'typeflag' => '0',
                'linkname' => '',
                'body' => $localeFiles['package/LICENSE'],
            ],
            [
                'name' => 'package/main/en/',
                'prefix' => '',
                'typeflag' => '5',
                'linkname' => '',
                'body' => '',
            ],
            [
                'name' => 'territories.json',
                'prefix' => 'package/main/en',
                'typeflag' => '0',
                'linkname' => '',
                'body' => $territoriesJson,
            ],
            [
                'name' => 'pax_global_header',
                'prefix' => '',
                'typeflag' => 'g',
                'linkname' => '',
                'body' => $paxGlobalBody,
            ],
            [
                'name' => 'PaxHeaders/languages.json',
                'prefix' => '',
                'typeflag' => 'x',
                'linkname' => '',
                'body' => $paxNextBody,
            ],
            [
                'name' => 'package/placeholder.tmp',
                'prefix' => '',
                'typeflag' => '0',
                'linkname' => '',
                'body' => $languagesJson,
                'headerSizeOverride' => 0,
            ],
            [
                'name' => 'replaced-by-global-pax.txt',
                'prefix' => '',
                'typeflag' => '0',
                'linkname' => '',
                'body' => 'note',
            ],
        ];
        $ustarAndPaxArchive = $this->gzipBytes($this->buildTarFromEntries($ustarAndPaxEntries));
        $ustarAndPaxFixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'rawArchiveOverrides' => [CldrPackage::LocaleNames->value => $ustarAndPaxArchive],
        ]);

        $fetcher = $this->createFetcher($endpoint, ['en'], $ustarAndPaxFixture['routes']);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($fetcher, $ustarAndPaxFixture['routes']));
        $this->assertSame(
            'Germany (en/48.2.0)',
            $fetcher->result()->territoriesJson('en')['main']['en']['localeDisplayNames']['territories']['DE'],
        );
        $this->assertSame(
            'German (en/48.2.0)',
            $fetcher->result()->languagesJson('en')['main']['en']['localeDisplayNames']['languages']['de'],
        );
    }

    /**
     * (8) Verifies missing required files, malformed or mismatched JSON structures fail, while omitted pairs inside valid objects succeed.
     */
    public function testMissingFilesInvalidJsonContainersWrongLanguageAndOmittedPairs(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();

        $missingCases = [
            [CldrPackage::Core, 'package/LICENSE'],
            [CldrPackage::Numbers, 'package/main/en/currencies.json'],
            [CldrPackage::LocaleNames, 'package/main/de/languages.json'],
        ];
        foreach ($missingCases as [$package, $missingPath]) {
            $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en', 'de'], [
                'omitFiles' => [$package->value => [$missingPath]],
            ]);
            $this->assertReleaseFailure(
                $endpoint,
                ['en', 'de'],
                $fixture['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::MissingRequiredFile,
                $package,
            );
        }

        $invalidJsonCases = [
            [CldrPackage::Core, 'package/supplemental/territoryContainment.json', '{broken json'],
            [CldrPackage::Core, 'package/supplemental/territoryContainment.json', '[]'],
            [CldrPackage::Core, 'package/supplemental/currencyData.json', '{"supplemental":{"currencyData":{}}}'],
            [CldrPackage::Numbers, 'package/main/en/currencies.json', '{"main":{"en":{"numbers":{}}}}'],
            [CldrPackage::LocaleNames, 'package/main/en/territories.json', '{"main":{"en":{}}}'],
            [
                CldrPackage::LocaleNames,
                'package/main/en/territories.json',
                '{"main":{"en":{"localeDisplayNames":{"territories":[]}}}}',
            ],
            [
                CldrPackage::LocaleNames,
                'package/main/en/territories.json',
                '{"main":{"de":{"localeDisplayNames":{"territories":{"DE":"Deutschland"}}}}}',
            ],
        ];
        foreach ($invalidJsonCases as [$package, $filePath, $badContents]) {
            $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
                'fileOverrides' => [$package->value => [$filePath => $badContents]],
            ]);
            $this->assertReleaseFailure(
                $endpoint,
                ['en'],
                $fixture['routes'],
                CldrFailureKind::Corrupt,
                CldrFailureCode::InvalidJson,
                $package,
            );
        }

        $omittedPairsFixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'fileOverrides' => [
                CldrPackage::Core->value => [
                    'package/supplemental/territoryContainment.json' => '{"supplemental":{"territoryContainment":{}}}',
                    'package/supplemental/currencyData.json' => '{"supplemental":{"currencyData":{"region":{}}}}',
                ],
                CldrPackage::LocaleNames->value => [
                    'package/main/en/territories.json' => '{"main":{"en":{"localeDisplayNames":{"territories":{}}}}}',
                    'package/main/en/languages.json' => '{"main":{"en":{"localeDisplayNames":{"languages":{"en":"English"}}}}}',
                ],
                CldrPackage::Numbers->value => [
                    'package/main/en/currencies.json' => '{"main":{"en":{"numbers":{"currencies":{}}}}}',
                ],
            ],
        ]);
        $fetcher = $this->createFetcher($endpoint, ['en'], $omittedPairsFixture['routes']);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($fetcher, $omittedPairsFixture['routes']));
        $this->assertSame([], $fetcher->result()->territoriesJson('en')['main']['en']['localeDisplayNames']['territories']);
        $this->assertSame(['en' => 'English'], $fetcher->result()->languagesJson('en')['main']['en']['localeDisplayNames']['languages']);
        $this->assertSame([], $fetcher->result()->englishCurrencies()['main']['en']['numbers']['currencies']);
    }

    /**
     * (9) Verifies exact boundary succeeds and +1 over limit fails for response, entry, document, package, total, entries, and selection.
     */
    public function testExactAndExceededLimitsForResponseEntryDocumentPackageTotalEntriesAndSelection(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();

        $paddedCurrencies = '{"main":{"en":{"numbers":{"currencies":{"EUR":{"displayName":"Euro"}}}}}}'
            . str_repeat(' ', 2600);
        $unwantedExtraBody = str_repeat('Z', strlen($paddedCurrencies) + 400);

        $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'omitManifestCounts' => true,
            'fileOverrides' => [
                CldrPackage::Numbers->value => [
                    'package/main/en/currencies.json' => $paddedCurrencies,
                ],
            ],
            'extraFiles' => [
                CldrPackage::Core->value => [
                    'package/extra-unwanted.txt' => $unwantedExtraBody,
                    'package/extra-second.txt' => 'second',
                ],
            ],
        ]);

        $maxManifestBytes = 0;
        $maxArchiveCompressedBytes = 0;
        $maxArchiveUnpackedBytes = 0;
        $totalUnpackedBytes = 0;
        $maxArchiveEntries = 0;
        $maxEntryBytes = 0;
        $maxSelectedDocBytes = 0;
        $totalSelectedBytes = 0;

        foreach (CldrPackage::ordered() as $package) {
            $info = $fixture['packages'][$package->value];
            $maxManifestBytes = max($maxManifestBytes, strlen($info['manifestJson']));
            $maxArchiveCompressedBytes = max($maxArchiveCompressedBytes, strlen($info['tgz']));
            $maxArchiveUnpackedBytes = max($maxArchiveUnpackedBytes, $info['tarBytes']);
            $totalUnpackedBytes += $info['tarBytes'];
            $maxArchiveEntries = max($maxArchiveEntries, count($info['files']));

            foreach ($info['files'] as $path => $content) {
                $length = strlen($content);
                $maxEntryBytes = max($maxEntryBytes, $length);
                if (!str_starts_with($path, 'package/extra-')) {
                    $maxSelectedDocBytes = max($maxSelectedDocBytes, $length);
                    $totalSelectedBytes += $length;
                }
            }
        }

        $this->assertGreaterThan($maxSelectedDocBytes, $maxEntryBytes);
        $this->assertSame(strlen($paddedCurrencies), $maxSelectedDocBytes);

        $exactLimits = new CldrFetchLimits(
            maxManifestBytes: $maxManifestBytes,
            maxArchiveCompressedBytes: $maxArchiveCompressedBytes,
            maxArchiveUnpackedBytes: $maxArchiveUnpackedBytes,
            maxTotalUnpackedBytes: $totalUnpackedBytes,
            maxEntryUnpackedBytes: $maxEntryBytes,
            maxArchiveEntries: $maxArchiveEntries,
            maxSelectedBytes: $totalSelectedBytes,
            maxDocumentBytes: $maxSelectedDocBytes,
        );

        $exactFetcher = $this->createFetcher($endpoint, ['en'], $fixture['routes'], $exactLimits);
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($exactFetcher, $fixture['routes']));

        $generousBase = [
            'maxManifestBytes' => $maxManifestBytes + 1024,
            'maxArchiveCompressedBytes' => $maxArchiveCompressedBytes + 1024,
            'maxArchiveUnpackedBytes' => $maxArchiveUnpackedBytes + 4096,
            'maxTotalUnpackedBytes' => $totalUnpackedBytes + 8192,
            'maxEntryUnpackedBytes' => $maxEntryBytes + 1024,
            'maxArchiveEntries' => $maxArchiveEntries + 5,
            'maxSelectedBytes' => $totalSelectedBytes + 1024,
            'maxDocumentBytes' => $maxSelectedDocBytes + 1024,
        ];

        $thresholdChecks = [
            'manifest-response' => ['maxManifestBytes', $maxManifestBytes, CldrFailureCode::ResponseTooLarge],
            'archive-response' => ['maxArchiveCompressedBytes', $maxArchiveCompressedBytes, CldrFailureCode::ResponseTooLarge],
            'entry-size' => ['maxEntryUnpackedBytes', $maxEntryBytes, CldrFailureCode::ArchiveLimitExceeded],
            'document-size' => ['maxDocumentBytes', $maxSelectedDocBytes, CldrFailureCode::ArchiveLimitExceeded],
            'package-unpacked' => ['maxArchiveUnpackedBytes', $maxArchiveUnpackedBytes, CldrFailureCode::ArchiveLimitExceeded],
            'total-unpacked' => ['maxTotalUnpackedBytes', $totalUnpackedBytes, CldrFailureCode::ArchiveLimitExceeded],
            'archive-entries' => ['maxArchiveEntries', $maxArchiveEntries, CldrFailureCode::ArchiveLimitExceeded],
            'selected-bytes' => ['maxSelectedBytes', $totalSelectedBytes, CldrFailureCode::ArchiveLimitExceeded],
        ];

        foreach ($thresholdChecks as $label => [$field, $exactBound, $expectedCode]) {
            $atBoundArgs = $generousBase;
            $atBoundArgs[$field] = $exactBound;
            $atBoundFetcher = $this->createFetcher($endpoint, ['en'], $fixture['routes'], new CldrFetchLimits(...$atBoundArgs));
            $this->assertSame(
                CatalogUpdateStep::Succeeded,
                $this->driveToTerminal($atBoundFetcher, $fixture['routes']),
                "Expected exact boundary to succeed for {$label}",
            );

            $overBoundArgs = $generousBase;
            $overBoundArgs[$field] = $exactBound - 1;
            $overBoundFetcher = $this->createFetcher($endpoint, ['en'], $fixture['routes'], new CldrFetchLimits(...$overBoundArgs));
            $this->assertSame(
                CatalogUpdateStep::Failed,
                $this->driveToTerminal($overBoundFetcher, $fixture['routes']),
                "Expected +1 over boundary to fail for {$label}",
            );
            $failure = $overBoundFetcher->failure();
            $this->assertNotNull($failure, $label);
            $this->assertSame(CldrFailureKind::Corrupt, $failure->kind, $label);
            $this->assertSame($expectedCode, $failure->failureCode, $label);
        }
    }

    /**
     * (10) Verifies chunked hashing and unpacking progress counters, carryover-first parsing, and completion without false failure.
     */
    public function testIncrementalHashingUnpackingCarryoverAndCompletionAcrossSteps(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();

        $compressibleData = str_repeat('A', 16_384);
        $variedChunks = [];
        for ($i = 0; $i < 48; $i++) {
            $variedChunks[] = hash('sha256', "deterministic-block-{$i}");
        }
        $variedData = implode('', $variedChunks);

        $base = $this->buildReleaseFixture($endpoint, '48.2.0', ['en']);
        $coreFiles = $base['packages'][CldrPackage::Core->value]['files'];
        $orderedCoreEntries = $this->regularEntries([
            'package/compressible.txt' => $compressibleData,
            'package/varied.txt' => $variedData,
        ] + $coreFiles);
        $coreTar = $this->buildTarFromEntries($orderedCoreEntries);
        $coreTgz = $this->gzipBytes($coreTar);

        $stepLimits = new CldrFetchLimits(
            inflateInputStepBytes: 256,
            inflateOutputStepBytes: 1024,
        );

        $wantedCorePaths = [
            'package/package.json' => true,
            'package/LICENSE' => true,
            'package/supplemental/territoryContainment.json' => true,
            'package/supplemental/currencyData.json' => true,
        ];
        $extractor = new CldrTarExtractor(CldrPackage::Core, $coreTgz, $wantedCorePaths, $stepLimits);

        $carryoverStepObserved = false;
        $prevCompressed = 0;
        $prevRead = 0;
        $prevParsed = 0;
        $steps = 0;

        while (true) {
            $pendingCarryoverBefore = $prevRead - $prevParsed;
            $hasMoreCompressedBefore = $prevCompressed < strlen($coreTgz);

            $done = $extractor->advanceStep();
            $steps++;

            $compressedNow = $extractor->compressedBytesConsumed();
            $readNow = $extractor->unpackedBytesRead();
            $parsedNow = $extractor->unpackedBytesParsed();

            $this->assertLessThanOrEqual($stepLimits->inflateInputStepBytes, $compressedNow - $prevCompressed);
            $this->assertLessThanOrEqual($stepLimits->inflateOutputStepBytes, $parsedNow - $prevParsed);

            if ($pendingCarryoverBefore >= $stepLimits->inflateOutputStepBytes && $hasMoreCompressedBefore) {
                $this->assertSame($prevCompressed, $compressedNow);
                $this->assertSame($prevRead, $readNow);
                $this->assertSame($stepLimits->inflateOutputStepBytes, $parsedNow - $prevParsed);
                $carryoverStepObserved = true;
            }

            $prevCompressed = $compressedNow;
            $prevRead = $readNow;
            $prevParsed = $parsedNow;

            if ($done) {
                break;
            }
            $this->assertLessThan(self::MAX_DRIVE_STEPS, $steps);
        }

        $this->assertTrue($carryoverStepObserved, 'Expected a carryover step draining buffered output before feeding more compressed input');
        $this->assertSame(strlen($coreTgz), $extractor->compressedBytesConsumed());
        $this->assertSame(strlen($coreTar), $extractor->unpackedBytesRead());
        $this->assertSame(strlen($coreTar), $extractor->unpackedBytesParsed());
        $this->assertSame($coreFiles, $extractor->extractedFiles());
        $extractor->close();

        $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en'], [
            'rawArchiveOverrides' => [CldrPackage::Core->value => $coreTgz],
        ]);
        $fetcher = $this->createFetcher($endpoint, ['en'], $fixture['routes'], $stepLimits);

        $lastHashed = 0;
        $lastUnpacked = 0;
        $hashSteps = 0;
        $unpackSteps = 0;

        $step = $this->driveToTerminal(
            $fetcher,
            $fixture['routes'],
            function (CatalogUpdateStep $stepOutcome, CldrReleaseFetcher $instance) use (
                &$lastHashed,
                &$lastUnpacked,
                &$hashSteps,
                &$unpackSteps,
                $stepLimits,
            ): void {
                $hashedNow = $instance->hashedBytes();
                $unpackedNow = $instance->unpackedBytes();

                $hashDelta = $hashedNow - $lastHashed;
                $unpackDelta = $unpackedNow - $lastUnpacked;

                $this->assertGreaterThanOrEqual(0, $hashDelta);
                $this->assertLessThanOrEqual($stepLimits->inflateInputStepBytes, $hashDelta);
                $this->assertGreaterThanOrEqual(0, $unpackDelta);
                $this->assertLessThanOrEqual($stepLimits->inflateOutputStepBytes, $unpackDelta);

                if ($hashDelta > 0) {
                    $hashSteps++;
                    $this->assertSame(CatalogUpdateStep::Pending, $stepOutcome);
                }
                if ($unpackDelta > 0) {
                    $unpackSteps++;
                    $this->assertSame(CatalogUpdateStep::Pending, $stepOutcome);
                }

                $lastHashed = $hashedNow;
                $lastUnpacked = $unpackedNow;
            },
        );

        $expectedTotalCompressed = strlen($coreTgz)
            + strlen($fixture['packages'][CldrPackage::LocaleNames->value]['tgz'])
            + strlen($fixture['packages'][CldrPackage::Numbers->value]['tgz']);
        $expectedTotalUnpacked = strlen($coreTar)
            + $fixture['packages'][CldrPackage::LocaleNames->value]['tarBytes']
            + $fixture['packages'][CldrPackage::Numbers->value]['tarBytes'];

        $this->assertSame(CatalogUpdateStep::Succeeded, $step);
        $this->assertGreaterThan(5, $hashSteps);
        $this->assertGreaterThan(15, $unpackSteps);
        $this->assertSame($expectedTotalCompressed, $fetcher->hashedBytes());
        $this->assertSame($expectedTotalUnpacked, $fetcher->unpackedBytes());
        $this->assertSame('48.2.0', $fetcher->result()->version);
    }

    /**
     * (11) Verifies required JSON documents across multiple languages are validated at most one per advance() call.
     */
    public function testDocumentsAreValidatedOnePerStepAcrossMultipleLanguages(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();
        $languages = ['en', 'de', 'fr'];
        $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', $languages);
        $fetcher = $this->createFetcher($endpoint, $languages, $fixture['routes']);

        $previousValidated = 0;
        $observedIncrements = [];
        $finalStepWhenLastValidated = null;

        $step = $this->driveToTerminal(
            $fetcher,
            $fixture['routes'],
            function (CatalogUpdateStep $stepOutcome, CldrReleaseFetcher $instance) use (
                &$previousValidated,
                &$observedIncrements,
                &$finalStepWhenLastValidated,
            ): void {
                $current = $instance->validatedDocuments();
                $delta = $current - $previousValidated;

                $this->assertGreaterThanOrEqual(0, $delta);
                $this->assertLessThanOrEqual(1, $delta);

                if ($delta === 1) {
                    $this->assertSame(CldrFetchPhase::Validating, $instance->phase());
                    $observedIncrements[] = $current;
                    if ($current < 9) {
                        $this->assertSame(CatalogUpdateStep::Pending, $stepOutcome);
                    } else {
                        $finalStepWhenLastValidated = $stepOutcome;
                    }
                }

                $previousValidated = $current;
            },
        );

        $this->assertSame(CatalogUpdateStep::Succeeded, $step);
        $this->assertSame(CatalogUpdateStep::Succeeded, $finalStepWhenLastValidated);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9], $observedIncrements);
        $this->assertSame(9, $fetcher->validatedDocuments());
        $this->assertSame($languages, $fetcher->result()->languageCodes());
    }

    /**
     * (12) Verifies request and total deadlines via controlled clock inside one advance() call and control completion with headroom.
     */
    public function testControlledClockEnforcesRequestAndTotalDeadlinesInsideSingleAdvance(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();
        $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en']);

        // Variant 1a: before startNewRequest time remains; right after startNewRequest clock hits exact manifestTimeoutMs.
        $manifestClockMs = 1000.0;
        $manifestLimits = new CldrFetchLimits(
            manifestTimeoutMs: 250.0,
            archiveTimeoutMs: 400.0,
            totalTimeoutMs: 5000.0,
        );
        $manifestClients = [];
        $manifestFetcher = $this->createFetcher(
            $endpoint,
            ['en'],
            $fixture['routes'],
            $manifestLimits,
            static function () use (&$manifestClockMs): float {
                return $manifestClockMs;
            },
            createdClients: $manifestClients,
            onClientCreated: static function (SocketPairCldrHttpClient $client) use (&$manifestClockMs): void {
                $client->onStartRequest = static function () use (&$manifestClockMs): void {
                    $manifestClockMs = 1250.0;
                };
            },
        );

        $this->assertSame(CatalogUpdateStep::Failed, $manifestFetcher->advance());
        $manifestFailure = $manifestFetcher->failure();
        $this->assertNotNull($manifestFailure);
        $this->assertSame(CldrFailureKind::Unavailable, $manifestFailure->kind);
        $this->assertSame(CldrFailureCode::Timeout, $manifestFailure->failureCode);
        $this->assertSame(CldrPackage::Core, $manifestFailure->package);
        $this->assertCount(1, $manifestClients);
        $this->assertGreaterThanOrEqual(1, $manifestClients[0]->resetCount);
        $this->assertFalse($manifestClients[0]->isBusy());
        $this->assertPeerClosed($manifestClients[0]);
        $this->assertThrowsLogicException(static fn() => $manifestFetcher->result());

        // Variant 1b: same exact boundary after startNewRequest on the first archive fetch (archiveTimeoutMs).
        $archiveClockMs = 2000.0;
        $archiveClients = [];
        $archiveFetcher = $this->createFetcher(
            $endpoint,
            ['en'],
            $fixture['routes'],
            $manifestLimits,
            static function () use (&$archiveClockMs): float {
                return $archiveClockMs;
            },
            createdClients: $archiveClients,
            onClientCreated: static function (SocketPairCldrHttpClient $client, string $path) use (&$archiveClockMs): void {
                if (str_ends_with($path, '.tgz')) {
                    $client->onStartRequest = static function () use (&$archiveClockMs): void {
                        $archiveClockMs += 400.0;
                    };
                }
            },
        );
        $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($archiveFetcher, $fixture['routes']));
        $archiveFailure = $archiveFetcher->failure();
        $this->assertNotNull($archiveFailure);
        $this->assertSame(CldrFailureKind::Unavailable, $archiveFailure->kind);
        $this->assertSame(CldrFailureCode::Timeout, $archiveFailure->failureCode);
        $this->assertSame(CldrPackage::Core, $archiveFailure->package);
        $this->assertSame('48.2.0', $archiveFetcher->selectedVersion());
        $lastArchiveClient = $archiveClients[count($archiveClients) - 1];
        $this->assertGreaterThanOrEqual(1, $lastArchiveClient->resetCount);
        $this->assertFalse($lastArchiveClient->isBusy());
        $this->assertPeerClosed($lastArchiveClient);
        $this->assertThrowsLogicException(static fn() => $archiveFetcher->result());

        // Count exact clock reads in a clean baseline run so variant 2 hits totalTimeoutMs on the final check before Succeeded.
        $baselineClockCalls = 0;
        $baselineFetcher = $this->createFetcher(
            $endpoint,
            ['en'],
            $fixture['routes'],
            $manifestLimits,
            static function () use (&$baselineClockCalls): float {
                $baselineClockCalls++;

                return 1000.0 + $baselineClockCalls;
            },
        );
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($baselineFetcher, $fixture['routes']));
        $this->assertSame(5, $baselineFetcher->validatedDocuments());
        $this->assertGreaterThan(10, $baselineClockCalls);

        // Variant 2: final advance() enters with headroom (5999.0) and reaches exact totalTimeoutMs (6000.0) right before Succeeded.
        $totalDeadlineCalls = 0;
        $totalDeadlineClients = [];
        $totalDeadlineFetcher = $this->createFetcher(
            $endpoint,
            ['en'],
            $fixture['routes'],
            $manifestLimits,
            static function () use (&$totalDeadlineCalls, $baselineClockCalls): float {
                $totalDeadlineCalls++;
                if ($totalDeadlineCalls === $baselineClockCalls - 1) {
                    return 5999.0;
                }
                if ($totalDeadlineCalls >= $baselineClockCalls) {
                    return 6000.0;
                }

                return 1000.0;
            },
            createdClients: $totalDeadlineClients,
        );
        $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($totalDeadlineFetcher, $fixture['routes']));
        $totalFailure = $totalDeadlineFetcher->failure();
        $this->assertNotNull($totalFailure);
        $this->assertSame(CldrFailureKind::Unavailable, $totalFailure->kind);
        $this->assertSame(CldrFailureCode::Timeout, $totalFailure->failureCode);
        $this->assertNull($totalFailure->package);
        $this->assertSame(5, $totalDeadlineFetcher->validatedDocuments());
        $this->assertSame($baselineClockCalls, $totalDeadlineCalls);
        foreach ($totalDeadlineClients as $client) {
            $this->assertGreaterThanOrEqual(1, $client->resetCount);
            $this->assertFalse($client->isBusy());
        }
        $this->assertThrowsLogicException(static fn() => $totalDeadlineFetcher->result());

        // Variant 3: control run with headroom (5999.5 < 6000.0) on the final check succeeds.
        $controlCalls = 0;
        $controlFetcher = $this->createFetcher(
            $endpoint,
            ['en'],
            $fixture['routes'],
            $manifestLimits,
            static function () use (&$controlCalls, $baselineClockCalls): float {
                $controlCalls++;
                if ($controlCalls === $baselineClockCalls - 1) {
                    return 5999.0;
                }
                if ($controlCalls >= $baselineClockCalls) {
                    return 5999.5;
                }

                return 1000.0;
            },
        );
        $this->assertSame(CatalogUpdateStep::Succeeded, $this->driveToTerminal($controlFetcher, $fixture['routes']));
        $this->assertSame('48.2.0', $controlFetcher->result()->version);
    }

    /**
     * (13) Verifies phases, selectedVersion before and after agreement, late failures, unexpected exception, and idempotent close().
     */
    public function testPhaseSelectedVersionLateFailuresUnexpectedExceptionAndCloseCleanup(): void
    {
        $endpoint = CldrRegistryEndpoint::npm();
        $fixture = $this->buildReleaseFixture($endpoint, '48.2.0', ['en']);

        // Observe Fetching and Validating phases, null selectedVersion before agreement, and V on Pending before any archive request.
        $requestedPaths = [];
        $observedPhases = [];
        $versionAgreedAtStep = false;
        $phaseFetcher = $this->createFetcher($endpoint, ['en'], $fixture['routes'], requestedPaths: $requestedPaths);

        $this->assertSame(CldrFetchPhase::Fetching, $phaseFetcher->phase());
        $this->assertNull($phaseFetcher->selectedVersion());
        $this->assertThrowsLogicException(static fn() => $phaseFetcher->result());

        $this->driveToTerminal(
            $phaseFetcher,
            $fixture['routes'],
            function (CatalogUpdateStep $stepOutcome, CldrReleaseFetcher $instance) use (
                &$observedPhases,
                &$versionAgreedAtStep,
                &$requestedPaths,
            ): void {
                $observedPhases[$instance->phase()->value] = true;
                if ($instance->selectedVersion() === null) {
                    $this->assertThrowsLogicException(static fn() => $instance->result());
                    return;
                }

                if (!$versionAgreedAtStep) {
                    $versionAgreedAtStep = true;
                    $this->assertSame(CatalogUpdateStep::Pending, $stepOutcome);
                    $this->assertSame('48.2.0', $instance->selectedVersion());
                    $this->assertSame([
                        '/cldr-core/latest',
                        '/cldr-localenames-full/latest',
                        '/cldr-numbers-full/latest',
                    ], $requestedPaths);
                    $this->assertThrowsLogicException(static fn() => $instance->result());
                }
            },
        );

        $this->assertTrue($versionAgreedAtStep);
        $this->assertArrayHasKey(CldrFetchPhase::Fetching->value, $observedPhases);
        $this->assertArrayHasKey(CldrFetchPhase::Validating->value, $observedPhases);

        // Late HTTP 404 on archive: Unavailable / PackageNotPublished, no previous or raw body leak, selectedVersion kept.
        $routes404 = $fixture['routes'];
        $raw404Marker = 'UPSTREAM-RAW-404-DIAGNOSTIC-BODY';
        $routes404[$endpoint->archivePath(CldrPackage::Core, '48.2.0')] = $this->httpResponse(
            HttpConstants::HTTP_NOT_FOUND,
            $raw404Marker . str_repeat('A', 4096),
        );
        $clients404 = [];
        $fetcher404 = $this->createFetcher($endpoint, ['en'], $routes404, createdClients: $clients404);
        $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($fetcher404, $routes404));
        $failure404 = $fetcher404->failure();
        $this->assertNotNull($failure404);
        $this->assertSame(CldrFailureKind::Unavailable, $failure404->kind);
        $this->assertSame(CldrFailureCode::PackageNotPublished, $failure404->failureCode);
        $this->assertSame(CldrPackage::Core, $failure404->package);
        $this->assertNull($failure404->getPrevious());
        $this->assertStringNotContainsString($raw404Marker, $failure404->getMessage());
        $this->assertStringNotContainsString($raw404Marker, (string)$failure404);
        $this->assertSame('48.2.0', $fetcher404->selectedVersion());
        $this->assertThrowsLogicException(static fn() => $fetcher404->result());
        $this->assertGreaterThanOrEqual(1, $clients404[count($clients404) - 1]->resetCount);
        $this->assertSame(CatalogUpdateStep::Failed, $fetcher404->advance());
        $fetcher404->close();
        $fetcher404->close();
        $this->assertSame('48.2.0', $fetcher404->selectedVersion());
        $failure404AfterClose = $fetcher404->failure();
        $this->assertSame($failure404, $failure404AfterClose);
        $this->assertNotNull($failure404AfterClose);
        $this->assertNull($failure404AfterClose->getPrevious());
        $this->assertStringNotContainsString($raw404Marker, (string)$failure404AfterClose);

        // Late HTTP 503 on archive: Unavailable / HttpStatus, no previous or raw body leak, selectedVersion kept.
        $routes503 = $fixture['routes'];
        $raw503Marker = 'UPSTREAM-RAW-503-GATEWAY-BODY';
        $routes503[$endpoint->archivePath(CldrPackage::LocaleNames, '48.2.0')] = $this->httpResponse(
            HttpConstants::HTTP_SERVICE_UNAVAILABLE,
            $raw503Marker . str_repeat('B', 4096),
        );
        $clients503 = [];
        $fetcher503 = $this->createFetcher($endpoint, ['en'], $routes503, createdClients: $clients503);
        $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($fetcher503, $routes503));
        $failure503 = $fetcher503->failure();
        $this->assertNotNull($failure503);
        $this->assertSame(CldrFailureKind::Unavailable, $failure503->kind);
        $this->assertSame(CldrFailureCode::HttpStatus, $failure503->failureCode);
        $this->assertSame(CldrPackage::LocaleNames, $failure503->package);
        $this->assertNull($failure503->getPrevious());
        $this->assertStringNotContainsString($raw503Marker, $failure503->getMessage());
        $this->assertStringNotContainsString($raw503Marker, (string)$failure503);
        $this->assertSame('48.2.0', $fetcher503->selectedVersion());
        $this->assertThrowsLogicException(static fn() => $fetcher503->result());
        $this->assertGreaterThanOrEqual(1, $clients503[count($clients503) - 1]->resetCount);
        $fetcher503->close();
        $failure503AfterClose = $fetcher503->failure();
        $this->assertSame($failure503, $failure503AfterClose);
        $this->assertNotNull($failure503AfterClose);
        $this->assertNull($failure503AfterClose->getPrevious());
        $this->assertStringNotContainsString($raw503Marker, (string)$failure503AfterClose);

        // Late socket drop on archive: Unavailable / TransportFailed, no previous exception, selectedVersion kept.
        $routesDrop = $fixture['routes'];
        $routesDrop[$endpoint->archivePath(CldrPackage::Numbers, '48.2.0')] = ['mode' => 'close_immediately'];
        $clientsDrop = [];
        $fetcherDrop = $this->createFetcher($endpoint, ['en'], $routesDrop, createdClients: $clientsDrop);
        $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($fetcherDrop, $routesDrop));
        $failureDrop = $fetcherDrop->failure();
        $this->assertNotNull($failureDrop);
        $this->assertSame(CldrFailureKind::Unavailable, $failureDrop->kind);
        $this->assertSame(CldrFailureCode::TransportFailed, $failureDrop->failureCode);
        $this->assertSame(CldrPackage::Numbers, $failureDrop->package);
        $this->assertNull($failureDrop->getPrevious());
        $this->assertSame('48.2.0', $fetcherDrop->selectedVersion());
        $this->assertThrowsLogicException(static fn() => $fetcherDrop->result());
        $this->assertGreaterThanOrEqual(1, $clientsDrop[count($clientsDrop) - 1]->resetCount);
        $fetcherDrop->close();
        $failureDropAfterClose = $fetcherDrop->failure();
        $this->assertSame($failureDrop, $failureDropAfterClose);
        $this->assertNotNull($failureDropAfterClose);
        $this->assertNull($failureDropAfterClose->getPrevious());

        // Malformed Content-Length header on archive: Unavailable / TransportFailed, no previous or raw header leak.
        $routesMalformedHeader = $fixture['routes'];
        $rawMalformedLengthHeader = 'non-numeric-length-marker';
        $rawMalformedBodyMarker = 'UPSTREAM-RAW-MALFORMED-HEADER-BODY';
        $routesMalformedHeader[$endpoint->archivePath(CldrPackage::Numbers, '48.2.0')] = HttpConstants::HTTP_VERSION
            . ' ' . HttpConstants::HTTP_OK . ' OK' . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONTENT_LENGTH . ': ' . $rawMalformedLengthHeader . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONNECTION . ': ' . HttpConstants::CONNECTION_VALUE_CLOSE
            . HttpConstants::HTTP_DELIMITER
            . $rawMalformedBodyMarker;
        $clientsMalformedHeader = [];
        $fetcherMalformedHeader = $this->createFetcher(
            $endpoint,
            ['en'],
            $routesMalformedHeader,
            createdClients: $clientsMalformedHeader,
        );
        $this->assertSame(
            CatalogUpdateStep::Failed,
            $this->driveToTerminal($fetcherMalformedHeader, $routesMalformedHeader),
        );
        $failureMalformedHeader = $fetcherMalformedHeader->failure();
        $this->assertNotNull($failureMalformedHeader);
        $this->assertSame(CldrFailureKind::Unavailable, $failureMalformedHeader->kind);
        $this->assertSame(CldrFailureCode::TransportFailed, $failureMalformedHeader->failureCode);
        $this->assertSame(CldrPackage::Numbers, $failureMalformedHeader->package);
        $this->assertNull($failureMalformedHeader->getPrevious());
        $this->assertStringNotContainsString($rawMalformedLengthHeader, $failureMalformedHeader->getMessage());
        $this->assertStringNotContainsString($rawMalformedLengthHeader, (string)$failureMalformedHeader);
        $this->assertStringNotContainsString($rawMalformedBodyMarker, (string)$failureMalformedHeader);
        $this->assertSame('48.2.0', $fetcherMalformedHeader->selectedVersion());
        $this->assertThrowsLogicException(static fn() => $fetcherMalformedHeader->result());
        $this->assertGreaterThanOrEqual(1, $clientsMalformedHeader[count($clientsMalformedHeader) - 1]->resetCount);
        $fetcherMalformedHeader->close();
        $failureMalformedHeaderAfterClose = $fetcherMalformedHeader->failure();
        $this->assertSame($failureMalformedHeader, $failureMalformedHeaderAfterClose);
        $this->assertNotNull($failureMalformedHeaderAfterClose);
        $this->assertNull($failureMalformedHeaderAfterClose->getPrevious());
        $this->assertStringNotContainsString($rawMalformedLengthHeader, (string)$failureMalformedHeaderAfterClose);
        $this->assertStringNotContainsString($rawMalformedBodyMarker, (string)$failureMalformedHeaderAfterClose);

        // Socket connect failure on archive: Unavailable / TransportFailed, selectedVersion kept.
        $clientsConnectFail = [];
        $fetcherConnectFail = $this->createFetcher(
            $endpoint,
            ['en'],
            $fixture['routes'],
            createdClients: $clientsConnectFail,
            onClientCreated: static function (SocketPairCldrHttpClient $client, string $path): void {
                if (str_ends_with($path, '.tgz')) {
                    $client->failConnect = true;
                }
            },
        );
        $this->assertSame(CatalogUpdateStep::Failed, $this->driveToTerminal($fetcherConnectFail, $fixture['routes']));
        $failureConnect = $fetcherConnectFail->failure();
        $this->assertNotNull($failureConnect);
        $this->assertSame(CldrFailureKind::Unavailable, $failureConnect->kind);
        $this->assertSame(CldrFailureCode::TransportFailed, $failureConnect->failureCode);
        $this->assertSame(CldrPackage::Core, $failureConnect->package);
        $this->assertSame('48.2.0', $fetcherConnectFail->selectedVersion());
        $this->assertGreaterThanOrEqual(1, $clientsConnectFail[count($clientsConnectFail) - 1]->resetCount);

        // Unexpected exception after version agreement: cleans up active client, rethrows original, blocks result()/advance().
        $unexpected = new RuntimeException('Unexpected client failure');
        $clientsUnexpected = [];
        $fetcherUnexpected = $this->createFetcher(
            $endpoint,
            ['en'],
            $fixture['routes'],
            createdClients: $clientsUnexpected,
            onClientCreated: static function (SocketPairCldrHttpClient $client, string $path) use ($unexpected): void {
                if (str_ends_with($path, '.tgz')) {
                    $client->throwOnTick = $unexpected;
                }
            },
        );
        $caughtUnexpected = null;
        try {
            $this->driveToTerminal($fetcherUnexpected, $fixture['routes']);
        } catch (RuntimeException $e) {
            $caughtUnexpected = $e;
        }
        $this->assertSame($unexpected, $caughtUnexpected);
        $this->assertSame('48.2.0', $fetcherUnexpected->selectedVersion());
        $this->assertNull($fetcherUnexpected->failure());
        $unexpectedClient = $clientsUnexpected[count($clientsUnexpected) - 1];
        $this->assertGreaterThanOrEqual(1, $unexpectedClient->resetCount);
        $this->assertFalse($unexpectedClient->isBusy());
        $this->assertPeerClosed($unexpectedClient);
        $this->assertThrowsLogicException(static fn() => $fetcherUnexpected->result());
        $this->assertThrowsLogicException(static fn() => $fetcherUnexpected->advance());
        $fetcherUnexpected->close();
        $fetcherUnexpected->close();
        $this->assertSame('48.2.0', $fetcherUnexpected->selectedVersion());

        // Premature close() while archive request is active: releases socket, repeated close() safe, never restarts.
        $routesHold = $fixture['routes'];
        $routesHold[$endpoint->archivePath(CldrPackage::Core, '48.2.0')] = ['mode' => 'hold_open'];
        $clientsHold = [];
        $fetcherHold = $this->createFetcher($endpoint, ['en'], $routesHold, createdClients: $clientsHold);
        $this->driveWhile(
            $fetcherHold,
            $routesHold,
            static fn(CldrReleaseFetcher $instance): bool => $instance->selectedVersion() === null,
        );
        $this->assertSame('48.2.0', $fetcherHold->selectedVersion());
        $this->assertSame(CatalogUpdateStep::Pending, $fetcherHold->advance());
        $openClient = $clientsHold[count($clientsHold) - 1];
        $this->assertTrue($openClient->isBusy());

        $clientCountBeforeClose = count($clientsHold);
        $fetcherHold->close();
        $fetcherHold->close();

        $this->assertGreaterThanOrEqual(1, $openClient->resetCount);
        $this->assertFalse($openClient->isBusy());
        $this->assertPeerClosed($openClient);
        $this->assertSame('48.2.0', $fetcherHold->selectedVersion());
        $this->assertThrowsLogicException(static fn() => $fetcherHold->result());
        $this->assertThrowsLogicException(static fn() => $fetcherHold->advance());
        $this->assertCount($clientCountBeforeClose, $clientsHold);
    }

    /**
     * (14) Verifies standGateway() is forbidden outside TEST, on missing/invalid APP_ENV, and on EnvException, restoring Hilos::$env.
     */
    public function testStandGatewayEndpointForbiddenOutsideTestAndOnEnvReadFailure(): void
    {
        $previousEnv = Hilos::$env;
        $appEnvName = EnvConstants::APP_ENV->name;
        $previousProcessAppEnv = getenv($appEnvName);

        try {
            $forbiddenValues = [
                'production',
                AppEnv::PROD->value,
                AppEnv::DEV->value,
                'not-a-known-env',
                null,
            ];

            foreach ($forbiddenValues as $mode) {
                $this->assertTrue(putenv($mode === null ? $appEnvName : "{$appEnvName}={$mode}"));
                Hilos::$env = new EnvAccessor();
                $this->assertStandGatewayForbidden('key-1');
            }

            Hilos::$env = null;
            $this->assertStandGatewayForbidden('key-1');

            $this->assertTrue(putenv("{$appEnvName}=" . AppEnv::TEST->value));
            $unreadableEnv = new class extends EnvAccessor {
                public bool $appEnvRead = false;

                /**
                 * Throws EnvInvalidValueException when APP_ENV type is requested.
                 *
                 * @param EnvConstants|string $name Environment key name
                 * @return string Catalog type name
                 */
                public function typeFor(EnvConstants|string $name): string
                {
                    if ($name === EnvConstants::APP_ENV || $name === EnvConstants::APP_ENV->name) {
                        $this->appEnvRead = true;
                        throw new EnvInvalidValueException('APP_ENV type cannot be read');
                    }

                    return parent::typeFor($name);
                }
            };
            Hilos::$env = $unreadableEnv;
            $this->assertTrue(isset(Hilos::$env[EnvConstants::APP_ENV]));
            $this->assertFalse($unreadableEnv->appEnvRead);

            $caught = $this->assertStandGatewayForbidden('key-1');
            $this->assertTrue($unreadableEnv->appEnvRead);
            $this->assertInstanceOf(EnvInvalidValueException::class, $caught->getPrevious());

            Hilos::$env = new EnvAccessor();
            $allowed = CldrRegistryEndpoint::standGateway('key-1');
            $this->assertTrue($allowed->isStandGateway());
            $this->assertSame('https://stand-gateway:18000/cldr/key-1', $allowed->source());
        } finally {
            Hilos::$env = $previousEnv;
            if ($previousProcessAppEnv === false) {
                putenv($appEnvName);
            } else {
                putenv("{$appEnvName}={$previousProcessAppEnv}");
            }
        }
    }

    /**
     * Closes any socket-pair resources created during the test.
     */
    protected function tearDown(): void
    {
        foreach ($this->trackedClients as $client) {
            $client->reset();
            $client->closePeer();
        }
        $this->trackedClients = [];

        parent::tearDown();
    }

    /**
     * Builds a complete valid three-package CLDR release fixture and HTTP route table in memory.
     *
     * @param CldrRegistryEndpoint $endpoint Fixed registry endpoint
     * @param string $version Release npm version
     * @param list<string> $languages Language codes to include in cldr-localenames-full
     * @param array<string, mixed> $options Optional overrides for manifests, package.json, licenses, files, or raw archives
     * @return array{
     *     routes: array<string, string|array<string, mixed>>,
     *     packages: array<string, array{manifestJson: string, tgz: string, tar: string, tarBytes: int, files: array<string, string>}>
     * } Fixture routes and per-package metadata
     */
    private function buildReleaseFixture(
        CldrRegistryEndpoint $endpoint,
        string $version,
        array $languages,
        array $options = [],
    ): array {
        $cldrVersion = array_key_exists('cldrVersion', $options) && is_string($options['cldrVersion'])
            ? $options['cldrVersion']
            : $version;
        $defaultLicense = array_key_exists('defaultLicense', $options) && is_string($options['defaultLicense'])
            ? $options['defaultLicense']
            : self::UNICODE_LICENSE_48_2_0 . "\n";
        $omitManifestCounts = (bool)($options['omitManifestCounts'] ?? false);
        $licenses = $options['licenses'] ?? [];
        $manifestOverrides = $options['manifestOverrides'] ?? [];
        $packageJsonOverrides = $options['packageJsonOverrides'] ?? [];
        $fileOverrides = $options['fileOverrides'] ?? [];
        $extraFiles = $options['extraFiles'] ?? [];
        $omitFiles = $options['omitFiles'] ?? [];
        $rawArchiveOverrides = $options['rawArchiveOverrides'] ?? [];

        $routes = [];
        $packages = [];

        foreach (CldrPackage::ordered() as $package) {
            $pkgKey = $package->value;
            $licenseText = array_key_exists($pkgKey, $licenses) ? (string)$licenses[$pkgKey] : $defaultLicense;

            $packageJsonData = [
                'name' => $pkgKey,
                'version' => $version,
                'cldrVersion' => $cldrVersion,
                'license' => CldrPackageManifest::REQUIRED_LICENSE,
            ];
            if ($package->requiresCorePeer()) {
                $packageJsonData['peerDependencies'] = [CldrPackage::Core->value => $version];
            }
            if (isset($packageJsonOverrides[$pkgKey]) && is_array($packageJsonOverrides[$pkgKey])) {
                $packageJsonData = $this->mergeAssociative($packageJsonData, $packageJsonOverrides[$pkgKey]);
            }

            $files = [
                'package/package.json' => $this->encodeJson($packageJsonData),
                'package/LICENSE' => $licenseText,
            ] + $this->defaultPackageDataFiles($package, $version, $languages);

            if (isset($extraFiles[$pkgKey]) && is_array($extraFiles[$pkgKey])) {
                foreach ($extraFiles[$pkgKey] as $extraPath => $extraContent) {
                    $files[$extraPath] = $extraContent;
                }
            }
            if (isset($fileOverrides[$pkgKey]) && is_array($fileOverrides[$pkgKey])) {
                foreach ($fileOverrides[$pkgKey] as $overridePath => $overrideContent) {
                    $files[$overridePath] = $overrideContent;
                }
            }
            if (isset($omitFiles[$pkgKey]) && is_array($omitFiles[$pkgKey])) {
                foreach ($omitFiles[$pkgKey] as $omittedPath) {
                    unset($files[$omittedPath]);
                }
            }

            if (isset($rawArchiveOverrides[$pkgKey]) && is_string($rawArchiveOverrides[$pkgKey])) {
                $tgz = $rawArchiveOverrides[$pkgKey];
                $tar = '';
            } else {
                $tar = $this->buildTarFromEntries($this->regularEntries($files));
                $tgz = $this->gzipBytes($tar);
            }

            $unpackedContentBytes = 0;
            foreach ($files as $content) {
                $unpackedContentBytes += strlen($content);
            }

            $dist = [
                'tarball' => $endpoint->expectedTarballUrl($package, $version),
                'integrity' => 'sha512-' . base64_encode(hash('sha512', $tgz, true)),
            ];
            if (!$omitManifestCounts) {
                $dist['fileCount'] = count($files);
                $dist['unpackedSize'] = $unpackedContentBytes;
            }

            $manifestData = [
                'name' => $pkgKey,
                'version' => $version,
                'cldrVersion' => $cldrVersion,
                'license' => CldrPackageManifest::REQUIRED_LICENSE,
                'dist' => $dist,
            ];
            if ($package->requiresCorePeer()) {
                $manifestData['peerDependencies'] = [CldrPackage::Core->value => $version];
            }
            if (isset($manifestOverrides[$pkgKey]) && is_array($manifestOverrides[$pkgKey])) {
                $manifestData = $this->mergeAssociative($manifestData, $manifestOverrides[$pkgKey]);
            }

            $manifestJson = $this->encodeJson($manifestData);
            $routes[$endpoint->manifestPath($package)] = $this->httpResponse(HttpConstants::HTTP_OK, $manifestJson);
            $routes[$endpoint->archivePath($package, $version)] = $this->httpResponse(HttpConstants::HTTP_OK, $tgz);

            $packages[$pkgKey] = [
                'manifestJson' => $manifestJson,
                'tgz' => $tgz,
                'tar' => $tar,
                'tarBytes' => strlen($tar),
                'files' => $files,
            ];
        }

        return [
            'routes' => $routes,
            'packages' => $packages,
        ];
    }

    /**
     * Builds minimal valid CLDR JSON files for a single package.
     *
     * @param CldrPackage $package Target package
     * @param string $version Release version tag embedded in test labels
     * @param list<string> $languages Language codes for cldr-localenames-full
     * @return array<string, string> Archive path to JSON content map
     */
    private function defaultPackageDataFiles(CldrPackage $package, string $version, array $languages): array
    {
        if ($package === CldrPackage::Core) {
            return [
                'package/supplemental/territoryContainment.json' => $this->encodeJson([
                    'supplemental' => [
                        'territoryContainment' => [
                            'UN' => ['_contains' => ['DE', 'US'], '_grouping' => 'true'],
                        ],
                    ],
                ]),
                'package/supplemental/currencyData.json' => $this->encodeJson([
                    'supplemental' => [
                        'currencyData' => [
                            'region' => [
                                'DE' => [['EUR' => ['_from' => '2002-01-01']]],
                                'US' => [['USD' => ['_from' => '1792-01-01']]],
                            ],
                        ],
                    ],
                ]),
            ];
        }

        if ($package === CldrPackage::Numbers) {
            return [
                'package/main/en/currencies.json' => $this->encodeJson([
                    'main' => [
                        'en' => [
                            'numbers' => [
                                'currencies' => [
                                    'EUR' => ['displayName' => 'Euro', 'symbol' => '€'],
                                    'USD' => ['displayName' => 'US Dollar', 'symbol' => '$'],
                                ],
                            ],
                        ],
                    ],
                ]),
            ];
        }

        $files = [];
        foreach ($languages as $lang) {
            $files["package/main/{$lang}/territories.json"] = $this->encodeJson([
                'main' => [
                    $lang => [
                        'localeDisplayNames' => [
                            'territories' => [
                                'DE' => "Germany ({$lang}/{$version})",
                                'US' => "United States ({$lang}/{$version})",
                            ],
                        ],
                    ],
                ],
            ]);
            $files["package/main/{$lang}/languages.json"] = $this->encodeJson([
                'main' => [
                    $lang => [
                        'localeDisplayNames' => [
                            'languages' => [
                                'en' => "English ({$lang}/{$version})",
                                'de' => "German ({$lang}/{$version})",
                            ],
                        ],
                    ],
                ],
            ]);
        }

        return $files;
    }

    /**
     * Creates a fetcher backed by local socket-pair AsyncHttpClient instances.
     *
     * @param CldrRegistryEndpoint $endpoint Fixed registry endpoint
     * @param ?list<string> $languageCodes Language codes to request, or null for all built-in codes
     * @param array<string, string|array<string, mixed>> $routes Route response map (verified by reference)
     * @param ?CldrFetchLimits $limits Optional lowered limits
     * @param ?Closure(): float $clock Optional controlled monotonic clock
     * @param ?list<string> $requestedPaths Output list of paths passed to the client factory
     * @param ?list<SocketPairCldrHttpClient> $createdClients Output list of created clients
     * @param ?Closure(SocketPairCldrHttpClient, string): void $onClientCreated Optional client hook
     * @return CldrReleaseFetcher Configured fetcher instance
     */
    private function createFetcher(
        CldrRegistryEndpoint $endpoint,
        ?array $languageCodes,
        array $routes,
        ?CldrFetchLimits $limits = null,
        ?Closure $clock = null,
        ?array &$requestedPaths = null,
        ?array &$createdClients = null,
        ?Closure $onClientCreated = null,
    ): CldrReleaseFetcher {
        $requestedPaths ??= [];
        $createdClients ??= [];

        $clientFactory = function (CldrRegistryEndpoint $factoryEndpoint, string $path) use (
            &$requestedPaths,
            &$createdClients,
            $onClientCreated,
            $routes,
        ): AsyncHttpClient {
            $requestedPaths[] = $path;
            $client = new SocketPairCldrHttpClient($factoryEndpoint->host, $factoryEndpoint->port, $path, $factoryEndpoint->useTls);
            if (isset($routes[$path]) && is_array($routes[$path]) && ($routes[$path]['mode'] ?? null) === 'fail_connect') {
                $client->failConnect = true;
            }
            if ($onClientCreated !== null) {
                $onClientCreated($client, $path);
            }
            $this->trackedClients[] = $client;
            $createdClients[] = $client;

            return $client;
        };

        return new CldrReleaseFetcher($endpoint, $languageCodes, $limits, $clientFactory, $clock);
    }

    /**
     * Drives a fetcher over local socket pairs until advance() returns Succeeded or Failed.
     *
     * @param CldrReleaseFetcher $fetcher Fetcher under test
     * @param array<string, string|array<string, mixed>> $routes Route table keyed by HTTP path
     * @param ?Closure(CatalogUpdateStep, CldrReleaseFetcher): void $afterStep Optional observer called after every step
     * @return CatalogUpdateStep Terminal step outcome
     */
    private function driveToTerminal(
        CldrReleaseFetcher $fetcher,
        array $routes,
        ?Closure $afterStep = null,
    ): CatalogUpdateStep {
        $steps = 0;
        while (true) {
            $step = $fetcher->advance();
            $steps++;

            if ($afterStep !== null) {
                $afterStep($step, $fetcher);
            }

            if ($step !== CatalogUpdateStep::Pending) {
                return $step;
            }

            $this->pumpTrackedPeers($routes);
            $this->assertLessThan(self::MAX_DRIVE_STEPS, $steps, 'Fetcher did not reach a terminal state within step budget');
        }
    }

    /**
     * Drives a fetcher over local socket pairs while $condition returns true.
     *
     * @param CldrReleaseFetcher $fetcher Fetcher under test
     * @param array<string, string|array<string, mixed>> $routes Route table keyed by HTTP path
     * @param Closure(CldrReleaseFetcher): bool $condition Continuation predicate
     */
    private function driveWhile(
        CldrReleaseFetcher $fetcher,
        array $routes,
        Closure $condition,
    ): void {
        $steps = 0;
        while ($condition($fetcher)) {
            $step = $fetcher->advance();
            $steps++;
            $this->assertSame(CatalogUpdateStep::Pending, $step);
            $this->pumpTrackedPeers($routes);
            $this->assertLessThan(self::MAX_DRIVE_STEPS, $steps, 'Condition did not settle within step budget');
        }
    }

    /**
     * Non-blockingly serves pending HTTP requests on all open socket-pair server ends.
     *
     * @param array<string, string|array<string, mixed>> $routes Scripted responses keyed by request path
     */
    private function pumpTrackedPeers(array $routes): void
    {
        foreach ($this->trackedClients as $client) {
            $peer = $client->peer;
            if (!is_resource($peer)) {
                continue;
            }

            if (!$client->responseSelected) {
                $chunk = $this->readWithoutWarning($peer);
                if (is_string($chunk) && $chunk !== '') {
                    $client->requestBuffer .= $chunk;
                }

                if (!str_contains($client->requestBuffer, HttpConstants::HTTP_DELIMITER)) {
                    continue;
                }

                $requestLine = strtok($client->requestBuffer, HttpConstants::HTTP_LINE_SEPARATOR);
                $this->assertIsString($requestLine);
                $parts = explode(' ', $requestLine);
                $this->assertGreaterThanOrEqual(2, count($parts));
                $requestPath = $parts[1];
                $this->assertArrayHasKey($requestPath, $routes, "Unexpected request path '{$requestPath}'");

                $client->responseSelected = true;
                $spec = $routes[$requestPath];
                if (is_array($spec)) {
                    $mode = $spec['mode'] ?? 'raw';
                    if ($mode === 'close_immediately') {
                        $client->closePeer();
                        continue;
                    }
                    if ($mode === 'hold_open') {
                        $client->holdOpen = true;
                        continue;
                    }
                    if (array_key_exists('bytes', $spec) && is_string($spec['bytes'])) {
                        $client->pendingWrite = $spec['bytes'];
                    }
                } else {
                    $client->pendingWrite = $spec;
                }
            }

            if ($client->holdOpen) {
                continue;
            }

            if ($client->pendingWrite !== '') {
                $written = $this->writeWithoutWarning($peer, $client->pendingWrite);
                if ($written === false) {
                    $client->closePeer();
                    continue;
                }
                if ($written > 0) {
                    $client->pendingWrite = substr($client->pendingWrite, $written);
                }
            }

            if ($client->pendingWrite === '') {
                $client->closePeer();
            }
        }
    }

    /**
     * Runs a fetch attempt and asserts the exact CldrReleaseException failure fields.
     *
     * @param CldrRegistryEndpoint $endpoint Fixed registry endpoint
     * @param list<string> $languages Requested language codes
     * @param array<string, string|array<string, mixed>> $routes Route table
     * @param CldrFailureKind $expectedKind Expected failure category
     * @param CldrFailureCode $expectedCode Expected failure code
     * @param ?CldrPackage $expectedPackage Expected failing package or null
     * @param ?CldrFetchLimits $limits Optional lowered limits
     */
    private function assertReleaseFailure(
        CldrRegistryEndpoint $endpoint,
        array $languages,
        array $routes,
        CldrFailureKind $expectedKind,
        CldrFailureCode $expectedCode,
        ?CldrPackage $expectedPackage,
        ?CldrFetchLimits $limits = null,
    ): void {
        $fetcher = $this->createFetcher($endpoint, $languages, $routes, $limits);
        $step = $this->driveToTerminal($fetcher, $routes);

        $this->assertSame(CatalogUpdateStep::Failed, $step);
        $failure = $fetcher->failure();
        $this->assertNotNull($failure);
        $this->assertSame($expectedKind, $failure->kind);
        $this->assertSame($expectedCode, $failure->failureCode);
        $this->assertSame($expectedPackage, $failure->package);
        $this->assertThrowsLogicException(static fn() => $fetcher->result());
    }

    /**
     * Asserts that CldrRegistryEndpoint::standGateway() throws Corrupt / StandEndpointForbidden.
     *
     * @param string $testKey Candidate test key
     * @return CldrReleaseException Caught refusal exception
     */
    private function assertStandGatewayForbidden(string $testKey): CldrReleaseException
    {
        $caught = null;
        try {
            CldrRegistryEndpoint::standGateway($testKey);
        } catch (CldrReleaseException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'Expected CldrRegistryEndpoint::standGateway() to fail');
        $this->assertSame(CldrFailureKind::Corrupt, $caught->kind);
        $this->assertSame(CldrFailureCode::StandEndpointForbidden, $caught->failureCode);
        $this->assertNull($caught->package);

        return $caught;
    }

    /**
     * Asserts that the client end of a local socket pair has closed its connection.
     *
     * @param SocketPairCldrHttpClient $client Client whose peer socket is inspected
     */
    private function assertPeerClosed(SocketPairCldrHttpClient $client): void
    {
        $peer = $client->peer;
        if (!is_resource($peer)) {
            return;
        }

        for ($i = 0; $i < 16; $i++) {
            $data = $this->readWithoutWarning($peer);
            if ($data === '' && feof($peer)) {
                return;
            }
            if ($data === false) {
                return;
            }
        }

        $this->fail('Expected client end of the local socket pair to be closed');
    }

    /**
     * Asserts that the callable throws InvalidArgumentException.
     *
     * @param Closure(): mixed $callback Operation expected to throw
     */
    private function assertThrowsInvalidArgument(Closure $callback): void
    {
        $thrown = null;
        try {
            $callback();
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(InvalidArgumentException::class, $thrown);
    }

    /**
     * Asserts that the callable throws LogicException.
     *
     * @param Closure(): mixed $callback Operation expected to throw
     */
    private function assertThrowsLogicException(Closure $callback): void
    {
        $thrown = null;
        try {
            $callback();
        } catch (LogicException $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(LogicException::class, $thrown);
    }

    /**
     * Converts a path-to-content map into regular-file tar entry descriptors.
     *
     * @param array<string, string> $files Archive path to raw body map
     * @return list<array{name: string, prefix: string, typeflag: string, linkname: string, body: string}> Tar entries
     */
    private function regularEntries(array $files): array
    {
        $entries = [];
        foreach ($files as $path => $body) {
            $entries[] = [
                'name' => $path,
                'prefix' => '',
                'typeflag' => '0',
                'linkname' => '',
                'body' => $body,
            ];
        }

        return $entries;
    }

    /**
     * Assembles a POSIX ustar/PAX tar stream ending with two zero blocks.
     *
     * @param list<array{
     *     name: string,
     *     prefix: string,
     *     typeflag: string,
     *     linkname: string,
     *     body: string,
     *     headerSizeOverride?: int
     * }> $entries Ordered archive entries
     * @return string Uncompressed tar stream
     */
    private function buildTarFromEntries(array $entries): string
    {
        $tar = '';
        foreach ($entries as $entry) {
            $body = $entry['body'];
            $bodySize = strlen($body);
            $headerSize = array_key_exists('headerSizeOverride', $entry) ? $entry['headerSizeOverride'] : $bodySize;
            $tar .= $this->buildTarHeader(
                $entry['name'],
                $headerSize,
                $entry['typeflag'],
                $entry['linkname'],
                $entry['prefix'],
            );
            if ($bodySize > 0) {
                $tar .= $body;
                $pad = (self::TAR_BLOCK_BYTES - ($bodySize % self::TAR_BLOCK_BYTES)) % self::TAR_BLOCK_BYTES;
                if ($pad > 0) {
                    $tar .= str_repeat("\0", $pad);
                }
            }
        }

        return $tar . str_repeat("\0", self::TAR_END_ZERO_BLOCKS * self::TAR_BLOCK_BYTES);
    }

    /**
     * Builds a 512-byte POSIX ustar tar header block with valid octal checksum.
     *
     * @param string $name Header name field (up to 100 bytes)
     * @param int $size Declared octal size field
     * @param string $typeflag Single-byte tar typeflag
     * @param string $linkname Optional link target name
     * @param string $prefix Optional ustar path prefix (up to 155 bytes)
     * @return string 512-byte tar header block
     */
    private function buildTarHeader(
        string $name,
        int $size,
        string $typeflag = '0',
        string $linkname = '',
        string $prefix = '',
    ): string {
        $header = str_pad(pack(
            'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155',
            $name,
            '0000644',
            '0000000',
            '0000000',
            sprintf('%011o', $size),
            '00000000000',
            '        ',
            $typeflag,
            $linkname,
            "ustar\0",
            '00',
            '',
            '',
            '0000000',
            '0000000',
            $prefix,
        ), self::TAR_BLOCK_BYTES, "\0");

        $bytes = unpack('C*', $header);
        $this->assertIsArray($bytes);
        $checksum = sprintf("%06o\0 ", array_sum($bytes));

        return substr_replace($header, $checksum, self::TAR_CHECKSUM_OFFSET, strlen($checksum));
    }

    /**
     * Encodes one PAX extended header record ("<length> <key>=<value>\n").
     *
     * @param string $key PAX keyword
     * @param string $value PAX attribute value
     * @return string Encoded PAX record
     */
    private function paxRecord(string $key, string $value): string
    {
        $tail = " {$key}={$value}\n";
        $length = strlen($tail) + 1;
        while (strlen((string)$length) + strlen($tail) !== $length) {
            $length = strlen((string)$length) + strlen($tail);
        }

        return "{$length}{$tail}";
    }

    /**
     * Compresses raw bytes with gzip framing.
     *
     * @param string $raw Uncompressed payload
     * @return string Gzip-compressed archive bytes
     */
    private function gzipBytes(string $raw): string
    {
        $compressed = gzencode($raw);
        $this->assertIsString($compressed);

        return $compressed;
    }

    /**
     * Encodes structured fixture data as UTF-8 JSON.
     *
     * @param array<string, mixed> $data Structured array
     * @return string Encoded JSON string
     */
    private function encodeJson(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Builds a raw HTTP/1.1 response with exact Content-Length.
     *
     * @param int $statusCode HTTP status code
     * @param string $body Raw response body
     * @return string Complete HTTP response message
     */
    private function httpResponse(int $statusCode, string $body): string
    {
        return HttpConstants::HTTP_VERSION . " {$statusCode} Test" . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONTENT_LENGTH . ': ' . strlen($body) . HttpConstants::HTTP_LINE_SEPARATOR
            . HttpConstants::HEADER_CONNECTION . ': ' . HttpConstants::CONNECTION_VALUE_CLOSE
            . HttpConstants::HTTP_DELIMITER
            . $body;
    }

    /**
     * Recursively merges associative array overrides while replacing list or scalar values wholesale.
     *
     * @param array<string, mixed> $base Base map
     * @param array<string, mixed> $override Override map
     * @return array<string, mixed> Merged map
     */
    private function mergeAssociative(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (
                array_key_exists($key, $base)
                && is_array($base[$key])
                && is_array($value)
                && $value !== []
                && !array_is_list($value)
            ) {
                $base[$key] = $this->mergeAssociative($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * Reads from a non-blocking peer socket while silencing EPIPE/ECONNRESET warnings.
     *
     * @param resource $socket Peer socket resource
     * @return string|false Bytes read, empty string when nothing ready or EOF, or false on error
     */
    private function readWithoutWarning($socket): string|false
    {
        set_error_handler(static fn(): bool => true);
        try {
            return fread($socket, 8192);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Writes to a non-blocking peer socket while silencing broken-pipe warnings when the client closes early.
     *
     * @param resource $socket Peer socket resource
     * @param string $data Bytes to write
     * @return int|false Bytes written or false on write failure
     */
    private function writeWithoutWarning($socket, string $data): int|false
    {
        set_error_handler(static fn(): bool => true);
        try {
            return fwrite($socket, $data);
        } finally {
            restore_error_handler();
        }
    }
}

/**
 * Local Unix socket-pair AsyncHttpClient subclass used by CldrReleaseFetcherTest.
 */
final class SocketPairCldrHttpClient extends AsyncHttpClient
{
    /** @var ?resource Server end of the local socket pair */
    public $peer = null;

    /** @var int Number of times reset() was invoked on this client */
    public int $resetCount = 0;

    /** @var bool Whether establishSocket() should simulate a connect failure */
    public bool $failConnect = false;

    /** @var ?Throwable Optional unexpected exception thrown on the next tick() */
    public ?Throwable $throwOnTick = null;

    /** @var ?Closure(): void Optional callback invoked immediately after startNewRequest() opens the socket */
    public ?Closure $onStartRequest = null;

    /** @var string Accumulated raw HTTP request bytes read from the server peer */
    public string $requestBuffer = '';

    /** @var bool Whether the test pump has matched the HTTP request target to a route */
    public bool $responseSelected = false;

    /** @var bool Whether the server peer intentionally holds the connection open without responding */
    public bool $holdOpen = false;

    /** @var string Remaining raw HTTP response bytes awaiting non-blocking write to the server peer */
    public string $pendingWrite = '';

    /**
     * Starts a request and invokes the optional post-connect callback before returning.
     *
     * @param float $currentTimeMs Current time in milliseconds
     */
    public function startNewRequest(float $currentTimeMs): void
    {
        parent::startNewRequest($currentTimeMs);

        if ($this->onStartRequest !== null) {
            ($this->onStartRequest)();
        }
    }

    /**
     * Advances the HTTP state machine or raises an injected unexpected exception.
     *
     * @param float $currentTimeMs Current time in milliseconds
     */
    public function tick(float $currentTimeMs): void
    {
        if ($this->throwOnTick !== null) {
            $exception = $this->throwOnTick;
            $this->throwOnTick = null;

            throw $exception;
        }

        parent::tick($currentTimeMs);
    }

    /**
     * Tracks cleanup invocations and delegates socket closing to AsyncHttpClient::reset().
     */
    public function reset(): void
    {
        $this->resetCount++;
        parent::reset();
    }

    /**
     * Closes the test server end of the local socket pair if still open.
     */
    public function closePeer(): void
    {
        if (is_resource($this->peer)) {
            fclose($this->peer);
        }
        $this->peer = null;
    }

    /**
     * Creates a non-blocking local Unix socket pair or simulates a socket connect failure.
     *
     * @return resource|false Client socket resource, or false on simulated failure
     */
    protected function establishSocket()
    {
        if ($this->failConnect) {
            return false;
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if (!is_array($pair)) {
            return false;
        }

        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);
        $this->peer = $pair[1];

        return $pair[0];
    }

    /**
     * Marks TLS immediately ready over the in-memory socket pair.
     *
     * @param ?string $warning Unused warning output parameter
     * @return int|bool Always true on the local socket pair
     */
    protected function enableCrypto(?string &$warning): int|bool
    {
        return true;
    }
}

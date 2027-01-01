<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

use Closure;
use HashContext;
use Hilos\API\AsyncHttpClient;
use Hilos\API\Exception\AsyncHttpBusyException;
use Hilos\API\Exception\AsyncHttpException;
use Hilos\API\Exception\AsyncHttpMalformedResponseException;
use Hilos\API\Exception\AsyncHttpResponseTooLargeException;
use Hilos\API\Exception\AsyncHttpResultUnavailableException;
use Hilos\API\Exception\AsyncHttpStatusException;
use Hilos\API\Exception\AsyncHttpTimeoutException;
use Hilos\API\Exception\AsyncHttpTlsHandshakeException;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\I18n\Catalog\BuiltInI18nCatalog;
use Hilos\I18n\Exception\CldrReleaseException;
use Hilos\I18n\Update\CatalogUpdateStep;
use Hilos\Socket\SocketException;
use JsonException;
use stdClass;
use Throwable;

/**
 * Step-budgeted non-blocking fetcher for one agreed Unicode CLDR JSON release.
 *
 * Fetches and validates cldr-core, cldr-localenames-full, and cldr-numbers-full in fixed order
 * using bounded HTTP responses, chunked SHA-512 verification, streaming in-memory tar extraction,
 * strict package manifest, Unicode License v3, and JSON object checks, and monotonic millisecond
 * deadlines without blocking I/O, disk writes, or child processes.
 *
 * All state lives only on the per-attempt instance (transient worker-local buffer; no durable DB,
 * shared RT, or static storage is needed).
 *
 * CldrCatalogSelector reads the resulting CldrReleaseBundle for country selection.
 * SCAFFOLD: no production caller yet — HIL-2962 will drive this fetcher from the catalog update
 * work contract. HIL-2950 adds currency selection from the same bundle.
 */
final class CldrReleaseFetcher
{
    private const int STAGE_FETCH_MANIFEST = 0;
    private const int STAGE_VALIDATE_MANIFEST = 1;
    private const int STAGE_FETCH_ARCHIVE = 2;
    private const int STAGE_HASH_ARCHIVE = 3;
    private const int STAGE_EXTRACT_ARCHIVE = 4;
    private const int STAGE_VALIDATE_PACKAGE_METADATA = 5;
    private const int STAGE_VALIDATE_DOCUMENTS = 6;

    private const int TARGET_TERRITORY_CONTAINMENT = 0;
    private const int TARGET_CURRENCY_DATA = 1;
    private const int TARGET_ENGLISH_CURRENCIES = 2;
    private const int TARGET_TERRITORIES = 3;
    private const int TARGET_LANGUAGES = 4;

    private const string DOC_FIELD_PATH = 'path';
    private const string DOC_FIELD_OBJECT_PATH = 'objectPath';
    private const string DOC_FIELD_TARGET = 'target';
    private const string DOC_FIELD_LANGUAGE = 'language';

    private const string PATH_PACKAGE_JSON = 'package/package.json';
    private const string PATH_LICENSE = 'package/LICENSE';
    private const string PATH_TERRITORY_CONTAINMENT = 'package/supplemental/territoryContainment.json';
    private const string PATH_CURRENCY_DATA = 'package/supplemental/currencyData.json';
    private const string PATH_ENGLISH_CURRENCIES = 'package/main/en/currencies.json';

    private const string HASH_ALGORITHM = 'sha512';
    private const string SYNTHETIC_STAND_LICENSE = "Synthetic stand data, separate from the Unicode CLDR distribution.\n";
    private const string SPDX_PREFIX = 'SPDX-License-Identifier:';
    private const string REQUIRED_SPDX_LINE = 'SPDX-License-Identifier: Unicode-3.0';

    private const string LICENSE_HEADER_PATTERN = '/^(?i:UNICODE LICENSE V3) (?i:COPYRIGHT AND PERMISSION NOTICE) '
        . 'Copyright (?:(?:©|\([cC]\)) )?[0-9]{4}(?: ?[-–] ?[0-9]{4})? Unicode, Inc\. /u';

    private const string UNICODE_LICENSE_V3_BODY = <<<'TEXT'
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
TEXT;

    private readonly CldrRegistryEndpoint $endpoint;

    /** @var list<string> Ordered unique built-in language codes requested for this attempt */
    private readonly array $languageCodes;

    private readonly CldrFetchLimits $limits;

    /** @var ?Closure(CldrRegistryEndpoint, string): AsyncHttpClient Optional HTTP client factory */
    private readonly ?Closure $clientFactory;

    /** @var ?Closure(): float Optional monotonic millisecond clock */
    private readonly ?Closure $clock;

    /** @var list<CldrPackage> Fixed package processing order */
    private readonly array $packages;

    private CatalogUpdateStep $step = CatalogUpdateStep::Pending;
    private CldrFetchPhase $phase = CldrFetchPhase::Fetching;
    private int $stage = self::STAGE_FETCH_MANIFEST;
    private int $packageIndex = 0;
    private bool $terminated = false;

    private ?float $attemptStartedAtMs = null;
    private ?float $activeRequestStartedAtMs = null;
    private ?float $activeRequestTimeoutMs = null;
    private ?AsyncHttpClient $activeClient = null;

    private ?string $selectedVersion = null;
    private ?CldrReleaseException $failure = null;
    private ?CldrReleaseBundle $bundle = null;

    /** @var array<string, CldrPackageManifest> Validated latest manifests keyed by CldrPackage::value */
    private array $manifests = [];

    private ?string $pendingBody = null;
    private ?HashContext $hashContext = null;
    private int $hashOffset = 0;
    private ?CldrTarExtractor $extractor = null;
    private int $currentArchiveParsedBytes = 0;
    private int $totalUnpackedBytes = 0;
    private int $totalSelectedBytes = 0;

    /** @var array<string, string> Extracted wanted files of the current archive */
    private array $currentExtractedFiles = [];

    /**
     * @var list<array{path: string, objectPath: list<string>, target: int, language: ?string}>
     *     Ordered required JSON documents of the current package awaiting validation
     */
    private array $pendingDocuments = [];

    private int $documentIndex = 0;

    /** @var array<string, string> Unmodified validated package/LICENSE texts keyed by CldrPackage::value */
    private array $licenseNotices = [];

    private ?string $territoryContainmentJson = null;
    private ?string $currencyDataJson = null;
    private ?string $englishCurrenciesJson = null;

    /** @var array<string, string> Validated main/<lang>/territories.json raw strings by language code */
    private array $territoriesJsonByLanguage = [];

    /** @var array<string, string> Validated main/<lang>/languages.json raw strings by language code */
    private array $languagesJsonByLanguage = [];

    private int $hashedBytes = 0;
    private int $unpackedBytes = 0;
    private int $validatedDocuments = 0;

    /**
     * @param ?CldrRegistryEndpoint $endpoint Fixed registry endpoint, or null for production npm registry
     * @param ?array<array-key, mixed> $languageCodes Known installation language codes, or null for all built-in languages
     * @param ?CldrFetchLimits $limits Time, size, entry, and step limits, or null for production defaults
     * @param ?Closure(CldrRegistryEndpoint, string): AsyncHttpClient $clientFactory Optional HTTP client factory for tests
     * @param ?Closure(): float $clock Optional monotonic millisecond clock for tests
     * @throws InvalidArgumentException When languageCodes is empty, contains non-strings, or names an unknown language
     */
    public function __construct(
        ?CldrRegistryEndpoint $endpoint = null,
        ?array $languageCodes = null,
        ?CldrFetchLimits $limits = null,
        ?Closure $clientFactory = null,
        ?Closure $clock = null,
    ) {
        $this->endpoint = $endpoint ?? CldrRegistryEndpoint::npm();
        $this->languageCodes = self::resolveLanguageCodes($languageCodes);
        $this->limits = $limits ?? CldrFetchLimits::defaults();
        $this->clientFactory = $clientFactory;
        $this->clock = $clock;
        $this->packages = CldrPackage::ordered();
    }

    /**
     * Executes one short non-blocking step of the CLDR release fetch attempt.
     *
     * @return CatalogUpdateStep Current step outcome (Pending, Succeeded, or Failed)
     * @throws LogicException When called after premature close() or an unexpected failure, or when a callback violates invariants
     */
    public function advance(): CatalogUpdateStep
    {
        if ($this->step === CatalogUpdateStep::Succeeded || $this->step === CatalogUpdateStep::Failed) {
            return $this->step;
        }
        if ($this->terminated) {
            throw new LogicException('Cannot advance CLDR release fetcher after close() or an unexpected failure');
        }

        try {
            return $this->runAdvance();
        } catch (CldrReleaseException $e) {
            $this->fail($e);

            return CatalogUpdateStep::Failed;
        } catch (Throwable $e) {
            $this->terminateOnUnexpectedFailure();

            throw $e;
        }
    }

    /**
     * Returns the current observable phase of this fetch attempt.
     *
     * @return CldrFetchPhase Fetching or Validating
     */
    public function phase(): CldrFetchPhase
    {
        return $this->phase;
    }

    /**
     * Returns the agreed CLDR release version once all three latest manifests match.
     *
     * Remains available even after a later failure, unexpected exception, or close().
     *
     * @return ?string Agreed release version, or null before version agreement
     */
    public function selectedVersion(): ?string
    {
        return $this->selectedVersion;
    }

    /**
     * Returns the typed release failure recorded when advance() ends in Failed.
     *
     * @return ?CldrReleaseException Typed failure, or null when not failed
     */
    public function failure(): ?CldrReleaseException
    {
        return $this->failure;
    }

    /**
     * Returns the validated release bundle once advance() has returned Succeeded.
     *
     * @return CldrReleaseBundle Complete validated CLDR release bundle
     * @throws LogicException When the fetch attempt has not reached Succeeded
     */
    public function result(): CldrReleaseBundle
    {
        if ($this->step !== CatalogUpdateStep::Succeeded || $this->bundle === null) {
            throw new LogicException('CLDR release bundle is available only after advance() returns Succeeded');
        }

        return $this->bundle;
    }

    /**
     * Releases any active HTTP client and all intermediate buffers without restarting work.
     *
     * Safe to call repeatedly. Preserves selectedVersion() and failure().
     */
    public function close(): void
    {
        $this->releaseClient();
        $this->releaseIntermediateBuffers();

        if ($this->step === CatalogUpdateStep::Pending) {
            $this->terminated = true;
        }
    }

    /**
     * Returns cumulative compressed archive bytes fed into SHA-512 verification so far.
     *
     * @return int Verified SHA-512 input byte count
     */
    public function hashedBytes(): int
    {
        return $this->hashedBytes;
    }

    /**
     * Returns cumulative unpacked tar bytes parsed across archives so far.
     *
     * @return int Parsed unpacked tar byte count
     */
    public function unpackedBytes(): int
    {
        return $this->unpackedBytes;
    }

    /**
     * Returns how many required JSON documents have passed strict object validation so far.
     *
     * @return int Validated JSON document count
     */
    public function validatedDocuments(): int
    {
        return $this->validatedDocuments;
    }

    /**
     * @param ?array<array-key, mixed> $requested Optional caller-supplied language codes
     * @return list<string> Ordered unique built-in language codes
     * @throws InvalidArgumentException When requested is empty, contains non-strings, or names an unknown language
     */
    private static function resolveLanguageCodes(?array $requested): array
    {
        $builtIn = [];
        $allBuiltIn = [];
        foreach (BuiltInI18nCatalog::languages() as $language) {
            if (!isset($builtIn[$language->code])) {
                $builtIn[$language->code] = true;
                $allBuiltIn[] = $language->code;
            }
        }

        if ($requested === null) {
            return $allBuiltIn;
        }

        if ($requested === []) {
            throw new InvalidArgumentException('CLDR language code list must not be empty');
        }

        $seen = [];
        $selected = [];
        foreach ($requested as $code) {
            if (!is_string($code) || !isset($builtIn[$code])) {
                throw new InvalidArgumentException('CLDR language codes must be known strings from BuiltInI18nCatalog');
            }
            if (!isset($seen[$code])) {
                $seen[$code] = true;
                $selected[] = $code;
            }
        }

        return $selected;
    }

    /**
     * @param string $text Valid UTF-8 text
     * @param CldrPackage $package Package being validated
     * @return string Text with line breaks and whitespace runs collapsed to single spaces
     * @throws CldrReleaseException When UTF-8 whitespace normalization fails
     */
    private static function normalizeWhitespace(string $text, CldrPackage $package): string
    {
        $unix = str_replace(["\r\n", "\r"], "\n", $text);
        $collapsed = preg_replace('/\s+/u', ' ', trim($unix));
        if (!is_string($collapsed)) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsupportedLicense,
                $package,
                'Archive package/LICENSE could not be normalized as UTF-8 text',
            );
        }

        return $collapsed;
    }

    /**
     * @return CatalogUpdateStep Step result after executing the active stage
     * @throws CldrReleaseException When fetching, deadlines, integrity, unpacking, license, or JSON validation fails
     * @throws LogicException When internal state or an injected callback violates invariants
     */
    private function runAdvance(): CatalogUpdateStep
    {
        $stepStartMs = $this->nowMs();
        if ($this->attemptStartedAtMs === null) {
            $this->attemptStartedAtMs = $stepStartMs;
        }

        $this->assertTotalDeadlineNotExceeded($stepStartMs);

        return match ($this->stage) {
            self::STAGE_FETCH_MANIFEST => $this->stepFetchManifest($stepStartMs),
            self::STAGE_VALIDATE_MANIFEST => $this->stepValidateManifest(),
            self::STAGE_FETCH_ARCHIVE => $this->stepFetchArchive($stepStartMs),
            self::STAGE_HASH_ARCHIVE => $this->stepHashArchive(),
            self::STAGE_EXTRACT_ARCHIVE => $this->stepExtractArchive(),
            self::STAGE_VALIDATE_PACKAGE_METADATA => $this->stepValidatePackageMetadata(),
            self::STAGE_VALIDATE_DOCUMENTS => $this->stepValidateDocument(),
            default => throw new LogicException("Unknown CLDR release fetcher stage {$this->stage}"),
        };
    }

    /**
     * @param float $stepStartMs Monotonic timestamp at step entry in milliseconds
     * @return CatalogUpdateStep Pending until the current manifest is received
     * @throws CldrReleaseException When HTTP fetching or deadlines fail
     * @throws LogicException When an injected client factory or clock violates its contract
     */
    private function stepFetchManifest(float $stepStartMs): CatalogUpdateStep
    {
        $package = $this->currentPackage();

        return $this->stepHttpFetch(
            $stepStartMs,
            $package,
            $this->endpoint->manifestPath($package),
            $this->limits->manifestTimeoutMs,
            $this->limits->maxManifestBytes,
            'manifest',
            self::STAGE_VALIDATE_MANIFEST,
        );
    }

    /**
     * @return CatalogUpdateStep Pending after parsing the received manifest and optionally agreeing on V
     * @throws CldrReleaseException When manifest parsing, version agreement, or total deadline fails
     * @throws LogicException When no received manifest body is staged or the clock violates its contract
     */
    private function stepValidateManifest(): CatalogUpdateStep
    {
        $this->phase = CldrFetchPhase::Validating;
        $package = $this->currentPackage();

        if ($this->pendingBody === null) {
            throw new LogicException('Expected staged manifest body during manifest validation');
        }
        $rawJson = $this->pendingBody;
        $this->pendingBody = null;

        $manifest = CldrPackageManifest::parse($rawJson, $package, $this->endpoint, $this->limits);
        $this->manifests[$package->value] = $manifest;

        $corePackage = CldrPackage::Core;
        if ($package !== $corePackage) {
            $coreManifest = $this->manifests[$corePackage->value] ?? null;
            if ($coreManifest === null) {
                throw new LogicException('Expected validated cldr-core manifest before dependent manifest validation');
            }
            if ($manifest->version !== $coreManifest->version) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::VersionMismatch,
                    $package,
                    "Manifest version {$manifest->version} does not match {$corePackage->value} version {$coreManifest->version}",
                );
            }
        }

        $this->assertTotalDeadlineNotExceeded($this->nowMs());

        if ($this->packageIndex + 1 < count($this->packages)) {
            $this->packageIndex++;
            $this->stage = self::STAGE_FETCH_MANIFEST;

            return CatalogUpdateStep::Pending;
        }

        $this->selectedVersion = $manifest->version;
        $this->packageIndex = 0;
        $this->stage = self::STAGE_FETCH_ARCHIVE;

        return CatalogUpdateStep::Pending;
    }

    /**
     * @param float $stepStartMs Monotonic timestamp at step entry in milliseconds
     * @return CatalogUpdateStep Pending until the current archive tarball is received
     * @throws CldrReleaseException When HTTP fetching or deadlines fail
     * @throws LogicException When no version has been selected or an injected callback violates its contract
     */
    private function stepFetchArchive(float $stepStartMs): CatalogUpdateStep
    {
        if ($this->selectedVersion === null) {
            throw new LogicException('Cannot fetch CLDR archives before a release version is selected');
        }

        $package = $this->currentPackage();

        return $this->stepHttpFetch(
            $stepStartMs,
            $package,
            $this->endpoint->archivePath($package, $this->selectedVersion),
            $this->limits->archiveTimeoutMs,
            $this->limits->maxArchiveCompressedBytes,
            'archive',
            self::STAGE_HASH_ARCHIVE,
        );
    }

    /**
     * @param float $stepStartMs Monotonic timestamp at step entry in milliseconds
     * @param CldrPackage $package Package being fetched
     * @param string $path Request path under the fixed endpoint
     * @param float $timeoutMs Per-request timeout in milliseconds
     * @param int $maxResponseBytes Maximum HTTP response body bytes
     * @param string $resourceLabel Safe diagnostic label ('manifest' or 'archive')
     * @param int $nextStage Stage to enter once the HTTP body is completely received
     * @return CatalogUpdateStep Pending on normal progress
     * @throws CldrReleaseException When HTTP transport, status, size limit, or deadlines fail
     * @throws LogicException When an injected factory or clock violates its contract
     */
    private function stepHttpFetch(
        float $stepStartMs,
        CldrPackage $package,
        string $path,
        float $timeoutMs,
        int $maxResponseBytes,
        string $resourceLabel,
        int $nextStage,
    ): CatalogUpdateStep {
        $this->phase = CldrFetchPhase::Fetching;

        if ($this->activeClient === null) {
            $client = $this->createHttpClient($path, $timeoutMs, $maxResponseBytes);
            $this->activeClient = $client;
            $this->activeRequestStartedAtMs = $stepStartMs;
            $this->activeRequestTimeoutMs = $timeoutMs;

            $this->runHttpClientCall(
                static function () use ($client, $stepStartMs): void {
                    $client->startNewRequest($stepStartMs);
                },
                $package,
                $resourceLabel,
            );

            $afterConnectMs = $this->nowMs();
            $this->assertRequestDeadlineNotExceeded($afterConnectMs, $stepStartMs, $timeoutMs, $package, $resourceLabel);
            $this->assertTotalDeadlineNotExceeded($afterConnectMs);

            return CatalogUpdateStep::Pending;
        }

        if ($this->activeRequestStartedAtMs === null || $this->activeRequestTimeoutMs === null) {
            throw new LogicException('Active HTTP client is missing request deadline metadata');
        }

        $requestStartedAtMs = $this->activeRequestStartedAtMs;
        $requestTimeoutMs = $this->activeRequestTimeoutMs;
        $this->assertRequestDeadlineNotExceeded($stepStartMs, $requestStartedAtMs, $requestTimeoutMs, $package, $resourceLabel);

        $client = $this->activeClient;
        $this->runHttpClientCall(
            static function () use ($client, $stepStartMs): void {
                $client->tick($stepStartMs);
            },
            $package,
            $resourceLabel,
        );

        $receivedBody = null;
        if ($client->hasResult()) {
            $response = $this->runHttpClientCall(
                static fn() => $client->consumeResult(),
                $package,
                $resourceLabel,
            );
            $receivedBody = $response->body;
            $this->releaseClient();
        }

        $stepEndMs = $this->nowMs();
        $this->assertRequestDeadlineNotExceeded($stepEndMs, $requestStartedAtMs, $requestTimeoutMs, $package, $resourceLabel);
        $this->assertTotalDeadlineNotExceeded($stepEndMs);

        if ($receivedBody !== null) {
            $this->pendingBody = $receivedBody;
            if ($nextStage === self::STAGE_HASH_ARCHIVE) {
                $this->hashContext = hash_init(self::HASH_ALGORITHM);
                $this->hashOffset = 0;
            }
            $this->stage = $nextStage;
            $this->phase = CldrFetchPhase::Validating;
        }

        return CatalogUpdateStep::Pending;
    }

    /**
     * @return CatalogUpdateStep Pending after hashing one bounded chunk or initializing tar extraction
     * @throws CldrReleaseException When SHA-512 verification, inflator setup, or total deadline fails
     * @throws LogicException When staged archive state or the clock violates invariants
     */
    private function stepHashArchive(): CatalogUpdateStep
    {
        $this->phase = CldrFetchPhase::Validating;
        $package = $this->currentPackage();

        if ($this->pendingBody === null || $this->hashContext === null) {
            throw new LogicException('Expected staged compressed archive and hash context during archive hashing');
        }

        $bodyLength = strlen($this->pendingBody);
        $remaining = $bodyLength - $this->hashOffset;
        $chunkLength = min($this->limits->inflateInputStepBytes, $remaining);
        if ($chunkLength > 0) {
            hash_update($this->hashContext, substr($this->pendingBody, $this->hashOffset, $chunkLength));
            $this->hashOffset += $chunkLength;
            $this->hashedBytes += $chunkLength;
        }

        if ($this->hashOffset >= $bodyLength) {
            $digest = hash_final($this->hashContext, true);
            $this->hashContext = null;
            $this->hashOffset = 0;

            $manifest = $this->manifests[$package->value] ?? null;
            if ($manifest === null) {
                throw new LogicException("Missing validated manifest for package '{$package->value}'");
            }
            if (!hash_equals($manifest->integritySha512, $digest)) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::IntegrityMismatch,
                    $package,
                    "Archive SHA-512 digest does not match manifest dist.integrity for version {$manifest->version}",
                );
            }

            $compressedArchive = $this->pendingBody;
            $this->pendingBody = null;

            try {
                $this->extractor = new CldrTarExtractor(
                    $package,
                    $compressedArchive,
                    $this->wantedPathsForPackage($package),
                    $this->limits,
                    $this->totalUnpackedBytes,
                    $this->totalSelectedBytes,
                );
            } catch (InvalidArgumentException $e) {
                throw new LogicException('Internal CLDR tar extractor initialization failed', 0, $e);
            }

            $this->currentArchiveParsedBytes = 0;
            $this->stage = self::STAGE_EXTRACT_ARCHIVE;
        }

        $this->assertTotalDeadlineNotExceeded($this->nowMs());

        return CatalogUpdateStep::Pending;
    }

    /**
     * @return CatalogUpdateStep Pending after one streaming extraction step
     * @throws CldrReleaseException When decompression, tar validation, resource ceilings, or total deadline fails
     * @throws LogicException When no tar extractor is active or the clock violates invariants
     */
    private function stepExtractArchive(): CatalogUpdateStep
    {
        $this->phase = CldrFetchPhase::Validating;

        if ($this->extractor === null) {
            throw new LogicException('Expected active tar extractor during archive extraction');
        }

        $done = $this->extractor->advanceStep();
        $parsedNow = $this->extractor->unpackedBytesParsed();
        $this->unpackedBytes += $parsedNow - $this->currentArchiveParsedBytes;
        $this->currentArchiveParsedBytes = $parsedNow;

        if ($done) {
            $this->totalUnpackedBytes += $this->extractor->unpackedBytesRead();
            $this->totalSelectedBytes += $this->extractor->selectedBytesAdded();
            $this->currentExtractedFiles = $this->extractor->extractedFiles();
            $this->extractor->close();
            $this->extractor = null;
            $this->currentArchiveParsedBytes = 0;
            $this->stage = self::STAGE_VALIDATE_PACKAGE_METADATA;
        }

        $this->assertTotalDeadlineNotExceeded($this->nowMs());

        return CatalogUpdateStep::Pending;
    }

    /**
     * @return CatalogUpdateStep Pending after checking package/package.json, package/LICENSE, and required file presence
     * @throws CldrReleaseException When required files are missing, metadata or license fails validation, or total deadline expires
     * @throws LogicException When no version is selected or the clock violates invariants
     */
    private function stepValidatePackageMetadata(): CatalogUpdateStep
    {
        $this->phase = CldrFetchPhase::Validating;
        $package = $this->currentPackage();

        if ($this->selectedVersion === null) {
            throw new LogicException('Expected selected version before validating package metadata');
        }

        if (!array_key_exists(self::PATH_PACKAGE_JSON, $this->currentExtractedFiles)) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MissingRequiredFile,
                $package,
                "Archive is missing required file '" . self::PATH_PACKAGE_JSON . "'",
            );
        }
        $this->validatePackageJson($package, $this->currentExtractedFiles[self::PATH_PACKAGE_JSON], $this->selectedVersion);

        if (!array_key_exists(self::PATH_LICENSE, $this->currentExtractedFiles)) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MissingRequiredFile,
                $package,
                "Archive is missing required file '" . self::PATH_LICENSE . "'",
            );
        }
        $rawLicense = $this->currentExtractedFiles[self::PATH_LICENSE];
        $this->validateLicense($package, $rawLicense);
        $this->licenseNotices[$package->value] = $rawLicense;

        unset(
            $this->currentExtractedFiles[self::PATH_PACKAGE_JSON],
            $this->currentExtractedFiles[self::PATH_LICENSE],
        );

        $documents = $this->documentsForPackage($package);
        foreach ($documents as $document) {
            $path = $document[self::DOC_FIELD_PATH];
            if (!array_key_exists($path, $this->currentExtractedFiles)) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MissingRequiredFile,
                    $package,
                    "Archive is missing required file '{$path}'",
                );
            }
        }

        $this->pendingDocuments = $documents;
        $this->documentIndex = 0;
        $this->stage = self::STAGE_VALIDATE_DOCUMENTS;

        $this->assertTotalDeadlineNotExceeded($this->nowMs());

        return CatalogUpdateStep::Pending;
    }

    /**
     * Validates exactly one required JSON document for the current package.
     *
     * @return CatalogUpdateStep Pending when more work remains, or Succeeded after the final deadline check
     * @throws CldrReleaseException When JSON structure validation fails or the total deadline is reached
     * @throws LogicException When staged document state or bundle assembly violates invariants
     */
    private function stepValidateDocument(): CatalogUpdateStep
    {
        $this->phase = CldrFetchPhase::Validating;
        $package = $this->currentPackage();

        if (!isset($this->pendingDocuments[$this->documentIndex])) {
            throw new LogicException('Expected pending JSON document descriptor during document validation');
        }

        $document = $this->pendingDocuments[$this->documentIndex];
        $path = $document[self::DOC_FIELD_PATH];
        if (!array_key_exists($path, $this->currentExtractedFiles)) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MissingRequiredFile,
                $package,
                "Archive is missing required file '{$path}'",
            );
        }

        $rawJson = $this->currentExtractedFiles[$path];
        $this->validateJsonObjectHierarchy($package, $path, $rawJson, $document[self::DOC_FIELD_OBJECT_PATH]);
        $this->storeValidatedDocument($document[self::DOC_FIELD_TARGET], $document[self::DOC_FIELD_LANGUAGE], $rawJson);

        unset($this->currentExtractedFiles[$path]);
        $this->validatedDocuments++;
        $this->documentIndex++;

        if ($this->documentIndex < count($this->pendingDocuments)) {
            $this->assertTotalDeadlineNotExceeded($this->nowMs());

            return CatalogUpdateStep::Pending;
        }

        $this->currentExtractedFiles = [];
        $this->pendingDocuments = [];
        $this->documentIndex = 0;

        if ($this->packageIndex + 1 < count($this->packages)) {
            $this->packageIndex++;
            $this->stage = self::STAGE_FETCH_ARCHIVE;
            $this->assertTotalDeadlineNotExceeded($this->nowMs());

            return CatalogUpdateStep::Pending;
        }

        $bundle = $this->buildBundle();
        $this->assertTotalDeadlineNotExceeded($this->nowMs());

        $this->bundle = $bundle;
        $this->step = CatalogUpdateStep::Succeeded;
        $this->releaseIntermediateBuffers();

        return CatalogUpdateStep::Succeeded;
    }

    /**
     * @param CldrPackage $package Package whose package/package.json is being checked
     * @param string $rawJson Raw package/package.json contents
     * @param string $selectedVersion Agreed release version V
     * @throws CldrReleaseException When package.json is invalid, mismatched, or declares an unsupported license
     */
    private function validatePackageJson(CldrPackage $package, string $rawJson, string $selectedVersion): void
    {
        try {
            $decoded = json_decode($rawJson, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                'Archive package/package.json is not valid JSON',
                $e,
            );
        }

        if (!$decoded instanceof stdClass) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                'Archive package/package.json root must be a JSON object',
            );
        }

        if (!property_exists($decoded, 'name') || !is_string($decoded->name) || $decoded->name !== $package->value) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Archive package/package.json name does not match expected package '{$package->value}'",
            );
        }

        if (!property_exists($decoded, 'version') || !is_string($decoded->version)) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                'Archive package/package.json must declare a string version',
            );
        }
        if ($decoded->version !== $selectedVersion) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::VersionMismatch,
                $package,
                "Archive package/package.json version does not match agreed release version {$selectedVersion}",
            );
        }

        if (
            !property_exists($decoded, 'license')
            || !is_string($decoded->license)
            || $decoded->license !== CldrPackageManifest::REQUIRED_LICENSE
        ) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsupportedLicense,
                $package,
                "Archive package/package.json for version {$selectedVersion} must declare license '"
                    . CldrPackageManifest::REQUIRED_LICENSE . "'",
            );
        }

        if ($package->requiresCorePeer()) {
            if (!property_exists($decoded, 'peerDependencies') || !$decoded->peerDependencies instanceof stdClass) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::InvalidManifest,
                    $package,
                    "Archive package/package.json for version {$selectedVersion} must declare peerDependencies as an object",
                );
            }

            $coreName = CldrPackage::Core->value;
            if (
                !property_exists($decoded->peerDependencies, $coreName)
                || !is_string($decoded->peerDependencies->{$coreName})
            ) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::InvalidManifest,
                    $package,
                    "Archive package/package.json for version {$selectedVersion} must declare string peerDependencies.{$coreName}",
                );
            }

            if ($decoded->peerDependencies->{$coreName} !== $selectedVersion) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::VersionMismatch,
                    $package,
                    "Archive package/package.json peerDependencies.{$coreName} does not match agreed version {$selectedVersion}",
                );
            }
        }
    }

    /**
     * @param CldrPackage $package Package whose package/LICENSE is being checked
     * @param string $rawLicense Raw unmodified package/LICENSE text
     * @throws CldrReleaseException When the license text is invalid UTF-8, incomplete, or not Unicode License v3
     */
    private function validateLicense(CldrPackage $package, string $rawLicense): void
    {
        if ($rawLicense === '' || str_contains($rawLicense, "\0") || !mb_check_encoding($rawLicense, 'UTF-8')) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsupportedLicense,
                $package,
                'Archive package/LICENSE must be non-empty valid UTF-8 without NUL bytes',
            );
        }

        if ($this->endpoint->isStandGateway() && $rawLicense === self::SYNTHETIC_STAND_LICENSE) {
            return;
        }

        $normalized = self::normalizeWhitespace($rawLicense, $package);
        if (preg_match(self::LICENSE_HEADER_PATTERN, $normalized, $matches) !== 1) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsupportedLicense,
                $package,
                'Archive package/LICENSE is missing the required Unicode License v3 header and Unicode copyright notice',
            );
        }

        $afterHeader = substr($normalized, strlen($matches[0]));
        $canonicalBody = self::normalizeWhitespace(self::UNICODE_LICENSE_V3_BODY, $package);
        if (!str_starts_with($afterHeader, $canonicalBody)) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsupportedLicense,
                $package,
                'Archive package/LICENSE does not contain the complete Unicode License v3 permission and disclaimer text',
            );
        }

        $tail = substr($afterHeader, strlen($canonicalBody));
        if ($tail === '') {
            return;
        }

        if (!str_starts_with($tail, ' ')) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsupportedLicense,
                $package,
                'Archive package/LICENSE contains unexpected text attached to the Unicode License v3 notice',
            );
        }

        $trimmedTail = ltrim($tail, ' ');
        if (
            str_starts_with($trimmedTail, self::SPDX_PREFIX)
            && $trimmedTail !== self::REQUIRED_SPDX_LINE
            && !str_starts_with($trimmedTail, self::REQUIRED_SPDX_LINE . ' ')
        ) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsupportedLicense,
                $package,
                "Archive package/LICENSE declares an unsupported SPDX identifier instead of '"
                    . CldrPackageManifest::REQUIRED_LICENSE . "'",
            );
        }
    }

    /**
     * @param CldrPackage $package Package owning the document
     * @param string $path Normalized archive path of the document
     * @param string $rawJson Raw JSON document contents
     * @param list<string> $objectPath Required nested JSON object keys
     * @throws CldrReleaseException When the JSON is malformed or any required container is missing or not an object
     */
    private function validateJsonObjectHierarchy(
        CldrPackage $package,
        string $path,
        string $rawJson,
        array $objectPath,
    ): void {
        try {
            $decoded = json_decode($rawJson, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidJson,
                $package,
                "CLDR document '{$path}' is not valid JSON",
                $e,
            );
        }

        if (!$decoded instanceof stdClass) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidJson,
                $package,
                "CLDR document '{$path}' root must be a JSON object",
            );
        }

        $cursor = $decoded;
        $walked = [];
        foreach ($objectPath as $segment) {
            $walked[] = $segment;
            if (!property_exists($cursor, $segment) || !$cursor->{$segment} instanceof stdClass) {
                $joined = implode('.', $walked);

                throw CldrReleaseException::corrupt(
                    CldrFailureCode::InvalidJson,
                    $package,
                    "CLDR document '{$path}' is missing required JSON object '{$joined}'",
                );
            }
            $cursor = $cursor->{$segment};
        }
    }

    /**
     * @param int $target Internal target slot constant
     * @param ?string $languageCode Language code for localized documents, or null for global documents
     * @param string $rawJson Validated raw JSON string
     * @throws LogicException When the target slot or language code is invalid
     */
    private function storeValidatedDocument(int $target, ?string $languageCode, string $rawJson): void
    {
        switch ($target) {
            case self::TARGET_TERRITORY_CONTAINMENT:
                $this->territoryContainmentJson = $rawJson;
                return;

            case self::TARGET_CURRENCY_DATA:
                $this->currencyDataJson = $rawJson;
                return;

            case self::TARGET_ENGLISH_CURRENCIES:
                $this->englishCurrenciesJson = $rawJson;
                return;

            case self::TARGET_TERRITORIES:
                if ($languageCode === null) {
                    throw new LogicException('Expected language code when storing territories JSON');
                }
                $this->territoriesJsonByLanguage[$languageCode] = $rawJson;
                return;

            case self::TARGET_LANGUAGES:
                if ($languageCode === null) {
                    throw new LogicException('Expected language code when storing languages JSON');
                }
                $this->languagesJsonByLanguage[$languageCode] = $rawJson;
                return;

            default:
                throw new LogicException("Unknown CLDR document storage target {$target}");
        }
    }

    /**
     * @param CldrPackage $package Target package
     * @return list<array{path: string, objectPath: list<string>, target: int, language: ?string}>
     *     Ordered required JSON document descriptors
     */
    private function documentsForPackage(CldrPackage $package): array
    {
        if ($package === CldrPackage::Core) {
            return [
                [
                    self::DOC_FIELD_PATH => self::PATH_TERRITORY_CONTAINMENT,
                    self::DOC_FIELD_OBJECT_PATH => ['supplemental', 'territoryContainment'],
                    self::DOC_FIELD_TARGET => self::TARGET_TERRITORY_CONTAINMENT,
                    self::DOC_FIELD_LANGUAGE => null,
                ],
                [
                    self::DOC_FIELD_PATH => self::PATH_CURRENCY_DATA,
                    self::DOC_FIELD_OBJECT_PATH => ['supplemental', 'currencyData', 'region'],
                    self::DOC_FIELD_TARGET => self::TARGET_CURRENCY_DATA,
                    self::DOC_FIELD_LANGUAGE => null,
                ],
            ];
        }

        if ($package === CldrPackage::Numbers) {
            return [
                [
                    self::DOC_FIELD_PATH => self::PATH_ENGLISH_CURRENCIES,
                    self::DOC_FIELD_OBJECT_PATH => ['main', 'en', 'numbers', 'currencies'],
                    self::DOC_FIELD_TARGET => self::TARGET_ENGLISH_CURRENCIES,
                    self::DOC_FIELD_LANGUAGE => null,
                ],
            ];
        }

        $documents = [];
        foreach ($this->languageCodes as $languageCode) {
            $documents[] = [
                self::DOC_FIELD_PATH => "package/main/{$languageCode}/territories.json",
                self::DOC_FIELD_OBJECT_PATH => ['main', $languageCode, 'localeDisplayNames', 'territories'],
                self::DOC_FIELD_TARGET => self::TARGET_TERRITORIES,
                self::DOC_FIELD_LANGUAGE => $languageCode,
            ];
            $documents[] = [
                self::DOC_FIELD_PATH => "package/main/{$languageCode}/languages.json",
                self::DOC_FIELD_OBJECT_PATH => ['main', $languageCode, 'localeDisplayNames', 'languages'],
                self::DOC_FIELD_TARGET => self::TARGET_LANGUAGES,
                self::DOC_FIELD_LANGUAGE => $languageCode,
            ];
        }

        return $documents;
    }

    /**
     * @param CldrPackage $package Target package
     * @return array<string, true> Normalized archive paths required from this package
     */
    private function wantedPathsForPackage(CldrPackage $package): array
    {
        $wanted = [
            self::PATH_PACKAGE_JSON => true,
            self::PATH_LICENSE => true,
        ];

        foreach ($this->documentsForPackage($package) as $document) {
            $wanted[$document[self::DOC_FIELD_PATH]] = true;
        }

        return $wanted;
    }

    /**
     * @return CldrReleaseBundle Assembled immutable release bundle
     * @throws LogicException When any validated release component is unexpectedly missing or inconsistent
     */
    private function buildBundle(): CldrReleaseBundle
    {
        if (
            $this->selectedVersion === null
            || $this->territoryContainmentJson === null
            || $this->currencyDataJson === null
            || $this->englishCurrenciesJson === null
        ) {
            throw new LogicException('Cannot build CLDR release bundle before all required release data is validated');
        }

        try {
            return new CldrReleaseBundle(
                $this->selectedVersion,
                $this->endpoint->source(),
                CldrPackageManifest::REQUIRED_LICENSE,
                $this->licenseNotices,
                $this->territoryContainmentJson,
                $this->currencyDataJson,
                $this->englishCurrenciesJson,
                $this->territoriesJsonByLanguage,
                $this->languagesJsonByLanguage,
            );
        } catch (InvalidArgumentException $e) {
            throw new LogicException('Validated CLDR release data violated CldrReleaseBundle invariants', 0, $e);
        }
    }

    /**
     * @param string $path Request path under the fixed endpoint
     * @param float $timeoutMs Request timeout in milliseconds
     * @param int $maxResponseBytes Maximum HTTP response body bytes
     * @return AsyncHttpClient Configured async HTTP client
     * @throws LogicException When clientFactory returns a non-AsyncHttpClient value
     */
    private function createHttpClient(string $path, float $timeoutMs, int $maxResponseBytes): AsyncHttpClient
    {
        if ($this->clientFactory === null) {
            $client = new AsyncHttpClient(
                $this->endpoint->host,
                $this->endpoint->port,
                $path,
                $this->endpoint->useTls,
            );
        } else {
            $client = ($this->clientFactory)($this->endpoint, $path);
            if (!$client instanceof AsyncHttpClient) {
                throw new LogicException('CLDR release fetcher clientFactory must return an AsyncHttpClient instance');
            }
        }

        $client->timeout = $timeoutMs;
        $client->maxResponseBytes = $maxResponseBytes;

        return $client;
    }

    /**
     * @template TResult
     * @param Closure(): TResult $operation Client call to execute
     * @param CldrPackage $package Package affected by the HTTP request
     * @param string $resourceLabel Safe diagnostic label ('manifest' or 'archive')
     * @return TResult Operation return value
     * @throws CldrReleaseException When an expected HTTP, TLS, socket, or response size limit failure occurs
     * @throws LogicException When the HTTP client reports an unexpected internal state exception
     */
    private function runHttpClientCall(Closure $operation, CldrPackage $package, string $resourceLabel): mixed
    {
        try {
            return $operation();
        } catch (AsyncHttpStatusException $e) {
            // Do not chain $e: it retains the raw upstream response body.
            if ($e->statusCode === HttpConstants::HTTP_NOT_FOUND) {
                throw CldrReleaseException::unavailable(
                    CldrFailureCode::PackageNotPublished,
                    $package,
                    "Upstream endpoint returned HTTP 404 while fetching {$resourceLabel}",
                );
            }

            throw CldrReleaseException::unavailable(
                CldrFailureCode::HttpStatus,
                $package,
                "Upstream endpoint returned HTTP {$e->statusCode} while fetching {$resourceLabel}",
            );
        } catch (AsyncHttpTimeoutException $e) {
            throw CldrReleaseException::unavailable(
                CldrFailureCode::Timeout,
                $package,
                "HTTP request timed out while fetching {$resourceLabel}",
                $e,
            );
        } catch (AsyncHttpResponseTooLargeException $e) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ResponseTooLarge,
                $package,
                "HTTP {$resourceLabel} response ({$e->observedBytes} bytes) exceeded limit of {$e->maxBytes} bytes",
                $e,
            );
        } catch (AsyncHttpTlsHandshakeException $e) {
            throw CldrReleaseException::unavailable(
                CldrFailureCode::TransportFailed,
                $package,
                "TLS handshake failed while fetching {$resourceLabel}",
                $e,
            );
        } catch (AsyncHttpMalformedResponseException) {
            // Do not chain the exception: its message may quote raw upstream headers such as Content-Length.
            throw CldrReleaseException::unavailable(
                CldrFailureCode::TransportFailed,
                $package,
                "Upstream HTTP response was truncated or malformed while fetching {$resourceLabel}",
            );
        } catch (AsyncHttpException $e) {
            if ($e instanceof AsyncHttpBusyException || $e instanceof AsyncHttpResultUnavailableException) {
                throw new LogicException("Unexpected async HTTP client state while fetching {$resourceLabel}", 0, $e);
            }

            throw CldrReleaseException::unavailable(
                CldrFailureCode::TransportFailed,
                $package,
                "Async HTTP transport failed while fetching {$resourceLabel}",
                $e,
            );
        } catch (SocketException $e) {
            throw CldrReleaseException::unavailable(
                CldrFailureCode::TransportFailed,
                $package,
                "Socket transport failed while fetching {$resourceLabel}",
                $e,
            );
        }
    }

    /**
     * @return float Positive finite monotonic timestamp in milliseconds
     * @throws LogicException When an injected clock returns a non-numeric, non-finite, or non-positive value
     */
    private function nowMs(): float
    {
        if ($this->clock === null) {
            return hrtime(true) / TimeConstants::NS_PER_MILLISECOND;
        }

        $now = ($this->clock)();
        if ((!is_float($now) && !is_int($now)) || !is_finite((float)$now) || $now <= 0.0) {
            throw new LogicException('CLDR release fetcher clock must return positive finite milliseconds');
        }

        return (float)$now;
    }

    /**
     * @param float $nowMs Current monotonic timestamp in milliseconds
     * @throws CldrReleaseException When elapsed attempt time has reached totalTimeoutMs
     * @throws LogicException When the attempt start time has not been initialized
     */
    private function assertTotalDeadlineNotExceeded(float $nowMs): void
    {
        if ($this->attemptStartedAtMs === null) {
            throw new LogicException('CLDR release fetch attempt start time is not initialized');
        }

        $elapsedMs = $nowMs - $this->attemptStartedAtMs;
        if ($elapsedMs >= $this->limits->totalTimeoutMs) {
            throw CldrReleaseException::unavailable(
                CldrFailureCode::Timeout,
                null,
                "CLDR release fetch exceeded total deadline of {$this->limits->totalTimeoutMs} ms",
            );
        }
    }

    /**
     * @param float $nowMs Current monotonic timestamp in milliseconds
     * @param float $requestStartedAtMs Monotonic start timestamp of the active HTTP request
     * @param float $requestTimeoutMs Timeout limit for the active HTTP request
     * @param CldrPackage $package Package being fetched
     * @param string $resourceLabel Safe diagnostic label ('manifest' or 'archive')
     * @throws CldrReleaseException When elapsed request time has reached requestTimeoutMs
     */
    private function assertRequestDeadlineNotExceeded(
        float $nowMs,
        float $requestStartedAtMs,
        float $requestTimeoutMs,
        CldrPackage $package,
        string $resourceLabel,
    ): void {
        if (($nowMs - $requestStartedAtMs) >= $requestTimeoutMs) {
            throw CldrReleaseException::unavailable(
                CldrFailureCode::Timeout,
                $package,
                "HTTP {$resourceLabel} request exceeded timeout of {$requestTimeoutMs} ms",
            );
        }
    }

    /**
     * @return CldrPackage Active package for the current index
     * @throws LogicException When packageIndex is out of bounds
     */
    private function currentPackage(): CldrPackage
    {
        if (!isset($this->packages[$this->packageIndex])) {
            throw new LogicException("Invalid CLDR package index {$this->packageIndex}");
        }

        return $this->packages[$this->packageIndex];
    }

    private function fail(CldrReleaseException $failure): void
    {
        $this->releaseClient();
        $this->releaseIntermediateBuffers();
        $this->bundle = null;
        $this->failure = $failure;
        $this->step = CatalogUpdateStep::Failed;
    }

    private function terminateOnUnexpectedFailure(): void
    {
        $this->releaseClient();
        $this->releaseIntermediateBuffers();
        $this->bundle = null;
        $this->terminated = true;
    }

    private function releaseClient(): void
    {
        if ($this->activeClient !== null) {
            $client = $this->activeClient;
            $this->activeClient = null;
            $client->reset();
        }

        $this->activeRequestStartedAtMs = null;
        $this->activeRequestTimeoutMs = null;
    }

    private function releaseIntermediateBuffers(): void
    {
        if ($this->extractor !== null) {
            $extractor = $this->extractor;
            $this->extractor = null;
            $extractor->close();
        }

        $this->manifests = [];
        $this->pendingBody = null;
        $this->hashContext = null;
        $this->hashOffset = 0;
        $this->currentArchiveParsedBytes = 0;
        $this->currentExtractedFiles = [];
        $this->pendingDocuments = [];
        $this->documentIndex = 0;
        $this->licenseNotices = [];
        $this->territoryContainmentJson = null;
        $this->currencyDataJson = null;
        $this->englishCurrenciesJson = null;
        $this->territoriesJsonByLanguage = [];
        $this->languagesJsonByLanguage = [];
    }
}

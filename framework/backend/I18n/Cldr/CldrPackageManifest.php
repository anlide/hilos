<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

use Hilos\I18n\Exception\CldrReleaseException;
use JsonException;
use stdClass;

/**
 * Validated metadata from a package's npm latest manifest response.
 */
final readonly class CldrPackageManifest
{
    public const string REQUIRED_LICENSE = 'Unicode-3.0';
    public const int MAX_VERSION_BYTES = 32;
    public const string VERSION_PATTERN = '/^[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?$/D';

    private const string INTEGRITY_PREFIX = 'sha512-';
    private const int SHA512_DIGEST_BYTES = 64;
    private const string BASE64_PATTERN = '/^[A-Za-z0-9+\/]+={0,2}$/D';

    /**
     * @param CldrPackage $package Package this manifest belongs to
     * @param string $version Verified canonical package version
     * @param string $license Verified SPDX license identifier
     * @param string $tarballUrl Verified exact tarball URL
     * @param string $integrity Original SRI string ('sha512-<base64>')
     * @param string $integritySha512 Decoded raw 64-byte SHA-512 binary digest
     * @param ?int $unpackedSize Declared optional unpackedSize in bytes, or null when omitted
     * @param ?int $fileCount Declared optional fileCount, or null when omitted
     * @param ?string $corePeerVersion Declared peerDependencies['cldr-core'], or null for cldr-core
     */
    private function __construct(
        public CldrPackage $package,
        public string $version,
        public string $license,
        public string $tarballUrl,
        public string $integrity,
        public string $integritySha512,
        public ?int $unpackedSize,
        public ?int $fileCount,
        public ?string $corePeerVersion,
    ) {
    }

    /**
     * Parses and validates the JSON body of GET <basePath>/<package>/latest.
     *
     * @param string $rawJson Raw HTTP response body from the registry
     * @param CldrPackage $package Package whose manifest was requested
     * @param CldrRegistryEndpoint $endpoint Fixed registry endpoint used for the request
     * @param CldrFetchLimits $limits Active size and entry ceilings
     * @return self Validated package manifest
     * @throws CldrReleaseException When the manifest JSON, version, peer version, license, URL, integrity, or optional counts fail checks
     */
    public static function parse(
        string $rawJson,
        CldrPackage $package,
        CldrRegistryEndpoint $endpoint,
        CldrFetchLimits $limits,
    ): self {
        try {
            $decoded = json_decode($rawJson, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                'Manifest body is not valid JSON',
                $e,
            );
        }

        if (!$decoded instanceof stdClass) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                'Manifest JSON root must be an object',
            );
        }

        if (!property_exists($decoded, 'name') || !is_string($decoded->name) || $decoded->name !== $package->value) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest name does not match expected package '{$package->value}'",
            );
        }

        if (
            !property_exists($decoded, 'version')
            || !is_string($decoded->version)
            || strlen($decoded->version) > self::MAX_VERSION_BYTES
            || preg_match(self::VERSION_PATTERN, $decoded->version) !== 1
        ) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                'Manifest version must be a canonical semver string up to ' . self::MAX_VERSION_BYTES . ' bytes',
            );
        }
        $version = $decoded->version;

        $corePeerVersion = null;
        if ($package->requiresCorePeer()) {
            $corePeerVersion = self::readCorePeerVersion($decoded, $package, $version);
        }

        if (!property_exists($decoded, 'license') || !is_string($decoded->license) || $decoded->license !== self::REQUIRED_LICENSE) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsupportedLicense,
                $package,
                "Manifest for version {$version} must declare license '" . self::REQUIRED_LICENSE . "'",
            );
        }

        if (!property_exists($decoded, 'dist') || !$decoded->dist instanceof stdClass) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest for version {$version} must declare dist as an object",
            );
        }
        $dist = $decoded->dist;

        [$integrity, $integritySha512] = self::readIntegrity($dist, $package, $version);
        $unpackedSize = self::readOptionalLimit(
            $dist,
            'unpackedSize',
            $limits->maxArchiveUnpackedBytes,
            'bytes',
            $package,
            $version,
        );
        $fileCount = self::readOptionalLimit(
            $dist,
            'fileCount',
            $limits->maxArchiveEntries,
            'entries',
            $package,
            $version,
        );

        if (!property_exists($dist, 'tarball') || !is_string($dist->tarball)) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest for version {$version} must declare string dist.tarball",
            );
        }

        $expectedTarballUrl = $endpoint->expectedTarballUrl($package, $version);
        if ($dist->tarball !== $expectedTarballUrl) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnexpectedTarballUrl,
                $package,
                "Manifest dist.tarball does not match expected URL for version {$version}",
            );
        }

        return new self(
            $package,
            $version,
            self::REQUIRED_LICENSE,
            $expectedTarballUrl,
            $integrity,
            $integritySha512,
            $unpackedSize,
            $fileCount,
            $corePeerVersion,
        );
    }

    /**
     * @param stdClass $decoded Parsed manifest root object
     * @param CldrPackage $package Dependent CLDR package
     * @param string $version Verified package version
     * @return string Verified matching peerDependencies['cldr-core'] version
     * @throws CldrReleaseException When peerDependencies is missing, malformed, or mismatched
     */
    private static function readCorePeerVersion(stdClass $decoded, CldrPackage $package, string $version): string
    {
        if (!property_exists($decoded, 'peerDependencies') || !$decoded->peerDependencies instanceof stdClass) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest for version {$version} must declare peerDependencies as an object",
            );
        }

        $corePackageName = CldrPackage::Core->value;
        if (
            !property_exists($decoded->peerDependencies, $corePackageName)
            || !is_string($decoded->peerDependencies->{$corePackageName})
        ) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest for version {$version} must declare string peerDependencies.{$corePackageName}",
            );
        }

        $peerVersion = $decoded->peerDependencies->{$corePackageName};
        if ($peerVersion !== $version) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::VersionMismatch,
                $package,
                "Manifest peerDependencies.{$corePackageName} does not match package version {$version}",
            );
        }

        return $peerVersion;
    }

    /**
     * @param stdClass $dist Parsed manifest dist object
     * @param CldrPackage $package Package being validated
     * @param string $version Verified package version
     * @return array{0: string, 1: string} Pair of SRI integrity string and raw 64-byte binary SHA-512 digest
     * @throws CldrReleaseException When dist.integrity is missing or not a strict sha512 base64 digest
     */
    private static function readIntegrity(stdClass $dist, CldrPackage $package, string $version): array
    {
        if (
            !property_exists($dist, 'integrity')
            || !is_string($dist->integrity)
            || !str_starts_with($dist->integrity, self::INTEGRITY_PREFIX)
        ) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest for version {$version} must declare sha512 dist.integrity",
            );
        }

        $encoded = substr($dist->integrity, strlen(self::INTEGRITY_PREFIX));
        if (preg_match(self::BASE64_PATTERN, $encoded) !== 1) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest for version {$version} has invalid base64 in dist.integrity",
            );
        }

        $digest = base64_decode($encoded, true);
        if ($digest === false || strlen($digest) !== self::SHA512_DIGEST_BYTES || base64_encode($digest) !== $encoded) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest for version {$version} has invalid SHA-512 digest in dist.integrity",
            );
        }

        return [$dist->integrity, $digest];
    }

    /**
     * @param stdClass $dist Parsed manifest dist object
     * @param string $field Optional integer field name on dist
     * @param int $maxAllowed Upper bound for the field
     * @param string $unit Unit label for diagnostic reporting
     * @param CldrPackage $package Package being validated
     * @param string $version Verified package version
     * @return ?int Validated optional count or null when absent
     * @throws CldrReleaseException When the field has an invalid type, is negative, or exceeds its ceiling
     */
    private static function readOptionalLimit(
        stdClass $dist,
        string $field,
        int $maxAllowed,
        string $unit,
        CldrPackage $package,
        string $version,
    ): ?int {
        if (!property_exists($dist, $field)) {
            return null;
        }

        $value = $dist->{$field};
        if (!is_int($value) || $value < 0) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::InvalidManifest,
                $package,
                "Manifest for version {$version} has invalid dist.{$field}",
            );
        }

        if ($value > $maxAllowed) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $package,
                "Manifest dist.{$field} ({$value}) for version {$version} exceeds limit of {$maxAllowed} {$unit}",
            );
        }

        return $value;
    }
}

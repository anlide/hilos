<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

use Hilos\Core\Exception\InvalidArgumentException;

/**
 * Time, size, entry, and per-step processing ceilings for one CLDR release fetch attempt.
 */
final readonly class CldrFetchLimits
{
    public const float DEFAULT_MANIFEST_TIMEOUT_MS = 10_000.0;
    public const float DEFAULT_ARCHIVE_TIMEOUT_MS = 30_000.0;
    public const float DEFAULT_TOTAL_TIMEOUT_MS = 90_000.0;
    public const int DEFAULT_MAX_MANIFEST_BYTES = 262_144;
    public const int DEFAULT_MAX_ARCHIVE_COMPRESSED_BYTES = 16_777_216;
    public const int DEFAULT_MAX_ARCHIVE_UNPACKED_BYTES = 96_468_992;
    public const int DEFAULT_MAX_TOTAL_UNPACKED_BYTES = 167_772_160;
    public const int DEFAULT_MAX_ENTRY_UNPACKED_BYTES = 4_194_304;
    public const int DEFAULT_MAX_ARCHIVE_ENTRIES = 12_000;
    public const int DEFAULT_MAX_SELECTED_BYTES = 8_388_608;
    public const int DEFAULT_MAX_DOCUMENT_BYTES = 262_144;
    public const int DEFAULT_INFLATE_INPUT_STEP_BYTES = 65_536;
    public const int DEFAULT_INFLATE_OUTPUT_STEP_BYTES = 1_048_576;

    /**
     * @param float $manifestTimeoutMs Per-request timeout for manifest fetches in milliseconds
     * @param float $archiveTimeoutMs Per-request timeout for tarball fetches in milliseconds
     * @param float $totalTimeoutMs Overall release fetch attempt deadline in milliseconds
     * @param int $maxManifestBytes Maximum manifest HTTP response body size in bytes
     * @param int $maxArchiveCompressedBytes Maximum compressed tarball HTTP response size in bytes
     * @param int $maxArchiveUnpackedBytes Maximum unpacked tar stream size per package in bytes
     * @param int $maxTotalUnpackedBytes Maximum cumulative unpacked tar stream size across all packages in bytes
     * @param int $maxEntryUnpackedBytes Maximum unpacked body size for any single tar entry in bytes
     * @param int $maxArchiveEntries Maximum physical tar entries per package archive
     * @param int $maxSelectedBytes Maximum cumulative retained bytes across all selected files in bytes
     * @param int $maxDocumentBytes Maximum size of any single selected file in bytes
     * @param int $inflateInputStepBytes Maximum compressed bytes fed into inflate_add per step
     * @param int $inflateOutputStepBytes Maximum unpacked bytes parsed per step
     * @throws InvalidArgumentException When any threshold is not positive or a timeout is not finite
     */
    public function __construct(
        public float $manifestTimeoutMs = self::DEFAULT_MANIFEST_TIMEOUT_MS,
        public float $archiveTimeoutMs = self::DEFAULT_ARCHIVE_TIMEOUT_MS,
        public float $totalTimeoutMs = self::DEFAULT_TOTAL_TIMEOUT_MS,
        public int $maxManifestBytes = self::DEFAULT_MAX_MANIFEST_BYTES,
        public int $maxArchiveCompressedBytes = self::DEFAULT_MAX_ARCHIVE_COMPRESSED_BYTES,
        public int $maxArchiveUnpackedBytes = self::DEFAULT_MAX_ARCHIVE_UNPACKED_BYTES,
        public int $maxTotalUnpackedBytes = self::DEFAULT_MAX_TOTAL_UNPACKED_BYTES,
        public int $maxEntryUnpackedBytes = self::DEFAULT_MAX_ENTRY_UNPACKED_BYTES,
        public int $maxArchiveEntries = self::DEFAULT_MAX_ARCHIVE_ENTRIES,
        public int $maxSelectedBytes = self::DEFAULT_MAX_SELECTED_BYTES,
        public int $maxDocumentBytes = self::DEFAULT_MAX_DOCUMENT_BYTES,
        public int $inflateInputStepBytes = self::DEFAULT_INFLATE_INPUT_STEP_BYTES,
        public int $inflateOutputStepBytes = self::DEFAULT_INFLATE_OUTPUT_STEP_BYTES,
    ) {
        self::requirePositiveFloat($manifestTimeoutMs, 'manifestTimeoutMs');
        self::requirePositiveFloat($archiveTimeoutMs, 'archiveTimeoutMs');
        self::requirePositiveFloat($totalTimeoutMs, 'totalTimeoutMs');
        self::requirePositiveInt($maxManifestBytes, 'maxManifestBytes');
        self::requirePositiveInt($maxArchiveCompressedBytes, 'maxArchiveCompressedBytes');
        self::requirePositiveInt($maxArchiveUnpackedBytes, 'maxArchiveUnpackedBytes');
        self::requirePositiveInt($maxTotalUnpackedBytes, 'maxTotalUnpackedBytes');
        self::requirePositiveInt($maxEntryUnpackedBytes, 'maxEntryUnpackedBytes');
        self::requirePositiveInt($maxArchiveEntries, 'maxArchiveEntries');
        self::requirePositiveInt($maxSelectedBytes, 'maxSelectedBytes');
        self::requirePositiveInt($maxDocumentBytes, 'maxDocumentBytes');
        self::requirePositiveInt($inflateInputStepBytes, 'inflateInputStepBytes');
        self::requirePositiveInt($inflateOutputStepBytes, 'inflateOutputStepBytes');
    }

    /**
     * Returns the default production CLDR fetch limits.
     *
     * @return self Default fetch limits
     * @throws InvalidArgumentException When any default threshold is invalid
     */
    public static function defaults(): self
    {
        return new self();
    }

    /**
     * @param float $value Candidate positive finite limit
     * @param string $name Limit field name
     * @throws InvalidArgumentException When the value is not finite or not greater than zero
     */
    private static function requirePositiveFloat(float $value, string $name): void
    {
        if (!is_finite($value) || $value <= 0.0) {
            throw new InvalidArgumentException("CLDR fetch limit '{$name}' must be a finite positive number");
        }
    }

    /**
     * @param int $value Candidate positive integer limit
     * @param string $name Limit field name
     * @throws InvalidArgumentException When the value is not greater than zero
     */
    private static function requirePositiveInt(int $value, string $name): void
    {
        if ($value <= 0) {
            throw new InvalidArgumentException("CLDR fetch limit '{$name}' must be a positive integer");
        }
    }
}

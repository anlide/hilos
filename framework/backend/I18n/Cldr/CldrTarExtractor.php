<?php

declare(strict_types=1);

namespace Hilos\I18n\Cldr;

use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\I18n\Exception\CldrReleaseException;
use InflateContext;
use Throwable;

/**
 * Step-budgeted streaming gzip + POSIX/ustar/PAX tar extractor in memory.
 *
 * Extracts only the caller-requested file paths under 'package/' without touching disk or
 * PharData, while enforcing step I/O budgets, archive/entry/selected byte ceilings, entry count
 * ceilings, strict gzip and tar framing, and path safety checks across all physical entries.
 */
final class CldrTarExtractor
{
    private const int INFLATE_SUBCHUNK_BYTES = 512;

    private const int TAR_BLOCK_BYTES = 512;
    private const int TAR_NAME_OFFSET = 0;
    private const int TAR_NAME_LENGTH = 100;
    private const int TAR_SIZE_OFFSET = 124;
    private const int TAR_SIZE_LENGTH = 12;
    private const int TAR_CHECKSUM_OFFSET = 148;
    private const int TAR_CHECKSUM_LENGTH = 8;
    private const int TAR_TYPEFLAG_OFFSET = 156;
    private const int TAR_MAGIC_OFFSET = 257;
    private const int TAR_MAGIC_LENGTH = 6;
    private const int TAR_PREFIX_OFFSET = 345;
    private const int TAR_PREFIX_LENGTH = 155;
    private const int MIN_END_ZERO_BLOCKS = 2;

    private const int BUFFER_COMPACT_THRESHOLD_BYTES = 65_536;
    private const int MAX_PAX_RECORD_BYTES = 65_536;
    private const int MAX_TOTAL_PAX_METADATA_BYTES = 262_144;
    private const int MAX_PATH_BYTES = 4_096;
    private const int MAX_RETAINED_PATH_BYTES = 2_097_152;
    private const int MIN_PAX_RECORD_OVERHEAD_BYTES = 4;

    private const string USTAR_MAGIC = "ustar\0";
    private const string GNU_OLD_MAGIC = 'ustar ';

    private const string TYPEFLAG_FILE = '0';
    private const string TYPEFLAG_OLD_FILE = "\0";
    private const string TYPEFLAG_DIRECTORY = '5';
    private const string TYPEFLAG_PAX_NEXT = 'x';
    private const string TYPEFLAG_PAX_GLOBAL = 'g';

    private const string REQUIRED_ROOT_SEGMENT = 'package';
    private const string OCTAL_PATTERN = '/^[0-7]+$/D';
    private const string PAX_LENGTH_PATTERN = '/^[1-9][0-9]*$/D';
    private const string PAX_SIZE_PATTERN = '/^(?:0|[1-9][0-9]*)$/D';
    private const string PAX_KEY_PATH = 'path';
    private const string PAX_KEY_SIZE = 'size';

    private const int STATE_HEADER = 0;
    private const int STATE_ENTRY_BODY = 1;
    private const int STATE_ENTRY_PADDING = 2;

    private const int BODY_MODE_SKIP = 0;
    private const int BODY_MODE_COLLECT_FILE = 1;
    private const int BODY_MODE_PAX_NEXT = 2;
    private const int BODY_MODE_PAX_GLOBAL = 3;

    private ?InflateContext $inflator = null;
    private string $compressedArchive;
    private int $compressedLength;
    private int $compressedOffset = 0;
    private bool $gzipEnded = false;

    private string $unpackedBuffer = '';
    private int $unpackedBufferOffset = 0;
    private int $unpackedBytesRead = 0;
    private int $unpackedBytesParsed = 0;

    private int $state = self::STATE_HEADER;
    private string $headerBuffer = '';
    private int $endZeroBlocks = 0;

    private int $bodyMode = self::BODY_MODE_SKIP;
    private int $entryBytesRemaining = 0;
    private int $paddingBytesRemaining = 0;
    private ?string $currentEntryPath = null;
    private string $currentEntryBuffer = '';

    private int $entriesCount = 0;
    private int $selectedBytesAdded = 0;
    private int $paxMetadataBytes = 0;
    private int $retainedPathBytes = 0;

    /** @var array<string, true> Normalized paths already seen in this archive */
    private array $seenPaths = [];

    /** @var array<string, int|string> Global PAX ('g') overrides active for subsequent entries */
    private array $globalPax = [];

    /** @var array<string, int|string> Next-entry PAX ('x') overrides awaiting the next file or directory */
    private array $nextPax = [];

    private bool $hasPendingNextPax = false;

    /** @var array<string, true> Caller-requested normalized file paths to retain */
    private array $wantedPaths;

    /** @var array<string, string> Extracted contents for retained wanted paths */
    private array $extractedFiles = [];

    private bool $finished = false;
    private bool $closed = false;

    /**
     * @param CldrPackage $package Package whose archive is being extracted
     * @param string $compressedArchive Complete gzip-compressed tar archive bytes
     * @param array<string, true> $wantedPaths Normalized archive paths under 'package/' to retain
     * @param CldrFetchLimits $limits Step budgets and resource ceilings
     * @param int $priorTotalUnpackedBytes Unpacked tar bytes already accounted for in earlier packages
     * @param int $priorSelectedBytes Selected file bytes already retained from earlier packages
     * @throws InvalidArgumentException When prior counters are negative or wantedPaths entries are invalid
     * @throws CldrReleaseException When the gzip inflator cannot be initialized
     */
    public function __construct(
        private readonly CldrPackage $package,
        string $compressedArchive,
        array $wantedPaths,
        private readonly CldrFetchLimits $limits,
        private readonly int $priorTotalUnpackedBytes = 0,
        private readonly int $priorSelectedBytes = 0,
    ) {
        if ($priorTotalUnpackedBytes < 0) {
            throw new InvalidArgumentException('Prior total unpacked byte count must not be negative');
        }
        if ($priorSelectedBytes < 0) {
            throw new InvalidArgumentException('Prior selected byte count must not be negative');
        }

        foreach ($wantedPaths as $path => $keep) {
            if (!is_string($path) || $path === '' || $keep !== true) {
                throw new InvalidArgumentException('Wanted archive paths must map non-empty string paths to true');
            }
        }

        $this->compressedArchive = $compressedArchive;
        $this->compressedLength = strlen($compressedArchive);
        $this->wantedPaths = $wantedPaths;
        $this->inflator = $this->initInflator();
    }

    /**
     * Executes one step-budgeted pass of unpacking and tar parsing.
     *
     * Drains any buffered unpacked bytes from a previous step before feeding new compressed input.
     * Exhausting the step budget returns false with exact parser position preserved.
     *
     * @return bool True when the archive is completely parsed and streaming buffers are released, false when another step is needed
     * @throws CldrReleaseException When decompression, tar framing, path validation, or resource limits fail
     * @throws LogicException When called after close()
     */
    public function advanceStep(): bool
    {
        if ($this->closed) {
            throw new LogicException('Cannot advance a closed CLDR tar extractor');
        }
        if ($this->finished) {
            return true;
        }

        try {
            return $this->runStep();
        } catch (Throwable $e) {
            $this->releaseOnFailure();
            throw $e;
        }
    }

    /**
     * Returns how many compressed input bytes have been fed to the gzip inflator so far.
     *
     * @return int Consumed compressed bytes
     */
    public function compressedBytesConsumed(): int
    {
        return $this->compressedOffset;
    }

    /**
     * Returns how many unpacked tar bytes have been produced by gzip decompression so far.
     *
     * @return int Unpacked bytes read from inflator
     */
    public function unpackedBytesRead(): int
    {
        return $this->unpackedBytesRead;
    }

    /**
     * Returns how many unpacked tar bytes have been parsed by the tar state machine so far.
     *
     * @return int Unpacked bytes parsed
     */
    public function unpackedBytesParsed(): int
    {
        return $this->unpackedBytesParsed;
    }

    /**
     * Returns how many physical tar entries (files, directories, and PAX headers) have been seen.
     *
     * @return int Physical entry count
     */
    public function entriesCount(): int
    {
        return $this->entriesCount;
    }

    /**
     * Returns how many bytes of wanted files have been retained from this archive.
     *
     * @return int Retained wanted file bytes from this archive
     */
    public function selectedBytesAdded(): int
    {
        return $this->selectedBytesAdded;
    }

    /**
     * Returns the extracted contents of wanted files keyed by normalized archive path.
     *
     * @return array<string, string> Extracted wanted file contents
     */
    public function extractedFiles(): array
    {
        return $this->extractedFiles;
    }

    /**
     * Releases the gzip inflator and all internal buffers. Safe to call repeatedly.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->releaseStreamingBuffers();
        $this->extractedFiles = [];
        $this->wantedPaths = [];
        $this->closed = true;
    }

    /**
     * @return bool True when the entire archive has been parsed and validated
     * @throws CldrReleaseException When decompression, tar framing, path validation, or resource limits fail
     */
    private function runStep(): bool
    {
        $inputBudget = $this->limits->inflateInputStepBytes;
        $outputBudget = $this->limits->inflateOutputStepBytes;

        if ($this->unpackedAvailableBytes() > 0) {
            $outputBudget -= $this->parseUnpackedBuffer($outputBudget);
        }

        while (!$this->gzipEnded && $inputBudget > 0 && $outputBudget > 0) {
            if ($this->compressedOffset >= $this->compressedLength) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    'Compressed CLDR archive ended before gzip stream completion',
                );
            }

            $subchunkLength = min(
                self::INFLATE_SUBCHUNK_BYTES,
                $inputBudget,
                $this->compressedLength - $this->compressedOffset,
            );
            $chunk = substr($this->compressedArchive, $this->compressedOffset, $subchunkLength);
            $this->compressedOffset += $subchunkLength;
            $inputBudget -= $subchunkLength;

            $flushMode = $this->compressedOffset >= $this->compressedLength ? ZLIB_FINISH : ZLIB_NO_FLUSH;
            $inflated = $this->inflateSubchunk($chunk, $flushMode);

            $inflatedLength = strlen($inflated);
            $this->unpackedBytesRead += $inflatedLength;
            $this->enforceUnpackedLimits();

            if ($inflatedLength > 0) {
                $this->unpackedBuffer .= $inflated;
            }

            $this->checkInflateStatus();

            if ($this->unpackedAvailableBytes() > 0) {
                $outputBudget -= $this->parseUnpackedBuffer($outputBudget);
            }
        }

        $this->compactUnpackedBuffer(false);

        if ($this->gzipEnded && $this->unpackedAvailableBytes() === 0) {
            $this->verifyTarEndOfArchive();
            $this->releaseStreamingBuffers();
            $this->finished = true;

            return true;
        }

        return false;
    }

    /**
     * @return InflateContext Initialized gzip inflate context
     * @throws CldrReleaseException When zlib cannot initialize gzip inflation
     */
    private function initInflator(): InflateContext
    {
        $warning = false;
        $previous = get_error_handler();
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($previous, &$warning): bool {
            if ($severity === E_WARNING) {
                $warning = true;
                return true;
            }

            return $previous !== null && $previous($severity, $message, $file, $line) !== false;
        });

        try {
            $context = inflate_init(ZLIB_ENCODING_GZIP);
        } finally {
            restore_error_handler();
        }

        if ($warning || $context === false) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Could not initialize gzip inflator for CLDR archive',
            );
        }

        return $context;
    }

    /**
     * @param string $chunk Compressed subchunk (at most INFLATE_SUBCHUNK_BYTES)
     * @param int $flushMode Zlib flush constant
     * @return string Newly decompressed bytes
     * @throws CldrReleaseException When zlib reports corrupt or malformed gzip input
     */
    private function inflateSubchunk(string $chunk, int $flushMode): string
    {
        $inflator = $this->inflator;
        if ($inflator === null) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Gzip inflator is no longer active',
            );
        }

        $warning = false;
        $previous = get_error_handler();
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($previous, &$warning): bool {
            if ($severity === E_WARNING) {
                $warning = true;
                return true;
            }

            return $previous !== null && $previous($severity, $message, $file, $line) !== false;
        });

        try {
            $inflated = inflate_add($inflator, $chunk, $flushMode);
        } finally {
            restore_error_handler();
        }

        if ($warning || $inflated === false) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Gzip decompression failed while unpacking CLDR archive',
            );
        }

        return $inflated;
    }

    /**
     * @throws CldrReleaseException When unpacked bytes exceed the archive or cumulative limit
     */
    private function enforceUnpackedLimits(): void
    {
        if ($this->unpackedBytesRead > $this->limits->maxArchiveUnpackedBytes) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "Unpacked archive size ({$this->unpackedBytesRead}) exceeds limit of {$this->limits->maxArchiveUnpackedBytes} bytes",
            );
        }

        $totalUnpacked = $this->priorTotalUnpackedBytes + $this->unpackedBytesRead;
        if ($totalUnpacked > $this->limits->maxTotalUnpackedBytes) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "Total unpacked size ({$totalUnpacked}) exceeds limit of {$this->limits->maxTotalUnpackedBytes} bytes",
            );
        }
    }

    /**
     * @throws CldrReleaseException When the gzip stream has trailing bytes or ends truncated
     */
    private function checkInflateStatus(): void
    {
        $inflator = $this->inflator;
        if ($inflator === null) {
            return;
        }

        $status = inflate_get_status($inflator);
        if ($status === ZLIB_STREAM_END) {
            $readLength = inflate_get_read_len($inflator);
            if ($readLength !== $this->compressedLength) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    "Gzip stream ended at {$readLength} of {$this->compressedLength} compressed bytes",
                );
            }

            $this->gzipEnded = true;
            $this->inflator = null;
            $this->compressedArchive = '';

            return;
        }

        if ($this->compressedOffset >= $this->compressedLength) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Gzip stream ended without a valid completion trailer',
            );
        }
    }

    /**
     * @param int $budget Maximum unpacked bytes to parse during this call
     * @return int Actual unpacked bytes consumed from the unpacked buffer
     * @throws CldrReleaseException When tar headers, entries, paths, or limits fail validation
     */
    private function parseUnpackedBuffer(int $budget): int
    {
        $consumed = 0;

        while ($consumed < $budget && $this->unpackedAvailableBytes() > 0) {
            $available = $this->unpackedAvailableBytes();
            $remainingBudget = $budget - $consumed;

            if ($this->state === self::STATE_HEADER) {
                $needed = self::TAR_BLOCK_BYTES - strlen($this->headerBuffer);
                $take = min($available, $remainingBudget, $needed);
                $this->headerBuffer .= $this->takeUnpackedBytes($take);
                $consumed += $take;

                if (strlen($this->headerBuffer) === self::TAR_BLOCK_BYTES) {
                    $headerBlock = $this->headerBuffer;
                    $this->headerBuffer = '';
                    $this->processTarHeaderBlock($headerBlock);
                }

                continue;
            }

            if ($this->state === self::STATE_ENTRY_BODY) {
                $take = min($available, $remainingBudget, $this->entryBytesRemaining);
                $slice = $this->takeUnpackedBytes($take);
                $consumed += $take;
                $this->entryBytesRemaining -= $take;

                $this->consumeEntryBodySlice($slice);

                if ($this->entryBytesRemaining === 0) {
                    $this->finalizeCurrentEntryBody();
                    $this->state = $this->paddingBytesRemaining > 0
                        ? self::STATE_ENTRY_PADDING
                        : self::STATE_HEADER;
                }

                continue;
            }

            $take = min($available, $remainingBudget, $this->paddingBytesRemaining);
            $this->skipUnpackedBytes($take);
            $consumed += $take;
            $this->paddingBytesRemaining -= $take;

            if ($this->paddingBytesRemaining === 0) {
                $this->state = self::STATE_HEADER;
            }
        }

        $this->compactUnpackedBuffer(true);

        return $consumed;
    }

    /**
     * @param string $block 512-byte tar header block
     * @throws CldrReleaseException When the header is malformed, unsafe, duplicate, or exceeds limits
     */
    private function processTarHeaderBlock(string $block): void
    {
        if (strspn($block, "\0") === self::TAR_BLOCK_BYTES) {
            if ($this->hasPendingNextPax) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    'PAX extended header appeared without a following archive entry',
                );
            }

            $this->endZeroBlocks++;

            return;
        }

        if ($this->endZeroBlocks > 0) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Unexpected non-zero tar block after end-of-archive zero block',
            );
        }

        $this->verifyHeaderChecksum($block);

        $this->entriesCount++;
        if ($this->entriesCount > $this->limits->maxArchiveEntries) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "Archive entry count ({$this->entriesCount}) exceeds limit of {$this->limits->maxArchiveEntries} entries",
            );
        }

        $headerSize = $this->parseOctalField(
            substr($block, self::TAR_SIZE_OFFSET, self::TAR_SIZE_LENGTH),
            'size',
        );
        $typeflag = $block[self::TAR_TYPEFLAG_OFFSET];

        if ($typeflag === self::TYPEFLAG_PAX_NEXT || $typeflag === self::TYPEFLAG_PAX_GLOBAL) {
            $this->beginPaxEntry($typeflag, $headerSize);

            return;
        }

        if (
            $typeflag !== self::TYPEFLAG_FILE
            && $typeflag !== self::TYPEFLAG_OLD_FILE
            && $typeflag !== self::TYPEFLAG_DIRECTORY
        ) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsafeArchiveEntry,
                $this->package,
                'Tar archive contains unsupported entry typeflag',
            );
        }

        $effectivePax = $this->consumeEffectivePax();
        $entrySize = array_key_exists(self::PAX_KEY_SIZE, $effectivePax)
            ? (int)$effectivePax[self::PAX_KEY_SIZE]
            : $headerSize;

        if ($entrySize > $this->limits->maxEntryUnpackedBytes) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "Tar entry size ({$entrySize}) exceeds limit of {$this->limits->maxEntryUnpackedBytes} bytes",
            );
        }

        $isDirectory = $typeflag === self::TYPEFLAG_DIRECTORY;
        if ($isDirectory && $entrySize !== 0) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                "Directory tar entry must have zero size (declared {$entrySize} bytes)",
            );
        }

        $rawPath = array_key_exists(self::PAX_KEY_PATH, $effectivePax)
            ? (string)$effectivePax[self::PAX_KEY_PATH]
            : $this->extractUstarPath($block);

        $normalizedPath = $this->validateAndRecordPath($rawPath, $isDirectory);

        if ($isDirectory) {
            return;
        }

        $isWanted = isset($this->wantedPaths[$normalizedPath]);
        if ($isWanted) {
            $this->enforceSelectedFileBudget($entrySize);
        }

        if ($entrySize === 0) {
            if ($isWanted) {
                $this->extractedFiles[$normalizedPath] = '';
            }

            return;
        }

        $this->state = self::STATE_ENTRY_BODY;
        $this->entryBytesRemaining = $entrySize;
        $this->paddingBytesRemaining = (self::TAR_BLOCK_BYTES - ($entrySize % self::TAR_BLOCK_BYTES)) % self::TAR_BLOCK_BYTES;
        $this->currentEntryBuffer = '';

        if ($isWanted) {
            $this->bodyMode = self::BODY_MODE_COLLECT_FILE;
            $this->currentEntryPath = $normalizedPath;
        } else {
            $this->bodyMode = self::BODY_MODE_SKIP;
            $this->currentEntryPath = null;
        }
    }

    /**
     * @param string $typeflag PAX typeflag ('x' or 'g')
     * @param int $headerSize Declared PAX record body size in bytes
     * @throws CldrReleaseException When PAX sequence or size ceilings are violated
     */
    private function beginPaxEntry(string $typeflag, int $headerSize): void
    {
        if ($this->hasPendingNextPax) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Consecutive PAX extended header without an intermediate archive entry',
            );
        }

        $maxPaxRecordBytes = min(
            self::MAX_PAX_RECORD_BYTES,
            $this->limits->maxDocumentBytes,
            $this->limits->maxEntryUnpackedBytes,
        );
        if ($headerSize > $maxPaxRecordBytes) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "PAX extended header size ({$headerSize}) exceeds limit of {$maxPaxRecordBytes} bytes",
            );
        }

        $this->paxMetadataBytes += $headerSize;
        if ($this->paxMetadataBytes > self::MAX_TOTAL_PAX_METADATA_BYTES) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "Total PAX metadata ({$this->paxMetadataBytes}) exceeds limit of " . self::MAX_TOTAL_PAX_METADATA_BYTES . ' bytes',
            );
        }

        if ($headerSize === 0) {
            if ($typeflag === self::TYPEFLAG_PAX_NEXT) {
                $this->nextPax = [];
                $this->hasPendingNextPax = true;
            }

            return;
        }

        $this->state = self::STATE_ENTRY_BODY;
        $this->entryBytesRemaining = $headerSize;
        $this->paddingBytesRemaining = (self::TAR_BLOCK_BYTES - ($headerSize % self::TAR_BLOCK_BYTES)) % self::TAR_BLOCK_BYTES;
        $this->bodyMode = $typeflag === self::TYPEFLAG_PAX_NEXT ? self::BODY_MODE_PAX_NEXT : self::BODY_MODE_PAX_GLOBAL;
        $this->currentEntryPath = null;
        $this->currentEntryBuffer = '';
    }

    /**
     * @param string $slice Unpacked entry body bytes for the current entry
     * @throws CldrReleaseException When accumulating a wanted file violates document or selected ceilings
     */
    private function consumeEntryBodySlice(string $slice): void
    {
        if ($this->bodyMode === self::BODY_MODE_SKIP) {
            return;
        }

        if ($this->bodyMode === self::BODY_MODE_COLLECT_FILE) {
            $sliceLength = strlen($slice);
            $newDocSize = strlen($this->currentEntryBuffer) + $sliceLength;
            if ($newDocSize > $this->limits->maxDocumentBytes) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::ArchiveLimitExceeded,
                    $this->package,
                    "Selected file size ({$newDocSize}) exceeds document limit of {$this->limits->maxDocumentBytes} bytes",
                );
            }

            $newTotalSelected = $this->priorSelectedBytes + $this->selectedBytesAdded + $sliceLength;
            if ($newTotalSelected > $this->limits->maxSelectedBytes) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::ArchiveLimitExceeded,
                    $this->package,
                    "Selected files total ({$newTotalSelected}) exceeds limit of {$this->limits->maxSelectedBytes} bytes",
                );
            }

            $this->selectedBytesAdded += $sliceLength;
            $this->currentEntryBuffer .= $slice;

            return;
        }

        $this->currentEntryBuffer .= $slice;
    }

    /**
     * @throws CldrReleaseException When a completed PAX body is malformed or exceeds limits
     */
    private function finalizeCurrentEntryBody(): void
    {
        if ($this->bodyMode === self::BODY_MODE_COLLECT_FILE) {
            if ($this->currentEntryPath !== null) {
                $this->extractedFiles[$this->currentEntryPath] = $this->currentEntryBuffer;
            }
            $this->currentEntryPath = null;
            $this->currentEntryBuffer = '';
            $this->bodyMode = self::BODY_MODE_SKIP;

            return;
        }

        if ($this->bodyMode === self::BODY_MODE_PAX_NEXT || $this->bodyMode === self::BODY_MODE_PAX_GLOBAL) {
            $records = $this->parsePaxBody($this->currentEntryBuffer);
            $isNext = $this->bodyMode === self::BODY_MODE_PAX_NEXT;
            $this->currentEntryBuffer = '';
            $this->bodyMode = self::BODY_MODE_SKIP;

            if ($isNext) {
                $this->nextPax = $records;
                $this->hasPendingNextPax = true;
            } else {
                foreach ($records as $key => $value) {
                    $this->globalPax[$key] = $value;
                }
            }
        }
    }

    /**
     * @param string $body Complete PAX extended header body
     * @return array<string, int|string> Parsed path and size overrides
     * @throws CldrReleaseException When any PAX record is malformed or exceeds limits
     */
    private function parsePaxBody(string $body): array
    {
        $records = [];
        $bodyLength = strlen($body);
        $offset = 0;

        while ($offset < $bodyLength) {
            $spacePos = strpos($body, ' ', $offset);
            if ($spacePos === false || $spacePos === $offset) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    'PAX record is missing length delimiter',
                );
            }

            $lengthToken = substr($body, $offset, $spacePos - $offset);
            if (preg_match(self::PAX_LENGTH_PATTERN, $lengthToken) !== 1) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    'PAX record length is not a positive decimal integer',
                );
            }

            $recordLength = filter_var($lengthToken, FILTER_VALIDATE_INT);
            $prefixLength = $spacePos - $offset;
            if ($recordLength === false || $recordLength < $prefixLength + self::MIN_PAX_RECORD_OVERHEAD_BYTES) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    'PAX record length is out of bounds',
                );
            }

            if ($offset + $recordLength > $bodyLength || $body[$offset + $recordLength - 1] !== "\n") {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    'PAX record is truncated or missing trailing newline',
                );
            }

            $payload = substr($body, $spacePos + 1, $recordLength - $prefixLength - 2);
            $equalsPos = strpos($payload, '=');
            if ($equalsPos === false || $equalsPos === 0) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    'PAX record is missing key=value separator',
                );
            }

            $key = substr($payload, 0, $equalsPos);
            if (str_contains($key, "\0")) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    'PAX record key contains NUL byte',
                );
            }

            $value = substr($payload, $equalsPos + 1);
            if ($key === self::PAX_KEY_PATH) {
                if (strlen($value) > self::MAX_PATH_BYTES) {
                    throw CldrReleaseException::corrupt(
                        CldrFailureCode::ArchiveLimitExceeded,
                        $this->package,
                        'PAX path length exceeds maximum allowed path length of ' . self::MAX_PATH_BYTES . ' bytes',
                    );
                }
                $records[self::PAX_KEY_PATH] = $value;
            } elseif ($key === self::PAX_KEY_SIZE) {
                if (preg_match(self::PAX_SIZE_PATTERN, $value) !== 1) {
                    throw CldrReleaseException::corrupt(
                        CldrFailureCode::MalformedArchive,
                        $this->package,
                        'PAX size attribute must be a non-negative decimal integer',
                    );
                }

                $parsedSize = filter_var($value, FILTER_VALIDATE_INT);
                if ($parsedSize === false || $parsedSize > $this->limits->maxEntryUnpackedBytes) {
                    throw CldrReleaseException::corrupt(
                        CldrFailureCode::ArchiveLimitExceeded,
                        $this->package,
                        "PAX size attribute exceeds entry limit of {$this->limits->maxEntryUnpackedBytes} bytes",
                    );
                }
                $records[self::PAX_KEY_SIZE] = $parsedSize;
            }

            $offset += $recordLength;
        }

        return $records;
    }

    /**
     * @return array<string, int|string> Merged PAX overrides for the current entry
     */
    private function consumeEffectivePax(): array
    {
        $effective = $this->globalPax;
        foreach ($this->nextPax as $key => $value) {
            $effective[$key] = $value;
        }

        $this->nextPax = [];
        $this->hasPendingNextPax = false;

        return $effective;
    }

    /**
     * @param string $block 512-byte tar header block
     * @throws CldrReleaseException When the octal header checksum is invalid or does not match
     */
    private function verifyHeaderChecksum(string $block): void
    {
        $declared = $this->parseOctalField(
            substr($block, self::TAR_CHECKSUM_OFFSET, self::TAR_CHECKSUM_LENGTH),
            'checksum',
        );

        $normalized = substr_replace(
            $block,
            str_repeat(' ', self::TAR_CHECKSUM_LENGTH),
            self::TAR_CHECKSUM_OFFSET,
            self::TAR_CHECKSUM_LENGTH,
        );
        $bytes = unpack('C*', $normalized);
        $computed = $bytes === false ? 0 : array_sum($bytes);

        if ($computed !== $declared) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Tar header checksum mismatch',
            );
        }
    }

    /**
     * @param string $field Raw fixed-width octal header field
     * @param string $fieldName Field name for diagnostics
     * @return int Parsed non-negative integer
     * @throws CldrReleaseException When the field is empty, non-octal, or overflows integer bounds
     */
    private function parseOctalField(string $field, string $fieldName): int
    {
        $nullPos = strpos($field, "\0");
        if ($nullPos !== false) {
            $tail = substr($field, $nullPos + 1);
            if ($tail !== '' && strspn($tail, "\0 ") !== strlen($tail)) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::MalformedArchive,
                    $this->package,
                    "Tar header {$fieldName} field contains trailing non-padding bytes",
                );
            }
            $digits = substr($field, 0, $nullPos);
        } else {
            $digits = $field;
        }

        $digits = trim($digits, ' ');
        if ($digits === '' || preg_match(self::OCTAL_PATTERN, $digits) !== 1) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                "Tar header {$fieldName} field is not valid octal",
            );
        }

        $value = octdec($digits);
        if (!is_int($value) || $value < 0) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                "Tar header {$fieldName} field overflows integer range",
            );
        }

        return $value;
    }

    private function extractUstarPath(string $block): string
    {
        $nameField = substr($block, self::TAR_NAME_OFFSET, self::TAR_NAME_LENGTH);
        $nameNull = strpos($nameField, "\0");
        $name = $nameNull === false ? $nameField : substr($nameField, 0, $nameNull);

        $magic = substr($block, self::TAR_MAGIC_OFFSET, self::TAR_MAGIC_LENGTH);
        if ($magic !== self::USTAR_MAGIC && $magic !== self::GNU_OLD_MAGIC) {
            return $name;
        }

        $prefixField = substr($block, self::TAR_PREFIX_OFFSET, self::TAR_PREFIX_LENGTH);
        $prefixNull = strpos($prefixField, "\0");
        $prefix = $prefixNull === false ? $prefixField : substr($prefixField, 0, $prefixNull);

        if ($prefix === '') {
            return $name;
        }

        return $prefix . '/' . $name;
    }

    /**
     * @param string $rawPath Unvalidated entry path from ustar or PAX
     * @param bool $isDirectory Whether the entry is a directory ('5')
     * @return string Normalized safe archive path
     * @throws CldrReleaseException When the path is unsafe, outside 'package/', duplicated, or exceeds retained path limits
     */
    private function validateAndRecordPath(string $rawPath, bool $isDirectory): string
    {
        if (strlen($rawPath) > self::MAX_PATH_BYTES) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                'Tar entry path exceeds maximum allowed length of ' . self::MAX_PATH_BYTES . ' bytes',
            );
        }

        if (
            $rawPath === ''
            || str_contains($rawPath, "\0")
            || str_contains($rawPath, '\\')
            || str_starts_with($rawPath, '/')
        ) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsafeArchiveEntry,
                $this->package,
                'Tar entry path is empty, absolute, or contains forbidden characters',
            );
        }

        if ($isDirectory) {
            $normalized = str_ends_with($rawPath, '/') ? substr($rawPath, 0, -1) : $rawPath;
        } else {
            if (str_ends_with($rawPath, '/')) {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::UnsafeArchiveEntry,
                    $this->package,
                    'Regular file tar entry must not end with a slash',
                );
            }
            $normalized = $rawPath;
        }

        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw CldrReleaseException::corrupt(
                    CldrFailureCode::UnsafeArchiveEntry,
                    $this->package,
                    'Tar entry path contains empty or traversal segments',
                );
            }
        }

        if ($segments[0] !== self::REQUIRED_ROOT_SEGMENT) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsafeArchiveEntry,
                $this->package,
                "Tar entry path lies outside required '" . self::REQUIRED_ROOT_SEGMENT . "/' root",
            );
        }

        if (!$isDirectory && count($segments) < 2) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsafeArchiveEntry,
                $this->package,
                "Regular file tar entry must lie under '" . self::REQUIRED_ROOT_SEGMENT . "/'",
            );
        }

        if (isset($this->seenPaths[$normalized])) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::UnsafeArchiveEntry,
                $this->package,
                'Tar archive contains a duplicate normalized entry path',
            );
        }

        $this->retainedPathBytes += strlen($normalized);
        if ($this->retainedPathBytes > self::MAX_RETAINED_PATH_BYTES) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "Retained archive path metadata ({$this->retainedPathBytes}) exceeds limit of " . self::MAX_RETAINED_PATH_BYTES . ' bytes',
            );
        }

        $this->seenPaths[$normalized] = true;

        return $normalized;
    }

    /**
     * @param int $entrySize Declared regular file size in bytes
     * @throws CldrReleaseException When the declared file exceeds document or cumulative selected limits
     */
    private function enforceSelectedFileBudget(int $entrySize): void
    {
        if ($entrySize > $this->limits->maxDocumentBytes) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "Selected file size ({$entrySize}) exceeds document limit of {$this->limits->maxDocumentBytes} bytes",
            );
        }

        $projectedTotal = $this->priorSelectedBytes + $this->selectedBytesAdded + $entrySize;
        if ($projectedTotal > $this->limits->maxSelectedBytes) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::ArchiveLimitExceeded,
                $this->package,
                "Selected files total ({$projectedTotal}) exceeds limit of {$this->limits->maxSelectedBytes} bytes",
            );
        }
    }

    /**
     * @throws CldrReleaseException When the tar stream ended truncated, with pending PAX, or without end-of-archive markers
     */
    private function verifyTarEndOfArchive(): void
    {
        if ($this->state !== self::STATE_HEADER || $this->headerBuffer !== '') {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Tar archive ended mid-entry or with an incomplete 512-byte block',
            );
        }

        if ($this->hasPendingNextPax) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'PAX extended header appeared at end of archive without a following entry',
            );
        }

        if ($this->endZeroBlocks < self::MIN_END_ZERO_BLOCKS) {
            throw CldrReleaseException::corrupt(
                CldrFailureCode::MalformedArchive,
                $this->package,
                'Tar archive is missing the required two 512-byte zero end-of-archive blocks',
            );
        }
    }

    private function unpackedAvailableBytes(): int
    {
        return strlen($this->unpackedBuffer) - $this->unpackedBufferOffset;
    }

    private function takeUnpackedBytes(int $length): string
    {
        $slice = substr($this->unpackedBuffer, $this->unpackedBufferOffset, $length);
        $this->unpackedBufferOffset += $length;
        $this->unpackedBytesParsed += $length;

        return $slice;
    }

    private function skipUnpackedBytes(int $length): void
    {
        $this->unpackedBufferOffset += $length;
        $this->unpackedBytesParsed += $length;
    }

    private function compactUnpackedBuffer(bool $onlyAboveThreshold): void
    {
        $totalLength = strlen($this->unpackedBuffer);
        if ($this->unpackedBufferOffset >= $totalLength) {
            $this->unpackedBuffer = '';
            $this->unpackedBufferOffset = 0;

            return;
        }

        if (!$onlyAboveThreshold || $this->unpackedBufferOffset >= self::BUFFER_COMPACT_THRESHOLD_BYTES) {
            $this->unpackedBuffer = substr($this->unpackedBuffer, $this->unpackedBufferOffset);
            $this->unpackedBufferOffset = 0;
        }
    }

    private function releaseStreamingBuffers(): void
    {
        $this->inflator = null;
        $this->compressedArchive = '';
        $this->unpackedBuffer = '';
        $this->unpackedBufferOffset = 0;
        $this->headerBuffer = '';
        $this->currentEntryBuffer = '';
        $this->currentEntryPath = null;
        $this->seenPaths = [];
        $this->globalPax = [];
        $this->nextPax = [];
        $this->hasPendingNextPax = false;
    }

    private function releaseOnFailure(): void
    {
        $this->releaseStreamingBuffers();
        $this->extractedFiles = [];
        $this->closed = true;
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Closure;
use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogValue;
use Hilos\Files\ContentHash;
use Hilos\Fs\Exception\FileMoveException;
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FilePermissionException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
use Hilos\Utils\Logger;
use JsonException;
use stdClass;
use Throwable;

/**
 * Streaming codec for one immutable change log archive file.
 */
final class ChangeLogBatchFile
{
    public const string TABLE_KEY = 'table';
    public const string ROW_KEY = 'row';
    public const string SHA256_KEY = 'sha256';
    public const string BYTES_KEY = 'bytes';
    public const string COUNTS_KEY = 'counts';

    private const string FORMAT = 'hilos-change-log-batch';
    private const int FORMAT_VERSION = 1;

    private const string FORMAT_KEY = 'format';
    private const string FORMAT_VERSION_KEY = 'formatVersion';
    private const string MONTH_KEY = 'month';
    private const string FILE_VERSION_KEY = 'fileVersion';
    private const string WRITTEN_AT_KEY = 'writtenAt';
    private const string END_KEY = 'end';
    private const string REWRITE_PART_SUFFIX = '.part';

    private const int STREAM_BUFFER_ROWS = 1024;
    private const int RECORD_HASH_BYTES = 32;
    private const string GZIP_SIGNATURE = "\x1f\x8b\x08";
    private const int GZIP_TRAILER_BYTES = 8;
    // PHP can insert a docref link between the function origin and the diagnostic body.
    private const string GZIP_READ_ERRNO_PATTERN =
        "~\Agzgets\(\)(?: \[<a href='.*?'>.*?</a>\])?: Read of [0-9]+ bytes failed with errno=-?[0-9]+ ~s";
    /** Bound compressed bytes read and hashed per watchdog declaration. */
    private const int HASH_PORTION_BYTES = 4 * 1024 * 1024;
    private const string SNAPSHOT_PREFIX = 'hilos-change-log-return-';
    private const string UNSIGNED_BIGINT_MAX = '18446744073709551615';

    /** Integer columns other than id and created_at, which every archived table has. */
    private const array TABLE_INTEGER_COLUMNS = [
        ChangeLogReceipt::_table => [
            ChangeLogReceipt::actor_user_id, ChangeLogReceipt::subject_user_id, ChangeLogReceipt::session_id, ChangeLogReceipt::open_handovers,
        ],
        ChangeLogEntry::_table => [ChangeLogEntry::receipt_id, ChangeLogEntry::table_id],
        ChangeLogChange::_table => [ChangeLogChange::log_id, ChangeLogChange::field_id, ChangeLogChange::old_present, ChangeLogChange::new_present],
        ChangeLogValue::_table => [ChangeLogValue::change_id],
    ];

    private const array UNSIGNED_BIGINT_COLUMNS = [
        ChangeLogEntry::id, ChangeLogEntry::receipt_id, ChangeLogChange::log_id, ChangeLogValue::change_id,
    ];

    /**
     * @param ChangeLogMonth $month Archive month
     * @param int $version Positive file version for that month
     * @return string Published filename
     *
     * @throws InvalidFormatException When the file version is not positive
     */
    public static function fileName(ChangeLogMonth $month, int $version): string
    {
        if ($version < 1) {
            throw new InvalidFormatException('A change log file version must be positive');
        }

        return $month->toString() . ".v{$version}.jsonl.gz";
    }

    /**
     * Write a temporary file in iterator order. The caller owns cleanup and publication.
     *
     * @param string $partPath Absolute path of the temporary file
     * @param array{month: string, fileVersion: int, writtenAt: int} $header Calendar key, positive version and epoch milliseconds
     * @param iterable<array{table: string, row: array<string, int|string|null>}> $rows Live SQL rows with a binary record-key hash
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for each read and compression portion
     * @param int $portionRows Positive maximum rows per portion
     * @return array<string, int> Counts by physical table name, including tables with zero rows
     *
     * @throws FileWriteException When the header or a row is invalid, or the gzip file cannot be completed
     */
    public static function write(
        string $partPath,
        array $header,
        iterable $rows,
        ?Closure $withinPortion = null,
        int $portionRows = self::STREAM_BUFFER_ROWS,
    ): array {
        $portions = self::streamPortions(self::writeSteps($partPath, $header, $rows), $portionRows, $withinPortion);
        foreach ($portions as $portion) {
            // Advancing the stream compresses the rows inside the executor.
        }
        return $portions->getReturn();
    }

    /**
     * Read the verified copy in the caller's private restore directory. Expose the prepared file only after readback.
     * The caller owns cleanup of the directory, including any interrupted part.
     *
     * @param string $sourcePath Absolute path of the private unpacked batch
     * @param string $preparedPath Unused absolute path in the private directory, with an unused sibling part path
     * @param ChangeLogMonth $month Month named in the copy list
     * @param int $version File version named in the copy list
     * @param string $expectedSha256 Digest of the compressed input named in the copy list
     * @param Closure(ChangeLogMonth, string, array<string, int|string|null>): array<string, int|string|null> $transform Column-preserving rewrite
     * @return array{sha256: string, bytes: int, counts: array<string, int>} Prepared digest, compressed size and counts by physical table
     *
     * @throws FileReadException When the input or readback does not verify
     * @throws FileWriteException When the prepared file cannot be completed
     * @throws Throwable Any row transformation failure
     *
     * @internal
     */
    public static function rewrite(
        string $sourcePath,
        string $preparedPath,
        ChangeLogMonth $month,
        int $version,
        string $expectedSha256,
        Closure $transform,
    ): array {
        $monthKey = $month->toString();
        $partPath = $preparedPath . self::REWRITE_PART_SUFFIX;
        if (file_exists($preparedPath) || is_link($preparedPath) || file_exists($partPath) || is_link($partPath)) {
            throw new FileWriteException("Journal archive month {$monthKey}: the preparation path is already occupied");
        }

        try {
            self::verifyDigest($sourcePath, $expectedSha256);
            $header = [];
            $checkHeader = static function (array $metadata) use ($sourcePath, $month, $version, &$header): void {
                self::verifyBatchHeader($sourcePath, $metadata, $month, $version);
                $header = $metadata;
            };
            $source = self::scan($sourcePath, verifyHeader: $checkHeader);
            $source->rewind();
            $counts = self::write($partPath, $header, self::rewriteRows($source, $month, $transform));
            self::assertCounts($partPath, $counts, $source->getReturn(), 'input counts');

            $readback = self::scan($partPath);
            foreach ($readback as $row) {
                // Consume the finished gzip through its end counts and trailer.
            }
            self::assertCounts($partPath, $readback->getReturn(), $counts, 'written counts');
            $result = [
                self::SHA256_KEY => self::digest($partPath, null),
                self::BYTES_KEY => FsPath::size($partPath),
                self::COUNTS_KEY => $counts,
            ];
            FsPath::move($partPath, $preparedPath);
            return $result;
        } catch (FileReadException $failure) {
            throw new FileReadException("Journal archive month {$monthKey}: cannot verify the archive batch", previous: $failure);
        } catch (FileWriteException | FileNotFoundException | FileMoveException $failure) {
            throw new FileWriteException("Journal archive month {$monthKey}: cannot complete the prepared archive batch", previous: $failure);
        }
    }

    /**
     * @param string $path Absolute path of the batch file
     * @return iterable<array{table: string, row: array<string, int|string|null>}> Validated SQL rows in file order
     * @throws FileReadException During iteration if the file is absent, unreadable, incomplete, or malformed
     */
    public static function read(string $path): iterable
    {
        return self::scan($path);
    }

    /**
     * Deliver bounded, parent-first portions from a private copy of the exact compressed bytes hashed below.
     * During preparation the consumer may only save candidate chunks. During replay it must validate each
     * portion against the published manifest before writing, and reconcile counts only after this call returns.
     *
     * @param string $path Absolute path of the published batch file
     * @param ChangeLogMonth $month Archive month from the batch
     * @param int $version Active file version from the batch
     * @param string $expectedSha256 Published digest of the compressed file
     * @param int $expectedEntries Journal entry count from the batch
     * @param array<string, list<string>> $liveColumns Live journal column names by table
     * @param Closure(list<array{table: string, row: array<string, int|string|null>}>): void $accept Consumes one whole portion
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for snapshot I/O, hashing and reading
     * @param int $portionRows Positive maximum rows per portion
     * @param ?Closure(int): int $publishedPortionRows Published size of each one-based portion, or null when preparing a candidate
     * @return array<string, int> Counts verified against the end of the stream and batch metadata
     * @throws ChangeLogBatchReturnFileException When the file is absent, damaged or has different columns
     * @throws ChangeLogBatchReturnSnapshotException When a private snapshot read or close fails at the filesystem level
     * @throws FileWriteException When a private snapshot cannot be created or written
     * @throws FilePermissionException When the private snapshot cannot be restricted to the worker user
     * @throws LogicException When the portion size is invalid
     * @throws Throwable Any consumer or executor failure
     */
    public static function returnPortions(
        string $path,
        ChangeLogMonth $month,
        int $version,
        string $expectedSha256,
        int $expectedEntries,
        array $liveColumns,
        Closure $accept,
        ?Closure $withinPortion = null,
        int $portionRows = self::STREAM_BUFFER_ROWS,
        ?Closure $publishedPortionRows = null,
    ): array {
        if ($portionRows < 1) {
            throw new LogicException('A change log return portion must hold at least one row');
        }

        $open = static fn (): array => FsPath::openUnlinkedGzipSnapshot(self::SNAPSHOT_PREFIX);
        [$snapshot, $gzip] = $withinPortion === null ? $open() : $withinPortion($open);
        $readComplete = false;
        try {
            try {
                $snapshotBytes = self::copyVerifiedBytes($path, $snapshot, $expectedSha256, $withinPortion);
            } catch (ChangeLogBatchReturnFileException $failure) {
                throw $failure;
            } catch (FileReadException $failure) {
                $refusal = $failure->getPrevious() instanceof FileNotFoundException
                    ? ChangeLogBatchReturnRefusal::FileMissing
                    : ChangeLogBatchReturnRefusal::FileDamaged;
                throw new ChangeLogBatchReturnFileException($refusal, "Cannot verify change log batch {$path}", $failure);
            }
            $checkHeader = static fn (array $header) => self::verifyBatchHeader($path, $header, $month, $version);
            try {
                $readTrailer = static fn (): string => self::readGzipTrailerFromHandle($snapshot, $path, $snapshotBytes);
                $trailer = $withinPortion === null ? $readTrailer() : $withinPortion($readTrailer);
                $steps = self::streamPortions(
                    self::scanStream($gzip, $path, $trailer, verifyHeader: $checkHeader, privateSnapshot: true),
                    $publishedPortionRows ?? $portionRows,
                    $withinPortion,
                );
                $counts = self::consumeReturnPortions(
                    $steps, $path, $expectedEntries, $liveColumns, $accept, $portionRows, $publishedPortionRows !== null,
                );
                $readComplete = true;
                return $counts;
            } catch (ChangeLogBatchReturnFileException | ChangeLogBatchReturnSnapshotException $failure) {
                throw $failure;
            } catch (FileReadException $failure) {
                throw new ChangeLogBatchReturnFileException(
                    ChangeLogBatchReturnRefusal::FileDamaged,
                    "Cannot verify change log batch {$path}",
                    $failure,
                );
            }
        } finally {
            $close = static function () use ($snapshot, $gzip, $path, $readComplete): void {
                // warning-suppressed: a failed close triggers a retry after a complete read or is logged on an aborted one
                $closedReader = @gzclose($gzip);
                // warning-suppressed: the raw close is checked alongside the gzip close
                $closedSnapshot = @fclose($snapshot);
                if ($closedReader && $closedSnapshot) {
                    return;
                }
                $failedHandles = match (true) {
                    $closedReader => 'raw stream',
                    $closedSnapshot => 'gzip reader',
                    default => 'gzip reader and raw stream',
                };
                $message = "Cannot close the private return snapshot for {$path}: {$failedHandles}";
                if ($readComplete) {
                    throw new ChangeLogBatchReturnSnapshotException($message);
                }
                Logger::error($message);
            };
            $withinPortion === null ? $close() : $withinPortion($close);
        }
    }

    /**
     * Scan the batch for structure, exact counts and columns, and optionally verify the compressed bytes.
     *
     * @param string $path Absolute path of the batch file
     * @param ?string $expectedSha256 Expected digest of the compressed bytes, or null to skip the digest pass
     * @param array<string, int> $expectedCounts Expected row counts by physical table name, including zero counts
     * @param array<string, list<string>> $liveColumns Live column names by physical table name
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for each verification portion
     * @param int $portionRows Positive maximum rows per verification portion
     * @throws FileReadException When reading fails or the structure, counts, columns or digest differ
     */
    public static function verify(
        string $path,
        ?string $expectedSha256,
        array $expectedCounts,
        array $liveColumns,
        ?Closure $withinPortion = null,
        int $portionRows = self::STREAM_BUFFER_ROWS,
    ): void {
        $counts = self::verifyColumns($path, $liveColumns, $withinPortion, $portionRows);
        self::assertCounts($path, $counts, $expectedCounts, 'expected counts');
        if ($expectedSha256 !== null) {
            self::verifyDigest($path, $expectedSha256, $withinPortion);
        }
    }

    /**
     * Pin the digest before readback and check it again after every row has been verified.
     *
     * @param string $path Absolute path of the finished temporary file
     * @param array<string, int> $expectedCounts Counts selected from the snapshot
     * @param array<string, list<string>> $liveColumns Live journal columns by physical table
     * @param Closure(Closure): mixed $withinPortion Synchronous executor for verification and hashing
     * @param int $portionRows Positive maximum rows per verification portion
     * @return string Digest of the verified compressed bytes
     * @throws FileReadException When reading fails or any structure, count, column or digest check fails
     */
    public static function verifyAndDigest(
        string $path,
        array $expectedCounts,
        array $liveColumns,
        Closure $withinPortion,
        int $portionRows,
    ): string {
        $sha256 = self::digest($path, $withinPortion);
        self::verify($path, $sha256, $expectedCounts, $liveColumns, $withinPortion, $portionRows);
        return $sha256;
    }

    /**
     * Verifies an interrupted batch against the metadata available after live rows have been deleted.
     *
     * @param string $path Absolute published path
     * @param string $expectedSha256 Expected digest of compressed bytes
     * @param int $expectedEntries Expected journal entry count from the batch record
     * @param array<string, list<string>> $liveColumns Live journal columns by physical table
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for verification and hashing
     * @param int $portionRows Positive maximum rows per verification portion
     * @throws FileReadException When any structure, count, column or digest check fails
     */
    public static function verifyForDeletion(
        string $path,
        string $expectedSha256,
        int $expectedEntries,
        array $liveColumns,
        ?Closure $withinPortion = null,
        int $portionRows = self::STREAM_BUFFER_ROWS,
    ): void {
        $counts = self::verifyColumns($path, $liveColumns, $withinPortion, $portionRows, allowPreviousColumns: true);
        if ($counts[ChangeLogEntry::_table] !== $expectedEntries) {
            throw self::readFailure($path, 'entry count differs from batch metadata');
        }
        self::verifyDigest($path, $expectedSha256, $withinPortion);
    }

    /**
     * @param string $path Absolute batch path
     * @param string $expectedSha256 Digest stored before deletion
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for hashing
     * @throws FileReadException When the file is unreadable or has a different digest
     */
    public static function verifyDigest(string $path, string $expectedSha256, ?Closure $withinPortion = null): void
    {
        if (self::digest($path, $withinPortion) !== $expectedSha256) {
            throw self::readFailure($path, 'SHA-256 differs');
        }
    }

    /**
     * Advances a lazy stream inside the executor, including its initial open and final close.
     *
     * @template TValue
     * @template TResult
     * @param Generator<int, TValue, mixed, TResult> $steps A stream yielding once per row
     * @param int|Closure(int): int $portionRows Positive row limit, fixed or supplied for each one-based portion
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor, or null for direct calls
     * @return Generator<int, list<TValue>, mixed, TResult> Items read in each portion, followed by the stream result
     */
    public static function streamPortions(Generator $steps, int|Closure $portionRows, ?Closure $withinPortion): Generator
    {
        $started = false;
        $read = static function (int $limit) use ($steps, &$started): array {
            $portion = [];
            for ($offset = 0; $offset < $limit; ++$offset) {
                if ($started) {
                    $steps->next();
                }
                $started = true;
                if (!$steps->valid()) {
                    break;
                }
                $portion[] = $steps->current();
            }
            return $portion;
        };

        $number = 0;
        do {
            ++$number;
            $limit = $portionRows instanceof Closure ? $portionRows($number) : $portionRows;
            $portion = $withinPortion === null ? $read($limit) : $withinPortion(static fn (): array => $read($limit));
            if ($portion !== []) {
                yield $portion;
            }
        } while (count($portion) === $limit);

        return $steps->getReturn();
    }

    /**
     * @param iterable<array{table: string, row: array<string, int|string|null>}> $rows Decoded SQL rows
     * @param ChangeLogMonth $month Archive month passed to the transformation
     * @param Closure(ChangeLogMonth, string, array<string, int|string|null>): array<string, int|string|null> $transform Row rewrite
     * @return Generator<int, array{table: string, row: array<string, int|string|null>}> Rewritten SQL rows in input order
     * @throws FileWriteException When the transformation changes the column keys or their order
     * @throws Throwable Any input stream or transformation failure
     */
    private static function rewriteRows(iterable $rows, ChangeLogMonth $month, Closure $transform): Generator
    {
        foreach ($rows as $item) {
            $table = $item[self::TABLE_KEY];
            $row = $transform($month, $table, $item[self::ROW_KEY]);
            if (array_keys($row) !== array_keys($item[self::ROW_KEY])) {
                throw new FileWriteException("The rewrite changed the columns for {$table}");
            }
            yield [self::TABLE_KEY => $table, self::ROW_KEY => $row];
        }
    }

    /**
     * @param string $path Absolute path of the archive
     * @param resource $snapshot Unlinked file receiving the hashed compressed bytes
     * @param string $expectedSha256 Digest stored with the archive batch
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for copying and hashing
     * @return int Verified size of the private snapshot in bytes
     * @throws FileReadException When the archive cannot be read or its digest differs
     * @throws FileWriteException When the snapshot cannot be written in full
     */
    private static function copyVerifiedBytes(string $path, $snapshot, string $expectedSha256, ?Closure $withinPortion): int
    {
        $copiedBytes = 0;
        $copy = static function (string $bytes) use ($snapshot, $path, &$copiedBytes): void {
            // warning-suppressed: a failed or short write becomes FileWriteException below
            if (@fwrite($snapshot, $bytes) !== strlen($bytes)) {
                throw new FileWriteException("Cannot write the full private return snapshot for {$path}");
            }
            $copiedBytes += strlen($bytes);
        };
        if (self::digest($path, $withinPortion, $copy) !== $expectedSha256) {
            throw self::readFailure($path, 'SHA-256 differs');
        }
        $check = static function () use ($path, $snapshot, $copiedBytes): void {
            // warning-suppressed: a failed flush becomes FileWriteException below
            if (!@fflush($snapshot)) {
                throw new FileWriteException("Cannot flush the private return snapshot for {$path}");
            }
            // warning-suppressed: a failed stat or incomplete snapshot becomes FileWriteException below
            $stat = @fstat($snapshot);
            if ($stat === false || $stat['size'] !== $copiedBytes) {
                throw new FileWriteException("Cannot write the full private return snapshot for {$path}");
            }
        };
        $withinPortion === null ? $check() : $withinPortion($check);
        return $copiedBytes;
    }

    /**
     * @param string $path Absolute batch path
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for each compressed byte range
     * @param ?Closure(string): void $copy Receives each block of the compressed bytes when returning a batch
     * @return string SHA-256 of the compressed bytes
     * @throws FileReadException When the file is absent or unreadable
     */
    private static function digest(string $path, ?Closure $withinPortion, ?Closure $copy = null): string
    {
        $hash = ContentHash::start();
        $offset = 0;
        do {
            $consume = static fn (): int|string => self::digestBlock($path, $offset, $hash, $copy);
            $result = $withinPortion === null ? $consume() : $withinPortion($consume);
            if (is_string($result)) {
                return $result;
            }
            $offset += $result;
        } while (true);
    }

    /**
     * @param string $path Absolute batch path
     * @param int $offset Number of compressed bytes already hashed
     * @param ContentHash $hash Running SHA-256 for the file
     * @param ?Closure(string): void $copy Receives each block of the compressed bytes when returning a batch
     * @return int|string Bytes consumed, or the digest at EOF
     * @throws FileReadException When the next block cannot be read or hashed
     */
    private static function digestBlock(string $path, int $offset, ContentHash $hash, ?Closure $copy): int|string
    {
        try {
            return FsPath::readWith($path, static function ($handle) use ($path, $offset, $hash, $copy): int|string {
                // warning-suppressed: a failed seek becomes FileReadException below
                if (@fseek($handle, $offset) !== 0) {
                    throw self::readFailure($path, 'cannot seek to the next SHA-256 block');
                }
                // warning-suppressed: a failed read or empty read before EOF becomes FileReadException below
                $bytes = @fread($handle, self::HASH_PORTION_BYTES);
                if ($bytes === false || ($bytes === '' && !feof($handle))) {
                    throw self::readFailure($path, 'cannot read the next SHA-256 block');
                }
                if ($bytes === '') {
                    return $hash->finish();
                }
                $copy?->__invoke($bytes);
                $hash->update($bytes);
                return strlen($bytes);
            });
        } catch (FileNotFoundException $error) {
            throw self::readFailure($path, 'file not found during SHA-256 verification', $error);
        } catch (FileReadException $error) {
            if ($copy !== null) {
                clearstatcache(true, $path);
                if (!is_file($path)) {
                    throw new ChangeLogBatchReturnFileException(
                        ChangeLogBatchReturnRefusal::FileMissing,
                        "Cannot open change log batch {$path}",
                        $error,
                    );
                }
            }
            throw $error;
        } catch (LogicException $error) {
            throw self::readFailure($path, 'cannot complete SHA-256 verification', $error);
        }
    }

    /**
     * @param string $partPath Absolute path of the temporary file
     * @param array{month: string, fileVersion: int, writtenAt: int} $header Calendar key, version and write moment
     * @param iterable<array{table: string, row: array<string, int|string|null>}> $rows Selected SQL rows
     * @return Generator<int, null, mixed, array<string, int>> One step per compressed row, returning exact counts
     * @throws FileWriteException When the header or a row is invalid, or the gzip file cannot be completed
     */
    private static function writeSteps(string $partPath, array $header, iterable $rows): Generator
    {
        $header = [
            self::FORMAT_KEY => self::FORMAT,
            self::FORMAT_VERSION_KEY => self::FORMAT_VERSION,
            self::MONTH_KEY => $header[self::MONTH_KEY] ?? null,
            self::FILE_VERSION_KEY => $header[self::FILE_VERSION_KEY] ?? null,
            self::WRITTEN_AT_KEY => $header[self::WRITTEN_AT_KEY] ?? null,
        ];

        try {
            self::validateHeader($header);
        } catch (InvalidFormatException $error) {
            throw new FileWriteException("Cannot write change log batch {$partPath}: {$error->getMessage()}", previous: $error);
        }

        // warning-suppressed: false becomes FileWriteException below
        $gzip = @gzopen($partPath, 'wb');
        if ($gzip === false) {
            throw new FileWriteException("Cannot open change log batch for writing: {$partPath}");
        }

        $counts = self::emptyCounts();
        $finished = false;
        try {
            self::writeLine($gzip, $partPath, $header);
            foreach ($rows as $item) {
                $table = $item[self::TABLE_KEY] ?? null;
                $row = $item[self::ROW_KEY] ?? null;
                if (!is_string($table) || !isset($counts[$table]) || !is_array($row) || !self::isSqlRow($row)) {
                    throw new FileWriteException("Cannot write change log batch {$partPath}: invalid table row");
                }
                $hashColumn = ChangeLogEntry::record_key_hash;
                if ($table === ChangeLogEntry::_table && isset($row[$hashColumn])) {
                    $hash = $row[$hashColumn];
                    if (!is_string($hash) || strlen($hash) !== self::RECORD_HASH_BYTES) {
                        throw new FileWriteException("Cannot write change log batch {$partPath}: invalid record key hash");
                    }
                    $row[$hashColumn] = bin2hex($hash);
                }

                try {
                    self::writeEncodedLine($gzip, $partPath, self::encodeTableRow($partPath, $table, $row));
                } catch (JsonException $error) {
                    throw new FileWriteException("Cannot encode change log batch line in {$partPath}: {$error->getMessage()}", previous: $error);
                }
                ++$counts[$table];
                yield null;
            }
            self::writeLine($gzip, $partPath, [self::END_KEY => $counts]);
            $finished = true;
        } finally {
            // warning-suppressed: a failed close refuses a completed write and preserves any earlier failure
            if (!@gzclose($gzip) && $finished) {
                throw new FileWriteException("Cannot finish writing change log batch: {$partPath}");
            }
        }

        return $counts;
    }

    /**
     * @param string $path Absolute batch path
     * @param array<string, list<string>> $liveColumns Live journal columns by physical table
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for reading and validation
     * @param int $portionRows Positive maximum rows per portion
     * @param bool $allowPreviousColumns Whether to accept a batch written before trigger names were stored
     * @return array<string, int> Verified counts by physical table
     * @throws FileReadException When any row, column set or the stream trailer is invalid
     */
    private static function verifyColumns(
        string $path,
        array $liveColumns,
        ?Closure $withinPortion,
        int $portionRows,
        bool $allowPreviousColumns = false,
    ): array {
        $portions = self::streamPortions(self::scan($path, $liveColumns, $allowPreviousColumns), $portionRows, $withinPortion);
        foreach ($portions as $portion) {
            // The verification executor checks each portion before advancing.
        }
        return $portions->getReturn();
    }

    /**
     * @param Generator<int, list<array{table: string, row: array<string, int|string|null>}>, mixed, array<string, int>> $steps
     * @param string $path Original archive path
     * @param int $expectedEntries Journal entry count from the batch
     * @param array<string, list<string>> $liveColumns Live journal column names by table
     * @param Closure(list<array{table: string, row: array<string, int|string|null>}>): void $accept Consumes one whole portion
     * @param int $portionRows Maximum rows per portion
     * @param bool $published Whether the stream already uses the manifest's exact portion boundaries
     * @return array<string, int> Verified counts by table
     * @throws FileReadException When the entry count or schema differs
     * @throws Throwable Any consumer or executor failure
     */
    private static function consumeReturnPortions(
        Generator $steps,
        string $path,
        int $expectedEntries,
        array $liveColumns,
        Closure $accept,
        int $portionRows,
        bool $published,
    ): array {
        $differentTable = null;
        $fileColumns = [];
        $receiptId = null;
        $pending = [];
        $operation = [];
        foreach ($steps as $portion) {
            foreach ($portion as $item) {
                $table = $item[self::TABLE_KEY];
                $row = $item[self::ROW_KEY];
                $columns = $fileColumns[$table] ??= self::expectedColumns($table, $row, $liveColumns, allowPreviousColumns: true);
                if ($columns === null || !self::columnsMatch($row, $columns)) {
                    $differentTable ??= $table;
                }
                if ($differentTable !== null || $published) {
                    continue;
                }
                if (
                    $table === ChangeLogReceipt::_table
                    || ($table === ChangeLogEntry::_table
                        && ($receiptId === null || (string)$row[ChangeLogEntry::receipt_id] !== $receiptId))
                ) {
                    self::queueReturnOperation($pending, $operation, $accept, $portionRows);
                    $operation = [];
                    $receiptId = $table === ChangeLogReceipt::_table ? (string)$row[ChangeLogReceipt::id] : null;
                }
                $operation[] = $item;
                if (count($operation) === $portionRows) {
                    self::queueReturnOperation($pending, $operation, $accept, $portionRows);
                    $operation = [];
                }
            }
            if ($published && $differentTable === null) {
                $accept($portion);
            }
        }

        $counts = $steps->getReturn();
        if ($counts[ChangeLogEntry::_table] !== $expectedEntries) {
            throw self::readFailure($path, 'entry count differs from batch metadata');
        }
        if ($differentTable !== null) {
            throw new ChangeLogBatchReturnFileException(
                ChangeLogBatchReturnRefusal::FileSchema,
                "Cannot return change log batch {$path}: column set differs for {$differentTable}",
            );
        }
        self::queueReturnOperation($pending, $operation, $accept, $portionRows);
        if ($pending !== []) {
            $accept($pending);
        }
        return $counts;
    }

    /**
     * @param list<array{table: string, row: array<string, int|string|null>}> $pending Complete operations buffered for one portion
     * @param list<array{table: string, row: array<string, int|string|null>}> $operation Whole operation or full piece of a larger one
     * @param Closure(list<array{table: string, row: array<string, int|string|null>}>): void $accept Consumes one whole portion
     * @param int $portionRows Maximum rows per portion
     */
    private static function queueReturnOperation(array &$pending, array $operation, Closure $accept, int $portionRows): void
    {
        if (count($pending) + count($operation) > $portionRows) {
            $accept($pending);
            $pending = [];
        }
        array_push($pending, ...$operation);
        if (count($pending) === $portionRows) {
            $accept($pending);
            $pending = [];
        }
    }

    /**
     * @return array<string, int> One counter for each journal table in file format order
     */
    private static function emptyCounts(): array
    {
        return array_fill_keys(ChangeLogPartitions::TABLES, 0);
    }

    /**
     * @param array<string, mixed> $header Decoded header
     *
     * @throws InvalidFormatException When required file metadata is invalid
     */
    private static function validateHeader(array $header): void
    {
        if (
            ($header[self::FORMAT_KEY] ?? null) !== self::FORMAT
            || ($header[self::FORMAT_VERSION_KEY] ?? null) !== self::FORMAT_VERSION
            || !is_string($header[self::MONTH_KEY] ?? null)
            || !is_int($header[self::FILE_VERSION_KEY] ?? null)
            || $header[self::FILE_VERSION_KEY] < 1
            || !is_int($header[self::WRITTEN_AT_KEY] ?? null)
        ) {
            throw new InvalidFormatException('Invalid change log batch header');
        }
        ChangeLogMonth::fromString($header[self::MONTH_KEY]);
    }

    /**
     * @param string $path Absolute path of the batch file
     * @param array<string, mixed> $header Structurally validated header
     * @param ChangeLogMonth $month Expected archive month
     * @param int $version Expected file version
     * @throws FileReadException When the header identifies a different batch
     */
    private static function verifyBatchHeader(string $path, array $header, ChangeLogMonth $month, int $version): void
    {
        if ($header[self::MONTH_KEY] !== $month->toString() || $header[self::FILE_VERSION_KEY] !== $version) {
            throw self::readFailure($path, 'header month or version differs from batch metadata');
        }
    }

    /**
     * @param array<mixed> $row SQL row
     * @return bool Whether every column has a named key and scalar SQL value
     */
    private static function isSqlRow(array $row): bool
    {
        foreach ($row as $name => $value) {
            if (!is_string($name) || ($value !== null && !is_string($value) && !is_int($value))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $path Absolute batch path
     * @param string $table Physical journal table
     * @param array<string, int|string|null> $row SQL row with its binary hash already converted to hex
     * @return string JSON table line without the line terminator
     * @throws JsonException When a field cannot be encoded as JSON
     * @throws FileWriteException When a SQL integer cannot be represented exactly
     */
    private static function encodeTableRow(string $path, string $table, array $row): string
    {
        $wideIntegers = [];
        foreach ([ChangeLogEntry::id, ChangeLogEntry::created_at, ...self::TABLE_INTEGER_COLUMNS[$table]] as $column) {
            $value = $row[$column] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $integer = (int)$value;
            if ((string)$integer === $value) {
                $row[$column] = $integer;
                continue;
            }
            if (
                !in_array($column, self::UNSIGNED_BIGINT_COLUMNS, true)
                || !ctype_digit($value)
                || strlen($value) > strlen(self::UNSIGNED_BIGINT_MAX)
                || (strlen($value) === strlen(self::UNSIGNED_BIGINT_MAX) && strcmp($value, self::UNSIGNED_BIGINT_MAX) > 0)
                || $value[0] === '0'
            ) {
                throw new FileWriteException("Cannot encode integer {$table}.{$column} in change log batch {$path}");
            }
            $wideIntegers[$column] = $value;
        }

        if ($wideIntegers === []) {
            return json_encode([self::TABLE_KEY => $table, self::ROW_KEY => (object)$row], JSON_THROW_ON_ERROR);
        }

        // Write the validated decimal token directly. PHP's JSON encoder would quote it or lose precision through a float.
        $fields = [];
        foreach ($row as $column => $value) {
            $fields[] = json_encode($column, JSON_THROW_ON_ERROR) . ':' . ($wideIntegers[$column] ?? json_encode($value, JSON_THROW_ON_ERROR));
        }
        return '{"' . self::TABLE_KEY . '":' . json_encode($table, JSON_THROW_ON_ERROR)
            . ',"' . self::ROW_KEY . '":{' . implode(',', $fields) . '}}';
    }

    /**
     * @param resource $gzip Open gzip writer
     * @param string $path Absolute batch path
     * @param array<string, mixed> $fields Fields of one JSONL object
     *
     * @throws FileWriteException When encoding fails or the line is not fully written
     */
    private static function writeLine($gzip, string $path, array $fields): void
    {
        try {
            $line = json_encode($fields, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new FileWriteException("Cannot encode change log batch line in {$path}: {$error->getMessage()}", previous: $error);
        }
        self::writeEncodedLine($gzip, $path, $line);
    }

    /**
     * @param resource $gzip Open gzip writer
     * @param string $path Absolute batch path
     * @param string $line Encoded JSONL object without the line terminator
     * @throws FileWriteException When the line is not fully written
     */
    private static function writeEncodedLine($gzip, string $path, string $line): void
    {
        $line .= "\n";
        // warning-suppressed: a failed or short write becomes FileWriteException below
        if (@gzwrite($gzip, $line) !== strlen($line)) {
            throw new FileWriteException("Cannot write change log batch line: {$path}");
        }
    }

    /**
     * @param string $path Absolute batch path
     * @param ?array<string, list<string>> $liveColumns When set, verify columns and yield one empty step per row
     * @param bool $allowPreviousColumns Whether to accept a batch written before trigger names were stored
     * @param ?Closure(array<string, mixed>): void $verifyHeader Optional check of the validated header against the batch
     * @return Generator<int, array{table: string, row: array<string, int|string|null>}|null, mixed, array<string, int>> Scan steps and counts
     *
     * @throws FileReadException When the batch cannot be read to a valid end
     */
    private static function scan(
        string $path,
        ?array $liveColumns = null,
        bool $allowPreviousColumns = false,
        ?Closure $verifyHeader = null,
    ): Generator {
        $gzipTrailer = self::readGzipTrailer($path);
        // warning-suppressed: false becomes FileReadException below
        $gzip = @gzopen($path, 'rb');
        if ($gzip === false) {
            throw self::readFailure($path, 'cannot open the gzip stream');
        }

        $finished = false;
        try {
            $counts = yield from self::scanStream(
                $gzip,
                $path,
                $gzipTrailer,
                $liveColumns,
                $verifyHeader,
                allowPreviousColumns: $allowPreviousColumns,
            );
            $finished = true;
            return $counts;
        } finally {
            // warning-suppressed: a close failure refuses a fully consumed stream and preserves any earlier failure
            if (!@gzclose($gzip) && $finished) {
                throw self::readFailure($path, 'cannot close the gzip stream');
            }
        }
    }

    /**
     * @param resource $gzip Open gzip reader owned by the caller
     * @param string $path Archive path for diagnostics
     * @param string $gzipTrailer Raw CRC32 and uncompressed-size trailer
     * @param ?array<string, list<string>> $liveColumns When set, verify columns and yield one empty step per row
     * @param ?Closure(array<string, mixed>): void $verifyHeader Optional check of the validated header against the batch
     * @param bool $privateSnapshot Whether system read failures came from the private return snapshot
     * @param bool $allowPreviousColumns Whether to accept a batch written before trigger names were stored
     * @return Generator<int, array{table: string, row: array<string, int|string|null>}|null, mixed, array<string, int>> Scan steps and counts
     *
     * @throws FileReadException When the batch cannot be read to a valid end
     */
    private static function scanStream(
        $gzip,
        string $path,
        string $gzipTrailer,
        ?array $liveColumns = null,
        ?Closure $verifyHeader = null,
        bool $privateSnapshot = false,
        bool $allowPreviousColumns = false,
    ): Generator {
        $counts = self::emptyCounts();
        $fileColumns = [];
        $crc = hash_init('crc32b');
        $decodedBytes = 0;
        $header = self::readLine($gzip, $path, $privateSnapshot);
        if ($header === null) {
            throw self::readFailure($path, 'missing header');
        }
        try {
            $metadata = self::decodeLine($path, $header);
            self::validateHeader($metadata);
        } catch (InvalidFormatException $error) {
            throw self::readFailure($path, $error->getMessage(), $error);
        }
        $verifyHeader?->__invoke($metadata);
        hash_update($crc, $header);
        $decodedBytes += strlen($header);

        while (($line = self::readLine($gzip, $path, $privateSnapshot)) !== null) {
            hash_update($crc, $line);
            $decodedBytes += strlen($line);
            $item = self::decodeLine($path, $line);
            if (array_key_exists(self::END_KEY, $item)) {
                self::verifyEnd($gzip, $path, $item, $counts, $privateSnapshot);
                if ($gzipTrailer !== strrev(hash_final($crc, true)) . pack('V', $decodedBytes)) {
                    throw self::readFailure($path, 'gzip trailer does not match the decoded stream');
                }
                return $counts;
            }

            $item = self::decodeRow($path, $item, $counts);
            $table = $item[self::TABLE_KEY];
            ++$counts[$table];
            if ($liveColumns === null) {
                yield $item;
                continue;
            }
            $columns = $fileColumns[$table] ??= self::expectedColumns($table, $item[self::ROW_KEY], $liveColumns, $allowPreviousColumns);
            if ($columns === null || !self::columnsMatch($item[self::ROW_KEY], $columns)) {
                throw self::readFailure($path, "column set differs for {$table}");
            }
            yield null;
        }

        throw self::readFailure($path, 'missing end counts');
    }

    /**
     * Choose the expected column set from the first row of a table.
     *
     * @param string $table Physical journal table name
     * @param array<string, int|string|null> $row First SQL row for the table in the archive
     * @param array<string, list<string>> $liveColumns Live journal column names by table
     * @param bool $allowPreviousColumns Whether to accept a batch written before trigger names were stored
     * @return ?list<string> Expected columns, or null if the table has no live schema
     */
    private static function expectedColumns(
        string $table,
        array $row,
        array $liveColumns,
        bool $allowPreviousColumns,
    ): ?array {
        $columns = $liveColumns[$table] ?? null;
        if ($columns !== null && $allowPreviousColumns && $table === ChangeLogChange::_table
            && !array_key_exists(ChangeLogChange::custom_trigger_name, $row)) {
            return array_values(array_diff($columns, [ChangeLogChange::custom_trigger_name]));
        }
        return $columns;
    }

    /**
     * @param array<string, int|string|null> $row SQL row from the archive
     * @param list<string> $columns Expected column names for its table
     * @return bool Whether both sets name the same columns
     */
    private static function columnsMatch(array $row, array $columns): bool
    {
        return count($columns) === count($row) && array_diff($columns, array_keys($row)) === [];
    }

    /**
     * zlib can return the full text of a stream whose gzip trailer was cut off.
     * Sample the compressed boundaries without making another streaming pass.
     *
     * @param string $path Absolute batch path
     * @return string Raw CRC32 and uncompressed-size trailer
     *
     * @throws FileReadException When the gzip framing cannot be read
     */
    private static function readGzipTrailer(string $path): string
    {
        try {
            return FsPath::readWith($path, static fn ($handle): string => self::readGzipTrailerFromHandle($handle, $path));
        } catch (FileNotFoundException $error) {
            throw self::readFailure($path, 'file not found', $error);
        }
    }

    /**
     * @param resource $handle Open compressed file, initially at any offset
     * @param string $path Archive path for diagnostics
     * @param ?int $snapshotBytes Verified local snapshot size, or null for a direct archive scan
     * @return string Raw CRC32 and uncompressed-size trailer
     * @throws FileReadException When the gzip framing cannot be read
     */
    private static function readGzipTrailerFromHandle($handle, string $path, ?int $snapshotBytes = null): string
    {
        // warning-suppressed: a failed rewind becomes a framing I/O exception below
        if (!@rewind($handle)) {
            throw self::framingIoFailure($path, 'cannot locate the gzip signature', $snapshotBytes);
        }
        // warning-suppressed: the system failure and invalid signature are checked separately below
        $signature = @fread($handle, strlen(self::GZIP_SIGNATURE));
        if ($signature === false && $snapshotBytes !== null) {
            throw self::framingIoFailure($path, 'cannot read the gzip signature', $snapshotBytes);
        }
        if ($signature !== self::GZIP_SIGNATURE) {
            throw self::readFailure($path, 'invalid gzip signature');
        }

        if ($snapshotBytes !== null && $snapshotBytes < self::GZIP_TRAILER_BYTES) {
            throw self::readFailure($path, 'cannot locate the gzip trailer');
        }
        // warning-suppressed: a failed seek becomes a framing I/O exception below
        if (@fseek($handle, -self::GZIP_TRAILER_BYTES, SEEK_END) !== 0) {
            throw self::framingIoFailure($path, 'cannot locate the gzip trailer', $snapshotBytes);
        }

        // warning-suppressed: the system failure and short trailer are checked separately below
        $trailer = @fread($handle, self::GZIP_TRAILER_BYTES);
        if ($trailer === false) {
            throw self::framingIoFailure($path, 'cannot read the gzip trailer', $snapshotBytes);
        }
        if (strlen($trailer) !== self::GZIP_TRAILER_BYTES) {
            throw self::readFailure($path, 'cannot read the gzip trailer');
        }

        return $trailer;
    }

    /**
     * @param string $path Archive path for diagnostics
     * @param string $reason Failed gzip framing operation
     * @param ?int $snapshotBytes Verified local snapshot size, or null for a direct archive scan
     * @return FileReadException Failure classified by the source of the read
     */
    private static function framingIoFailure(string $path, string $reason, ?int $snapshotBytes): FileReadException
    {
        return $snapshotBytes === null
            ? self::readFailure($path, $reason)
            : new ChangeLogBatchReturnSnapshotException("Cannot read the private return snapshot for {$path}: {$reason}");
    }

    /**
     * @param resource $gzip Open gzip reader
     * @param string $path Absolute batch path
     * @param bool $privateSnapshot Whether the reader is over the private return snapshot
     * @return ?string Complete JSONL line, or null at the end of the stream
     *
     * @throws FileReadException When a line fails to read or ends without a newline
     */
    private static function readLine($gzip, string $path, bool $privateSnapshot): ?string
    {
        if ($privateSnapshot) {
            $line = self::readSnapshotGzipLine($gzip, $path);
        } else {
            // warning-suppressed: false away from EOF becomes FileReadException below
            $line = @gzgets($gzip);
        }
        if ($line === false) {
            if (!gzeof($gzip)) {
                throw self::readFailure($path, 'cannot read the gzip stream');
            }

            return null;
        }
        if (!str_ends_with($line, "\n")) {
            throw self::readFailure($path, 'incomplete JSONL line');
        }

        return $line;
    }

    /**
     * PHP emits an errno notice when zlib reports a system read failure.
     *
     * @param resource $gzip Open gzip reader over the private return snapshot
     * @param string $path Archive path for diagnostics
     * @return string|false Line data or the gzip reader's false result
     * @throws ChangeLogBatchReturnSnapshotException When PHP reports a system read failure
     */
    private static function readSnapshotGzipLine($gzip, string $path): string|false
    {
        $diagnostic = null;
        $previous = get_error_handler();
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($previous, &$diagnostic): bool {
            if ($severity === E_NOTICE && preg_match(self::GZIP_READ_ERRNO_PATTERN, $message) === 1) {
                $diagnostic ??= $message;
                return true;
            }

            return $previous !== null && $previous($severity, $message, $file, $line) !== false;
        });
        try {
            $line = gzgets($gzip);
        } finally {
            restore_error_handler();
        }

        if ($diagnostic !== null) {
            throw new ChangeLogBatchReturnSnapshotException("Cannot read the private return snapshot for {$path}: {$diagnostic}");
        }

        return $line;
    }

    /**
     * @param string $path Absolute batch path
     * @param string $line One JSONL line
     * @return array<string, mixed> Fields of the decoded object
     *
     * @throws FileReadException When a line is malformed
     */
    private static function decodeLine(string $path, string $line): array
    {
        try {
            $value = json_decode($line, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $error) {
            throw self::readFailure($path, 'invalid JSONL: ' . $error->getMessage(), $error);
        }
        if (!$value instanceof stdClass) {
            throw self::readFailure($path, 'expected a JSON object');
        }

        return (array)$value;
    }

    /**
     * @param string $path Absolute batch path
     * @param array<string, mixed> $item Decoded table line
     * @param array<string, int> $counts Counters of known tables
     * @return array{table: string, row: array<string, int|string|null>} Row in its live SQL representation
     *
     * @throws FileReadException When the table line is malformed
     */
    private static function decodeRow(string $path, array $item, array $counts): array
    {
        $table = $item[self::TABLE_KEY] ?? null;
        $value = $item[self::ROW_KEY] ?? null;
        if (count($item) !== 2 || !is_string($table) || !isset($counts[$table]) || !$value instanceof stdClass) {
            throw self::readFailure($path, 'invalid table row');
        }
        $row = (array)$value;
        if (!self::isSqlRow($row)) {
            throw self::readFailure($path, "invalid column value in {$table}");
        }

        $hashColumn = ChangeLogEntry::record_key_hash;
        if ($table === ChangeLogEntry::_table && isset($row[$hashColumn])) {
            $hex = $row[$hashColumn];
            if (!is_string($hex) || strlen($hex) !== self::RECORD_HASH_BYTES * 2 || strspn($hex, '0123456789abcdef') !== strlen($hex)) {
                throw self::readFailure($path, 'invalid record key hash');
            }
            $row[$hashColumn] = hex2bin($hex);
        }

        return [self::TABLE_KEY => $table, self::ROW_KEY => $row];
    }

    /**
     * @param resource $gzip Open gzip reader
     * @param string $path Absolute batch path
     * @param array<string, mixed> $item Decoded final line
     * @param array<string, int> $counts Actual row counts
     * @param bool $privateSnapshot Whether the reader is over the private return snapshot
     *
     * @throws FileReadException When end counts differ, the final read fails, or more data follows the counts
     */
    private static function verifyEnd($gzip, string $path, array $item, array $counts, bool $privateSnapshot): void
    {
        if (count($item) !== 1 || !$item[self::END_KEY] instanceof stdClass) {
            throw self::readFailure($path, 'invalid end counts');
        }
        self::assertCounts($path, $counts, (array)$item[self::END_KEY], 'end counts');
        if (self::readLine($gzip, $path, $privateSnapshot) !== null) {
            throw self::readFailure($path, 'data follows the end counts');
        }
    }

    /**
     * @param string $path Absolute batch path
     * @param array<string, int> $actual Actual row counts
     * @param array<string, mixed> $reference Counts to match
     * @param string $source Source of reference counts
     *
     * @throws FileReadException When the table set or any count differs
     */
    private static function assertCounts(string $path, array $actual, array $reference, string $source): void
    {
        if (count($actual) !== count($reference)) {
            throw self::readFailure($path, "{$source} do not name the four journal tables");
        }
        foreach ($actual as $table => $count) {
            if (($reference[$table] ?? null) !== $count) {
                throw self::readFailure($path, "{$source} differ for {$table}");
            }
        }
    }

    private static function readFailure(string $path, string $reason, ?Throwable $previous = null): FileReadException
    {
        return new FileReadException("Cannot read change log batch {$path}: {$reason}", previous: $previous);
    }
}

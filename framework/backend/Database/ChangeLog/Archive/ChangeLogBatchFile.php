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
use Hilos\Fs\Exception\FileNotFoundException;
use Hilos\Fs\Exception\FileReadException;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Fs\FsPath;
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

    private const string FORMAT = 'hilos-change-log-batch';
    private const int FORMAT_VERSION = 1;

    private const string FORMAT_KEY = 'format';
    private const string FORMAT_VERSION_KEY = 'formatVersion';
    private const string MONTH_KEY = 'month';
    private const string FILE_VERSION_KEY = 'fileVersion';
    private const string WRITTEN_AT_KEY = 'writtenAt';
    private const string END_KEY = 'end';

    private const int STREAM_BUFFER_ROWS = 1024;
    private const int RECORD_HASH_BYTES = 32;
    private const string GZIP_SIGNATURE = "\x1f\x8b\x08";
    private const int GZIP_TRAILER_BYTES = 8;
    /** Bound compressed bytes read and hashed per watchdog declaration. */
    private const int HASH_PORTION_BYTES = 4 * 1024 * 1024;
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
     * @param string $path Absolute path of the batch file
     * @return iterable<array{table: string, row: array<string, int|string|null>}> Validated SQL rows in file order
     * @throws FileReadException During iteration if the file is absent, unreadable, incomplete, or malformed
     */
    public static function read(string $path): iterable
    {
        return self::scan($path);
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
        $counts = self::verifyColumns($path, $liveColumns, $withinPortion, $portionRows);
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
     * @param int $portionRows Positive maximum rows per executor call
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor, or null for direct calls
     * @return Generator<int, list<TValue>, mixed, TResult> Items read in each portion, followed by the stream result
     */
    public static function streamPortions(Generator $steps, int $portionRows, ?Closure $withinPortion): Generator
    {
        $started = false;
        $read = static function () use ($steps, $portionRows, &$started): array {
            $portion = [];
            for ($offset = 0; $offset < $portionRows; ++$offset) {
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

        do {
            $portion = $withinPortion === null ? $read() : $withinPortion($read);
            if ($portion !== []) {
                yield $portion;
            }
        } while (count($portion) === $portionRows);

        return $steps->getReturn();
    }

    /**
     * @param string $path Absolute batch path
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for each compressed byte range
     * @return string SHA-256 of the compressed bytes
     * @throws FileReadException When the file is absent or unreadable
     */
    private static function digest(string $path, ?Closure $withinPortion): string
    {
        $hash = ContentHash::start();
        $offset = 0;
        do {
            $consume = static fn (): int|string => self::digestBlock($path, $offset, $hash);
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
     * @return int|string Bytes consumed, or the digest at EOF
     * @throws FileReadException When the next block cannot be read or hashed
     */
    private static function digestBlock(string $path, int $offset, ContentHash $hash): int|string
    {
        try {
            return FsPath::readWith($path, static function ($handle) use ($path, $offset, $hash): int|string {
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
                $hash->update($bytes);
                return strlen($bytes);
            });
        } catch (FileNotFoundException $error) {
            throw self::readFailure($path, 'file not found during SHA-256 verification', $error);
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
     * @return array<string, int> Verified counts by physical table
     * @throws FileReadException When any row, column set or the stream trailer is invalid
     */
    private static function verifyColumns(string $path, array $liveColumns, ?Closure $withinPortion, int $portionRows): array
    {
        $portions = self::streamPortions(self::scan($path, $liveColumns), $portionRows, $withinPortion);
        foreach ($portions as $portion) {
            // The verification executor checks each portion before advancing.
        }
        return $portions->getReturn();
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
     * @return Generator<int, array{table: string, row: array<string, int|string|null>}|null, mixed, array<string, int>> Scan steps and counts
     *
     * @throws FileReadException When the batch cannot be read to a valid end
     */
    private static function scan(string $path, ?array $liveColumns = null): Generator
    {
        $gzipTrailer = self::readGzipTrailer($path);
        // warning-suppressed: false becomes FileReadException below
        $gzip = @gzopen($path, 'rb');
        if ($gzip === false) {
            throw self::readFailure($path, 'cannot open the gzip stream');
        }

        $counts = self::emptyCounts();
        $crc = hash_init('crc32b');
        $decodedBytes = 0;
        $finished = false;
        try {
            $header = self::readLine($gzip, $path);
            if ($header === null) {
                throw self::readFailure($path, 'missing header');
            }
            try {
                self::validateHeader(self::decodeLine($path, $header));
            } catch (InvalidFormatException $error) {
                throw self::readFailure($path, $error->getMessage(), $error);
            }
            hash_update($crc, $header);
            $decodedBytes += strlen($header);

            while (($line = self::readLine($gzip, $path)) !== null) {
                hash_update($crc, $line);
                $decodedBytes += strlen($line);
                $item = self::decodeLine($path, $line);
                if (array_key_exists(self::END_KEY, $item)) {
                    self::verifyEnd($gzip, $path, $item, $counts);
                    if ($gzipTrailer !== strrev(hash_final($crc, true)) . pack('V', $decodedBytes)) {
                        throw self::readFailure($path, 'gzip trailer does not match the decoded stream');
                    }
                    $finished = true;

                    return $counts;
                }

                $item = self::decodeRow($path, $item, $counts);
                $table = $item[self::TABLE_KEY];
                ++$counts[$table];
                if ($liveColumns === null) {
                    yield $item;
                    continue;
                }
                $row = $item[self::ROW_KEY];
                $columns = $liveColumns[$table] ?? null;
                if ($columns === null || count($columns) !== count($row) || array_diff($columns, array_keys($row)) !== []) {
                    throw self::readFailure($path, "column set differs for {$table}");
                }
                yield null;
            }

            throw self::readFailure($path, 'missing end counts');
        } finally {
            // warning-suppressed: a close failure refuses a fully consumed stream and preserves any earlier failure
            if (!@gzclose($gzip) && $finished) {
                throw self::readFailure($path, 'cannot close the gzip stream');
            }
        }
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
            return FsPath::readWith($path, static function ($handle) use ($path): string {
                // warning-suppressed: a short or failed read becomes FileReadException below
                $signature = @fread($handle, strlen(self::GZIP_SIGNATURE));
                if ($signature !== self::GZIP_SIGNATURE) {
                    throw self::readFailure($path, 'invalid gzip signature');
                }

                // warning-suppressed: a failed seek becomes FileReadException below
                if (@fseek($handle, -self::GZIP_TRAILER_BYTES, SEEK_END) !== 0) {
                    throw self::readFailure($path, 'cannot locate the gzip trailer');
                }

                // warning-suppressed: a short or failed read becomes FileReadException below
                $trailer = @fread($handle, self::GZIP_TRAILER_BYTES);
                if ($trailer === false || strlen($trailer) !== self::GZIP_TRAILER_BYTES) {
                    throw self::readFailure($path, 'cannot read the gzip trailer');
                }

                return $trailer;
            });
        } catch (FileNotFoundException $error) {
            throw self::readFailure($path, 'file not found', $error);
        }
    }

    /**
     * @param resource $gzip Open gzip reader
     * @param string $path Absolute batch path
     * @return ?string Complete JSONL line, or null at the end of the stream
     *
     * @throws FileReadException When a line fails to read or ends without a newline
     */
    private static function readLine($gzip, string $path): ?string
    {
        // warning-suppressed: false away from EOF becomes FileReadException below
        $line = @gzgets($gzip);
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
     *
     * @throws FileReadException When end counts differ or more data follows them
     */
    private static function verifyEnd($gzip, string $path, array $item, array $counts): void
    {
        if (count($item) !== 1 || !$item[self::END_KEY] instanceof stdClass) {
            throw self::readFailure($path, 'invalid end counts');
        }
        self::assertCounts($path, $counts, (array)$item[self::END_KEY], 'end counts');
        if (self::readLine($gzip, $path) !== null) {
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

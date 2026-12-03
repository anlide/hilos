<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Closure;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch;
use Hilos\Database\Schema\ChangeLogArchiveTablesWithoutEntity;
use Hilos\Files\ContentHash;
use Hilos\Hilos;
use Hilos\HilosException;
use JsonException;
use Throwable;

/**
 * Durable portions for the archive owner's return of one active file version.
 *
 * @phpstan-import-type FileRow from ChangeLogBatchReturnChunk
 * @phpstan-import-type SqlRow from ChangeLogBatchReturnChunk
 */
final readonly class ChangeLogBatchReturnManifest
{
    private const int CLEANUP_PORTION_CHUNKS = 64;

    private const string CHUNK_NUMBER = 'chunk_number';
    private const string KEYS_JSON = 'keys_json';
    private const string ROWS_SHA256 = 'rows_sha256';

    /**
     * @param string $month UTC receipt month
     * @param int $version Active archive file version
     * @param string $fileSha256 Digest of the compressed archive
     * @param string $chunkTable Qualified physical return chunk table
     * @param string $batchTable Qualified physical archive batch table
     */
    private function __construct(
        private string $month,
        private int $version,
        private string $fileSha256,
        private string $chunkTable,
        private string $batchTable,
    ) {
    }

    /**
     * @param ChangeLogMonth $month Archive month
     * @param int $version Active archive file version
     * @param string $fileSha256 Published digest of the compressed archive
     * @return self Storage for this exact archive batch
     * @throws DatabaseException When the physical journal schema is invalid
     */
    public static function forJournal(ChangeLogMonth $month, int $version, string $fileSha256): self
    {
        [$chunkTable, $batchTable] = self::journalTables();
        return new self(
            $month->toString(),
            $version,
            $fileSha256,
            $chunkTable,
            $batchTable,
        );
    }

    /**
     * Sweep candidate and completed portions on startup, including portions of superseded file versions.
     *
     * @param Closure(Closure): mixed $withinPortion Synchronous executor for each read or write
     * @param Closure(string, int, DatabaseException): void $onFailure Reports a version whose deletion failed
     * @throws HilosException When listing or authorization fails
     * @throws Throwable Any other executor or observer failure
     */
    public static function cleanupUnpublished(Closure $withinPortion, Closure $onFailure): void
    {
        [$chunkTable, $batchTable] = self::journalTables();
        $cursor = null;
        do {
            $cursor = $withinPortion(static fn (): ?array => self::nextVersion($chunkTable, $cursor));
            if ($cursor === null) {
                return;
            }
            [$month, $version] = $cursor;
            $delete = static fn (): int => self::deletePortion($chunkTable, $batchTable, $month, $version);
            try {
                while ($withinPortion($delete) > 0) {
                    // Each deletion rechecks the publication of this version.
                }
            } catch (DatabaseException $failure) {
                $onFailure($month, $version, $failure);
            }
        } while (true);
    }

    /**
     * @param int $number One-based portion number
     * @param list<FileRow> $rows Nonempty portion produced by the return reader
     * @throws HilosException When authorization or storage fails, or the batch no longer admits preparation
     * @throws ChangeLogBatchReturnFileException When a row has an invalid physical key
     */
    public function writeCandidate(int $number, array $rows): void
    {
        if ($number < 1 || $rows === []) {
            throw new DatabaseException('Change log return candidates need a positive portion number and at least one key');
        }
        $index = self::guardWrite();
        $chunk = ChangeLogBatchReturnChunk::fromRows($number, $rows);
        try {
            $keysJson = json_encode($chunk->keys, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DatabaseException("Cannot encode change log return keys in portion {$number}", previous: $error);
        }
        Database::sql(
            "INSERT INTO {$this->chunkTable} (`month`, `file_version`, `chunk_number`, `keys_json`, `rows_sha256`)"
            . " SELECT `month`, `file_version`, ?, ?, ? FROM {$this->batchTable}"
            . ' WHERE `month` = ? AND `file_version` = ? AND `file_sha256` = ? AND `state` = ? AND `return_manifest_sha256` IS NULL',
            [$number, $keysJson, $chunk->rowsSha256, $this->month, $this->version, $this->fileSha256, ChangeLogBatchState::Returning->value],
            index: $index,
        );
        if (Database::affectedRows($index) !== 1) {
            throw new DatabaseException("Archive batch {$this->month} no longer admits candidate return portions");
        }
    }

    /**
     * Call after the file reader has returned its verified counts and every candidate write has committed.
     *
     * @param int $expectedChunks Number of saved candidate portions
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for each read and digest update
     * @return string Digest binding every stored portion to the month, version and file digest
     * @throws DatabaseException When the candidate list is incomplete or invalid
     * @throws Throwable Any executor failure
     */
    public function candidateDigest(int $expectedChunks, ?Closure $withinPortion = null): string
    {
        [$digest, $count] = $this->digestStored($withinPortion);
        if ($count !== $expectedChunks) {
            throw new DatabaseException("Incomplete change log return candidate for {$this->month}");
        }
        return $digest;
    }

    /**
     * Verify the complete immutable key list before replay or rollback. The owner holds the publication for the whole use.
     *
     * @param string $expectedSha256 Manifest digest from the published batch
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for each read and digest update
     * @return int Number of published portions to consume or delete
     * @throws HilosException When the publication or its portions no longer match the batch
     * @throws Throwable Any executor failure
     */
    public function verifyPublished(string $expectedSha256, ?Closure $withinPortion = null): int
    {
        $read = fn () => Hilos::$db->changeLogBatches->readForTransfer($this->month);
        $batch = $withinPortion === null ? $read() : $withinPortion($read);
        if ($batch === null || $batch->state !== ChangeLogBatchState::Returning->value || $batch->fileVersion !== $this->version
            || $batch->fileSha256 !== $this->fileSha256 || $batch->returnManifestSha256 !== $expectedSha256) {
            throw new DatabaseException("Change log return publication differs for {$this->month}");
        }
        [$digest, $count] = $this->digestStored($withinPortion);
        if ($digest !== $expectedSha256) {
            throw new DatabaseException("Change log return manifest differs for {$this->month}");
        }
        return $count;
    }

    /**
     * @param int $number One-based portion number in a verified manifest
     * @return ChangeLogBatchReturnChunk The stored portion, with ordered keys
     * @throws DatabaseException When the portion is missing or cannot be read
     */
    public function read(int $number): ChangeLogBatchReturnChunk
    {
        return $this->find($number, '=')
            ?? throw new DatabaseException("Missing change log return portion {$number} for {$this->month}");
    }

    /**
     * Read and compare both the ordered keys and the content digest before exposing the rows for insertion.
     *
     * @param int $number One-based next portion number in the verified published list
     * @param list<FileRow> $rows The next portion from the return reader
     * @return array<string, list<SqlRow>> Validated rows grouped for insertion
     * @throws DatabaseException When the stored portion is missing or unreadable
     * @throws ChangeLogBatchReturnFileException When the file supplies a different portion
     */
    public function verifyPortion(int $number, array $rows): array
    {
        $stored = $this->read($number);
        $actual = ChangeLogBatchReturnChunk::fromRows($number, $rows);
        if ($stored->keys !== $actual->keys || $stored->rowsSha256 !== $actual->rowsSha256) {
            throw new ChangeLogBatchReturnFileException(
                ChangeLogBatchReturnRefusal::FileDamaged,
                "Change log file no longer matches return portion {$number} for {$this->month}",
            );
        }
        $grouped = [];
        foreach ($rows as $item) {
            $grouped[$item[ChangeLogBatchFile::TABLE_KEY]][] = $item[ChangeLogBatchFile::ROW_KEY];
        }
        return $grouped;
    }

    /**
     * Delete one bounded group of candidate or completed portions. The statement rechecks publication
     * every time, including when a later return reuses this month and version.
     *
     * @return int Number of portions deleted; call again until zero before starting a new candidate
     * @throws HilosException When authorization or deletion fails
     */
    public function deleteUnpublished(): int
    {
        return self::deletePortion($this->chunkTable, $this->batchTable, $this->month, $this->version);
    }

    /**
     * @param string $chunkTable Qualified physical return chunk table
     * @param ?array{string, int} $cursor Previous month and version, when present
     * @return ?array{string, int} Next stored month and version in primary key order
     * @throws DatabaseException When stored versions cannot be read
     */
    private static function nextVersion(string $chunkTable, ?array $cursor): ?array
    {
        $where = $cursor === null ? '' : ' WHERE `month` > ? OR (`month` = ? AND `file_version` > ?)';
        $row = Database::sql(
            "SELECT `month`, `file_version` FROM {$chunkTable}{$where} ORDER BY `month`, `file_version` LIMIT 1",
            $cursor === null ? [] : [$cursor[0], ...$cursor],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->row();
        return $row === null ? null : [$row[ChangeLogBatch::month], (int)$row[ChangeLogBatch::file_version]];
    }

    /**
     * @param string $chunkTable Qualified physical return chunk table
     * @param string $batchTable Qualified physical archive batch table
     * @param string $month UTC receipt month
     * @param int $version File version whose unpublished portions can be deleted
     * @return int Number of portions deleted
     * @throws HilosException When authorization or deletion fails
     */
    private static function deletePortion(string $chunkTable, string $batchTable, string $month, int $version): int
    {
        $index = self::guardWrite();
        Database::sql(
            "DELETE FROM {$chunkTable} WHERE `month` = ? AND `file_version` = ?"
            . " AND NOT EXISTS (SELECT 1 FROM {$batchTable}"
            . ' WHERE `month` = ? AND `file_version` = ? AND `return_manifest_sha256` IS NOT NULL)'
            . ' ORDER BY `chunk_number` LIMIT ?',
            [$month, $version, $month, $version, self::CLEANUP_PORTION_CHUNKS],
            index: $index,
        );
        return Database::affectedRows($index);
    }

    /**
     * @return array{string, string} Qualified names of the return chunks and archive batches tables
     * @throws DatabaseException When the physical journal schema is invalid
     */
    private static function journalTables(): array
    {
        $schema = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        return [
            $schema . '.' . ChangeLogDatabase::identifier(ChangeLogArchiveTablesWithoutEntity::RETURN_CHUNK_TABLE),
            $schema . '.' . ChangeLogDatabase::identifier(ChangeLogBatch::_table),
        ];
    }

    /**
     * @param ?Closure(Closure): mixed $withinPortion Synchronous executor for each read and digest update
     * @return array{string, int} Ordered digest and number of portions
     * @throws DatabaseException When a stored portion is missing or invalid
     * @throws Throwable Any executor failure
     */
    private function digestStored(?Closure $withinPortion): array
    {
        $hash = hash_init(ContentHash::ALGORITHM);
        hash_update($hash, serialize([$this->month, $this->version, $this->fileSha256]));
        $number = 0;
        do {
            $step = function () use ($number, $hash): ?ChangeLogBatchReturnChunk {
                $chunk = $this->find($number, '>');
                if ($chunk !== null) {
                    if ($chunk->number !== $number + 1) {
                        throw new DatabaseException("Gap in change log return portions for {$this->month}");
                    }
                    hash_update($hash, serialize([$chunk->number, $chunk->keys, $chunk->rowsSha256]));
                }
                return $chunk;
            };
            $chunk = $withinPortion === null ? $step() : $withinPortion($step);
            if ($chunk !== null) {
                $number = $chunk->number;
            }
        } while ($chunk !== null);
        return [hash_final($hash), $number];
    }

    /**
     * @param int $number One-based portion number or zero before the first
     * @param '>'|'=' $comparison Fixed comparison for a keyset step or an exact primary-key read
     * @return ?ChangeLogBatchReturnChunk The requested portion when present
     * @throws DatabaseException When the portion cannot be read or decoded
     */
    private function find(int $number, string $comparison): ?ChangeLogBatchReturnChunk
    {
        $row = Database::sql(
            "SELECT `chunk_number`, `keys_json`, `rows_sha256` FROM {$this->chunkTable}"
            . " WHERE `month` = ? AND `file_version` = ? AND `chunk_number` {$comparison} ? ORDER BY `chunk_number` LIMIT 1",
            [$this->month, $this->version, $number],
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->row();
        return $row === null ? null : ChangeLogBatchReturnChunk::fromStorage(
            (int)$row[self::CHUNK_NUMBER],
            $row[self::KEYS_JSON],
            $row[self::ROWS_SHA256],
        );
    }

    /**
     * @return int Authorized journal connection index
     * @throws HilosException When the archive write claim or transaction ownership refuses
     */
    private static function guardWrite(): int
    {
        DbWriteGuard::guardCollectionWrite(HilosDbContext::changeLogBatches, TruthSourceOperation::Update);
        Database::assertCanWrite(ChangeLogDatabase::CONNECTION_INDEX);
        return ChangeLogDatabase::CONNECTION_INDEX;
    }
}

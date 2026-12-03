<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

use Generator;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogValue;
use Hilos\HilosException;
use Throwable;

/**
 * Moves physical journal rows, including trigger-owned rows and their exact partition keys.
 *
 * @phpstan-type SqlRow array<string, int|string|null>
 * @phpstan-type FileRow array{table: string, row: SqlRow}
 */
final class ChangeLogBatchRows
{
    private const string KEY_PAIR = '(CAST(? AS UNSIGNED), CAST(? AS SIGNED))';

    /** @param string $schema Configured physical journal database */
    private function __construct(private readonly string $schema)
    {
    }

    /**
     * @return self Row mover for the configured journal
     * @throws DatabaseException When the journal schema is invalid
     */
    public static function forJournal(): self
    {
        return new self(ChangeLogDatabase::configuredName());
    }

    /**
     * Consume inside the journal snapshot. Receipt operations precede bare entries,
     * and parents precede their children. SQL pages are bounded, and the file writer
     * consumes and compresses one row at a time.
     *
     * @param ChangeLogMonth $month Month being moved
     * @param list<int> $archivedOpenReceipts Archive receipt ids read in the same snapshot
     * @param int $portionRows Maximum rows per SELECT
     * @return Generator<int, FileRow> Ordered receipt and bare entry operations
     * @throws DatabaseException When journal SQL fails
     */
    public function operations(ChangeLogMonth $month, array $archivedOpenReceipts, int $portionRows): Generator
    {
        $monthRange = 'r.`created_at` >= ? AND r.`created_at` < ?';
        $monthParams = [$month->startMs(), $month->endMs()];
        $receiptTable = $this->table(ChangeLogReceipt::_table);
        foreach ($this->select(ChangeLogReceipt::_table, $monthRange, $monthParams, $portionRows) as $receipt) {
            yield [ChangeLogBatchFile::TABLE_KEY => ChangeLogReceipt::_table, ChangeLogBatchFile::ROW_KEY => $receipt];
            foreach ($this->select(
                ChangeLogEntry::_table,
                'r.`receipt_id` = CAST(? AS UNSIGNED)',
                [$receipt[ChangeLogReceipt::id]],
                $portionRows,
            ) as $entry) {
                yield from $this->entryRows($entry, $portionRows);
            }
        }

        $bare = 'r.`receipt_id` IS NULL';
        if ($archivedOpenReceipts !== []) {
            $bare .= " OR (r.`receipt_id` IN (SELECT ids.id FROM JSON_TABLE(?, '$[*]' COLUMNS (id BIGINT UNSIGNED PATH '$')) ids)"
                . " AND NOT EXISTS (SELECT 1 FROM {$receiptTable} found WHERE found.`id` = r.`receipt_id`))";
            $monthParams[] = json_encode($archivedOpenReceipts);
        }
        foreach ($this->select(ChangeLogEntry::_table, "{$monthRange} AND ({$bare})", $monthParams, $portionRows) as $entry) {
            yield from $this->entryRows($entry, $portionRows);
        }
    }

    /**
     * Uses the same month membership as operations(). Each seek advances past an entire occupied UTC month.
     *
     * @param ChangeLogMonth $limit First month outside the search
     * @param list<int> $archivedOpenReceipts Receipt ids listed as open in current archive files
     * @return list<string> Months with operations in the database, oldest first
     * @throws DatabaseException When journal SQL fails
     * @throws InvalidFormatException When a journal moment has no YYYY-MM key
     */
    public function operationMonthsBefore(ChangeLogMonth $limit, array $archivedOpenReceipts): array
    {
        $months = [];
        foreach ($this->scanOperationMonthsBefore($limit, $archivedOpenReceipts) as $month) {
            $months[] = $month->toString();
        }
        return $months;
    }

    /**
     * Seeks only as far as the caller consumes.
     *
     * @param ChangeLogMonth $limit First month outside the search
     * @param list<int> $archivedOpenReceipts Receipt ids listed as open in current archive files
     * @return Generator<int, ChangeLogMonth> Occupied operation months in ascending order
     * @throws DatabaseException When journal SQL fails
     * @throws InvalidFormatException When a journal moment has no YYYY-MM key
     */
    public function scanOperationMonthsBefore(ChangeLogMonth $limit, array $archivedOpenReceipts): Generator
    {
        $receiptTable = $this->table(ChangeLogReceipt::_table);
        $entryTable = $this->table(ChangeLogEntry::_table);
        $archivedCandidates = '';
        $receiptIdsJson = null;
        if ($archivedOpenReceipts !== []) {
            $receiptIdsJson = json_encode($archivedOpenReceipts);
            // A scalar lookup keeps the live receipt check keyed by id, even across all partitions.
            $archivedCandidates = <<<SQL
                UNION ALL
                SELECT (
                    SELECT r.`created_at` FROM {$entryTable} r FORCE INDEX (`idx_hcl_receipt`)
                    WHERE r.`receipt_id` = ids.id AND r.`created_at` >= ? AND r.`created_at` < ?
                    ORDER BY r.`created_at` LIMIT 1
                )
                FROM JSON_TABLE(?, '$[*]' COLUMNS (id BIGINT UNSIGNED PATH '$')) ids
                WHERE (SELECT found.`id` FROM {$receiptTable} found WHERE found.`id` = ids.id LIMIT 1) IS NULL
                SQL;
        }
        $seek = <<<SQL
            SELECT MIN(candidate.`created_at`) AS `created_at`
            FROM (
                (SELECT r.`created_at` FROM {$receiptTable} r FORCE INDEX (`idx_hcl_receipt_created`)
                 WHERE r.`created_at` >= ? AND r.`created_at` < ? ORDER BY r.`created_at` LIMIT 1)
                UNION ALL
                (SELECT r.`created_at` FROM {$entryTable} r FORCE INDEX (`idx_hcl_receipt`)
                 WHERE r.`receipt_id` IS NULL AND r.`created_at` >= ? AND r.`created_at` < ?
                 ORDER BY r.`created_at` LIMIT 1)
                {$archivedCandidates}
            ) candidate
            SQL;

        $start = PHP_INT_MIN;
        $end = $limit->startMs();
        while ($start < $end) {
            $params = [$start, $end, $start, $end];
            if ($receiptIdsJson !== null) {
                array_push($params, $start, $end, $receiptIdsJson);
            }
            $createdAt = Database::sql($seek, $params, index: DatabaseConnectionDefaults::PRIMARY_INDEX)
                ->field(ChangeLogEntry::created_at);
            if ($createdAt === null) {
                break;
            }

            $month = ChangeLogMonth::current((int)$createdAt);
            yield $month;
            $start = $month->endMs();
        }
    }

    /**
     * @param array<string, int> $countsByTable Selected rows by physical table name
     * @param array<string, int> $payloadBytesByTable Bytes of their SQL values by physical table name
     * @return int Approximate database weight before deletion
     * @throws DatabaseException When the table statistics cannot be read
     */
    public function measure(array $countsByTable, array $payloadBytesByTable): int
    {
        $bytes = 0.0;
        foreach (Database::sql(
            'SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (' . self::tablePlaceholders() . ')',
            [$this->schema, ...ChangeLogPartitions::TABLES],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows() as $row) {
            $table = $row['TABLE_NAME'];
            $tableRows = (int)$row['TABLE_ROWS'];
            $bytes += $tableRows > 0
                ? $countsByTable[$table] * ($row['DATA_LENGTH'] + $row['INDEX_LENGTH']) / $tableRows
                : $payloadBytesByTable[$table];
        }

        return array_sum($countsByTable) > 0 ? max(1, (int)ceil($bytes)) : 0;
    }

    /**
     * @param array<string, list<array{int|string, int|string}>> $keysByTable Exact (id, created_at) pairs read from the verified file
     * @return array<string, int> Number of rows deleted per table with supplied keys, including zero counts
     * @throws HilosException When authorization, deletion or commit fails
     * @throws Throwable Whatever the transaction callback raises, preserved through rollback
     */
    public function delete(array $keysByTable): array
    {
        $index = ChangeLogDatabase::CONNECTION_INDEX;
        DbWriteGuard::guardCollectionWrite(HilosDbContext::changeLogBatches, TruthSourceOperation::Update);
        Database::assertCanWrite($index);

        Database::transactionStart($index);
        try {
            $counts = [];
            foreach (array_reverse(ChangeLogPartitions::TABLES) as $table) {
                $keys = $keysByTable[$table] ?? [];
                if ($keys === []) {
                    continue;
                }
                // Legacy files carry decimal strings. Cast in SQL to compare exact integer keys across the full BIGINT range.
                $pairs = implode(', ', array_fill(0, count($keys), self::KEY_PAIR));
                Database::sql(
                    'DELETE FROM ' . $this->table($table) . " WHERE (`id`, `created_at`) IN ({$pairs})",
                    array_merge(...$keys),
                    index: $index,
                );
                $counts[$table] = Database::affectedRows($index);
            }
            Database::transactionCommit($index);
            return $counts;
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent($index);
            throw $failure;
        }
    }

    /**
     * Restore a verified portion in parent-first order. Rows already present keep their live values.
     *
     * @param array<string, list<SqlRow>> $rowsByTable Rows from one verified file portion, with binary hashes decoded
     * @return array<string, int> Number of exact keys present per table at commit, including zero counts
     * @throws HilosException When authorization, insertion or commit fails
     * @throws Throwable Any other failure, preserved through rollback
     */
    public function insertMissing(array $rowsByTable): array
    {
        $index = ChangeLogDatabase::CONNECTION_INDEX;
        DbWriteGuard::guardCollectionWrite(HilosDbContext::changeLogBatches, TruthSourceOperation::Update);
        Database::assertCanWrite($index);

        Database::transactionStart($index);
        try {
            $counts = [];
            foreach (ChangeLogPartitions::TABLES as $table) {
                $counts[$table] = $this->restoreTableRows($table, $rowsByTable[$table] ?? []);
            }
            Database::transactionCommit($index);
            return $counts;
        } catch (Throwable $failure) {
            Database::transactionRollbackSilent($index);
            throw $failure;
        }
    }

    /**
     * @return array<string, list<string>> Physical column names of the four archived tables
     * @throws DatabaseException When journal column metadata cannot be read
     */
    public function liveColumns(): array
    {
        $columns = [];
        foreach (Database::sql(
            'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN (' . self::tablePlaceholders() . ') ORDER BY ORDINAL_POSITION',
            [$this->schema, ...ChangeLogPartitions::TABLES],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->rows() as $row) {
            $columns[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
        }
        return $columns;
    }

    /**
     * @param string $table Physical journal table
     * @param list<SqlRow> $rows Verified rows for the current portion
     * @return int Number of distinct exact keys present after the inserts
     * @throws DatabaseException When selecting or inserting journal rows fails
     */
    private function restoreTableRows(string $table, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $keys = [];
        foreach ($rows as $row) {
            $keys[] = [$row[ChangeLogEntry::id], $row[ChangeLogEntry::created_at]];
        }
        $pairs = implode(', ', array_fill(0, count($keys), self::KEY_PAIR));
        $present = [];
        foreach (Database::sql(
            'SELECT `id`, `created_at` FROM ' . $this->table($table) . " WHERE (`id`, `created_at`) IN ({$pairs}) FOR UPDATE",
            array_merge(...$keys),
            index: ChangeLogDatabase::CONNECTION_INDEX,
        )->rows() as $key) {
            $present[self::keyIndex($key)] = true;
        }

        foreach ($rows as $row) {
            $key = self::keyIndex($row);
            if (!isset($present[$key])) {
                $this->insertRow($table, $row);
                $present[$key] = true;
            }
        }

        return count($present);
    }

    /**
     * @param SqlRow $row Row carrying the composite physical key
     * @return string Exact key, with the delimiter separating two decimal integers
     */
    private static function keyIndex(array $row): string
    {
        return $row[ChangeLogEntry::id] . ':' . $row[ChangeLogEntry::created_at];
    }

    /**
     * @param string $table Physical journal table
     * @param SqlRow $row Decoded values of one missing row
     * @throws DatabaseException When the insert fails
     */
    private function insertRow(string $table, array $row): void
    {
        $columns = [];
        $values = [];
        foreach ($row as $column => $value) {
            $columns[] = ChangeLogDatabase::identifier($column);
            $values[] = match ($column) {
                ChangeLogEntry::id => 'CAST(? AS UNSIGNED)',
                ChangeLogEntry::created_at => 'CAST(? AS SIGNED)',
                ChangeLogEntry::record_key_hash => 'UNHEX(?)',
                default => '?',
            };
            if ($column === ChangeLogEntry::record_key_hash && $value !== null) {
                $row[$column] = bin2hex($value);
            }
        }
        // A single row can contain a long value. Keep each SQL statement to one such row.
        Database::sql(
            'INSERT INTO ' . $this->table($table) . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ')',
            array_values($row),
            index: ChangeLogDatabase::CONNECTION_INDEX,
        );
    }

    /** @return string Placeholders for the four archived physical tables */
    private static function tablePlaceholders(): string
    {
        return implode(', ', array_fill(0, count(ChangeLogPartitions::TABLES), '?'));
    }

    /**
     * @param SqlRow $entry Entry selected for this batch
     * @param int $limit Maximum rows per SELECT
     * @return Generator<int, FileRow> Entry, field changes and long values
     * @throws DatabaseException When journal SQL fails
     */
    private function entryRows(array $entry, int $limit): Generator
    {
        yield [ChangeLogBatchFile::TABLE_KEY => ChangeLogEntry::_table, ChangeLogBatchFile::ROW_KEY => $entry];
        $createdAt = (int)$entry[ChangeLogEntry::created_at];
        $changes = $this->table(ChangeLogChange::_table);
        $valueTable = $this->table(ChangeLogValue::_table);
        // Page only the value keys. The unique child key lets each buffered lookup contain at most one LONGTEXT row.
        $valueKeys = $this->select(
            ChangeLogValue::_table,
            'c.`log_id` = CAST(? AS UNSIGNED) AND r.`created_at` = ?',
            [$entry[ChangeLogEntry::id], $createdAt],
            $limit,
            " JOIN {$changes} c ON c.`id` = r.`change_id` AND c.`created_at` = r.`created_at`",
            ChangeLogValue::change_id,
            'r.`created_at`, r.`change_id`',
        );
        foreach ($this->select(
            ChangeLogChange::_table,
            'r.`log_id` = CAST(? AS UNSIGNED) AND r.`created_at` = ?',
            [$entry[ChangeLogEntry::id], $createdAt],
            $limit,
        ) as $change) {
            yield [ChangeLogBatchFile::TABLE_KEY => ChangeLogChange::_table, ChangeLogBatchFile::ROW_KEY => $change];
            $valueKey = $valueKeys->current();
            if ($valueKey === null || (string)$valueKey[ChangeLogValue::change_id] !== (string)$change[ChangeLogChange::id]) {
                continue;
            }
            $value = Database::sql(
                "SELECT * FROM {$valueTable} WHERE `change_id` = CAST(? AS UNSIGNED) AND `created_at` = ?",
                [$change[ChangeLogChange::id], $createdAt],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            )->row();
            if ($value === null) {
                throw new DatabaseException('Change log value is missing from its archive snapshot');
            }
            yield [ChangeLogBatchFile::TABLE_KEY => ChangeLogValue::_table, ChangeLogBatchFile::ROW_KEY => $value];
            unset($value);
            $valueKeys->next();
        }
    }

    /**
     * @param string $table Physical journal table
     * @param string $where Fixed selection predicate over alias r
     * @param list<int|string|null> $params Bound parameters
     * @param int $limit Maximum rows in a buffered result
     * @param string $join Fixed child-to-parent join, when selecting long values
     * @param string $keyColumn Unique secondary sort key within one moment
     * @param string $projection Fixed column selection over alias r
     * @return Generator<int, SqlRow> Rows in ascending moment and key order
     * @throws DatabaseException When journal SQL fails
     */
    private function select(
        string $table,
        string $where,
        array $params,
        int $limit,
        string $join = '',
        string $keyColumn = ChangeLogEntry::id,
        string $projection = 'r.*',
    ): Generator {
        $table = $this->table($table);
        $key = 'r.' . ChangeLogDatabase::identifier($keyColumn);
        $after = '';
        $anchor = [];
        do {
            $result = Database::sql(
                "SELECT {$projection} FROM {$table} r{$join} WHERE {$where}{$after} ORDER BY r.`created_at`, {$key} LIMIT ?",
                [...$params, ...$anchor, $limit],
                index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            );
            $seen = 0;
            while (($row = $result->row()) !== null) {
                $createdAt = (int)$row[ChangeLogEntry::created_at];
                $anchor = [$createdAt, $createdAt, $row[$keyColumn]];
                ++$seen;
                yield $row;
            }
            $after = " AND (r.`created_at` > ? OR (r.`created_at` = ? AND {$key} > CAST(? AS UNSIGNED)))";
        } while ($seen === $limit);
    }

    /**
     * @param string $table Physical journal table
     * @return string Qualified SQL identifier
     * @throws DatabaseException When the schema or table name is invalid
     */
    private function table(string $table): string
    {
        return ChangeLogDatabase::identifier($this->schema) . '.' . ChangeLogDatabase::identifier($table);
    }
}

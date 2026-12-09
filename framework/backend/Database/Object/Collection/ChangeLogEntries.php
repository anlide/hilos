<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use DateTimeImmutable;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\CustomTriggerDeliveryKey;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumns;
use Hilos\Database\ChangeLog\Section\ChangeLogEntry;
use Hilos\Database\ChangeLog\Section\ChangeLogFieldChange;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryAnchor;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryFilter;
use Hilos\Database\ChangeLog\Section\ChangeLogHistoryRow;
use Hilos\Database\ChangeLog\Section\ChangeLogReadCollection;
use Hilos\Database\ChangeLog\Section\ChangeLogReadSnapshot;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Collection\ChangeLogEntries as EntityChangeLogEntries;
use Hilos\Database\Entity\Item\ChangeLogChange as EntityChangeLogChange;
use Hilos\Database\Entity\Item\ChangeLogEntry as EntityChangeLogEntry;
use Hilos\Database\Entity\Item\ChangeLogField as EntityChangeLogField;
use Hilos\Database\Entity\Item\ChangeLogReceipt as EntityChangeLogReceipt;
use Hilos\Database\Entity\Item\ChangeLogTable as EntityChangeLogTable;
use Hilos\Database\Entity\Item\ChangeLogValue as EntityChangeLogValue;
use Hilos\Database\Exception\DatabaseConnectionException;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\DatabaseRuntimeException;
use Hilos\Database\Exception\InvalidMountedCollectionException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Object\Item\ChangeLogEntry as ObjectChangeLogEntry;
use Hilos\Database\Object\Objects;
use Hilos\Database\PhpType;
use Hilos\Database\Schema\JournaledTables;
use Hilos\Database\View\Collection\ChangeLogEntries as ViewChangeLogEntries;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Logger;

/**
 * @extends Objects<ObjectChangeLogEntry>
 * @method ObjectChangeLogEntry|null current()
 * @method ObjectChangeLogEntry|null first()
 * @method ObjectChangeLogEntry|null last()
 * @method ObjectChangeLogEntry|null get(int|string $key)
 * @method ObjectChangeLogEntry|null offsetGet(mixed $offset)
 */
class ChangeLogEntries extends Objects
{
    public const string OBJECT_CLASS = ObjectChangeLogEntry::class;
    public const string ENTITY_COLLECTION_CLASS = EntityChangeLogEntries::class;
    public const string COLLECTION_KEY = HilosDbContext::changeLogEntries;
    public const bool CACHE_ROWS = false;

    private const string DATABASE_REQUIRED_MESSAGE = 'Journal section reads require a database-backed collection';
    private const string LONG_VALUE_KIND = 'long';
    private const array INTEGER_KEY_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];

    /**
     * @return ?int UTC epoch-ms source time of the lowest journal id, or null for an empty journal
     * @throws DatabaseException When the collection is not database-backed or SQL fails
     */
    public function oldestCreatedAt(): ?int
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $table = $binding->getSqlTableName($this->getTableName());
        $row = Database::sql(
            "SELECT `created_at` FROM {$table} ORDER BY `id` ASC LIMIT 1",
            index: $binding->connectionIndex,
        )->row();
        return $row === null ? null : (int)$row['created_at'];
    }

    /**
     * A caller's application transaction on the journal row connection supplies the read isolation and sees its own writes.
     *
     * @param int $receiptId Receipt whose journal rows are read
     * @param ?int $afterEntryId Last row of the preceding portion; must belong to this receipt
     * @param int $limit Requested rows, capped at the section window limit
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return ChangeLogReadCollection<ChangeLogEntry> Dense full entries ordered by source time and id; empty for an invalid cursor
     * @throws HilosException When journal SQL fails
     */
    public function receiptEntries(int $receiptId, ?int $afterEntryId, int $limit, ?array $openReceiptMonths = null): ChangeLogReadCollection
    {
        $limit = max(0, min(ViewChangeLogEntries::MAX_WINDOW_ROWS, $limit));
        if ($limit === 0) {
            return ChangeLogReadCollection::fromArray([]);
        }

        return ChangeLogReadSnapshot::read(
            function (array $months) use ($receiptId, $afterEntryId, $limit): ChangeLogReadCollection {
                $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
                $table = $binding->getSqlTableName($this->getTableName());
                $cursor = '';
                $params = [$receiptId];
                if ($afterEntryId !== null) {
                    $row = Database::sql(
                        "SELECT `created_at` FROM {$table} WHERE `id` = ? AND `receipt_id` = ? LIMIT 1",
                        [$afterEntryId, $receiptId],
                        index: $binding->connectionIndex,
                    )->row();
                    if ($row === null) {
                        return ChangeLogReadCollection::fromArray([]);
                    }
                    $cursor = ' AND (`created_at` > ? OR (`created_at` = ? AND `id` > ?))';
                    array_push($params, $row['created_at'], $row['created_at'], $afterEntryId);
                }
                $rows = Database::sql(
                    "SELECT `id` FROM {$table} WHERE `receipt_id` = ?{$cursor} ORDER BY `created_at` ASC, `id` ASC LIMIT {$limit}",
                    $params,
                    index: $binding->connectionIndex,
                )->rows();
                $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
                $entries = $this->sectionEntriesByIds($ids, true, $months);
                $orderedEntries = [];
                foreach ($ids as $id) {
                    $entry = $entries->get($id);
                    if ($entry !== null) {
                        $orderedEntries[] = $entry;
                    }
                }
                return ChangeLogReadCollection::fromArray($orderedEntries);
            },
            $openReceiptMonths,
            reuseApplicationTransaction: true,
        );
    }

    /**
     * Projects target presence before filtering keys and keeps deliverable rows in journal order.
     * A receipt can span time partitions.
     *
     * @param int $receiptId Receipt whose journal rows are read
     * @param list<string> $tables Exact physical names of the selected journaled target tables
     * @param CustomTriggerWriteColumns $catalog Verified primary catalog selecting the targets
     * @return array{hasTargetEntries: bool, rowsByTable: array<string, list<array{record_key: list<int|string>, mutation_type: string}>>} Projection
     * @throws DatabaseException When the collection has no database binding
     * @throws NamedDatabaseException When the physical journal schema is invalid
     * @throws DatabaseConnectionException When the row connection is unavailable
     * @throws DatabaseParamsException When the query parameters are invalid
     * @throws DatabaseRuntimeException When journal SQL fails
     * @throws InvalidMountedCollectionException When a mounted collection has no valid Entity
     */
    public function receiptTouches(int $receiptId, array $tables, CustomTriggerWriteColumns $catalog): array
    {
        if ($tables === []) {
            return [ViewChangeLogEntries::HAS_TARGET_ENTRIES => false, ViewChangeLogEntries::ROWS_BY_TABLE => []];
        }

        $keys = array_fill_keys($tables, 'target table has no mounted Entity in the verified database');
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $readsUtf8 = Database::getConnectionConfig($binding->connectionIndex)->charset === DatabaseConnectionDefaults::CHARSET;
        $logTable = $binding->getSqlTableName($this->getTableName());
        $dictionary = $binding->getSqlTableName(EntityChangeLogTable::_table);
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        $rows = Database::sql(
            'SELECT t.`name`, l.`record_key`, l.`mutation_type`'
            . " FROM {$logTable} l FORCE INDEX (`idx_hcl_receipt`) JOIN {$dictionary} t ON t.`id` = l.`table_id`"
            . " WHERE l.`receipt_id` = ? AND t.`name` IN ({$placeholders}) ORDER BY l.`created_at`, l.`id`",
            [$receiptId, ...array_keys($keys)],
            index: $binding->connectionIndex,
        )->rows();

        foreach (JournaledTables::mounted() as $collectionKey => $entity) {
            if (isset($keys[$entity::_table]) && $catalog->matchesDatabase($entity::getDatabase())) {
                $keys[$entity::_table] = self::receiptKeyMapping($catalog, $collectionKey, $entity);
            }
        }

        $rowsByTable = [];
        foreach ($rows as $row) {
            $table = $row[EntityChangeLogTable::name];
            $mapping = $keys[$table] ?? 'physical table is unconfirmed';
            $key = is_string($mapping) ? $mapping : self::deliveryKey($row[EntityChangeLogEntry::record_key], $readsUtf8, ...$mapping);
            if (is_string($key)) {
                Logger::warning('Custom trigger journal row skipped.', ['table' => $table, 'receiptId' => $receiptId, 'reason' => $key]);
                continue;
            }
            $rowsByTable[$table][] = [
                EntityChangeLogEntry::record_key => $key,
                EntityChangeLogEntry::mutation_type => $row[EntityChangeLogEntry::mutation_type],
            ];
        }
        return [
            ViewChangeLogEntries::HAS_TARGET_ENTRIES => $rows !== [],
            ViewChangeLogEntries::ROWS_BY_TABLE => $rowsByTable,
        ];
    }

    /**
     * @param CustomTriggerWriteColumns $catalog Verified physical catalog
     * @param string $collectionKey Mounted collection of the target
     * @param class-string<Entity> $entity Entity mapped to the physical table
     * @return array{CustomTriggerDeliveryKey, list<value-of<PhpType>>}|string Physical key and mapped types, or a refusal reason
     * @throws NamedDatabaseException When the target binding has no physical identity
     * @throws DatabaseException When the target connection is not configured
     */
    private static function receiptKeyMapping(CustomTriggerWriteColumns $catalog, string $collectionKey, string $entity): array|string
    {
        $primary = (array)$entity::_primary;
        $key = $catalog->deliveryKey($entity::getDatabase(), $entity::_table, $primary);
        if (is_string($key)) {
            return $key;
        }

        $mappedTypes = [];
        foreach ($key->columns as $column => $physical) {
            $mapped = $entity::_types[$column] ?? null;
            if ($physical->value === $mapped) {
                $mappedTypes[] = $mapped;
                continue;
            }
            if ($physical === PhpType::INTEGER && $mapped === PhpType::BOOLEAN->value
                && Hilos::$db->mountedObjectCollection($collectionKey)?->customTriggerRowAddressing()?->confirmsBooleanDomain === true) {
                $mappedTypes[] = $mapped;
                continue;
            }
            return 'mapped primary key type or domain is unconfirmed for ' . $column;
        }

        return [$key, $mappedTypes];
    }

    /**
     * Decode the original journal array with strict UTF-8 and preserve the JSON scalar types.
     * A JSON number outside the PHP integer range is never a text component.
     *
     * @param string $recordKey Stored record key as written by the service trigger
     * @param bool $readsUtf8 Whether the journal connection reads text as UTF-8 without narrowing it
     * @param CustomTriggerDeliveryKey $physicalKey Confirmed physical primary key and its CHAR widths
     * @param list<value-of<PhpType>> $types Confirmed component types in primary key order
     * @return list<int|string>|string Exact wire components or a refusal reason
     */
    private static function deliveryKey(string $recordKey, bool $readsUtf8, CustomTriggerDeliveryKey $physicalKey, array $types): array|string
    {
        $decoded = json_decode($recordKey);
        if (!is_array($decoded) || count($decoded) !== count($types)) {
            return 'journal key is not a portable array of the confirmed width';
        }
        foreach ($types as $position => $type) {
            $part = $decoded[$position];
            if (!$readsUtf8 && is_string($part)) {
                return 'journal connection does not confirm exact UTF-8 reads';
            }
            $exact = match ($type) {
                PhpType::INTEGER->value => is_int($part),
                PhpType::BOOLEAN->value => $part === 0 || $part === 1,
                default => is_string($part),
            };
            if (!$exact) {
                return 'journal key component is not an exact value of its physical type';
            }
        }

        return $physicalKey->paddingRefusal($decoded) ?? $decoded;
    }

    /**
     * @param int $entryId Journal row number
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return ?ChangeLogEntry Complete entry with long values, or null when absent
     * @throws HilosException When journal SQL fails
     */
    public function sectionEntry(int $entryId, ?array $openReceiptMonths = null): ?ChangeLogEntry
    {
        return $this->sectionEntriesByIds([$entryId], true, $openReceiptMonths)->get($entryId);
    }

    /**
     * The finite selection is read in bounded batches and never retained in the ORM map.
     *
     * @param list<int> $ids Selected journal row numbers, omitting absent ids and deduplicating repeats
     * @param bool $includeLong Whether to fetch long-value bodies
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return ChangeLogReadCollection<ChangeLogEntry> Fresh entries keyed by journal row number
     * @throws HilosException When journal SQL fails
     */
    public function sectionEntriesByIds(array $ids, bool $includeLong, ?array $openReceiptMonths = null): ChangeLogReadCollection
    {
        if ($ids === []) {
            return ChangeLogReadCollection::fromArray([]);
        }

        return ChangeLogReadSnapshot::read(
            function (array $months) use ($ids, $includeLong): ChangeLogReadCollection {
                $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
                $table = $binding->getSqlTableName($this->getTableName());
                $tables = $binding->getSqlTableName(EntityChangeLogTable::_table);
                $entries = [];
                foreach (array_chunk(array_values(array_unique($ids)), ViewChangeLogEntries::MAX_WINDOW_ROWS) as $batch) {
                    $placeholders = implode(', ', array_fill(0, count($batch), '?'));
                    $rows = Database::sql(
                        'SELECT l.`id`, l.`created_at`, l.`receipt_id`, t.`name`, l.`record_key`, l.`mutation_type`'
                        . " FROM {$table} l JOIN {$tables} t ON t.`id` = l.`table_id` WHERE l.`id` IN ({$placeholders})",
                        $batch,
                        index: $binding->connectionIndex,
                    )->rows();
                    $archived = $this->archivedReceiptMonths($rows, $months, $binding);
                    $changes = $this->changesByEntryIds($batch, $includeLong);
                    foreach ($rows as $row) {
                        $id = (int)$row['id'];
                        $receiptId = $row['receipt_id'] === null ? null : (int)$row['receipt_id'];
                        $archivedMonth = $receiptId === null ? null : ($archived[$receiptId] ?? null);
                        $entries[$id] = new ChangeLogEntry(
                            $id,
                            (int)$row['created_at'],
                            $archivedMonth === null ? $receiptId : null,
                            (string)$row['name'],
                            self::recordKey($row['record_key']),
                            (string)$row['mutation_type'],
                            $changes->get($id)?->toArray() ?? [],
                            $archivedMonth,
                        );
                    }
                }
                return ChangeLogReadCollection::fromArray($entries);
            },
            $openReceiptMonths,
        );
    }

    /**
     * @param list<array<string, mixed>> $rows Bounded journal rows selected for hydration
     * @param array<int, string> $openReceiptMonths Archive facts from the journal snapshot
     * @param DatabaseBinding $binding Binding for the same journal snapshot
     * @return array<int, string> Archive months of selected receipts absent from the database
     * @throws DatabaseException When receipt SQL fails
     */
    private function archivedReceiptMonths(array $rows, array $openReceiptMonths, DatabaseBinding $binding): array
    {
        $archived = [];
        foreach ($rows as $row) {
            $receiptId = $row['receipt_id'];
            if ($receiptId !== null && isset($openReceiptMonths[$receiptId])) {
                $archived[$receiptId] = $openReceiptMonths[$receiptId];
            }
        }
        if ($archived === []) {
            return [];
        }

        $table = $binding->getSqlTableName(EntityChangeLogReceipt::_table);
        $placeholders = implode(', ', array_fill(0, count($archived), '?'));
        $live = Database::sql(
            "SELECT `id` FROM {$table} WHERE `id` IN ({$placeholders})",
            array_keys($archived),
            index: $binding->connectionIndex,
        )->rows();
        foreach ($live as $row) {
            unset($archived[$row['id']]);
        }
        return $archived;
    }

    /**
     * Selection uses bounded SQL; hydration reuses the finite entry and receipt snapshots.
     *
     * @param string $table Live or formerly journaled table name
     * @param ChangeLogHistoryFilter $filter Record, field, person and period filters
     * @param bool $newestFirst Whether canonical order is descending source time and id
     * @param ?ChangeLogHistoryAnchor $anchor Complete row key, or an edge
     * @param TableAnchorDirection $direction Side of the anchor in canonical order
     * @param int $limit Requested rows, capped at the section window limit
     * @param int $skip Edge offset, clamped to nonnegative and bounded by the count ceiling
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return ChangeLogReadCollection<ChangeLogHistoryRow> Dense rows in canonical order, omitting vanished entries
     * @throws InvalidArgumentException When the record key is invalid or a skip is used with an anchor
     * @throws HilosException When journal, dictionary, schema or person reads fail
     */
    public function historyWindow(
        string $table,
        ChangeLogHistoryFilter $filter,
        bool $newestFirst,
        ?ChangeLogHistoryAnchor $anchor,
        TableAnchorDirection $direction,
        int $limit,
        int $skip = 0,
        ?array $openReceiptMonths = null,
    ): ChangeLogReadCollection {
        if ($anchor !== null && $skip !== 0) {
            throw new InvalidArgumentException('Change log skip requires an edge');
        }
        $skip = max(0, $skip);
        if ($skip > TableConstants::COUNT_CEILING) {
            return ChangeLogReadCollection::fromArray([]);
        }
        return ChangeLogReadSnapshot::read(
            function (array $months) use ($table, $filter, $newestFirst, $anchor, $direction, $limit, $skip): ChangeLogReadCollection {
                $tableId = Hilos::$db->changeLogTables->sectionIdByName($table);
                $limit = max(0, min(ViewChangeLogEntries::MAX_WINDOW_ROWS, $limit));
                if ($tableId === null || $limit === 0) {
                    return ChangeLogReadCollection::fromArray([]);
                }
                $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
                $entriesTable = $binding->getSqlTableName($this->getTableName());
                $params = [];
                $where = $this->historyWhere($tableId, $table, $filter, $params);
                $cursor = self::historyAnchorClause($anchor, $newestFirst, $direction, $params);
                $descending = $newestFirst === ($direction === TableAnchorDirection::After);
                $order = $descending ? 'DESC' : 'ASC';
                $selected = Database::sql(
                    "SELECT l.`id` FROM {$entriesTable} l"
                    . " WHERE {$where}{$cursor} ORDER BY l.`created_at` {$order}, l.`id` {$order} LIMIT {$limit} OFFSET {$skip}",
                    $params,
                    index: $binding->connectionIndex,
                )->rows();
                $ids = array_map(static fn(array $row): int => (int)$row['id'], $selected);
                if ($direction === TableAnchorDirection::Before) {
                    $ids = array_reverse($ids);
                }
                return ChangeLogReadCollection::fromArray(array_values($this->historyRows($ids, $months)->toArray()));
            },
            $openReceiptMonths,
        );
    }

    /**
     * @param string $table Live or formerly journaled table name
     * @param ChangeLogHistoryFilter $filter Record, field, person and period filters
     * @param int $ceiling Exact-count ceiling, clamped to the table ceiling
     * @return int Matching rows, capped at the clamped ceiling plus one without entry hydration
     * @throws InvalidArgumentException When the record key does not match the live primary key
     * @throws HilosException When journal, dictionary, schema or person reads fail
     */
    public function historyCount(
        string $table,
        ChangeLogHistoryFilter $filter,
        int $ceiling = TableConstants::COUNT_CEILING,
    ): int {
        $tableId = Hilos::$db->changeLogTables->sectionIdByName($table);
        return $tableId === null ? 0 : $this->boundedHistoryCount($tableId, $table, $filter, null, true, $ceiling);
    }

    /**
     * @param string $table Live or formerly journaled table name
     * @param ChangeLogHistoryFilter $filter Record, field, person and period filters
     * @param bool $newestFirst Chosen canonical order
     * @param ChangeLogHistoryAnchor $anchor Complete row key
     * @param int $ceiling Exact-count ceiling, clamped to the table ceiling
     * @return int Strictly preceding rows, capped at the clamped ceiling plus one without entry hydration
     * @throws InvalidArgumentException When the record key does not match the live primary key
     * @throws HilosException When journal, dictionary, schema or person reads fail
     */
    public function historyCountBefore(
        string $table,
        ChangeLogHistoryFilter $filter,
        bool $newestFirst,
        ChangeLogHistoryAnchor $anchor,
        int $ceiling = TableConstants::COUNT_CEILING,
    ): int {
        $tableId = Hilos::$db->changeLogTables->sectionIdByName($table);
        return $tableId === null ? 0
            : $this->boundedHistoryCount($tableId, $table, $filter, $anchor, $newestFirst, $ceiling);
    }

    /**
     * Selects the given ids of the table by primary key and hydrates them the way historyWindow hydrates its rows.
     *
     * @param string $table Live or formerly journaled table name
     * @param list<int> $entryIds Selected journal row numbers, deduplicated and read in batches of at most MAX_WINDOW_ROWS
     * @param ?array<int, string> $openReceiptMonths Archive facts from the enclosing snapshot
     * @return ChangeLogReadCollection<ChangeLogHistoryRow> Rows keyed by entry id in the given order, without absent or foreign ids
     * @throws HilosException When journal, dictionary or person reads fail
     */
    public function historyRowsByIds(string $table, array $entryIds, ?array $openReceiptMonths = null): ChangeLogReadCollection
    {
        if ($entryIds === []) {
            return ChangeLogReadCollection::fromArray([]);
        }

        return ChangeLogReadSnapshot::read(
            function (array $months) use ($table, $entryIds): ChangeLogReadCollection {
                $tableId = Hilos::$db->changeLogTables->sectionIdByName($table);
                if ($tableId === null) {
                    return ChangeLogReadCollection::fromArray([]);
                }
                $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
                $entriesTable = $binding->getSqlTableName($this->getTableName());
                $rows = [];
                foreach (array_chunk(array_values(array_unique($entryIds)), ViewChangeLogEntries::MAX_WINDOW_ROWS) as $batch) {
                    $placeholders = implode(', ', array_fill(0, count($batch), '?'));
                    $selected = Database::sql(
                        "SELECT l.`id` FROM {$entriesTable} l WHERE l.`table_id` = ? AND l.`id` IN ({$placeholders})",
                        [$tableId, ...$batch],
                        index: $binding->connectionIndex,
                    )->rows();
                    $held = array_fill_keys(array_map(static fn(array $row): int => (int)$row['id'], $selected), true);
                    $ids = array_values(array_filter($batch, static fn(int $id): bool => isset($held[$id])));
                    $rows += $this->historyRows($ids, $months)->toArray();
                }
                return ChangeLogReadCollection::fromArray($rows);
            },
            $openReceiptMonths,
        );
    }

    /**
     * @param string $table Live or formerly journaled table name
     * @param ChangeLogHistoryFilter $filter Record, field, person and period filters
     * @param int $entryId Journal row number
     * @return bool Whether the entry is one of those historyCount counts for the filter, read without hydration
     * @throws InvalidArgumentException When the record key does not match the live primary key
     * @throws HilosException When journal, dictionary, schema or person reads fail
     */
    public function historyHolds(string $table, ChangeLogHistoryFilter $filter, int $entryId): bool
    {
        $tableId = Hilos::$db->changeLogTables->sectionIdByName($table);
        if ($tableId === null) {
            return false;
        }
        $params = [];
        $where = $this->historyWhere($tableId, $table, $filter, $params);
        $params[] = $entryId;
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $entries = $binding->getSqlTableName($this->getTableName());
        return Database::sql(
            "SELECT l.`id` FROM {$entries} l WHERE {$where} AND l.`id` = ? LIMIT 1",
            $params,
            index: $binding->connectionIndex,
        )->row() !== null;
    }

    /**
     * The selected entry ids are bounded; their fields are read in full, without a field-count cap.
     * Journal Entities share this collection's binding; joins retain both parts of partitioned row keys.
     *
     * @param list<int> $ids Entry numbers in one bounded batch
     * @param bool $includeLong Whether to join long-value bodies
     * @return ChangeLogReadCollection<ChangeLogReadCollection<ChangeLogFieldChange>> Ordered fields grouped by entry id
     * @throws DatabaseException When journal SQL fails
     */
    private function changesByEntryIds(array $ids, bool $includeLong): ChangeLogReadCollection
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $table = $binding->getSqlTableName($this->getTableName());
        $changesTable = $binding->getSqlTableName(EntityChangeLogChange::_table);
        $fields = $binding->getSqlTableName(EntityChangeLogField::_table);
        $valueJoin = '';
        if ($includeLong) {
            $values = $binding->getSqlTableName(EntityChangeLogValue::_table);
            $valueJoin = " LEFT JOIN {$values} v ON v.`change_id` = ch.`id` AND v.`created_at` = ch.`created_at`";
        }
        $oldValue = $includeLong ? "CASE WHEN ch.`kind` = 'long' THEN v.`old_value` ELSE ch.`old_value` END" : 'ch.`old_value`';
        $newValue = $includeLong ? "CASE WHEN ch.`kind` = 'long' THEN v.`new_value` ELSE ch.`new_value` END" : 'ch.`new_value`';
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $rows = Database::sql(
            'SELECT ch.`log_id`, f.`name`, ch.`kind`, ch.`old_present`, ch.`new_present`,'
            . " {$oldValue} AS old_value, {$newValue} AS new_value, ch.`custom_trigger_name` FROM {$table} l"
            . " JOIN {$changesTable} ch ON ch.`log_id` = l.`id` AND ch.`created_at` = l.`created_at`"
            . " JOIN {$fields} f ON f.`id` = ch.`field_id`{$valueJoin}"
            . " WHERE l.`id` IN ({$placeholders}) ORDER BY ch.`log_id`, ch.`id`",
            $ids,
            index: $binding->connectionIndex,
        )->rows();
        $changes = [];
        foreach ($rows as $row) {
            $longOmitted = !$includeLong && $row['kind'] === self::LONG_VALUE_KIND;
            $changes[(int)$row['log_id']][] = new ChangeLogFieldChange(
                (string)$row['name'],
                (string)$row['kind'],
                (bool)$row['old_present'],
                (bool)$row['new_present'],
                $longOmitted || $row['old_value'] === null ? null : (string)$row['old_value'],
                $longOmitted || $row['new_value'] === null ? null : (string)$row['new_value'],
                $longOmitted,
                $row['custom_trigger_name'] === null ? null : (string)$row['custom_trigger_name'],
            );
        }
        $groups = [];
        foreach ($changes as $id => $fieldsForEntry) {
            $groups[$id] = ChangeLogReadCollection::fromArray($fieldsForEntry);
        }
        return ChangeLogReadCollection::fromArray($groups);
    }

    /**
     * @param list<int> $ids Selected journal row numbers of one table, unique and in output order
     * @param array<int, string> $openReceiptMonths Archive facts from the journal snapshot
     * @return ChangeLogReadCollection<ChangeLogHistoryRow> Rows keyed by journal row number in the given order, omitting vanished entries
     * @throws HilosException When journal or person SQL fails
     */
    private function historyRows(array $ids, array $openReceiptMonths): ChangeLogReadCollection
    {
        $entries = $this->sectionEntriesByIds($ids, false, $openReceiptMonths);
        $receiptIds = [];
        foreach ($entries as $entry) {
            if ($entry->receiptId !== null) {
                $receiptIds[$entry->receiptId] = true;
            }
        }
        $headers = Hilos::$db->changeLogReceipts->sectionHeadersByIds(array_keys($receiptIds));
        $rows = [];
        foreach ($ids as $id) {
            $entry = $entries->get($id);
            if ($entry !== null) {
                $rows[$id] = new ChangeLogHistoryRow(
                    $entry,
                    $entry->receiptId === null ? null : $headers->get($entry->receiptId),
                );
            }
        }
        return ChangeLogReadCollection::fromArray($rows);
    }

    /**
     * @param int $tableId Journal dictionary id
     * @param string $table Live table name for primary-key type validation
     * @param ChangeLogHistoryFilter $filter Selected history subset
     * @param list<mixed> $params Appended SQL parameters
     * @return string AND-joined SQL predicate for journal alias l
     * @throws InvalidArgumentException When the record key does not match the live primary key
     * @throws DatabaseException When the binding, live schema or person projection cannot be read
     */
    private function historyWhere(int $tableId, string $table, ChangeLogHistoryFilter $filter, array &$params): string
    {
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $where = ['l.`table_id` = ?'];
        $params[] = $tableId;
        if ($filter->recordKey !== null) {
            $previous = Database::getCurrentIndex();
            try {
                $schemas = LiveSchemaReader::read(DatabaseConnectionDefaults::PRIMARY_INDEX);
            } finally {
                Database::useConnection($previous);
            }
            $schema = $schemas[$table] ?? null;
            if ($schema === null || count($filter->recordKey) !== count($schema->primaryKey)) {
                throw new InvalidArgumentException("Record key does not match the live primary key of {$table}");
            }
            $keys = [];
            foreach ($schema->primaryKey as $position => $column) {
                $value = $filter->recordKey[$position];
                if (in_array($schema->typeOf($column), self::INTEGER_KEY_TYPES, true)) {
                    $number = self::decimalInteger((string)$value);
                    if ($number === null) {
                        throw new InvalidArgumentException("Record key {$table}.{$column} is not an integer");
                    }
                    $keys[] = $number;
                } else {
                    $keys[] = (string)$value;
                }
            }
            $placeholders = implode(', ', array_fill(0, count($keys), '?'));
            $where[] = "l.`record_key_hash` = UNHEX(SHA2(JSON_ARRAY({$placeholders}), 256))";
            array_push($params, ...$keys);
        }
        if ($filter->field !== null) {
            $changes = $binding->getSqlTableName(EntityChangeLogChange::_table);
            $fields = $binding->getSqlTableName(EntityChangeLogField::_table);
            $where[] = "l.`mutation_type` = 'update' AND EXISTS (SELECT 1"
                . " FROM {$changes} ch"
                . " JOIN {$fields} f ON f.`id` = ch.`field_id`"
                . ' WHERE ch.`log_id` = l.`id` AND ch.`created_at` = l.`created_at` AND f.`name` = ?)';
            $params[] = $filter->field;
        }
        if ($filter->who !== null) {
            $receipts = $binding->getSqlTableName(EntityChangeLogReceipt::_table);
            $whoCondition = self::personCondition($filter->who, $params);
            $where[] = "EXISTS (SELECT 1 FROM {$receipts} r"
                . " WHERE r.`id` = l.`receipt_id` AND {$whoCondition})";
        }
        self::appendPeriod('l', $filter->since, $filter->until, $where, $params);
        return implode(' AND ', $where);
    }

    /**
     * @param ?ChangeLogHistoryAnchor $anchor Complete journal row key
     * @param bool $newestFirst Chosen canonical order
     * @param TableAnchorDirection $direction Side of the key in that order
     * @param list<mixed> $params Appended SQL parameters
     * @return string Predicate including leading AND, or empty at an edge
     */
    private static function historyAnchorClause(
        ?ChangeLogHistoryAnchor $anchor,
        bool $newestFirst,
        TableAnchorDirection $direction,
        array &$params,
    ): string {
        if ($anchor === null) {
            return '';
        }
        $moment = $anchor->createdAt;
        array_push($params, $moment, $moment, $anchor->id);
        $afterIsOlder = $newestFirst === ($direction === TableAnchorDirection::After);
        $operator = $afterIsOlder ? '<' : '>';
        return " AND (l.`created_at` {$operator} ?"
            . " OR (l.`created_at` = ? AND l.`id` {$operator} ?))";
    }

    /**
     * @param int $tableId Journal dictionary id
     * @param string $table Live table name for primary-key type validation
     * @param ChangeLogHistoryFilter $filter Selected history subset
     * @param ?ChangeLogHistoryAnchor $anchor Count rows preceding this key
     * @param bool $newestFirst Chosen canonical order
     * @param int $ceiling Exact-count ceiling
     * @return int Count capped at ceiling plus one
     * @throws InvalidArgumentException When the record key does not match the live primary key
     * @throws DatabaseException When journal, live schema or person SQL fails
     */
    private function boundedHistoryCount(
        int $tableId,
        string $table,
        ChangeLogHistoryFilter $filter,
        ?ChangeLogHistoryAnchor $anchor,
        bool $newestFirst,
        int $ceiling,
    ): int {
        $params = [];
        $where = $this->historyWhere($tableId, $table, $filter, $params);
        $cursor = self::historyAnchorClause($anchor, $newestFirst, TableAnchorDirection::Before, $params);
        $limit = max(0, min($ceiling, TableConstants::COUNT_CEILING)) + 1;
        $binding = $this->getDatabase() ?? throw new DatabaseException(self::DATABASE_REQUIRED_MESSAGE);
        $entries = $binding->getSqlTableName($this->getTableName());
        return (int)Database::sql(
            "SELECT COUNT(*) AS total_count FROM (SELECT 1 FROM {$entries} l"
            . " WHERE {$where}{$cursor} LIMIT {$limit}) capped",
            $params,
            index: $binding->connectionIndex,
        )->field('total_count');
    }

    /**
     * @param string $who Trimmed soft person number or current name substring
     * @param list<mixed> $params Appended SQL boundary parameters
     * @return string Predicate over receipt alias r, never a join across database bindings
     * @throws DatabaseException When current matching person ids cannot be read
     */
    private static function personCondition(string $who, array &$params): string
    {
        if (preg_match('/\A#?[0-9]+\z/D', $who) === 1) {
            $digits = ltrim($who, '#0');
            $id = $digits === '' ? 0 : filter_var($digits, FILTER_VALIDATE_INT);
            if ($id === false) {
                return '0 = 1';
            }
            array_push($params, $id, $id);
            return '(r.`actor_user_id` = ? OR r.`subject_user_id` = ?)';
        }
        $ids = Hilos::$db->users->idsMatchingName($who);
        if ($ids === []) {
            return '0 = 1';
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        array_push($params, ...$ids, ...$ids);
        return "(r.`actor_user_id` IN ({$placeholders}) OR r.`subject_user_id` IN ({$placeholders}))";
    }

    /**
     * @param string $text Signed decimal digits, possibly padded with zeroes
     * @return ?int Integer value, or null for malformed or overflowing input
     */
    private static function decimalInteger(string $text): ?int
    {
        $negative = str_starts_with($text, '-');
        $digits = $negative ? substr($text, 1) : $text;
        if ($digits === '' || !ctype_digit($digits)) {
            return null;
        }
        $normalized = ltrim($digits, '0');
        if ($normalized === '') {
            return 0;
        }
        if ($negative) {
            $normalized = '-' . $normalized;
        }
        $number = filter_var($normalized, FILTER_VALIDATE_INT);
        return $number === false ? null : $number;
    }

    /**
     * @param string $alias SQL source alias selected by this collection
     * @param ?DateTimeImmutable $since Inclusive lower bound
     * @param ?DateTimeImmutable $until Exclusive upper bound
     * @param list<string> $where Appended SQL predicates
     * @param list<mixed> $params Appended SQL parameters
     */
    private static function appendPeriod(
        string $alias,
        ?DateTimeImmutable $since,
        ?DateTimeImmutable $until,
        array &$where,
        array &$params,
    ): void {
        if ($since !== null) {
            $where[] = "{$alias}.`created_at` >= ?";
            $params[] = $since->getTimestamp() * TimeConstants::MS_PER_SECOND + (int)$since->format('v');
        }
        if ($until !== null) {
            $where[] = "{$alias}.`created_at` < ?";
            $params[] = $until->getTimestamp() * TimeConstants::MS_PER_SECOND + (int)$until->format('v');
        }
    }

    /**
     * @param mixed $value Stored JSON_ARRAY text or an anonymized key
     * @return ?list<int|string|null> Decoded key, or null for masked or malformed storage
     */
    private static function recordKey(mixed $value): ?array
    {
        $decoded = json_decode((string)$value, true, flags: JSON_BIGINT_AS_STRING);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return null;
        }
        foreach ($decoded as &$part) {
            if (is_float($part)) {
                $part = (string)$part;
            } elseif (is_bool($part)) {
                $part = (int)$part;
            } elseif (!is_int($part) && !is_string($part) && $part !== null) {
                return null;
            }
        }
        unset($part);
        return $decoded;
    }
}

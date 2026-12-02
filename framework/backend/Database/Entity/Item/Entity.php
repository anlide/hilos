<?php

declare(strict_types=1);

namespace Hilos\Database\Entity\Item;

use Closure;
use Hilos\Backup\Anonymization\AnonymizationStrategy;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\TruthSource\Exception\ExternalWriterException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Exception\DatabaseParamsException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Exception\Transaction\NestedTransactionRefusedException;
use Hilos\Database\Exception\Transaction\TransactionNotOpenException;
use Hilos\Database\Exception\TriggerOwnedColumnException;
use Hilos\Database\PhpType;
use Hilos\Database\SqlParam;
use Hilos\Database\SqlIndexType;
use Hilos\Database\SqlParamCollection;
use Hilos\Database\SqlSortDirection;
use Throwable;

/**
 * Base Entity class for representing a row in a database table.
 *
 * Child classes must define:
 * - const string _table — table name
 * - const string _database — optional logical database name, inherited as primary by default
 * - const bool _externalWriter — whether rows are written outside the application, default false
 * - const string|array _primary — primary key column(s)
 * - const array _columns — all column names
 * - const array _types — column types mapping
 * - const array _foreign — foreign key relationships (optional)
 * - const array _indexes — index definitions (optional). An element of an index's column
 *   list is either a column name, which declares that column ascending, or an
 *   {@see Entity::INDEX_COLUMN} / {@see Entity::INDEX_DIRECTION} pair naming its direction.
 *   An index definition may also specify {@see Entity::INDEX_TYPE} using {@see SqlIndexType}
 *   constants (defaults to {@see SqlIndexType::BTREE} when omitted).
 * - const array|AnonymizationStrategy _pii — the personal-data verdict: a column to
 *   {@see AnonymizationStrategy} map, or {@see AnonymizationStrategy::PURGE} for a table
 *   emptied whole. Absent means the table was never classified, which is what the
 *   coverage gate of a restore names table by table.
 * - const array _piiNotPersonal — the columns looked at and found to hold no personal
 *   data. Absent on a purged table, where no row survives to hold anything.
 * - const string _setVia — the column this table's set is cut by, or {@see Entity::SET_STANDALONE}
 *   when its rows belong to nobody's set. A nullable column is not an owner: a row that can
 *   fall out of the set was never in it.
 * - const bool _setRoot — whether other tables may hang their sets off this one.
 * - const string _setShortPath — optional: a column beside _setVia that carries the key at the
 *   top of the table's set tree directly, so the right reads it off the row instead of walking
 *   up. Declared only where that column is kept true.
 * - const bool _journaled — whether the table belongs to the change log.
 * - const list<string> _journalSecrets — columns whose values and changes never enter the log.
 * - const array<string, string> _journalNoise — columns excluded from the log, each with a
 *   non-empty reason shown to an administrator.
 *
 * @property-read bool $_related
 */
abstract class Entity
{
    // Meta property names
    public const string META_TABLE = '_table';
    public const string META_DATABASE = '_database';
    public const string META_EXTERNAL_WRITER = '_externalWriter';
    public const string META_PRIMARY = '_primary';
    public const string META_COLUMNS = '_columns';
    public const string META_TYPES = '_types';
    public const string META_FOREIGN = '_foreign';
    public const string META_INDEXES = '_indexes';
    public const string META_PII = '_pii';
    public const string META_PII_NOT_PERSONAL = '_piiNotPersonal';
    public const string META_SET_VIA = '_setVia';
    public const string META_SET_ROOT = '_setRoot';
    public const string META_SET_SHORT_PATH = '_setShortPath';
    public const string META_JOURNALED = '_journaled';
    public const string META_JOURNAL_SECRETS = '_journalSecrets';
    public const string META_JOURNAL_NOISE = '_journalNoise';
    public const string META_MOMENTS = '_moments';
    public const string META_MOMENT_STORAGE = '_momentStorage';

    public const string _database = DatabaseNames::PRIMARY;
    public const bool _externalWriter = false;
    public const bool _journaled = false;
    public const array _journalSecrets = [];
    public const array _journalNoise = [];

    /** @var list<string> Absolute moments of the physical table, including columns outside _columns */
    public const array _moments = [];

    /** @var array<string, string> Project-owned storage exceptions; absence requires signed BIGINT epoch milliseconds */
    public const array _momentStorage = [];

    // The _setVia value of a table whose rows belong to nobody's set. The leading underscore
    // is what keeps it apart from a real column: column names in this project carry none.
    public const string SET_STANDALONE = '_standalone';

    // Index definition keys (for _indexes array structure)
    public const string INDEX_COLUMNS = 'columns';
    public const string INDEX_UNIQUE = 'unique';
    public const string INDEX_TYPE = 'type';

    // Keys of the pair form an element of INDEX_COLUMNS takes when it names a direction
    public const string INDEX_COLUMN = 'column';
    public const string INDEX_DIRECTION = 'direction';

    // Internal property names
    public const string PROP_RELATED = '_related';

    /** @var bool Whether this entity is related to a database row */
    private bool $_related = false;

    /** @var array<string, mixed> original row data from DB (for change tracking) */
    private array $_originalData = [];

    /**
     * Resets relation status and original data on clone.
     */
    public function __clone()
    {
        $this->_related = false;
        $this->_originalData = [];
    }

    /**
     * Creates entity instance (child classes use this for initialization).
     */
    public function __construct()
    {
    }

    /**
     * @return string Logical metadata name, without requiring database configuration
     */
    public static function getDatabaseName(): string
    {
        return static::_database;
    }

    /**
     * @return DatabaseBinding Binding of this Entity's declared logical database
     * @throws NamedDatabaseException When the declared name or its configuration cannot be resolved
     */
    public static function getDatabase(): DatabaseBinding
    {
        return Database::getDatabase(static::getDatabaseName());
    }

    /**
     * @return string Fully quoted physical schema and table name
     * @throws NamedDatabaseException When the database or table identifier cannot be resolved
     */
    public static function getSqlTableName(): string
    {
        return static::getDatabase()->getSqlTableName(static::_table);
    }

    /**
     * Save entity to database.
     *
     * @param list<string> $columns Explicit write intent, selecting update columns when nonempty
     * @return bool Always true on success
     * @throws DatabaseException When the write or read-back fails, or a foreign application transaction forbids the write
     * @throws ExternalWriterException When the table is written outside the application
     * @throws WriteNotAllowedException When the primary trigger catalog is unconfirmed
     * @throws TriggerOwnedColumnException When an explicit column belongs to a custom trigger
     * @throws TransactionNotOpenException When the local read-back transaction cannot commit its level
     * @throws AnnouncementFailedException When an announcement released at local commit fails
     */
    public function save(array $columns = []): bool
    {
        self::assertApplicationWritable();
        $binding = static::getDatabase();
        Database::assertCanWrite($binding->connectionIndex);
        $catalog = CustomTriggerWriteColumnSource::admitWrite($binding);
        $triggerColumns = $catalog?->forTable($binding, static::_table) ?? [];
        foreach ($columns as $column) {
            if (isset($triggerColumns[$column])) {
                throw new TriggerOwnedColumnException(static::_table, $column);
            }
        }

        $event = $this->_related ? 'UPDATE' : 'INSERT';
        $readColumns = $catalog?->forBeforeEvent($binding, static::_table, $event) ?? [];
        if ($this->_related) {
            $this->saveUpdate($binding, $columns, $triggerColumns, $readColumns);
        } else {
            $this->saveInsert($binding, $triggerColumns, $readColumns);
        }
        return true;
    }

    /**
     * Save only columns that differ from the original entity state.
     *
     * @param Entity $originalEntity Entity state to compare against
     * @return bool True if saved (or no changes)
     * @throws DatabaseException When the write or read-back fails, or a foreign application transaction forbids the diff
     * @throws ExternalWriterException When the table is written outside the application, even for an unchanged diff
     * @throws WriteNotAllowedException When the primary trigger catalog is unconfirmed for a changed diff
     * @throws TriggerOwnedColumnException When a changed column belongs to a custom trigger
     * @throws TransactionNotOpenException When the local read-back transaction cannot commit its level
     * @throws AnnouncementFailedException When an announcement released at local commit fails
     */
    public function saveDiff(Entity $originalEntity): bool
    {
        self::assertApplicationWritable();
        Database::assertCanWrite(static::getDatabase()->connectionIndex);

        $before = $this->_related ? null : $originalEntity->snapshotInitializedColumns();
        $after = $this->_related ? null : $this->snapshotInitializedColumns();
        $changedColumns = [];

        foreach (static::_columns as $column) {
            $changed = $before === null
                ? $this->$column !== $originalEntity->$column
                : array_key_exists($column, $before) !== array_key_exists($column, $after)
                    || ($before[$column] ?? null) !== ($after[$column] ?? null);
            if ($changed) {
                $changedColumns[] = $column;
            }
        }

        if (empty($changedColumns)) {
            return true; // No changes
        }

        return $this->save($changedColumns);
    }

    /**
     * Insert new row and update auto-increment primary key.
     *
     * @param DatabaseBinding $binding Physical row target
     * @param array<string, true> $triggerColumns Columns owned by custom triggers
     * @param array<string, true> $readColumns Columns assigned by BEFORE INSERT on this table
     * @throws DatabaseException When the insert or its read-back fails
     * @throws TransactionNotOpenException When the local insert transaction cannot commit its level
     * @throws AnnouncementFailedException When an announcement released at local commit fails
     */
    private function saveInsert(DatabaseBinding $binding, array $triggerColumns, array $readColumns): void
    {
        $table = $binding->getSqlTableName(static::_table);
        $primaryKeys = (array)static::_primary;
        $insertColumns = [];
        $params = SqlParamCollection::empty();

        foreach (static::_columns as $column) {
            if (isset($triggerColumns[$column])) {
                continue;
            }
            $value = $this->$column;

            // Skip auto-increment primary keys if null
            if (in_array($column, $primaryKeys, true) && $value === null) {
                continue;
            }

            $insertColumns[] = "`{$column}`";
            $params->add(self::createParam($value, static::_types[$column]));
        }

        $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
        $sql = "INSERT INTO {$table} (" . implode(', ', $insertColumns) . ") VALUES ({$placeholders})";

        $index = $binding->connectionIndex;
        $projection = array_intersect_key(array_flip(static::_columns), $readColumns + $triggerColumns);
        $insert = function () use ($sql, $params, $index, $primaryKeys): void {
            Database::sql($sql, $params, index: $index);
            $primaryKey = $primaryKeys[0];
            $this->$primaryKey ??= Database::lastInsertId($index);
        };

        $this->saveRow($insert, $table, $index, $projection);
    }

    /**
     * When a projection is needed, keeps the write and read-back on one transaction and one link.
     *
     * @param Closure(): void $write Executes the DML and sets a generated key on insert
     * @param string $table Quoted physical table used by the write
     * @param int $index Connection used by the write
     * @param array<string, int> $projection Mapped read-back columns in Entity order, keyed by name
     * @param list<string> $updateColumns Mapped columns explicitly written by an update
     * @throws DatabaseException When starting the local transaction, writing or reading back the row fails
     * @throws TransactionNotOpenException When the local transaction cannot commit its level
     * @throws AnnouncementFailedException When an announcement released at local commit fails
     */
    private function saveRow(Closure $write, string $table, int $index, array $projection, array $updateColumns = []): void
    {
        $persist = function () use ($write, $table, $index, $projection, $updateColumns): void {
            $write();
            if ($projection !== []) {
                $this->readWrittenColumns($table, $index, array_keys($projection));
            }

            if ($this->_related) {
                $savedColumns = $projection + array_fill_keys($updateColumns, true);
                $this->_originalData = array_replace($this->_originalData, array_intersect_key($this->snapshotInitializedColumns(), $savedColumns));
            } else {
                $this->_originalData = $this->toArray();
                $this->_related = true;
            }
        };
        if ($projection === []) {
            $persist();
            return;
        }

        $related = $this->_related;
        $before = $related ? $this->_originalData : $this->snapshotInitializedColumns();
        $undo = function () use ($before, $related): void {
            if ($related) {
                $this->setRelatedData($before);
            } else {
                $this->restoreStored($before, related: false);
            }
        };
        $level = Database::runtimeTransactionLevel($index);
        if ($level === null) {
            try {
                Database::transactionStart(index: $index);
            } catch (NestedTransactionRefusedException $failure) {
                throw new DatabaseException('The trigger read-back transaction could not start.', previous: $failure);
            }
        }

        // A lost link can run the undo during either statement. Object_ adds its own undo after saving.
        Database::onRollback($undo, index: $index);
        try {
            Database::withoutReconnectRetries(function () use ($persist, $index, $level): void {
                $persist();
                if ($level === null) {
                    Database::transactionCommit(index: $index);
                }
            }, $index);
        } catch (AnnouncementFailedException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            if ($level === null) {
                Database::transactionRollbackSilent(index: $index);
            } elseif (!$level->isFailed()) {
                $undo();
            }
            if ($failure instanceof DatabaseException || $failure instanceof TransactionNotOpenException) {
                throw $failure;
            }
            throw new DatabaseException('The write with trigger read-back failed.', previous: $failure);
        }
    }

    /**
     * Uses a current read even when the update matched a row without making a new version.
     *
     * @param string $table Quoted physical table used by the write
     * @param int $index Connection used by the write
     * @param list<string> $readColumns Mapped columns to hydrate
     * @throws DatabaseException When the written row cannot be read back
     */
    private function readWrittenColumns(string $table, int $index, array $readColumns): void
    {
        $key = [];
        foreach ((array)static::_primary as $column) {
            $key[$column] = $this->$column;
        }
        [$where, $params] = self::buildWhere($key);
        $columns = implode(', ', array_map(static fn (string $column): string => "`{$column}`", $readColumns));
        $row = Database::sql("SELECT {$columns} FROM {$table}{$where} FOR UPDATE", $params, index: $index)->firstRow();
        if ($row === null) {
            throw new DatabaseException('The written row could not be read back from ' . static::_table . '.');
        }

        foreach ($readColumns as $column) {
            $this->$column = self::castValue($row[$column], static::_types[$column]);
        }
    }

    /**
     * Update existing row.
     *
     * @param DatabaseBinding $binding Physical row target
     * @param list<string> $columns Columns to update (empty = all writable non-primary columns)
     * @param array<string, true> $triggerColumns Columns owned by custom triggers
     * @param array<string, true> $readColumns Columns assigned by BEFORE UPDATE on this table
     * @throws DatabaseException When the update or its read-back fails
     * @throws TransactionNotOpenException When the local update transaction cannot commit its level
     * @throws AnnouncementFailedException When an announcement released at local commit fails
     */
    private function saveUpdate(DatabaseBinding $binding, array $columns, array $triggerColumns, array $readColumns): void
    {
        $table = $binding->getSqlTableName(static::_table);
        $types = static::_types;
        $primaryKeys = (array)static::_primary;

        if ($columns === []) {
            $columns = array_diff(static::_columns, $primaryKeys, array_keys($triggerColumns));
            if ($columns === []) {
                return;
            }
        }

        $updateParts = [];
        $params = SqlParamCollection::empty();

        foreach ($columns as $column) {
            $value = $this->$column;
            $updateParts[] = "`{$column}` = ?";
            $params->add(self::createParam($value, $types[$column]));
        }

        // Add WHERE conditions for primary key(s)
        $whereParts = [];
        foreach ($primaryKeys as $primaryKey) {
            $whereParts[] = "`{$primaryKey}` = ?";
            $params->add(self::createParam($this->$primaryKey, $types[$primaryKey]));
        }

        $sql = "UPDATE {$table} SET " . implode(', ', $updateParts) . " WHERE " . implode(' AND ', $whereParts);

        $index = $binding->connectionIndex;
        $this->saveRow(
            static function () use ($sql, $params, $index): void {
                Database::sql($sql, $params, index: $index);
            },
            $table,
            $index,
            array_intersect_key(array_flip(static::_columns), $readColumns),
            array_values($columns),
        );
    }

    /**
     * Delete entity from database.
     *
     * @throws DatabaseException When the entity is unrelated, SQL fails, or a foreign application transaction forbids the write
     * @throws ExternalWriterException When the table is written outside the application
     * @throws WriteNotAllowedException When the primary trigger catalog is unconfirmed
     */
    public function delete(): void
    {
        self::assertApplicationWritable();
        $binding = static::getDatabase();
        Database::assertCanWrite($binding->connectionIndex);

        if (!$this->_related) {
            throw new DatabaseException("Cannot delete entity that is not related to database");
        }

        self::triggerWriteColumns($binding);
        $table = $binding->getSqlTableName(static::_table);
        $primaryKeys = is_array(static::_primary) ? static::_primary : [static::_primary];
        $types = static::_types;

        $whereParts = [];
        $params = SqlParamCollection::empty();

        foreach ($primaryKeys as $primaryKey) {
            $whereParts[] = "`{$primaryKey}` = ?";
            $params->add(self::createParam($this->$primaryKey, $types[$primaryKey]));
        }

        $sql = "DELETE FROM {$table} WHERE " . implode(' AND ', $whereParts);

        Database::sql($sql, $params, index: $binding->connectionIndex);

        $this->_related = false;
        $this->_originalData = [];
    }

    /**
     * @param DatabaseBinding $binding Physical row target
     * @return array<string, true> Columns owned by custom triggers on the verified table
     * @throws WriteNotAllowedException When the primary trigger catalog is unconfirmed
     * @throws NamedDatabaseException When the physical identity cannot be resolved
     */
    private static function triggerWriteColumns(DatabaseBinding $binding): array
    {
        return CustomTriggerWriteColumnSource::admitWrite($binding)?->forTable($binding, static::_table) ?? [];
    }

    /**
     * Refuses even low-level writes with no mounted collection, before resolving a database or changing saved state.
     *
     * @throws ExternalWriterException When the Entity declares an external database writer
     */
    private static function assertApplicationWritable(): void
    {
        if (static::_externalWriter) {
            throw new ExternalWriterException(static::_table);
        }
    }

    /**
     * Set entity data from database row and mark as related.
     *
     * @param array<string, mixed> $row Database row data
     */
    protected function setRelatedData(array $row): void
    {
        $columns = static::_columns;

        foreach ($columns as $column) {
            if (array_key_exists($column, $row)) {
                $this->$column = self::castValue($row[$column], static::_types[$column]);
            }
        }

        $this->_related = true;
        $this->_originalData = $row;
    }

    /**
     * Apply partial column values from cross-process DB sync.
     * Keys must be Entity::_columns (same contract as fromRow / DB_SYNC_CREATED row).
     *
     * @param array<string, mixed> $row Column name => value (typically a diff subset)
     */
    public function applySyncPartialRow(array $row): void
    {
        foreach (static::_columns as $column) {
            if (!array_key_exists($column, $row)) {
                continue;
            }
            $this->$column = self::castValue($row[$column], static::_types[$column]);
        }
        if ($this->_related) {
            $this->_originalData = $this->toArray();
        }
    }

    /**
     * Check if entity is persisted to a database row.
     *
     * @return bool True if entity has DB row
     */
    public function isRelated(): bool
    {
        return $this->_related;
    }

    /**
     * Mark entity as related and snapshot current data as original.
     */
    public function flushRelated(): void
    {
        $this->_related = true;
        $this->_originalData = $this->toArray();
    }

    /**
     * Puts a stored state back into this very instance, keeping or cutting its tie to the row.
     *
     * The values are written as they come, already typed by the entity of the same class.
     * In a new row's snapshot, missing columns were uninitialized. A clone cannot do this job -
     * {@see __clone()} cuts the tie to the row, and that rule stays - so a row going back to what
     * the table holds goes back here, in place, and the next save of it writes the difference.
     *
     * @param array<string, mixed> $row Full stored row or {@see snapshotInitializedColumns()} of a new row
     * @param bool $related Whether this instance stands for a row the table holds
     */
    public function restoreStored(array $row, bool $related): void
    {
        foreach (static::_columns as $column) {
            if (array_key_exists($column, $row)) {
                $this->$column = $row[$column];
            } elseif (!$related) {
                unset($this->$column);
            }
        }

        $this->_related = $related;
        $this->_originalData = $related ? $this->toArray() : [];
    }

    /**
     * Builds WHERE clause and params from filters.
     *
     * @param array<string, mixed>|string $filters Column => value pairs or raw WHERE clause
     * @param array<int, mixed>|string $filtersParam Bound parameters for raw WHERE clause
     * @return array Tuple of [whereClause, params]
     * @throws DatabaseParamsException When raw filter params cannot be wrapped into SqlParam
     */
    private static function buildWhere(array|string $filters = [], array|string $filtersParam = []): array
    {
        $whereClause = '';
        $params = SqlParamCollection::empty();

        if (!empty($filters)) {
            if (is_string($filters)) {
                $whereClause = " WHERE {$filters}";
                if (is_array($filtersParam)) {
                    $params = SqlParamCollection::fromArray($filtersParam);
                }
            } elseif (is_array($filters)) {
                $whereParts = [];
                foreach ($filters as $key => $value) {
                    $whereParts[] = "`{$key}` = ?";
                    $params->add(SqlParam::auto($value));
                }
                if (!empty($whereParts)) {
                    $whereClause = " WHERE " . implode(' AND ', $whereParts);
                }
            }
        }

        return [$whereClause, $params];
    }

    /**
     * Builds ORDER BY clause from orderBy specification.
     *
     * The array form quotes each column and doubles any backtick inside it, so a name that
     * tries to close the quote and continue the statement stays one (nonexistent) column
     * name. This is a backstop under the caller, not a substitute for one: a column name is
     * whitelisted before it gets here, and the escaping is what makes a lapse in that
     * whitelist a failed query instead of a foreign statement. The direction is one of two
     * keywords by contract, so a third value is the caller's error rather than something to
     * normalize into ascending.
     *
     * The string form stays as the deliberate escape hatch for a clause the ORM cannot
     * express: there the caller builds the identifiers itself and answers for them, and no
     * client input reaches it — no browser-driven path leads to this form.
     *
     * @param array<string, string>|string $orderBy Column => direction pairs, or a raw clause the caller built itself
     * @return string ORDER BY clause (with leading space) or empty string
     * @throws InvalidArgumentException When a direction is neither SqlSortDirection::ASC nor ::DESC
     */
    private static function buildOrderBy(array|string $orderBy = []): string
    {
        if (empty($orderBy)) {
            return '';
        }

        if (is_string($orderBy)) {
            return " ORDER BY {$orderBy}";
        }

        $orderByParts = [];
        foreach ($orderBy as $column => $direction) {
            if ($direction !== SqlSortDirection::ASC && $direction !== SqlSortDirection::DESC) {
                throw new InvalidArgumentException(
                    "Order direction must be " . SqlSortDirection::ASC . " or " . SqlSortDirection::DESC
                    . ", got '{$direction}' for column '{$column}'",
                );
            }
            $escapedColumn = str_replace('`', '``', (string) $column);
            $orderByParts[] = "`{$escapedColumn}` {$direction}";
        }

        // external-boundary: the neutral element of the SQL being built — no ordering adds no clause
        return !empty($orderByParts) ? " ORDER BY " . implode(', ', $orderByParts) : '';
    }

    /**
     * Build and execute SELECT query with optional filters, ordering and pagination.
     *
     * @param array<string, mixed>|string $filters Column => value pairs or raw WHERE clause
     * @param array<int, mixed>|string $filtersParam Bound parameters for raw WHERE clause
     * @param array<string, string>|string $orderBy Column => SqlSortDirection pairs, or a raw clause the caller built
     * @param int $limit Row limit (TableConstants::NO_LIMIT = all rows)
     * @param int $offset Zero-based offset
     *
     * @return EntityCollection Entity collection
     * @throws DatabaseException When SQL execution fails
     * @throws InvalidArgumentException When an order direction is neither SqlSortDirection::ASC nor ::DESC
     */
    private static function getEntities(
        array|string $filters = [],
        array|string $filtersParam = [],
        array|string $orderBy = [],
        int $limit = TableConstants::NO_LIMIT,
        int $offset = 0,
    ): EntityCollection {
        $table = static::getSqlTableName();

        [$whereClause, $params] = self::buildWhere($filters, $filtersParam);
        $orderByClause = self::buildOrderBy($orderBy);

        $limitClause = '';
        if ($limit !== TableConstants::NO_LIMIT) {
            $limitClause = " LIMIT {$limit} OFFSET {$offset}";
        }

        $sql = "SELECT * FROM {$table}{$whereClause}{$orderByClause}{$limitClause}";

        $resultSetCollection = Database::sql($sql, $params, index: static::getDatabase()->connectionIndex);
        $firstResultSet = $resultSetCollection->first();

        if ($firstResultSet === null) {
            return EntityCollection::empty();
        }

        $primaryKey = is_array(static::class::_primary) ? static::class::_primary[0] : static::class::_primary;
        return $firstResultSet->toEntityCollection(static::class, $primaryKey);
    }

    /**
     * Get entities matching the given filters.
     *
     * Child classes should override the return type via @method PHPDoc
     * to return their typed EntityCollection subclass.
     *
     * @param array<string, mixed>|string $filters Column => value pairs or raw WHERE clause
     * @param array<int, mixed>|string $filtersParam Bound parameters for raw WHERE clause
     * @param array<string, string>|string $orderBy Column => SqlSortDirection pairs, or a raw clause the caller built
     * @param int $limit Row limit (TableConstants::NO_LIMIT = all rows)
     * @param int $offset Zero-based offset
     *
     * @return EntityCollection Entity collection
     * @throws DatabaseException When SQL execution fails
     * @throws InvalidArgumentException When an order direction is neither SqlSortDirection::ASC nor ::DESC
     */
    public static function get(
        array|string $filters = [],
        array|string $filtersParam = [],
        array|string $orderBy = [],
        int $limit = TableConstants::NO_LIMIT,
        int $offset = 0,
    ): EntityCollection {
        return self::getEntities($filters, $filtersParam, $orderBy, $limit, $offset);
    }

    /**
     * Count entities matching the given filters.
     *
     * @param array<string, mixed>|string $filters Column => value pairs or raw WHERE clause
     * @param array<int, mixed>|string $filtersParam Bound parameters for raw WHERE clause
     *
     * @return int Row count
     * @throws DatabaseException When SQL execution fails
     */
    public static function count(array|string $filters = [], array|string $filtersParam = []): int
    {
        $table = static::getSqlTableName();

        [$whereClause, $params] = self::buildWhere($filters, $filtersParam);

        $sql = "SELECT COUNT(*) as `cnt` FROM {$table}{$whereClause}";

        $resultSetCollection = Database::sql($sql, $params, index: static::getDatabase()->connectionIndex);
        $firstResultSet = $resultSetCollection->first();

        if ($firstResultSet === null) {
            return 0;
        }

        $row = $firstResultSet->first();
        return $row !== null ? (int) ($row['cnt'] ?? 0) : 0;
    }

    /**
     * Count entities matching the given filters, stopping once the count passes a ceiling.
     *
     * The rows are counted inside a subquery the database stops itself, so a set larger than the
     * ceiling costs the ceiling rather than the whole of it — which is the point: {@see count()}
     * reads every matching row, and a table window repeats that read every time it is served.
     * One row past the ceiling is taken on purpose, because that is what tells a set of exactly
     * the ceiling apart from a larger one.
     *
     * @param int $ceiling Rows to count before the database may stop
     * @param array<string, mixed>|string $filters Column => value pairs or raw WHERE clause
     * @param array<int, mixed>|string $filtersParam Bound parameters for raw WHERE clause
     *
     * @return int Rows counted, from zero to the ceiling plus one; the ceiling plus one means "more than the ceiling"
     * @throws DatabaseException When SQL execution fails
     */
    public static function countUpTo(int $ceiling, array|string $filters = [], array|string $filtersParam = []): int
    {
        $table = static::getSqlTableName();

        [$whereClause, $params] = self::buildWhere($filters, $filtersParam);

        $capped = $ceiling + 1;
        $sql = "SELECT COUNT(*) as `cnt` FROM (SELECT 1 FROM {$table}{$whereClause} LIMIT {$capped}) as `capped`";

        $resultSetCollection = Database::sql($sql, $params, index: static::getDatabase()->connectionIndex);
        $firstResultSet = $resultSetCollection->first();

        if ($firstResultSet === null) {
            return 0;
        }

        $row = $firstResultSet->first();
        return $row !== null ? (int) ($row['cnt'] ?? 0) : 0;
    }

    /**
     * Get entity by primary key value.
     *
     * @param mixed $id Primary key value
     * @return ?static Entity or null if not found
     * @throws DatabaseException When SQL execution fails
     * @throws InvalidArgumentException When the entity query is given an invalid order direction
     */
    public static function getById(mixed $id): ?static
    {
        $primaryKey = is_array(static::_primary) ? static::_primary[0] : static::_primary;
        $collection = self::get([$primaryKey => $id]);
        return $collection->first();
    }

    /**
     * Create a new entity instance not related to any database row.
     *
     * @return static New entity instance
     */
    public static function getEmpty(): static
    {
        return new static();
    }

    /**
     * Get all entities from the table.
     *
     * @return EntityCollection Entity collection
     * @throws DatabaseException When SQL execution fails
     * @throws InvalidArgumentException When the entity query is given an invalid order direction
     */
    public static function getAll(): EntityCollection
    {
        return self::get();
    }

    /**
     * Create entity from database row array.
     *
     * @param array<string, mixed> $row Database row data
     * @return static Entity instance
     */
    public static function fromRow(array $row): static
    {
        $entity = new static();
        $entity->setRelatedData($row);
        return $entity;
    }

    /**
     * Read one index definition as its ordered columns, each with the direction it was
     * declared in. A column written as a bare name is ascending — the form all existing
     * declarations use. This is the only place that reads the shape of an index's column
     * list, so the ORM and the schema audit cannot come to disagree about what it says.
     *
     * @param array<string, mixed> $definition One entry of the entity's _indexes
     * @return list<array{column: string, direction: string}> Columns in declared order, each with its direction
     * @throws InvalidArgumentException When a column pair is incomplete or names an unknown direction
     */
    public static function indexComponents(array $definition): array
    {
        /** @var list<string|array<string, string>> $declared */
        $declared = $definition[self::INDEX_COLUMNS] ?? [];

        $components = [];
        foreach ($declared as $element) {
            if (!is_array($element)) {
                $components[] = ['column' => (string) $element, 'direction' => SqlSortDirection::ASC];
                continue;
            }
            if (!isset($element[self::INDEX_COLUMN], $element[self::INDEX_DIRECTION])) {
                throw new InvalidArgumentException(
                    "An index column written as a pair must carry both '" . self::INDEX_COLUMN
                    . "' and '" . self::INDEX_DIRECTION . "', got: " . implode(', ', array_keys($element)),
                );
            }
            $column = (string) $element[self::INDEX_COLUMN];
            $direction = (string) $element[self::INDEX_DIRECTION];
            if ($direction !== SqlSortDirection::ASC && $direction !== SqlSortDirection::DESC) {
                throw new InvalidArgumentException(
                    "Order direction must be " . SqlSortDirection::ASC . " or " . SqlSortDirection::DESC
                    . ", got '{$direction}' for column '{$column}'",
                );
            }
            $components[] = ['column' => $column, 'direction' => $direction];
        }

        return $components;
    }

    /**
     * Reads the declared index type of an index definition.
     *
     * Omission means {@see SqlIndexType::BTREE}, matching all existing declarations in the tree.
     *
     * @param array<string, mixed> $definition One entry of the entity's _indexes
     * @return string The declared index type
     * @throws InvalidArgumentException When the declaration names an unknown index type
     */
    public static function indexType(array $definition): string
    {
        if (!isset($definition[self::INDEX_TYPE])) {
            return SqlIndexType::BTREE;
        }

        $type = (string) $definition[self::INDEX_TYPE];
        if (
            $type !== SqlIndexType::BTREE
            && $type !== SqlIndexType::FULLTEXT
            && $type !== SqlIndexType::HASH
            && $type !== SqlIndexType::RTREE
        ) {
            throw new InvalidArgumentException(
                "Index type must be " . SqlIndexType::BTREE . ", " . SqlIndexType::FULLTEXT . ", "
                . SqlIndexType::HASH . " or " . SqlIndexType::RTREE . ", got '{$type}'",
            );
        }

        return $type;
    }

    /**
     * Magic getter for entity properties.
     *
     * @param string $name Property name
     * @return mixed Property value
     * @throws DatabaseException When property does not exist
     */
    public function __get(string $name): mixed
    {
        if ($name === self::PROP_RELATED) {
            return $this->_related;
        }

        if (property_exists($this, $name)) {
            return $this->$name;
        }

        throw new DatabaseException("Property {$name} does not exist on " . static::class);
    }

    /**
     * Convert entity to associative array of column => value pairs.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [];
        foreach (static::_columns as $column) {
            $data[$column] = $this->$column;
        }
        return $data;
    }

    /**
     * Captures a draft's initialized mapped properties for comparison or rollback, including assigned null values.
     *
     * @internal
     * @return array<string, mixed> Initialized columns and their values
     */
    public function snapshotInitializedColumns(): array
    {
        return array_intersect_key(get_object_vars($this), array_flip(static::_columns));
    }

    /**
     * Create SqlParam from PHP value and PHP type.
     *
     * Converts PHP value to SqlParam for database operations.
     *
     * @param mixed $value PHP value
     * @param string $type PHP type (from _types array: 'integer', 'string', 'boolean', etc.)
     * @return SqlParam Parameter ready for database query
     */
    private static function createParam(mixed $value, string $type): SqlParam
    {
        if ($value === null) {
            return SqlParam::auto(null);
        }

        return match ($type) {
            PhpType::INTEGER->value => SqlParam::int((int)$value),
            PhpType::FLOAT->value, PhpType::DECIMAL->value, PhpType::DOUBLE->value => SqlParam::double((float)$value),
            PhpType::BOOLEAN->value => SqlParam::bool((bool)$value),
            default => SqlParam::string((string)$value),
        };
    }

    /**
     * Cast database value to PHP type.
     *
     * Converts value from database to appropriate PHP type.
     *
     * @param mixed $value Value from database
     * @param string $type PHP type (from _types array: 'integer', 'string', 'boolean', etc.)
     * @return mixed Value cast to PHP type
     */
    private static function castValue(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            PhpType::INTEGER->value => (int)$value,
            PhpType::FLOAT->value, PhpType::DECIMAL->value, PhpType::DOUBLE->value => (float)$value,
            PhpType::BOOLEAN->value => (bool)$value,
            PhpType::STRING->value, PhpType::TEXT->value => (string)$value,
            // datetime, date, time, json, binary are handled as strings but not explicitly cast
            // to preserve their original format from database
            default => $value,
        };
    }
}

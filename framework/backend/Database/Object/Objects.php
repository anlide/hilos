<?php

declare(strict_types=1);

namespace Hilos\Database\Object;

use ArrayAccess;
use Countable;
use Generator;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableWindowFrameDTO;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Core\Table\TableSearchField;
use Hilos\Core\Table\TableSearchTerm;
use Hilos\Core\Table\TableWindowPlan;
use Hilos\Core\Table\TableConstants;
use Hilos\Core\Table\TableSortWhitelist;
use Hilos\Core\Sync\DTO\DbSyncClearedSignalData;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\ChangeLog\CustomTriggerRowAddress;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\Database;
use Hilos\Database\DatabaseBinding;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\CollectionNotFullyLoadedException;
use Hilos\Database\Exception\OrmForgetRefusedException;
use Hilos\Database\Exception\UnknownLazyStrategyException;
use Hilos\Database\Exception\UnboundedCollectionReadException;
use Hilos\Environment\NonProductionGate;
use Hilos\Hilos;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Filter\ColumnFilter;
use Hilos\Database\Filter\FilterInterface;
use Hilos\Database\Filter\KeysetAnchorFilter;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\PhpType;
use Hilos\Database\SqlIndexType;
use Hilos\Database\SqlParam;
use Hilos\Database\SqlSortDirection;
use Hilos\HilosException;
use IteratorAggregate;

/**
 * Abstract base class for Object collections.
 *
 * Provides lazy loading support and common collection operations.
 *
 * Child classes should define OBJECT_CLASS, ENTITY_COLLECTION_CLASS, and COLLECTION_KEY constants
 * to get default implementations of all collection methods.
 *
 * @template T of Object_
 * @implements ArrayAccess<int|string, T>
 * @implements IteratorAggregate<int|string, T>
 *
 * @property-read bool allowLazyLoading
 */
abstract class Objects implements IteratorAggregate, ArrayAccess, Countable
{
    public const string allowLazyLoading = 'allowLazyLoading';

    /** @var class-string<Object_> */
    public const string OBJECT_CLASS = '';

    /** @var class-string<EntityCollection> */
    public const string ENTITY_COLLECTION_CLASS = '';

    /** Collection key for TruthSourceRegistry */
    public const string COLLECTION_KEY = '';

    /** Whether a mounted collection retains rows between reads. */
    public const bool CACHE_ROWS = true;

    /**
     * Lazy loading strategies
     */
    public const int LAZY_STRATEGY_NONE = 0;           // Never lazy load, always full load
    public const int LAZY_STRATEGY_KEY = 1;            // Lazy load by key only, never load all
    public const int LAZY_STRATEGY_BATCH = 2;          // Lazy load by key, but load all on iteration
    public const int LAZY_STRATEGY_FULL_ON_ACCESS = 3; // Load all on first access

    /** @var array<string|int, T> objects stored in collection (key => Object_) */
    protected array $objects = [];

    /** @var bool whether lazy loading is enabled */
    protected bool $_allowLazyLoading = false;

    /** @var int lazy loading strategy */
    protected int $_lazyStrategy = self::LAZY_STRATEGY_NONE;

    /** @var bool whether all objects have been loaded */
    protected bool $_allLoaded = false;

    /**
     * Whether this collection promised the whole table and reads it on its own first read.
     *
     * A flag of its own and not the strategy, because LAZY_STRATEGY_NONE is what the strategy
     * property holds by default: a collection built by initEmpty() and a FilteredCollection are
     * in exactly that state, and neither has a table to read. initDB() under that strategy
     * makes the promise; the plain test reset forgetLoadedDataForTest() also retains it for a
     * collection previously loaded whole, and forgetHoldingForTest() takes that retained promise
     * away again, leaving only the one the mount made.
     *
     * @var bool
     */
    private bool $_loadsWholeOnFirstRead = false;

    /** Whether initDB() attached this instance to its Entity's database. */
    private bool $databaseBacked = false;

    /** How many times the held objects were dropped or replaced as a whole. */
    private int $holdingEpoch = 0;

    /**
     * Initialize collection with database loading strategy
     * Automatically determines loading behavior based on strategy
     *
     * @param int $strategy Lazy loading strategy (LAZY_STRATEGY_BATCH by default)
     * @return static Collection instance
     * @throws UnknownLazyStrategyException When the strategy is none of the four this class names
     * @throws UnboundedCollectionReadException When a cacheless collection is mounted with a whole-table strategy
     */
    public static function initDB(int $strategy = self::LAZY_STRATEGY_BATCH): static
    {
        if (!in_array($strategy, [
            self::LAZY_STRATEGY_NONE,
            self::LAZY_STRATEGY_KEY,
            self::LAZY_STRATEGY_BATCH,
            self::LAZY_STRATEGY_FULL_ON_ACCESS,
        ], true)) {
            // Refused at the mount and not at the first read or write: nothing past this point
            // switches over the strategy any more, and a walk under an unknown one would quietly
            // read memory.
            throw new UnknownLazyStrategyException(
                "Unknown lazy loading strategy {$strategy} for collection '" . static::COLLECTION_KEY . "'"
            );
        }

        if (!static::CACHE_ROWS && $strategy !== self::LAZY_STRATEGY_KEY) {
            throw new UnboundedCollectionReadException(static::COLLECTION_KEY);
        }

        $self = new static();
        $self->databaseBacked = true;
        $self->_lazyStrategy = $strategy;
        // LAZY_STRATEGY_NONE is eager by promise, not by load: the collection reads the table
        // whole on its own first read - by key, a count, a walk, first()/last() - whichever
        // entrance handed it out (HIL-1144). Nothing is read here.
        $self->restoreMountState();

        return $self;
    }

    /**
     * @internal
     * @return ?CustomTriggerRowAddress Declaration confirmed for this concrete DB mount
     */
    final public function customTriggerRowAddressing(): ?CustomTriggerRowAddress
    {
        if (!$this->databaseBacked) {
            return null;
        }

        $address = $this->declareCustomTriggerRowAddress();
        return $address !== null && $address->declaringClass === static::class && $address->strategy === $this->_lazyStrategy
            ? $address : null;
    }

    /**
     * All available loaders, including delegated Entity loaders, must agree with Object and DB sync.
     * Use self::class to bind the declaration to the class that makes it.
     * A mount declaring a boolean key must guarantee that its stored domain is 0 and 1.
     *
     * @return ?CustomTriggerRowAddress Pure address calculation for the declared strategy
     */
    protected function declareCustomTriggerRowAddress(): ?CustomTriggerRowAddress
    {
        return null;
    }

    /**
     * Load all objects from database.
     *
     * Clears existing objects and loads all from database.
     *
     * Under an open transaction the whole map and its flags are remembered first: rows read
     * inside a transaction may carry what it never commits, so a rollback forgets them.
     *
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException If database query fails
     * @throws HilosException When the concrete collection refuses to be loaded directly
     */
    public function loadAllFromDB(): void
    {
        $this->requireBoundedRead();
        $this->rememberWhole();
        $this->objects = [];
        $this->countHoldingReset();
        $entityCollectionClass = static::ENTITY_COLLECTION_CLASS;
        $objectClass = static::OBJECT_CLASS;
        $entityCollection = $entityCollectionClass::initFullDB();
        foreach ($entityCollection as $key => $entity) {
            $this->objects[$key] = $objectClass::fromEntity($entity);
        }
        $this->_allLoaded = true;
        $this->_allowLazyLoading = false;
    }

    /**
     * Initialize empty collection.
     *
     * @return static Empty collection instance
     * @throws HilosException When the concrete collection refuses to be initialized directly
     */
    public static function initEmpty(): static
    {
        return new static();
    }

    /**
     * The Entity class this collection's rows are read as, reached through the link
     * constants rather than named: OBJECT_CLASS names the object, and the object names
     * its Entity. A concrete collection builds every row it reads through this and
     * through static::OBJECT_CLASS, never by naming a framework class — a subclass chain
     * mounted under the framework's key is then what gets built, and the row carries the
     * project's columns (inheritance.md, ORM-CHAIN-OPEN).
     *
     * @return class-string<Entity> Entity class behind OBJECT_CLASS
     */
    protected static function entityClass(): string
    {
        return (static::OBJECT_CLASS)::ENTITY_CLASS;
    }

    /**
     * Lazy load object by key.
     *
     * @param int|string|null $key Object key (usually primary key), or null for a missing optional relation key
     * @return ?T Object instance or null if not found
     * @throws DatabaseException When SQL execution fails
     */
    protected function lazyLoadObject(int|string|null $key): ?Object_
    {
        if ($key === null) {
            return null;
        }
        $objectClass = static::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;
        $entity = $entityClass::getById((int)$key);
        return $entity !== null ? $objectClass::fromEntity($entity) : null;
    }

    /**
     * Lazy load total count from database.
     *
     * @return int Row count for collection
     * @throws DatabaseException When SQL execution fails
     */
    protected function lazyLoadCount(): int
    {
        return static::entityClass()::count();
    }

    /**
     * Load all objects from database (for batch strategy)
     * Only loads objects that aren't already in memory.
     *
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When loading the full object collection from the database fails
     */
    protected function lazyLoadAll(): void
    {
        $this->requireBoundedRead();
        // Remembered whole, so the completeness flags its callers set after the read go back too.
        $this->rememberWhole();
        $entityCollectionClass = static::ENTITY_COLLECTION_CLASS;
        $objectClass = static::OBJECT_CLASS;
        $entityCollection = $entityCollectionClass::initFullDB();

        foreach ($entityCollection as $key => $entity) {
            if (!isset($this->objects[$key])) {
                $this->objects[$key] = $objectClass::fromEntity($entity);
            }
        }

        $this->_allLoaded = true;
    }

    /**
     * Reads the table whole when this collection promised to and has not yet.
     *
     * The promise is its own flag rather than the strategy, because LAZY_STRATEGY_NONE is what
     * the strategy property holds by default: a collection built by {@see self::initEmpty()} and
     * a {@see FilteredCollection} are in exactly that state, and neither has a table to read.
     * {@see self::initDB()} under that strategy makes the promise, and
     * {@see self::forgetLoadedDataForTest()} preserves it for a previously full collection too.
     * {@see self::forgetHoldingForTest()} takes the preserved promise away: after it only the
     * promise of the mount is left.
     *
     * The read fills in what memory does not hold rather than clearing and re-reading, so a row
     * already held - put there by a lookup by key or by a write on this node - keeps its instance
     * under the View wrappers already handed out. {@see self::loadAllFromDB()} replaces every
     * instance, which is why the demos clear their view caches after it, and it declares
     * HilosException for the collections that refuse it; neither belongs on a read.
     *
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When loading the full object collection from the database fails
     */
    protected function loadWholeIfPromised(): void
    {
        if (!$this->_loadsWholeOnFirstRead || $this->_allLoaded) {
            return;
        }
        $this->lazyLoadAll();
    }

    /**
     * Preload all objects (explicit full load)
     *
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When loading the full object collection from the database fails
     */
    public function preloadAll(): void
    {
        $this->requireBoundedRead();
        if (!$this->_allLoaded && $this->_allowLazyLoading) {
            $this->lazyLoadAll();
            $this->_allLoaded = true;
        }
    }

    /**
     * Loads the rows whose column holds one of the given values, and answers with their keys.
     *
     * A promised whole table loads once; a full or manual set reads its held objects. A partial
     * lazy set queries SQL and silently hydrates only missing rows. Memory matches canonical
     * domain scalars by declared type, without emulating arbitrary SQL coercion or collation.
     *
     * @param string $column Entity column to match, or the object field name standing for it
     * @param int|string ...$values Values to match; no values means no query and no keys
     * @return Generator<int, int|string> Matching keys, each once
     * @throws InvalidArgumentException When the column is neither a column of this entity nor a field naming one
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When the lookup query fails
     */
    public function loadByColumn(string $column, int|string ...$values): Generator
    {
        yield from $this->loadColumnKeys($column, $values, forView: false);
    }

    /**
     * @internal Select candidates for a live View result. Resolve held rows before comparing their values.
     * @param string $column Entity column or mapped object field
     * @param int|string ...$values Canonical domain scalars to match
     * @return Generator<int, int|string> Matching keys, each once
     * @throws InvalidArgumentException When the column is unknown
     * @throws LogicException When the entity collection class is not configured
     * @throws DatabaseException When the lookup or a pending snapshot fails
     */
    public function loadViewColumnKeys(string $column, int|string ...$values): Generator
    {
        yield from $this->loadColumnKeys($column, $values, forView: true);
    }

    /**
     * @param string $column Entity column or mapped object field
     * @param array<int|string, int|string> $values Canonical domain scalars to match
     * @param bool $forView Whether to settle held rows before matching their values
     * @return Generator<int, int|string> Matching keys, each once
     * @throws InvalidArgumentException When the column is unknown
     * @throws LogicException When the entity collection class is not configured
     * @throws DatabaseException When the lookup or a pending snapshot fails
     */
    private function loadColumnKeys(string $column, array $values, bool $forView): Generator
    {
        $this->requireBoundedRead();
        $resolvedColumn = $this->requireColumn($column);
        if ($values === []) {
            return;
        }
        $this->loadWholeIfPromised();
        if (!$this->_allowLazyLoading || $this->_allLoaded) {
            yield from $this->matchingColumnKeys($forView ? $this->availableColumnCandidates() : $this, $resolvedColumn, ...$values);
            return;
        }

        $objectClass = static::OBJECT_CLASS;
        foreach ($this->readStoredByColumn($resolvedColumn, ...$values) as $key => $entity) {
            if (!isset($this->objects[$key])) {
                $this->hydrate($key, $objectClass::fromEntity($entity));
            }
            yield $key;
        }
    }

    /**
     * Reads persisted rows for a bounded set of values without consulting or updating the mirror.
     *
     * @param string $column Entity column or mapped object field
     * @param int|string ...$values Values to match, empty to read nothing
     * @return Generator<int|string, Entity> Rows keyed by their primary key
     * @throws InvalidArgumentException When the column is unknown or the query is invalid
     * @throws LogicException When the entity collection class is not configured
     * @throws DatabaseException When the lookup query fails
     */
    protected function readStoredByColumn(string $column, int|string ...$values): Generator
    {
        if ($values === []) {
            return;
        }
        $resolvedColumn = $this->requireColumn($column);
        $entityClass = static::entityClass();
        yield from count($values) === 1
            ? $entityClass::get([$resolvedColumn => $values[0]])
            : $entityClass::get(
                filters: $this->columnInCondition($resolvedColumn, count($values)),
                filtersParam: array_values($values),
            );
    }

    /**
     * @param string $column Entity column name or object field alias
     * @return string Validated Entity column name
     * @throws InvalidArgumentException When this collection has no such column
     */
    private function requireColumn(string $column): string
    {
        return $this->columnForField($column) ?? throw new InvalidArgumentException(
            "database collection '" . $this->getCollectionKey() . "' has no column '{$column}'"
        );
    }

    /**
     * Walks a local or complete set after loadColumnKeys() has chosen in-memory matching.
     *
     * @return Generator<int|string, T> Available candidates by key
     * @throws DatabaseException When a pending snapshot cannot be read
     */
    private function availableColumnCandidates(): Generator
    {
        foreach (array_keys($this->objects) as $key) {
            $object = $this->heldObject($key);
            if ($object?->isAvailableForRead()) {
                yield $key => $object;
            }
        }
    }

    /**
     * Called only after the collection has settled its completeness, or for a manual set.
     * Canonical integer strings retain their value; invalid or overflowing numbers never become zero.
     *
     * @param iterable<int|string, T> $objects Candidate rows
     * @param string $column Validated Entity column name
     * @param int|string ...$values Canonical domain scalars to match
     * @return Generator<int, int|string> Matching held keys, each once
     * @throws InvalidArgumentException When an object's Entity has no such column
     */
    private function matchingColumnKeys(iterable $objects, string $column, int|string ...$values): Generator
    {
        $type = (static::entityClass())::_types[$column] ?? null;
        $typedValues = [];
        foreach ($values as $value) {
            $typedValue = match ($type) {
                PhpType::INTEGER->value => (string)(int)$value === (string)$value ? (int)$value : null,
                PhpType::BOOLEAN->value => in_array($value, [0, 1, '0', '1'], true) ? (bool)$value : null,
                PhpType::FLOAT->value, PhpType::DECIMAL->value, PhpType::DOUBLE->value =>
                    is_numeric($value) && is_finite((float)$value) ? (float)$value : null,
                PhpType::STRING->value, PhpType::TEXT->value, PhpType::BINARY->value,
                PhpType::JSON->value, PhpType::DATETIME->value, PhpType::DATE->value, PhpType::TIME->value => (string)$value,
                default => $value,
            };
            if ($typedValue !== null) {
                $typedValues[] = $typedValue;
            }
        }

        foreach ($objects as $key => $object) {
            if (in_array($object->valueForColumn($column), $typedValues, true)) {
                yield $key;
            }
        }
    }

    /**
     * @param string $column Validated Entity column name
     * @param int $valueCount Number of bound values
     * @return string SQL IN condition with positional placeholders
     */
    private function columnInCondition(string $column, int $valueCount): string
    {
        return '`' . str_replace('`', '``', $column) . '` IN ('
            . implode(', ', array_fill(0, $valueCount, '?')) . ')';
    }

    /**
     * Tells whether a column is the one this collection keys its rows by.
     *
     * The question a join asks before it decides how to read: a child row found by its own
     * primary key is already reachable by key, and only a column that is somebody else's needs
     * the table asked. A composite primary key is no single join column, so it answers false.
     *
     * @param string $column Entity column name, or the object field name standing for it
     * @return bool True when the column is this entity's whole primary key
     */
    public function isKeyColumn(string $column): bool
    {
        $resolvedColumn = $this->columnForField($column);
        if ($resolvedColumn === null) {
            return false;
        }
        $objectClass = static::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;

        return $resolvedColumn === $entityClass::_primary;
    }

    /**
     * Tells whether a column is one the table can be searched by without reading all of it.
     *
     * The question a declaration is held against: reading a set by a column the table has no
     * index for turns a silently short answer into a silently full scan, which is the same
     * defect wearing a different cost. Only the LEFTMOST column of an index counts - that is the
     * only position a lookup by one column can use. Indexes whose type cannot answer an equality
     * lookup by value (such as FULLTEXT or RTREE) do not count.
     *
     * @param string $column Entity column name, or the object field name standing for it
     * @return bool True when an index of this entity begins with the column
     * @throws InvalidArgumentException When an index declaration names a direction or a type it cannot name
     */
    public function isIndexLeadColumn(string $column): bool
    {
        $resolvedColumn = $this->columnForField($column);
        if ($resolvedColumn === null) {
            return false;
        }
        $objectClass = static::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;

        /** @var array<string, array<string, mixed>> $indexes */
        $indexes = defined("{$entityClass}::" . Entity::META_INDEXES)
            ? constant("{$entityClass}::" . Entity::META_INDEXES)
            : [];
        foreach ($indexes as $index) {
            if (!SqlIndexType::answersEqualityLookup(Entity::indexType($index))) {
                continue;
            }
            $components = Entity::indexComponents($index);
            if ($components !== [] && $components[0]['column'] === $resolvedColumn) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves a declared field name to the entity column it names.
     *
     * The two vocabularies are genuinely different: a browser source declares `userId`, the
     * object layer's own name for the field, while the table has `user_id`. The correspondence
     * is the one {@see ColumnFilter} already builds SQL by, and the entity's own column list is
     * what decides — a name that resolves to nothing is refused rather than quoted into a query.
     *
     * Two readers share this correspondence: reading a join out of the table ({@see self::loadByColumn()}),
     * and the browser fan-out matching a declared field against the columns of a database change.
     *
     * A collection with no object class behind it names no column at all, which is the honest
     * answer for a base collection nobody configured rather than a reason to fail on its emptiness.
     *
     * @param string $field Entity column name or the object field name standing for it
     * @return ?string Entity column name, or null when the entity has no such column
     */
    public function columnForField(string $field): ?string
    {
        $objectClass = static::OBJECT_CLASS;
        if ($objectClass === '') {
            return null;
        }
        $entityClass = $objectClass::ENTITY_CLASS;
        if (in_array($field, $entityClass::_columns, true)) {
            return $field;
        }

        $column = strtolower((string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $field));

        return in_array($column, $entityClass::_columns, true) ? $column : null;
    }

    /**
     * Builds the WHERE condition the window's search term stands for.
     *
     * One description of the search, read by the window and by the question about a single row
     * alike: a second copy of these LIKE clauses would drift from this one without anything
     * failing, and the drift would surface as a counter that disagrees with the rows on screen.
     *
     * The columns are the ones the query carries, which is the table's own declaration and not
     * this layer's guess: a table knows what a reader is looking for, while everything the object
     * layer could work out for itself is "every column of the entity" - the timestamps, the flags
     * and the foreign keys included. A term arriving with nothing declared to search by is refused
     * here as well as at the table boundary, because the alternative is a set silently wider than
     * the one the reader asked for.
     *
     * The pattern is built per field, because the declaration says how each field is matched: a
     * star is a mask in a field declared as one and a character everywhere else.
     *
     * Subclasses may extend this condition with their typed window filters; queryPage and
     * containsRow both read it so membership and the displayed set keep one predicate.
     *
     * @param TableQueryDTO $query Window query carrying the search term and the fields it reads
     * @return array{0: string, 1: list<SqlParam>} Raw WHERE clause, empty when nothing is searched, and its params
     * @throws TableSearchNotSupportedException When a term arrives with no searchable fields declared
     * @throws TableSearchFieldUnknownException When a declared field names no column of this entity
     * @throws ValidationException When a collection-specific window filter is malformed
     */
    protected function searchCondition(TableQueryDTO $query): array
    {
        $search = TableSearchTerm::normalize($query->search);
        if ($search === null) {
            return ['', []];
        }

        $objectClass = static::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;
        if ($query->searchableFields === []) {
            throw new TableSearchNotSupportedException($entityClass);
        }

        $likeParts = [];
        $filtersParam = [];
        foreach ($query->searchableFields as $field => $declared) {
            $searchField = TableSearchField::of($declared);
            if (!in_array($searchField->column, $entityClass::_columns, true)) {
                throw new TableSearchFieldUnknownException($entityClass, $field, $searchField->column);
            }
            $likeParts[] = "`{$searchField->column}` " . TableSearchTerm::LIKE_COMPARISON;
            $filtersParam[] = SqlParam::string(TableSearchTerm::likePattern($search, $searchField->match));
        }

        return ['(' . implode(' OR ', $likeParts) . ')', $filtersParam];
    }

    /**
     * Answers whether the row under a key belongs to the set the window query describes.
     *
     * The set is described the same way the window describes it, plus the key of the one row
     * being asked about, so the answer costs an indexed lookup rather than the pass over the
     * whole set a re-count would cost. A composite primary key is addressed by its first
     * column, which is the key {@see getById()} addresses a row by as well.
     *
     * @param TableQueryDTO $query Window query whose search describes the set
     * @param string|int $rowKey Primary key value of the row to place against it
     * @return bool Whether the row is in the set
     * @throws DatabaseException If the database query fails
     * @throws TableSearchNotSupportedException When a term arrives with no searchable fields declared
     * @throws TableSearchFieldUnknownException When a declared field names no column of this entity
     * @throws ValidationException When a collection-specific window filter is malformed
     */
    public function containsRow(TableQueryDTO $query, string|int $rowKey): bool
    {
        $objectClass = static::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;

        [$filters, $filtersParam] = $this->searchCondition($query);

        $primaryColumn = is_array($entityClass::_primary) ? $entityClass::_primary[0] : $entityClass::_primary;
        $keyCondition = "`{$primaryColumn}` = ?";
        $filters = $filters === '' ? $keyCondition : "({$filters}) AND {$keyCondition}";
        $filtersParam[] = SqlParam::auto($rowKey);

        return $entityClass::count(filters: $filters, filtersParam: $filtersParam) > 0;
    }

    /**
     * Query a page of objects from DB with search, sort and keyset pagination.
     * Cached collections merge loaded objects into common storage; cacheless reads return fresh snapshots.
     *
     * The order's fields are held against the entity's own columns here as well as at the table
     * boundary: this is where a name becomes an SQL identifier, so it answers for itself
     * rather than trusting whoever built the query. A field that is no column of this entity
     * leaves the page in the table's default order, and takes the rest of its order with it.
     *
     * The order runs by its components in the sequence they were asked for, and is settled by
     * the entity's primary key in the direction of the last of them: without the key a column
     * with repeats leaves two neighbouring pages free to show one row twice and another not at
     * all, and a key running the other way to the column before it would need an index nobody
     * would think to build. With no order at all the key alone orders the page ascending, so
     * the default is unambiguous too.
     *
     * The window is taken from an anchor, so a page costs the same at any depth and a row
     * deleted above the window no longer shifts it. Paging back inverts the order and turns
     * the rows over afterwards; without the inversion LIMIT would hand back the start of the
     * set instead of the rows next to the anchor.
     *
     * A jump to a numbered page is the one thing an anchor cannot express — page seven has no
     * anchor until somebody has shown it — so it still skips rows, counted from whichever edge
     * of the set is nearer. The worst skip is then half the set, and the last page costs what
     * the first one does.
     *
     * A windowed query counts only up to {@see TableConstants::COUNT_CEILING} and says so, because
     * the exact size of a large set costs a full pass over it on every window served and buys the
     * reader nothing: past the ceiling the table shows "500+" and offers no page numbers. A query
     * with no limit reads the whole set anyway, so there its count is exact and free.
     *
     * Where the window sits is answered beside it, as the rows of the set standing before its
     * first row. A window addressed by anchor is the only one that has to be counted for it, and
     * only under an exact count: a numbered page starts where the pages before it end, the first
     * window of the set starts at nothing, and past the ceiling there are no page numbers for a
     * place to be read into.
     *
     * The places framing the window are answered beside it too, and never become objects: the
     * query takes the rows standing right outside the window, and they are cut off before the
     * window, its anchors and its place are built, so those stay what they are without them.
     *
     * @param TableQueryDTO $query Query parameters
     * @return array<string, mixed> Keys: objects (array<int|string, Object_>), totalCount (int),
     *     totalExact (bool), firstAnchor (?TableAnchorDTO), lastAnchor (?TableAnchorDTO),
     *     rowsBefore (?int), frame (?TableWindowFrameDTO)
     * @throws DatabaseException If database query fails
     * @throws InvalidArgumentException When an order direction is neither SqlSortDirection::ASC nor ::DESC
     * @throws TableSearchNotSupportedException When a term arrives with no searchable fields declared
     * @throws TableSearchFieldUnknownException When a declared field names no column of this entity
     * @throws ValidationException When a collection-specific window filter is malformed
     */
    public function queryPage(TableQueryDTO $query): array
    {
        if ($query->limit <= 0) {
            $this->requireBoundedRead();
        }
        $objectClass = static::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;

        [$filters, $filtersParam] = $this->searchCondition($query);

        $orderBy = [];
        $order = TableSortWhitelist::resolve(
            $query->sort,
            array_combine($entityClass::_columns, $entityClass::_columns),
            $entityClass,
        );
        $tieBreakerDirection = SqlSortDirection::ASC;
        if ($order !== null) {
            foreach ($order->components as $component) {
                $orderBy[$component->column ?? $component->field] = $component->direction === TableConstants::ORDER_DESC
                    ? SqlSortDirection::DESC
                    : SqlSortDirection::ASC;
            }
            $tieBreakerDirection = $order->last()->direction === TableConstants::ORDER_DESC
                ? SqlSortDirection::DESC
                : SqlSortDirection::ASC;
        }
        $primaryColumns = is_array($entityClass::_primary) ? $entityClass::_primary : [$entityClass::_primary];
        foreach ($primaryColumns as $primaryColumn) {
            // A key column the client already sorts by keeps the direction the client chose.
            if (!isset($orderBy[$primaryColumn])) {
                $orderBy[$primaryColumn] = $tieBreakerDirection;
            }
        }

        if ($query->limit === TableConstants::NO_LIMIT) {
            $totalCount = $entityClass::count(
                filters: $filters,
                filtersParam: $filtersParam,
            );
            $totalExact = true;
        } else {
            $counted = $entityClass::countUpTo(
                TableConstants::COUNT_CEILING,
                filters: $filters,
                filtersParam: $filtersParam,
            );
            $totalExact = $counted <= TableConstants::COUNT_CEILING;
            $totalCount = $totalExact ? $counted : TableConstants::COUNT_CEILING;
        }

        $plan = TableWindowPlan::forQuery($query, $orderBy, $totalCount, $totalExact);
        if ($plan === null) {
            // The only refused window is a numbered page lying past the end of an exactly counted
            // set, and its place is where that page would have started.
            return [
                TableConstants::RESULT_KEY_OBJECTS => [],
                TableConstants::RESULT_KEY_TOTAL_COUNT => $totalCount,
                TableConstants::RESULT_KEY_TOTAL_EXACT => $totalExact,
                TableConstants::RESULT_KEY_FIRST_ANCHOR => null,
                TableConstants::RESULT_KEY_LAST_ANCHOR => null,
                TableConstants::RESULT_KEY_ROWS_BEFORE => $totalExact
                    ? $this->rowsBeforeWindow($query, $orderBy, null, $totalCount, $filters, $filtersParam)
                    : null,
                TableConstants::RESULT_KEY_FRAME => null,
            ];
        }

        $windowFilters = $filters;
        $windowFiltersParam = $filtersParam;
        if ($plan->keyset !== null) {
            [$windowFilters, $windowFiltersParam] = self::narrowedByKeyset($filters, $filtersParam, $plan->keyset, $entityClass::_table);
        }

        $anchorColumns = array_keys($orderBy);
        $entityCollection = $entityClass::get(
            filters: $windowFilters,
            filtersParam: $windowFiltersParam,
            orderBy: $plan->orderBy,
            limit: $plan->limit,
            offset: $plan->offset,
        );

        $entities = [];
        foreach ($entityCollection as $key => $entity) {
            $entities[$key] = $entity;
        }
        [$entities, $frame] = $plan->cut(
            $entities,
            static fn(Entity $entity): TableAnchorDTO => TableAnchorDTO::fromRow($entity->toArray(), $anchorColumns),
        );

        $pageObjects = [];
        foreach ($entities as $key => $entity) {
            if (!$this->cachesRows()) {
                $pageObjects[$key] = $objectClass::fromEntity($entity);
            } elseif (isset($this->objects[$key])) {
                $pageObjects[$key] = $this->objects[$key];
            } else {
                $object = $objectClass::fromEntity($entity);
                $this->rememberKey($key, held: null);
                $this->objects[$key] = $object;
                $pageObjects[$key] = $object;
            }
        }

        $firstKey = array_key_first($entities);
        $lastKey = array_key_last($entities);
        $firstAnchor = $firstKey === null
            ? null
            : TableAnchorDTO::fromRow($entities[$firstKey]->toArray(), $anchorColumns);

        return [
            TableConstants::RESULT_KEY_OBJECTS => $pageObjects,
            TableConstants::RESULT_KEY_TOTAL_COUNT => $totalCount,
            TableConstants::RESULT_KEY_TOTAL_EXACT => $totalExact,
            TableConstants::RESULT_KEY_FIRST_ANCHOR => $firstAnchor,
            TableConstants::RESULT_KEY_LAST_ANCHOR => $lastKey === null
                ? null
                : TableAnchorDTO::fromRow($entities[$lastKey]->toArray(), $anchorColumns),
            TableConstants::RESULT_KEY_ROWS_BEFORE => $totalExact
                ? $this->rowsBeforeWindow($query, $orderBy, $firstAnchor, $totalCount, $filters, $filtersParam)
                : null,
            TableConstants::RESULT_KEY_FRAME => $frame,
        ];
    }

    /**
     * Counts the rows of the set standing before a window, which is where that window sits in it.
     *
     * Addresses with a known place are answered by {@see TableWindowPlan::knownRowsBefore()}.
     * Only a nonempty window taken from an anchor needs this collection's SQL count.
     *
     * The count runs to {@see TableConstants::COUNT_CEILING} like the count of the set does, and
     * the caller asks only under an exact total, so the ceiling is never what comes back: a window
     * of a set no larger than the ceiling has fewer rows than that standing before it.
     *
     * @param TableQueryDTO $query Window query, which carries the address the window was asked by
     * @param array<string, string> $orderBy Key column => SqlSortDirection the whole set is ordered by
     * @param ?TableAnchorDTO $firstAnchor Place the first row of the window sits at, or null when it is empty
     * @param int $totalCount Rows the set holds, which is the place of a window addressed past its end
     * @param string $filters WHERE clause describing the set, empty when nothing narrows it
     * @param list<SqlParam> $filtersParam Bound parameters of that clause
     * @return int Rows of the set standing before the window
     * @throws DatabaseException If the count query fails
     */
    private function rowsBeforeWindow(
        TableQueryDTO $query,
        array $orderBy,
        ?TableAnchorDTO $firstAnchor,
        int $totalCount,
        string $filters,
        array $filtersParam,
    ): int {
        $known = TableWindowPlan::knownRowsBefore($query, $firstAnchor, $totalCount);
        if ($known !== null) {
            return $known;
        }

        $objectClass = static::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;
        [$beforeFilters, $beforeFiltersParam] = self::narrowedByKeyset(
            $filters,
            $filtersParam,
            new KeysetAnchorFilter($orderBy, $firstAnchor, TableAnchorDirection::Before),
            $entityClass::_table,
        );

        return $entityClass::countUpTo(
            TableConstants::COUNT_CEILING,
            filters: $beforeFilters,
            filtersParam: $beforeFiltersParam,
        );
    }

    /**
     * Narrows the filter of a set by the condition placing a window against its order.
     *
     * The window query and the count of what stands before that window ask one question of one
     * set, a side of the anchor each, so the keyset reaches the filter through one place: written
     * twice, the two spellings would answer the same descriptor differently the day either moved.
     *
     * @param string $filters WHERE clause describing the set, empty when nothing narrows it
     * @param list<SqlParam> $filtersParam Bound parameters of that clause
     * @param KeysetAnchorFilter $keyset Condition placing the window against the set's order
     * @param string $table Table whose columns the condition is written over
     * @return array{string, list<SqlParam>} The narrowed clause and its parameters
     */
    private static function narrowedByKeyset(
        string $filters,
        array $filtersParam,
        KeysetAnchorFilter $keyset,
        string $table,
    ): array {
        $condition = $keyset->toSql($table);
        foreach ($keyset->getParams() as $value) {
            $filtersParam[] = is_bool($value) ? SqlParam::bool($value) : SqlParam::auto($value);
        }

        return [$filters === '' ? $condition : "({$filters}) AND {$condition}", $filtersParam];
    }

    /**
     * Prevents direct instantiation. Use initEmpty() or initDB() instead.
     */
    protected function __construct()
    {
    }

    /**
     * Prevents cloning of collection instances.
     */
    protected function __clone(): void
    {
    }

    /**
     * Debug info for var_dump/print_r.
     *
     * @return array<string, mixed> Collection data as array
     * @throws UnboundedCollectionReadException When a mounted cacheless collection is serialized as a set
     * @throws DatabaseException When an object cannot refresh its stored snapshot
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /**
     * List the keys currently stored, in insertion order.
     *
     * A walk settles a partially loaded batch collection before taking its key snapshot.
     * An incomplete KEY collection refuses the set walk. Pending reads of individual held
     * rows stay pending.
     *
     * @return list<int|string> Object keys
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When loading the full object collection from the database fails
     * @throws CollectionNotFullyLoadedException When the collection is walked as a set it does not hold
     */
    public function keys(): array
    {
        $this->settleSetForWalk();

        return array_keys($this->objects);
    }

    /**
     * Brings a collection to a state in which a walk answers for the whole set, or refuses.
     *
     * The answer is one per strategy rather than one bit, and reading {@see self::isAllLoaded()}
     * alone gets it wrong: the batch strategy becomes complete BY being walked, and it is what
     * {@see self::initDB()} gives out by default, so a naive gate refuses most of the
     * repository. So the batch strategy is loaded here rather than refused, and what is refused
     * is the narrow case the other two name - a lazy collection that loads nothing on a walk
     * being walked anyway.
     *
     * A collection that promised the whole table reads it here first, so the walk is its first
     * read like any other. Every caller past this point therefore holds either a collection that
     * is not lazy or one that is fully loaded, which is what lets a walk read memory without
     * asking again.
     *
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When loading the full object collection from the database fails
     * @throws CollectionNotFullyLoadedException When the collection declares no completeness
     */
    private function settleSetForWalk(): void
    {
        $this->requireBoundedRead();
        $this->loadWholeIfPromised();

        if (!$this->_allowLazyLoading || $this->_allLoaded) {
            return;
        }
        if ($this->_lazyStrategy === self::LAZY_STRATEGY_BATCH) {
            $this->preloadAll();

            return;
        }
        if ($this->_lazyStrategy !== self::LAZY_STRATEGY_KEY &&
            $this->_lazyStrategy !== self::LAZY_STRATEGY_FULL_ON_ACCESS) {
            return;
        }

        throw new CollectionNotFullyLoadedException(
            "database collection '" . $this->getCollectionKey() . "' is walked as a set but declared no completeness"
        );
    }

    /**
     * Walk the objects over a snapshot of the keys taken when the walk starts.
     *
     * Each walk gets its own generator, so a nested foreach over the same collection does not
     * disturb the outer one. A key removed after the snapshot was taken is skipped rather than
     * answered as null, and an object added during the walk is not seen.
     *
     * @return Generator<int|string, T> Object key => Object_
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When loading the full object collection from the database fails
     * @throws CollectionNotFullyLoadedException When the collection is walked as a set it does not hold
     */
    public function getIterator(): Generator
    {
        foreach ($this->keys() as $key) {
            $object = $this->objects[$key] ?? null;
            if ($object === null) {
                continue;
            }
            yield $key => $object;
        }
    }

    /**
     * Set object at offset and announce the new membership of the mirror.
     *
     * Announced from here rather than from the roads that lead here, so that every road is
     * covered: what a dependent view has to hear is that this key now holds a different object.
     * Reading the collection out of the database goes through {@see self::hydrate()} instead,
     * which is what keeps a load from announcing rows as new. Under an open transaction what the
     * key held is remembered first, for a rollback to put back. A cacheless mount announces the
     * same fact without retaining the row; an appended row uses its own id as the announcement key.
     *
     * @param mixed $offset Array key (int or string), or null to append under the next one
     * @param T $value Object instance to set
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws DatabaseException When the backing database cannot be resolved
     */
    public function offsetSet($offset, $value): void
    {
        if (!($value instanceof Object_)) {
            return;
        }
        $objectClass = static::OBJECT_CLASS;
        if ($objectClass !== '' && !($value instanceof $objectClass)) {
            return;
        }
        if (!$this->cachesRows()) {
            $offset ??= $value->getIdString();
        } elseif ($offset === null) {
            $this->objects[] = $value;
            $offset = array_key_last($this->objects);
            // The key is known only once the row is in, and it held nothing before.
            $this->rememberKey($offset, held: null);
        } else {
            $this->rememberKey($offset, held: $this->objects[$offset] ?? null);
            $this->objects[$offset] = $value;
        }
        $collectionKey = $this->getCollectionKey();
        if ($collectionKey === '') {
            return;
        }
        $change = SourceChange::dbCreated(
            $collectionKey,
            (string)$offset,
            $value->toArray(),
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
        );
        $index = $this->getDatabase()?->connectionIndex;
        Database::catalogCapture($collectionKey, $index)?->mark($value, $change, creating: true);
        SourceChangeBus::publish($change, connectionIndex: $index);
    }

    /**
     * Put a row read out of storage into the store, announcing nothing.
     *
     * The silence is deliberate, and it is the whole reason this seam exists next to the door:
     * a load changes what this process HOLDS, not what the table CONTAINS. Sent through
     * {@see self::offsetSet()}, every row read back would be announced as a new membership of
     * the mirror, and dependent views would be told that rows they already show just appeared.
     *
     * A row read inside a transaction may carry what that transaction never commits, so under an
     * open one the key is remembered first and a rollback forgets the row again.
     *
     * @param int|string $key Array key the row is stored under
     * @param T $object Object read out of storage
     * @throws DatabaseException When the backing database cannot be resolved
     */
    protected function hydrate(int|string $key, Object_ $object): void
    {
        if (!$this->cachesRows()) {
            return;
        }
        $this->rememberKey($key, held: $this->objects[$key] ?? null);
        $this->objects[$key] = $object;
    }

    /**
     * The removal counterpart of hydrate(). The caller repairs mirrors separately.
     *
     * @param int|string $key Key confirmed absent in storage
     * @throws DatabaseException When the backing database cannot be resolved
     */
    protected function dropHydrated(int|string $key): void
    {
        if (isset($this->objects[$key])) {
            $this->rememberKey($key, $this->objects[$key]);
            unset($this->objects[$key]);
        }
    }

    /**
     * Check if offset exists.
     *
     * @param mixed $offset Array key to check, or null for a missing optional relation key
     * @return bool True if offset exists
     */
    public function offsetExists($offset): bool
    {
        if ($offset === null) {
            return false;
        }
        return isset($this->objects[$offset]);
    }

    /**
     * @internal Inspect a retained pair without loading the collection or resolving a pending read.
     * @param int|string $key Key in this store
     * @return ?T Object currently held at the key
     */
    public function heldObject(int|string $key): ?Object_
    {
        return $this->objects[$key] ?? null;
    }

    /**
     * Unset object at offset and announce the lost membership of the mirror.
     *
     * The object is read out before the key is dropped, so the announcement carries what the key
     * held. A cached key holding nothing is not announced. A cacheless mount announces the removal
     * with no previous row. Neither branch fetches a row through {@see self::offsetGet()}.
     *
     * @param mixed $offset Array key to unset, or null for no-op
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws DatabaseException When the backing database cannot be resolved
     */
    public function offsetUnset($offset): void
    {
        if ($offset === null) {
            return;
        }
        $previous = $this->objects[$offset] ?? null;
        if ($previous !== null) {
            $this->rememberKey($offset, held: $previous);
        }
        unset($this->objects[$offset]);
        $collectionKey = $this->getCollectionKey();
        if (($previous === null && $this->cachesRows()) || $collectionKey === '') {
            return;
        }
        SourceChangeBus::publish(SourceChange::dbDeleted(
            $collectionKey,
            (string)$offset,
            $previous?->toArray() ?? [],
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
        ), connectionIndex: $this->getDatabase()?->connectionIndex);
    }

    /**
     * Get object at offset.
     *
     * A miss in memory on a collection that promised the whole table is its first read: the
     * table comes in and memory is asked once more. The lazy strategies get their turn after
     * that, as before.
     *
     * @param mixed $offset Array key, or null for a missing optional relation key
     * @return ?T Object instance or null if not found
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When lazy-loading an object from the database fails
     */
    public function offsetGet($offset): ?Object_
    {
        if ($offset === null) {
            return null;
        }
        if (!$this->cachesRows()) {
            return $this->lazyLoadObject($offset);
        }
        if (!isset($this->objects[$offset])) {
            $this->loadWholeIfPromised();
        }
        $held = $this->objects[$offset] ?? null;
        if ($held !== null) {
            return $held->isAvailableForRead() ? $held : null;
        }

        // Lazy load if enabled and strategy allows
        if ($this->_allowLazyLoading && !$this->_allLoaded) {
            if ($this->_lazyStrategy === self::LAZY_STRATEGY_KEY ||
                $this->_lazyStrategy === self::LAZY_STRATEGY_BATCH) {
                $object = $this->lazyLoadObject($offset);
                if ($object !== null) {
                    $this->rememberKey($offset, held: null);
                    $this->objects[$offset] = $object;
                }
                return $object;
            } elseif ($this->_lazyStrategy === self::LAZY_STRATEGY_FULL_ON_ACCESS) {
                $this->lazyLoadAll();
                $this->_allLoaded = true;
                return $this->objects[$offset] ?? null;
            }
        }

        return null;
    }

    /**
     * Get count of objects.
     *
     * A collection that promised the whole table reads it first and counts memory; a lazy one
     * asks the database for the count without loading anything.
     *
     * @return int Number of objects in collection
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When SQL execution fails
     */
    public function count(): int
    {
        if (!$this->cachesRows()) {
            return $this->lazyLoadCount();
        }
        $this->loadWholeIfPromised();

        if ($this->_allowLazyLoading && !$this->_allLoaded) {
            if ($this->_lazyStrategy === self::LAZY_STRATEGY_KEY) {
                return $this->lazyLoadCount();
            }
            if ($this->_lazyStrategy === self::LAZY_STRATEGY_BATCH) {
                return $this->lazyLoadCount();
            }
        }

        return count($this->objects);
    }

    /**
     * Uses the same canonical scalar matching as loadByColumn() for a full or manual set.
     * A partial lazy set uses SQL COUNT without hydrating rows; a promised whole table loads once.
     *
     * @param string $column Entity column to match, or the object field name standing for it
     * @param int|string ...$values Values to match; no values means zero without loading
     * @return int Number of matching rows, ignoring duplicate values
     * @throws InvalidArgumentException When the column names no field of this entity
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When the lookup query fails
     */
    public function countByColumn(string $column, int|string ...$values): int
    {
        $resolvedColumn = $this->requireColumn($column);
        if ($values === []) {
            return 0;
        }
        $this->loadWholeIfPromised();
        if (!$this->_allowLazyLoading || $this->_allLoaded) {
            return iterator_count($this->matchingColumnKeys($this, $resolvedColumn, ...$values));
        }

        $entityClass = static::entityClass();
        return count($values) === 1
            ? $entityClass::count([$resolvedColumn => $values[0]])
            : $entityClass::count(
                filters: $this->columnInCondition($resolvedColumn, count($values)),
                filtersParam: array_values($values),
            );
    }

    /**
     * Magic getter for object properties.
     *
     * @param string $property Property name (allowLazyLoading)
     * @return bool Property value
     * @throws InvalidArgumentException If property does not exist
     */
    public function __get(string $property): bool
    {
        return match ($property) {
            self::allowLazyLoading => $this->_allowLazyLoading,
            default => throw new InvalidArgumentException("Property [{$property}] does not exist on " . static::class),
        };
    }

    /**
     * Get lazy loading strategy
     *
     * @return int Lazy loading strategy constant
     */
    public function getLazyStrategy(): int
    {
        return $this->_lazyStrategy;
    }

    /**
     * Check if all objects are loaded
     *
     * @return bool True if all objects are loaded
     */
    public function isAllLoaded(): bool
    {
        return $this->_allLoaded;
    }

    /**
     * Counts the times this instance dropped or replaced its held objects as a whole.
     *
     * A reader that keeps rows between reads compares two readings. A moved count means the rows
     * it kept may be detached: later changes reach other instances, and rows created meanwhile
     * may be missing. An equal count means the held set was not reset in between, so a kept
     * instance is still the collection's unless that one row changed: a load by key, a hydrate,
     * a create, an edit and a delete of a single row do not move the count. The number lives in
     * this process and is compared with nothing outside it.
     *
     * @return int Resets of the holding since this instance was built
     */
    public function holdingEpoch(): int
    {
        return $this->holdingEpoch;
    }

    /**
     * Get table name derived from Entity class
     *
     * @return string Table name
     */
    public function getTableName(): string
    {
        $objectClass = static::OBJECT_CLASS;
        $entityClass = $objectClass::ENTITY_CLASS;
        return $entityClass::_table;
    }

    /**
     * Resolves metadata without opening a connection. Manual sets have no backing database.
     *
     * @return ?DatabaseBinding Entity binding for a DB-backed collection, null for a manual set
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     */
    public function getDatabase(): ?DatabaseBinding
    {
        return $this->databaseBacked ? static::entityClass()::getDatabase() : null;
    }

    /**
     * Manual selections retain their own bounded snapshots regardless of the mount policy.
     *
     * @return bool Whether reads and hydration may retain rows in this instance
     */
    public function cachesRows(): bool
    {
        return !$this->databaseBacked || static::CACHE_ROWS;
    }

    /**
     * Get collection key for TruthSourceRegistry
     *
     * @return string Collection key
     */
    public function getCollectionKey(): string
    {
        return static::COLLECTION_KEY;
    }

    /**
     * Deletes all rows from the table and clears the collection.
     *
     * @throws DatabaseException If delete fails
     * @throws InvalidArgumentException When the cleared DB-sync signal cannot be named
     * @throws WriteNotAllowedException When the truth source or the primary trigger catalog does not admit the deletion
     */
    public function deleteAll(): void
    {
        DbWriteGuard::guardCollectionWrite(static::COLLECTION_KEY, TruthSourceOperation::Remove);

        $database = $this->getDatabase();
        $index = $database?->connectionIndex ?? Database::getCurrentIndex();
        if ($database !== null) {
            Database::assertCanWrite($index);
        }
        if ($database !== null || in_array($index, Database::getConfiguredIndices(), true)) {
            CustomTriggerWriteColumnSource::admitWrite(
                $database ?? new DatabaseBinding(Database::getConnectionConfig($index)->database, $index, $index),
            );
        }
        Database::sql(
            'DELETE FROM ' . ($database?->getSqlTableName($this->getTableName()) ?? '`' . $this->getTableName() . '`') . ' WHERE true;',
            index: $index,
        );
        $this->clearInMemory();

        $collectionKey = static::COLLECTION_KEY;
        if ($collectionKey !== '') {
            Hilos::$sr?->queueDbSyncClearedSignal(
                new DbSyncClearedSignalData(
                    $collectionKey,
                    ExecutionContext::currentAcceptKey(),
                    ExecutionContext::currentRequestId(),
                ),
                connectionIndex: $this->getDatabase()?->connectionIndex,
            );
        }
    }

    /**
     * Drops every row from the in-memory collection without touching the database.
     *
     * Local half of deleteAll(): the DELETE ran in this process, so the rows are known
     * to be gone and dropping them needs no re-read. An incoming DB_SYNC_CLEARED from
     * another process goes through reHydrate() instead — there the mirror has to be
     * reconciled with the table rather than assumed empty.
     *
     * Under an open transaction the whole map is remembered first: a rollback brings the rows
     * back, since the DELETE that dropped them is rolled back too.
     *
     * @throws DatabaseException When the backing database cannot be resolved
     */
    public function clearInMemory(): void
    {
        $this->rememberWhole();
        $this->objects = [];
        $this->countHoldingReset();
    }

    /**
     * Resets the collection to its fresh post-initDB() state when this process can no
     * longer trust its mirror: the DB was replaced under a live daemon (external
     * db-reset or restore), or another process reported a truncate.
     *
     * Unlike clearInMemory(), which drops rows this process just deleted itself, this
     * re-reads a table that was already loaded whole, so the daemon stops holding rows
     * it only assumes. A collection still cold waits for its first read.
     *
     * A collection already loaded whole reloads now, whether it was loaded by the first-read
     * promise of LAZY_STRATEGY_NONE or by {@see preloadAll()} (HIL-670). The latter's fullness
     * is a declaration: something is drawing a list from it. A reset that forgot it would leave
     * that list missing rows. A LAZY_STRATEGY_NONE collection nobody read stays cold, as it was
     * when mounted (HIL-104); otherwise a restore would read tables the project never created.
     * Every other lazy collection drops its rows and fetches them on next access.
     *
     * @throws LogicException When the entity collection class is not configured for a full reload
     * @throws DatabaseException If reloading the full collection from the fresh DB fails
     * @throws HilosException When the concrete collection refuses to be loaded directly
     */
    public function reHydrate(): void
    {
        $this->rememberWhole();
        // Read before the line below drops it: what has to survive the reset is the CLAIM this
        // collection was making about itself, and that claim is gone one statement later.
        $wasAllLoaded = $this->_allLoaded;

        $this->objects = [];
        // A lazy or cold collection stops here, so the reset is counted here and not only by the reload.
        $this->countHoldingReset();
        // Dropped before the reload, not after: a failed read then leaves the collection
        // empty AND not loaded, so the next access reads the DB again. Left true, a failed
        // read would pin an empty mirror over a non-empty table for the process lifetime.
        $this->_allLoaded = false;

        if ($wasAllLoaded) {
            $this->loadAllFromDB();
        }
    }

    /**
     * Drops loaded rows for tests without reading the table or publishing a source change.
     * A previously full collection keeps its promise to read whole on the next access,
     * including across repeated resets before that access. Existing row references stay detached.
     *
     * @throws OrmForgetRefusedException When the environment is not admitted or any transaction is open
     */
    public function forgetLoadedDataForTest(): void
    {
        $this->requireTestForgetAdmitted();

        $this->_loadsWholeOnFirstRead = $this->_loadsWholeOnFirstRead || $this->_allLoaded;
        $this->objects = [];
        $this->countHoldingReset();
        $this->_allLoaded = false;
        $this->_allowLazyLoading = $this->_lazyStrategy !== self::LAZY_STRATEGY_NONE;
    }

    /**
     * Ends this process's holding of the set for tests: drops loaded rows and restores the mount
     * state, without reading the table or publishing a source change. A collection loaded whole
     * loses the promise {@see self::forgetLoadedDataForTest()} would keep; only the one initDB()
     * made under LAZY_STRATEGY_NONE stays. Truth-source claims are untouched, and existing row
     * references stay detached.
     *
     * @throws OrmForgetRefusedException When the environment is not admitted or any transaction is open
     */
    public function forgetHoldingForTest(): void
    {
        $this->requireTestForgetAdmitted();

        $this->objects = [];
        $this->countHoldingReset();
        $this->restoreMountState();
    }

    /**
     * @return ?T First available Object among the held keys
     * @throws LogicException When the entity collection class is not configured
     * @throws DatabaseException When loading the promised set or refreshing its edge fails
     */
    public function first(): ?Object_
    {
        $this->requireBoundedRead();
        $this->loadWholeIfPromised();

        return $this->findAvailableEdge(array_keys($this->objects), reverse: false)[1] ?? null;
    }

    /**
     * @return ?T Last available Object among the held keys
     * @throws LogicException When the entity collection class is not configured
     * @throws DatabaseException When loading the promised set or refreshing its edge fails
     */
    public function last(): ?Object_
    {
        $this->requireBoundedRead();
        $this->loadWholeIfPromised();

        return $this->findAvailableEdge(array_keys($this->objects), reverse: true)[1] ?? null;
    }

    /**
     * A promised whole table loads first. A View edge of a nonempty store uses the set-walk admission.
     *
     * @internal Select the key and Object together so a pending read can remove a candidate safely.
     * @param bool $reverse Start from the last held key
     * @return array{int|string, T}|null Nearest available pair at the chosen edge
     * @throws LogicException When the entity collection class is not configured
     * @throws DatabaseException When loading the promised set or refreshing its edge fails
     * @throws CollectionNotFullyLoadedException When the edge is walked as a set the collection does not hold
     */
    public function viewEdge(bool $reverse): ?array
    {
        $this->requireBoundedRead();
        $this->loadWholeIfPromised();

        return $this->objects === [] ? null : $this->findAvailableEdge($this->keys(), $reverse);
    }

    /**
     * @param list<int|string> $keys Snapshot of candidate keys
     * @param bool $reverse Start from the last held key
     * @return array{int|string, T}|null Nearest available pair at the chosen edge
     * @throws DatabaseException When a pending snapshot cannot be read
     */
    private function findAvailableEdge(array $keys, bool $reverse): ?array
    {
        foreach ($reverse ? array_reverse($keys) : $keys as $key) {
            $object = $this->heldObject($key);
            if ($object?->isAvailableForRead()) {
                return [$key, $object];
            }
        }

        return null;
    }

    /**
     * Get object by key.
     *
     * @param int|string|null $key Object key (id or string), or null for a missing optional relation key
     * @return ?T Object or null if not found
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When lazy-loading an object from the database fails
     */
    public function get(int|string|null $key): ?Object_
    {
        return $this->offsetGet($key);
    }

    /**
     * Filter collection by filter criteria
     * Uses truth source to avoid loading from DB if keys are already in memory
     *
     * Filtering is a walk with a predicate, so it answers for the same completeness a walk does -
     * on every branch, the truth-source ones included. Those used to filter memory unguarded,
     * which made the refusal a property of how the collection happened to be registered rather
     * than of whether it holds the set.
     *
     * @param FilterInterface $filter Filter criteria
     * @return FilteredCollection Filtered collection
     * @throws LogicException When entity collection class is not configured
     * @throws DatabaseException When loading the full object collection from the database fails
     * @throws CollectionNotFullyLoadedException When the collection is filtered as a set it does not hold
     */
    public function filter(FilterInterface $filter): FilteredCollection
    {
        $this->settleSetForWalk();
        $collectionKey = $this->getCollectionKey();
        $truthSourceKeys = TruthSourceRegistry::getTruthSourceKeys($collectionKey);

        $filteredObjects = [];

        $keys = $truthSourceKeys !== null && !$truthSourceKeys->coversEveryKey()
            ? $truthSourceKeys->listedKeys()
            : array_keys($this->objects);
        foreach ($keys as $key) {
            $object = $this->heldObject($key);
            if ($object?->isAvailableForRead() && $filter->matches($object)) {
                $filteredObjects[$key] = $object;
            }
        }

        return new FilteredCollection($this, $filteredObjects);
    }

    /**
     * Convert collection to array
     *
     * @return array<int|string, array<string, mixed>> Array of object arrays (key preserved)
     * @throws UnboundedCollectionReadException When a mounted cacheless collection is serialized as a set
     * @throws DatabaseException When an object cannot refresh its stored snapshot
     */
    public function toArray(): array
    {
        $this->requireBoundedRead();
        $rows = [];
        foreach ($this->objects as $key => $object) {
            if ($object->isAvailableForRead()) {
                $rows[$key] = $object->toArray();
            }
        }
        return $rows;
    }

    /**
     * @throws UnboundedCollectionReadException When the mounted store cannot answer for a whole set
     */
    private function requireBoundedRead(): void
    {
        if (!$this->cachesRows()) {
            throw new UnboundedCollectionReadException($this->getCollectionKey());
        }
    }

    /**
     * Sets the completeness flags to what a mount under the current strategy starts with.
     *
     * Only a collection attached by initDB() under LAZY_STRATEGY_NONE promises the whole table:
     * that strategy is also the default of a collection built by initEmpty() and of a
     * FilteredCollection, and neither has a table to read.
     */
    private function restoreMountState(): void
    {
        $this->_allLoaded = false;
        $this->_allowLazyLoading = $this->_lazyStrategy !== self::LAZY_STRATEGY_NONE;
        $this->_loadsWholeOnFirstRead = $this->databaseBacked && $this->_lazyStrategy === self::LAZY_STRATEGY_NONE;
    }

    /** Records one drop or replacement of the whole held map, read by {@see self::holdingEpoch()}. */
    private function countHoldingReset(): void
    {
        $this->holdingEpoch++;
    }

    /**
     * The two guards every test-only forget entrance passes before it changes anything.
     *
     * @throws OrmForgetRefusedException When the environment is not admitted or any transaction is open
     */
    private function requireTestForgetAdmitted(): void
    {
        if (!NonProductionGate::admitted()) {
            throw OrmForgetRefusedException::forEnvironment();
        }
        if (Database::hasOpenTransactions()) {
            throw OrmForgetRefusedException::forOpenTransaction();
        }
    }

    /**
     * Remembers what one key holds, for a rollback to put it back: the object, or nothing.
     *
     * Outside a transaction nothing is remembered ({@see Database::onRollback()}). The step puts
     * the very instance back - so View wrappers and callers holding it keep their object - or
     * drops the key, and tells the mirrors when the instance under the key changed by it.
     *
     * @param int|string $key Key about to change
     * @param ?T $held Object the key holds before the change, null when it holds none
     * @throws DatabaseException When the backing database cannot be resolved
     */
    private function rememberKey(int|string $key, ?Object_ $held): void
    {
        Database::onRollback(function () use ($key, $held): void {
            $replaced = $this->objects[$key] ?? null;
            if ($held === null) {
                unset($this->objects[$key]);
            } else {
                $this->objects[$key] = $held;
            }
            $this->announceRestored($key, $held, $replaced);
        }, index: $this->getDatabase()?->connectionIndex);
    }

    /**
     * Remembers the whole map and its completeness flags, for a rollback to put them back.
     *
     * Taken where the collection is cleared or read anew as a whole: a snapshot by key would be
     * longer there than the map itself, and the map is copied lazily - its first change after
     * this pays for one copy. The step tells the mirrors about every key whose instance it changed.
     *
     * @throws DatabaseException When the backing database cannot be resolved
     */
    private function rememberWhole(): void
    {
        $map = $this->objects;
        $allLoaded = $this->_allLoaded;
        $allowLazyLoading = $this->_allowLazyLoading;
        Database::onRollback(function () use ($map, $allLoaded, $allowLazyLoading): void {
            $replaced = $this->objects;
            $this->objects = $map;
            $this->_allLoaded = $allLoaded;
            $this->_allowLazyLoading = $allowLazyLoading;
            $this->countHoldingReset();
            if ($this->getCollectionKey() === '') {
                return;
            }
            foreach (array_keys($map + $replaced) as $key) {
                $this->announceRestored($key, $map[$key] ?? null, $replaced[$key] ?? null);
            }
        }, index: $this->getDatabase()?->connectionIndex);
    }

    /**
     * Tells the mirrors a rollback changed what one key holds: the object put back, or the one taken away.
     *
     * The mirrors alone, the way they heard the write itself: a reaction and the other processes
     * never heard what the rollback takes back.
     *
     * @param int|string $key Key the rollback changed
     * @param ?T $restored Object the key holds again, null when the rollback dropped the key
     * @param ?T $replaced Object the key held until the rollback, null when it held none
     * @throws SourceChangeSubscriberException Whatever a mirror raises
     */
    private function announceRestored(int|string $key, ?Object_ $restored, ?Object_ $replaced): void
    {
        $collectionKey = $this->getCollectionKey();
        if ($collectionKey === '' || $restored === $replaced) {
            return;
        }

        if ($restored !== null) {
            SourceChangeBus::publishToMirrors(SourceChange::dbCreated(
                $collectionKey,
                (string)$key,
                $restored->rollbackMirrorRow(),
                ExecutionContext::currentAcceptKey(),
                ExecutionContext::currentRequestId(),
            ));
        } elseif ($replaced !== null) {
            SourceChangeBus::publishToMirrors(SourceChange::dbDeleted(
                $collectionKey,
                (string)$key,
                $replaced->rollbackMirrorRow(),
                ExecutionContext::currentAcceptKey(),
                ExecutionContext::currentRequestId(),
            ));
        }
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Database\View\Collection;

use ArrayAccess;
use Countable;
use Generator;
use Hilos\Core\Table\DTO\TableAnchorDTO;
use Hilos\Core\Table\DTO\TableQueryDTO;
use Hilos\Core\Table\DTO\TableWindowFrameDTO;
use Hilos\Core\Table\Exception\TableSearchFieldUnknownException;
use Hilos\Core\Table\Exception\TableSearchNotSupportedException;
use Hilos\Core\Table\Definition\TableDefinition;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Actions\Collection\DbActions;
use Hilos\Database\Actions\Item\DbActions as ItemDbActions;
use Hilos\Database\Actions\Exception\ObjectCollectionNullException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\CollectionNotFullyLoadedException;
use Hilos\Database\Exception\UnboundedCollectionReadException;
use Hilos\Database\Exception\View\Collection\ActionsClassException;
use Hilos\Database\Exception\View\Collection\CloneException;
use Hilos\Database\Exception\View\Collection\DirectSetException;
use Hilos\Database\Exception\View\Collection\DirectUnsetException;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Exception\View\Collection\PropertyNotFoundException;
use Hilos\Database\Exception\View\Collection\UnserializeException;
use Hilos\Database\Exception\View\CollectionNotManualException;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Item\DbItem;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\ValidationException;
use Hilos\HilosException;
use IteratorAggregate;

/**
 * Base Db collection: lazy loading and relation management between Db items.
 *
 * Supports two modes:
 * 1. Automatic mode (default): Wraps ObjectCollection from storage, lazy loading handled by ObjectCollection
 * 2. Manual mode: Empty collection that can be populated manually with DbItem instances
 *
 * DbCollection contains array of DbItem instances.
 * Each DbItem references a specific Object stored in ObjectCollection.
 *
 * @template T of DbItem
 * @template TObjectCollection of Objects
 * @implements ArrayAccess<int|string, T>
 * @implements IteratorAggregate<int|string, T>
 * @property-read TObjectCollection $objectCollection Object collection shortcut (throws if manual)
 */
abstract class DbCollection implements ArrayAccess, Countable, IteratorAggregate
{
    public const string actions = 'actions';
    public const string objectCollection = 'objectCollection';
    public const string itemActionsClass = 'itemActionsClass';

    /** @var class-string<T> */
    public const string DB_ITEM_CLASS = '';

    /** @var class-string<TObjectCollection> */
    public const string OBJECT_COLLECTION_CLASS = '';

    /** @var bool whether collection is manual (empty, populated via add) vs auto (wraps ObjectCollection) */
    protected bool $isManual = false;

    /**
     * Cached DbItem instances for iteration
     * Key is the primary key ID, value is DbItem instance
     *
     * @var array<string|int, T>
     */
    private array $items = [];

    /**
     * Object collection reference (set via setObjectCollection)
     * Used in automatic mode to access Object collection
     *
     * @var ?Objects
     */
    private ?Objects $_objectCollection = null;

    /**
     * Actions class name (set via setActionsClass)
     * Used to create Actions instance on demand
     *
     * @var ?class-string<DbActions>
     */
    private ?string $_actionsClass = null;

    /** @var ?class-string<ItemDbActions> item actions class for each DbItem (set via setItemActionsClass) */
    private ?string $_itemActionsClass = null;

    /**
     * Cached Actions instance (created lazily)
     *
     * @var ?DbActions<T, TObjectCollection>
     */
    private ?DbActions $_actions = null;

    /**
     * Creates empty collection. Should be called by child classes via init() or initEmpty().
     */
    protected function __construct()
    {
    }

    /**
     * Initialize collection in automatic mode (wraps ObjectCollection).
     *
     * Default implementation - child classes can override if needed.
     *
     * @return static New collection instance in automatic mode
     */
    public static function init(): static
    {
        $instance = new static();
        $instance->isManual = false;
        return $instance;
    }

    /**
     * Initialize empty collection in manual mode (populated manually via add()).
     *
     * Default implementation - child classes can override if needed.
     *
     * @return static New empty collection in manual mode
     */
    public static function initEmpty(): static
    {
        $instance = new static();
        $instance->isManual = true;
        return $instance;
    }

    /**
     * Create a manual collection containing only the given item.
     * Use when a single DbItem must be represented as a DbCollection (e.g. for DTO full payload).
     *
     * @param DbItem $item Single item to wrap
     * @return static New manual collection with one item
     * @throws ObjectGetIdStringNotImplementedException If DbItem's Object does not implement
     *     getIdString() (thrown by add() while keying the item by ID)
     * @throws CollectionNotManualException When add() rejects the item on a non-manual collection
     */
    public static function fromSingleItem(DbItem $item): static
    {
        $collection = static::initEmpty();
        $collection->add($item);
        return $collection;
    }

    /**
     * Public clone - prevent cloning.
     *
     * DbCollection instances should not be cloned.
     *
     * @throws CloneException Always, cloning not allowed
     */
    public function __clone(): void
    {
        throw new CloneException('Db collection cannot be cloned');
    }

    /**
     * Public wakeup - prevent unserialization.
     *
     * DbCollection instances cannot be safely unserialized.
     *
     * @throws UnserializeException Always, unserialization not allowed
     */
    public function __wakeup(): void
    {
        throw new UnserializeException('Db collection cannot be unserialized');
    }

    /**
     * Set backing Object collection
     * Called when collection is registered
     *
     * @param Objects $objectCollection Object collection instance
     */
    public function setObjectCollection(Objects $objectCollection): void
    {
        $this->_objectCollection = $objectCollection;
    }

    /**
     * Set Actions class name.
     * Called when collection is registered.
     *
     * @param ?class-string<DbActions> $actionsClass Actions class name or null to use default
     */
    public function setActionsClass(?string $actionsClass): void
    {
        $this->_actionsClass = $actionsClass;
    }

    /**
     * Set Item Actions class name.
     * Called when collection is registered.
     *
     * @param ?class-string<ItemDbActions> $itemActionsClass Item actions class name or null
     */
    public function setItemActionsClass(?string $itemActionsClass): void
    {
        $this->_itemActionsClass = $itemActionsClass;
    }

    /**
     * @return ?class-string<DbActions> Actions class registered for the collection, or null when none was
     */
    public function getActionsClass(): ?string
    {
        return $this->_actionsClass;
    }

    /**
     * @return ?class-string<ItemDbActions> Item actions class registered for the items, or null when none was
     */
    public function getItemActionsClass(): ?string
    {
        return $this->_itemActionsClass;
    }

    /**
     * Get Actions instance
     * Creates Actions instance lazily on first access
     *
     * @return DbActions<T, TObjectCollection>
     * @throws ActionsClassException If Actions class is not set and default class cannot be used
     */
    protected function getActions(): DbActions
    {
        if ($this->_actions === null) {
            $class = $this->_actionsClass ?? DbActions::class;
            if (!is_subclass_of($class, DbActions::class)) {
                throw new ActionsClassException("Actions class [{$class}] must extend DbActions");
            }
            $this->_actions = new $class($this);
            $this->_actions->setCreateDbItemCallback(function (Object_ $object): DbItem {
                return $this->createDbItem($object);
            });
            $this->_actions->setClearCacheCallback(function (): void {
                $this->clearCache();
            });
        }
        return $this->_actions;
    }

    /**
     * Get ObjectCollection
     * Returns the Object collection reference set via setObjectCollection()
     * Returns null for manual collections.
     * Public method to allow Actions and child classes to access ObjectCollection.
     * Modifications to the returned object will affect the stored collection.
     *
     * @return ?Objects ObjectCollection instance, or null for manual collections
     */
    public function getObjectCollection(): ?Objects
    {
        /** @var ?Objects $objectCollection */
        $objectCollection = $this->_objectCollection;
        return $objectCollection;
    }

    /**
     * Passes on how often the object collection behind this one reset its holding, so a reader
     * that keeps rows never reaches into the object layer; see {@see Objects::holdingEpoch()}.
     *
     * @return int The object collection's count, 0 for a manual collection, which has none
     */
    public function holdingEpoch(): int
    {
        return $this->getObjectCollection()?->holdingEpoch() ?? 0;
    }

    /**
     * Create DbItem instance from Object.
     * Uses DB_ITEM_CLASS and OBJECT_COLLECTION_CLASS constants defined by child classes.
     *
     * @param Object_ $object Object instance
     * @return T DbItem instance for the given Object
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     */
    protected function createDbItem(Object_ $object): DbItem
    {
        $itemClass = static::DB_ITEM_CLASS;
        $objectCollectionClass = static::OBJECT_COLLECTION_CLASS;
        if ($itemClass === '' || $objectCollectionClass === '') {
            throw new LogicException(static::class . ' must define DB_ITEM_CLASS and OBJECT_COLLECTION_CLASS constants');
        }
        $objectClass = $objectCollectionClass::OBJECT_CLASS;
        if (!($object instanceof $objectClass)) {
            throw new InvalidArgumentException("Object must be instance of {$objectClass}");
        }
        $item = new $itemClass($object);
        $item->setCollection($this);
        $item->setActionsClass($this->_itemActionsClass);
        return $item;
    }

    /**
     * Add DbItem to manual collection
     * Only works for manual collections (created via initEmpty())
     *
     * @param DbItem $item DbItem instance to add
     * @throws CollectionNotManualException If collection is not manual, or item has no ID
     * @throws ObjectGetIdStringNotImplementedException If DbItem's Object does not implement
     *     getIdString() (required for manual collections to use ID as key)
     */
    public function add(DbItem $item): void
    {
        if (!$this->isManual) {
            throw new CollectionNotManualException("Can only add items to manual collections (created via initEmpty())");
        }
        $this->items[$item->getIdString()] = $item;
    }

    /**
     * Merge available items in traversal order, keeping the first available item for each key.
     *
     * @param DbCollection $other Collection whose available items to append
     * @return static New manual collection
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When an Object type does not match the collection
     * @throws DatabaseException When a collection load or pending refresh fails
     * @throws ObjectGetIdStringNotImplementedException If an item's Object does not implement
     *     getIdString() (thrown by add() while keying items by ID)
     * @throws CollectionNotManualException When add() rejects an item on a non-manual collection
     */
    public function mergeWith(DbCollection $other): static
    {
        $result = static::initEmpty();
        foreach ($this as $item) {
            $result->add($item);
        }
        foreach ($other as $key => $item) {
            if (!$result->offsetExists($key)) {
                $result->add($item);
            }
        }
        return $result;
    }

    /**
     * @internal Inspect the wrapper cache without resolving the key or refreshing the Object.
     * @param int|string $key Key of the retained object
     * @param Object_ $object Object whose wrapper is sought
     * @return ?T Cached wrapper for that exact object
     */
    public function cachedItemForObject(int|string $key, Object_ $object): ?DbItem
    {
        $item = $this->items[$key] ?? null;

        return $item?->getObject() === $object ? $item : null;
    }

    /**
     * @internal Restore a retained wrapper after mirror repair, using the current held pair.
     * @param int|string $key Key captured before transaction undo
     * @param T $item Wrapper originally issued by this collection
     * @throws ObjectGetIdStringNotImplementedException When the item's Object has no mapped key
     */
    public function restoreCachedItem(int|string $key, DbItem $item): void
    {
        if ($item->getCollection() === $this && $this->_objectCollection?->heldObject($key) === $item->getObject()
            && $item->getIdString() === (string)$key) {
            $this->items[$key] = $item;
        }
    }

    /**
     * Whether held items are checked for read availability and stale wrappers are replaced on read.
     *
     * @return bool True when held items require availability checks and current-object wrapper matching
     */
    protected function validatesHeldItemsOnRead(): bool
    {
        return false;
    }

    /**
     * Get DbItem instance for object at key.
     * Automatic reads may load the Object by key; collections validating held items on read also
     * check availability and match cached wrappers against the current Object.
     *
     * @param int|string|null $key Primary key ID, or null for a missing optional relation key
     * @return ?T DbItem instance for object at key, or null if not found (e.g. deleted)
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     * @throws DatabaseException When lazy-loading an object from the database fails
     */
    protected function getItemForKey(int|string|null $key): ?DbItem
    {
        if ($key === null) {
            return null;
        }
        if ($this->isManual) {
            $item = $this->items[$key] ?? null;
            if ($item === null || !$this->validatesHeldItemsOnRead()) {
                return $item;
            }
            return $item->getObject()->isAvailableForRead() ? $item : null;
        }
        $objectCollection = $this->getObjectCollection();
        if ($objectCollection === null) {
            return null;
        }
        if ($objectCollection->cachesRows() && isset($this->items[$key])) {
            if (!$this->validatesHeldItemsOnRead()) {
                return $this->items[$key];
            }
            $object = $objectCollection->heldObject($key) ?? $this->items[$key]->getObject();
            if (!$object->isAvailableForRead()) {
                unset($this->items[$key]);
                return null;
            }
        } else {
            $object = $objectCollection->offsetGet($key);
            if ($object === null) {
                return null;
            }
        }
        return $this->getOrCreateItemForLoadedObject($key, $object);
    }

    /**
     * Get or create DbItem for an already-loaded Object row.
     *
     * @param int|string $key Primary key ID
     * @param Object_ $object Loaded object row
     * @return T DbItem instance for the object
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     */
    protected function getOrCreateItemForLoadedObject(int|string $key, Object_ $object): DbItem
    {
        if (!$this->isManual && $this->getObjectCollection()?->cachesRows() === false) {
            return $this->createDbItem($object);
        }
        if (!$this->validatesHeldItemsOnRead()) {
            if (isset($this->items[$key])) {
                return $this->items[$key];
            }
        } else {
            $cached = $this->cachedItemForObject($key, $object);
            if ($cached !== null) {
                return $cached;
            }
        }

        $item = $this->createDbItem($object);
        $this->items[$key] = $item;

        return $item;
    }

    /**
     * Convert to array.
     *
     * Serializes already-loaded rows without lazy-loading missing keys individually.
     * Collections validating held items on read serialize the collection walk, where a held
     * Object may refresh a pending snapshot and is omitted if absent.
     *
     * @param bool $withId Include ID fields
     * @param bool $idAsIndex Use ID as array index
     * @param bool $withBridges Include bridge/junction table data
     * @param bool $withCalculation Include calculated fields
     * @param bool $toFrontend When true, exclude fields that must not be sent to frontend (e.g. sessionToken)
     * @return array<int|string, array<string, mixed>> Items keyed by ID or sequential
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     * @throws DatabaseException When a stored item snapshot or a related row cannot be loaded
     */
    public function toArray(
        bool $withId = true,
        bool $idAsIndex = true,
        bool $withBridges = false,
        bool $withCalculation = false,
        bool $toFrontend = false,
    ): array {
        $result = [];
        if (!$this->validatesHeldItemsOnRead()) {
            if ($this->isManual) {
                foreach ($this->items as $key => $item) {
                    $data = $item->toArray($withId, $idAsIndex, $withBridges, $withCalculation, $toFrontend);
                    if ($idAsIndex) {
                        $result[$key] = $data;
                    } else {
                        $result[] = $data;
                    }
                }
            } else {
                $objectCollection = $this->getObjectCollection();
                if ($objectCollection !== null) {
                    foreach ($objectCollection as $key => $object) {
                        $item = $this->getOrCreateItemForLoadedObject($key, $object);
                        $data = $item->toArray($withId, $idAsIndex, $withBridges, $withCalculation, $toFrontend);
                        if ($idAsIndex) {
                            $result[$key] = $data;
                        } else {
                            $result[] = $data;
                        }
                    }
                }
            }
            return $result;
        }
        foreach ($this as $key => $item) {
            $data = $item->toArray($withId, $idAsIndex, $withBridges, $withCalculation, $toFrontend);
            if ($idAsIndex) {
                $result[$key] = $data;
            } else {
                $result[] = $data;
            }
        }
        return $result;
    }

    /**
     * Filter collection by callback
     * Returns a new manual collection with filtered items
     * Note: For lazy-loaded collections, this may trigger full load
     *
     * @param callable $callback Filter predicate (receives DbItem, key; returns bool)
     * @return static New filtered manual collection of available items
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     * @throws DatabaseException When lazy-loading objects from the database fails
     * @throws ObjectGetIdStringNotImplementedException If a filtered item's Object does not implement
     *     getIdString() (thrown by add() while keying items by ID)
     * @throws CollectionNotManualException When add() rejects an item on a non-manual collection
     */
    public function filter(callable $callback): static
    {
        $filtered = static::initEmpty();
        if (!$this->validatesHeldItemsOnRead()) {
            if ($this->isManual) {
                foreach ($this->items as $key => $item) {
                    if ($callback($item, $key)) {
                        $filtered->add($item);
                    }
                }
            } else {
                $objectCollection = $this->getObjectCollection();
                if ($objectCollection !== null) {
                    if ($objectCollection->allowLazyLoading
                        && $objectCollection->getLazyStrategy() === Objects::LAZY_STRATEGY_BATCH
                        && !$objectCollection->isAllLoaded()) {
                        $objectCollection->preloadAll();
                    }
                    foreach ($objectCollection as $key => $object) {
                        $item = $this->getItemForKey($key);
                        if ($item !== null && $callback($item, $key)) {
                            $filtered->add($item);
                        }
                    }
                }
            }
            return $filtered;
        }
        $objectCollection = $this->getObjectCollection();
        if ($objectCollection !== null && $objectCollection->allowLazyLoading
            && $objectCollection->getLazyStrategy() === Objects::LAZY_STRATEGY_BATCH && !$objectCollection->isAllLoaded()) {
            $objectCollection->preloadAll();
        }
        foreach ($this as $key => $item) {
            if ($callback($item, $key)) {
                $filtered->add($item);
            }
        }
        return $filtered;
    }

    /**
     * Tells whether a column is the one this collection keys its items by.
     *
     * A manual collection keys by whatever was added to it and answers false, which is the
     * honest answer for a set that is nobody's table.
     *
     * @param string $column Entity column name, or the object field name standing for it
     * @return bool True when the column is the primary key of the backing entity
     */
    public function isKeyColumn(string $column): bool
    {
        return $this->getObjectCollection()?->isKeyColumn($column) ?? false;
    }

    /**
     * Resolves a declared field name to the entity column it names.
     *
     * @param string $field Entity column name, or the object field name standing for it
     * @return ?string Entity column name, or null when the entity has no such column
     */
    public function columnForField(string $field): ?string
    {
        return $this->getObjectCollection()?->columnForField($field);
    }

    /**
     * Returns the items whose column holds one value, as a collection of the same class.
     *
     * A full Object collection reads its held rows; a partial lazy collection queries SQL.
     * A promised whole table loads on its first nonempty read. No match is an empty typed
     * collection, and a null value returns that empty selection without loading.
     *
     * @param string $column Entity column to match, or the object field name standing for it
     * @param int|string|null $value Value to match, or null for an empty result
     * @return static Items holding that value
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When the column names no field of this entity, or an object type does not match
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException If a matched item's Object does not implement
     *     getIdString() (thrown by add() while keying items by ID)
     * @throws CollectionNotManualException When add() rejects an item on a non-manual collection
     */
    public function whereColumnIs(string $column, int|string|null $value): static
    {
        if ($this->getObjectCollection()?->cachesRows() === false) {
            throw new UnboundedCollectionReadException($this->getObjectCollection()->getCollectionKey());
        }
        if ($value === null) {
            return static::initEmpty();
        }

        return $this->whereColumnIn($column, $value);
    }

    /**
     * Returns the items whose column holds one of several values, as a collection of the same class.
     *
     * Full Object collections match held rows; partial lazy collections use one SQL IN query.
     * Matching uses canonical domain scalars, without emulating arbitrary SQL collation in memory.
     * The selection retains the current View items; no values returns it empty without loading.
     *
     * @param string $column Entity column to match, or the object field name standing for it
     * @param int|string ...$values Values to match; no values means an empty result and no query
     * @return static Items holding one of those values
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When the column names no field of this entity, or an object type does not match
     * @throws DatabaseException When the lookup query fails
     * @throws ObjectGetIdStringNotImplementedException If a matched item's Object does not implement
     *     getIdString() (thrown by add() while keying items by ID)
     * @throws CollectionNotManualException When add() rejects an item on a non-manual collection
     */
    public function whereColumnIn(string $column, int|string ...$values): static
    {
        $matched = static::initEmpty();
        $objectCollection = $this->getObjectCollection();
        if ($objectCollection?->cachesRows() === false) {
            throw new UnboundedCollectionReadException($objectCollection->getCollectionKey());
        }
        if ($objectCollection === null || $values === []) {
            return $matched;
        }

        $keys = $this->validatesHeldItemsOnRead()
            ? $objectCollection->loadViewColumnKeys($column, ...$values)
            : $objectCollection->loadByColumn($column, ...$values);
        foreach ($keys as $key) {
            $item = $this->getItemForKey($key);
            if ($item !== null) {
                $matched->add($item);
            }
        }

        return $matched;
    }

    /**
     * Query a page of items from DB via the Object layer.
     * Objects follow the store's cache policy; DbItems pass through View-layer
     * transformations (toFrontend filtering, calculated fields, etc.).
     *
     * @param TableQueryDTO $query Query parameters
     *
     * @return array<string, mixed> Keys: rows (list of item arrays), totalCount (int),
     *     totalExact (bool), firstAnchor (?TableAnchorDTO), lastAnchor (?TableAnchorDTO),
     *     rowsBefore (?int), frame (?TableWindowFrameDTO)
     * @throws DatabaseException On query or connection error
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     * @throws TableSearchNotSupportedException When a term arrives with no searchable fields declared
     * @throws TableSearchFieldUnknownException When a declared field names no column of the entity
     * @throws ValidationException When a collection-specific window filter is malformed
     */
    public function queryPage(TableQueryDTO $query): array
    {
        $result = $this->queryPageItems($query);

        $rows = [];
        foreach ($result[TableConstants::RESULT_KEY_ROWS] as $item) {
            $rows[] = $item->toArray(toFrontend: true);
        }

        return [
            TableConstants::RESULT_KEY_ROWS => $rows,
            TableConstants::RESULT_KEY_TOTAL_COUNT => $result[TableConstants::RESULT_KEY_TOTAL_COUNT],
            TableConstants::RESULT_KEY_TOTAL_EXACT => $result[TableConstants::RESULT_KEY_TOTAL_EXACT],
            TableConstants::RESULT_KEY_FIRST_ANCHOR => $result[TableConstants::RESULT_KEY_FIRST_ANCHOR],
            TableConstants::RESULT_KEY_LAST_ANCHOR => $result[TableConstants::RESULT_KEY_LAST_ANCHOR],
            TableConstants::RESULT_KEY_ROWS_BEFORE => $result[TableConstants::RESULT_KEY_ROWS_BEFORE],
            TableConstants::RESULT_KEY_FRAME => $result[TableConstants::RESULT_KEY_FRAME],
        ];
    }

    /**
     * Answers whether the row under a key belongs to the set a window query describes.
     *
     * This is the count's question, not the window's: a live total under an active search moves
     * by one row at a time, and asking about that one row costs an indexed lookup where counting
     * the set again costs a pass over all of it.
     *
     * A manual collection has no queryable set behind it and therefore holds no row this
     * question is about. Tables ask through {@see TableDefinition::containsRowInDbCollection()},
     * which is where that case turns into "cannot say" and leaves the count where it was.
     *
     * @param TableQueryDTO $query Window query whose search describes the set
     * @param string|int $rowKey Row key to place against the set
     * @return bool Whether the row is in the set
     * @throws DatabaseException On query or connection error
     * @throws TableSearchNotSupportedException When a term arrives with no searchable fields declared
     * @throws TableSearchFieldUnknownException When a declared field names no column of the entity
     * @throws ValidationException When a collection-specific window filter is malformed
     */
    public function containsRow(TableQueryDTO $query, string|int $rowKey): bool
    {
        $objectCollection = $this->getObjectCollection();

        return $objectCollection !== null && $objectCollection->containsRow($query, $rowKey);
    }

    /**
     * Query a page of typed DbItems from DB via the Object layer.
     *
     * Use this when a caller owns a browser/table row shape that must not be
     * sourced from the generic frontend serialization of the DbItem.
     *
     * @param TableQueryDTO $query Query parameters
     *
     * @return array{rows: list<T>, totalCount: int, totalExact: bool, firstAnchor: ?TableAnchorDTO,
     *     lastAnchor: ?TableAnchorDTO, rowsBefore: ?int, frame: ?TableWindowFrameDTO} Window rows, how many
     *     the set holds and whether that number is the whole of it, the two places the window sits between,
     *     how many rows of the set stand before it, and the places standing right outside it (null for a
     *     manual collection, which has no set to be framed in)
     * @throws DatabaseException On query or connection error
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     * @throws TableSearchNotSupportedException When a term arrives with no searchable fields declared
     * @throws TableSearchFieldUnknownException When a declared field names no column of the entity
     * @throws ValidationException When a collection-specific window filter is malformed
     */
    public function queryPageItems(TableQueryDTO $query): array
    {
        $objectCollection = $this->getObjectCollection();
        if ($objectCollection === null) {
            return [
                TableConstants::RESULT_KEY_ROWS => [],
                TableConstants::RESULT_KEY_TOTAL_COUNT => 0,
                TableConstants::RESULT_KEY_TOTAL_EXACT => true,
                TableConstants::RESULT_KEY_FIRST_ANCHOR => null,
                TableConstants::RESULT_KEY_LAST_ANCHOR => null,
                TableConstants::RESULT_KEY_ROWS_BEFORE => 0,
                TableConstants::RESULT_KEY_FRAME => null,
            ];
        }

        $result = $objectCollection->queryPage($query);

        $rows = [];
        foreach ($result[TableConstants::RESULT_KEY_OBJECTS] as $key => $object) {
            $rows[] = $this->getOrCreateItemForLoadedObject($key, $object);
        }

        return [
            TableConstants::RESULT_KEY_ROWS => $rows,
            TableConstants::RESULT_KEY_TOTAL_COUNT => $result[TableConstants::RESULT_KEY_TOTAL_COUNT],
            TableConstants::RESULT_KEY_TOTAL_EXACT => $result[TableConstants::RESULT_KEY_TOTAL_EXACT],
            TableConstants::RESULT_KEY_FIRST_ANCHOR => $result[TableConstants::RESULT_KEY_FIRST_ANCHOR],
            TableConstants::RESULT_KEY_LAST_ANCHOR => $result[TableConstants::RESULT_KEY_LAST_ANCHOR],
            TableConstants::RESULT_KEY_ROWS_BEFORE => $result[TableConstants::RESULT_KEY_ROWS_BEFORE],
            TableConstants::RESULT_KEY_FRAME => $result[TableConstants::RESULT_KEY_FRAME],
        ];
    }

    /**
     * Map collection
     *
     * @param callable $callback Map function (receives each available DbItem and its key)
     * @return array<int|string, mixed>
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When an Object type does not match the collection
     * @throws DatabaseException When a collection load or pending refresh fails
     */
    public function map(callable $callback): array
    {
        $result = [];
        foreach ($this as $key => $item) {
            $result[$key] = $callback($item, $key);
        }
        return $result;
    }

    /**
     * @return ?T First available DbItem, or null if none is available
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When an Object type does not match the collection
     * @throws DatabaseException When a collection load or pending refresh fails
     * @throws CollectionNotFullyLoadedException When a nonempty automatic collection cannot be walked as a set
     */
    public function first(): ?DbItem
    {
        if ($this->validatesHeldItemsOnRead()) {
            return $this->availableEdge(reverse: false);
        }
        if ($this->isManual) {
            $keys = array_keys($this->items);
            $firstKey = $keys[0] ?? null;
            return $firstKey !== null ? $this->items[$firstKey] : null;
        }
        $objectCollection = $this->getObjectCollection();
        if ($objectCollection === null) {
            return null;
        }
        $firstObject = $objectCollection->first();
        if ($firstObject === null) {
            return null;
        }
        $firstKey = $objectCollection->keys()[0] ?? null;
        return $firstKey !== null ? $this->getItemForKey($firstKey) : null;
    }

    /**
     * @return ?T Last available DbItem, or null if none is available
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When an Object type does not match the collection
     * @throws DatabaseException When a collection load or pending refresh fails
     * @throws CollectionNotFullyLoadedException When a nonempty automatic collection cannot be walked as a set
     */
    public function last(): ?DbItem
    {
        if ($this->validatesHeldItemsOnRead()) {
            return $this->availableEdge(reverse: true);
        }
        if ($this->isManual) {
            $keys = array_keys($this->items);
            $lastKey = end($keys);
            return $lastKey !== false ? $this->items[$lastKey] : null;
        }
        $objectCollection = $this->getObjectCollection();
        if ($objectCollection === null) {
            return null;
        }
        $lastObject = $objectCollection->last();
        if ($lastObject === null) {
            return null;
        }
        $keys = $objectCollection->keys();
        $lastKey = end($keys);
        return $lastKey !== false ? $this->getItemForKey($lastKey) : null;
    }

    /**
     * @param bool $reverse Start from the last held key
     * @return ?T Nearest available item at the chosen edge
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When an Object type does not match the collection
     * @throws DatabaseException When a collection load or pending refresh fails
     * @throws CollectionNotFullyLoadedException When a nonempty automatic collection cannot be walked as a set
     */
    private function availableEdge(bool $reverse): ?DbItem
    {
        if ($this->isManual) {
            foreach ($this->walkManual($reverse) as $item) {
                return $item;
            }
            return null;
        }

        $pair = $this->getObjectCollection()?->viewEdge($reverse);
        return $pair === null ? null : $this->getOrCreateItemForLoadedObject(...$pair);
    }

    /**
     * Check if element exists at offset.
     *
     * A miss in memory is answered by a read, whatever the strategy: a collection that promised
     * the whole table reads it here, a lazy one asks for the key, and a loaded, manual or empty
     * one checks its held entries. When held items are validated on read, a held entry may settle
     * a pending snapshot. The Object layer's own offsetExists() checks only cache membership for
     * callers such as DB sync.
     *
     * @param mixed $offset Primary key ID, or null for a missing optional relation key
     * @return bool True if element exists at offset
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     * @throws DatabaseException When lazy-loading an object from the database fails
     */
    public function offsetExists(mixed $offset): bool
    {
        if ($offset === null) {
            return false;
        }
        if ($this->isManual) {
            if (!$this->validatesHeldItemsOnRead()) {
                return isset($this->items[$offset]);
            }
            return ($this->items[$offset] ?? null)?->getObject()->isAvailableForRead() ?? false;
        }
        $objectCollection = $this->getObjectCollection();
        if ($objectCollection === null) {
            return false;
        }
        if (!$this->validatesHeldItemsOnRead() && isset($objectCollection[$offset])) {
            return true;
        }

        return $objectCollection->offsetGet($offset) !== null;
    }

    /**
     * Get the item by primary key; a key that holds no item, `null` included, refuses.
     *
     * `isset()` and `??` ask `offsetExists()` first and never reach the refusal; a direct `[]`
     * read is a row the caller counts on.
     *
     * @param mixed $offset Primary key ID of a row the caller requires; `null` holds no item
     * @return T Item at the key
     * @throws ItemNotFoundException When no item holds the key, `null` included
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     * @throws DatabaseException When lazy-loading an object from the database fails
     */
    public function offsetGet(mixed $offset): DbItem
    {
        return $this->getItemForKey($offset) ?? throw new ItemNotFoundException(static::class, $offset);
    }

    /**
     * Set item by key (not supported).
     *
     * @param mixed $offset Key
     * @param mixed $value Value
     * @throws DirectSetException Always
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new DirectSetException("Cannot directly set items in collection");
    }

    /**
     * Remove item at offset (ArrayAccess).
     *
     * @param mixed $offset Primary key ID to remove, or null for no-op
     * @throws DirectUnsetException Always for a real key, direct unset not allowed
     */
    public function offsetUnset(mixed $offset): void
    {
        if ($offset === null) {
            return;
        }
        throw new DirectUnsetException();
    }

    /**
     * Magic getter for actions and objectCollection.
     *
     * @param string $name Property name
     * @return DbActions<T, TObjectCollection>|Objects
     * @throws PropertyNotFoundException If property does not exist
     * @throws ActionsClassException If actions class is not set or invalid
     * @throws ObjectCollectionNullException If object collection is null (manual collection)
     * @throws HilosException Whatever the child's own case raises before it reaches here
     */
    public function __get(string $name)
    {
        return match ($name) {
            self::actions => $this->getActions(),
            self::objectCollection => $this->getObjectCollection()
                ?? throw new ObjectCollectionNullException("ObjectCollection is null (manual collection)"),
            default => throw new PropertyNotFoundException("Property [{$name}] does not exist on " . static::class),
        };
    }

    /**
     * Get number of elements in collection.
     * For automatic collections, delegates to underlying ObjectCollection.
     *
     * @return int Number of elements
     * @throws DatabaseException When counting the underlying ObjectCollection hits the database and fails
     */
    public function count(): int
    {
        if ($this->isManual) {
            return count($this->items);
        }
        $objectCollection = $this->getObjectCollection();
        return $objectCollection !== null ? $objectCollection->count() : 0;
    }

    /**
     * Walk current available items over a snapshot of keys.
     *
     * A manual walk resolves each saved key when it reaches it. An automatic walk walks the
     * store's key snapshot with its completeness requirements; when held items are validated
     * on read, a pending refresh can fail or establish absence. Removed or absent rows are
     * skipped, newly added keys are outside the snapshot, and a nested walk has its own snapshot.
     *
     * @return Generator<int|string, T> Available DbItems by key
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When an Object type does not match the collection
     * @throws DatabaseException When a collection load or pending refresh fails
     */
    public function getIterator(): Generator
    {
        if ($this->isManual) {
            yield from $this->walkManual();
            return;
        }
        $objectCollection = $this->getObjectCollection();
        if ($objectCollection === null) {
            return;
        }
        if (!$this->validatesHeldItemsOnRead()) {
            foreach ($objectCollection->keys() as $key) {
                $item = $this->getItemForKey($key);
                if ($item === null) {
                    continue;
                }
                yield $key => $item;
            }
            return;
        }
        foreach ($objectCollection as $key => $object) {
            if ($object->isAvailableForRead()) {
                yield $key => $this->getOrCreateItemForLoadedObject($key, $object);
            }
        }
    }

    /**
     * @param bool $reverse Start from the last held key
     * @return Generator<int|string, T> Available items among the snapshotted manual keys
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When an Object type does not match the collection
     * @throws DatabaseException When a pending refresh fails
     */
    private function walkManual(bool $reverse = false): Generator
    {
        $keys = array_keys($this->items);
        foreach ($reverse ? array_reverse($keys) : $keys as $key) {
            $item = $this->getItemForKey($key);
            if ($item !== null) {
                yield $key => $item;
            }
        }
    }

    /**
     * Debug info for var_dump (returns collection as array).
     *
     * @return array<int|string, array<string, mixed>> Collection data
     * @throws LogicException When collection class constants are not configured
     * @throws InvalidArgumentException When object type does not match the collection
     * @throws DatabaseException When a stored item snapshot or a related row cannot be loaded
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /**
     * Clear cached DbItem instances.
     */
    public function clearCache(): void
    {
        $this->items = [];
    }

    /**
     * Drop the cached DbItem of one key, so the next read rebuilds it from the object.
     *
     * Safe to call from inside a walk, unlike {@see clearCache()}, which would make every
     * later key rebuild its wrapper. A walk in progress is unaffected either way: it holds its
     * own snapshot of the keys and resolves each one when it gets there, so a key dropped from
     * this cache is simply rebuilt, and a key dropped from the object collection is skipped.
     *
     * A key with nothing cached under it is a silent no-op.
     *
     * @param int|string $key Primary key ID whose cached item is dropped
     */
    public function forgetCachedItem(int|string $key): void
    {
        unset($this->items[$key]);
    }
}

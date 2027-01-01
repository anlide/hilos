# ORM: DbCollection

`Hilos::$db` is the database context entry point for the current application.
Access table-backed data through its typed collections:

```php
Hilos::$db->users;
Hilos::$db->events;
Hilos::$db->settings;
```

The available names are defined in the project's `DbContext` subclass, such as
`ChatDbContext`. A caller should use these existing access paths before adding a
new collection, helper, table method, or page-level query.

## Layer Model

`DbContext` owns the app-level DB context. It registers object collections in
`_objectCollections`, then maps each one to a view collection with
`setRepresent()`.

The Entity also determines which logical database the collection's rows belong
to; mounting a collection does not create a second public context for that
database.

```php
final class ChatDbContext extends HilosDbContext
{
    public const string events = 'events';

    public function configure(): void
    {
        parent::configure();

        $this->mountObjectCollection(ObjectEvents::class, Objects::LAZY_STRATEGY_KEY);
        $this->setRepresent(self::events, Events::class, EventsActions::class);
    }
}
```

The mount method uses `ObjectEvents::COLLECTION_KEY` as the actual key and refuses
an empty or occupied key. `setRepresent()` remains a separate call under that
same key. Framework collections are registered under their framework keys by
`HilosDbContext::configure()`; projects extend their whole chain through
`frameworkExtensions()`.

`DbContext::getMountedEntities()` returns the mounted key to Entity class map in
registration order. It reads class constants without a database query or a
reader-interest check and refuses any collection whose Object, Entity, or table
cannot be resolved.

`Hilos::$db->events` calls the context magic getter and returns the registered
`DbCollection` wrapper.

The layers are:

| Layer | Role | Example |
|---|---|---|
| Entity item | Raw DB row fields and table mapping only | `Database/Entity/Item/User.php` |
| Object item | Enriched state, calculated values, sync/delete behavior | `Database/Object/Item/User.php` |
| Object collection | Loading, lazy strategy, DB-backed lookup/query helpers | `Database/Object/Collection/Users.php` |
| View item (`DbItem`) | Read-only caller-facing item wrapper | `Database/View/Item/User.php` |
| View collection (`DbCollection`) | Caller-facing collection API and lookup helpers | `Database/View/Collection/Users.php` |
| Actions | Write operations for collection or item | `Database/Actions/...` |

Do not skip these layers with page/table-specific SQL when the behavior belongs
to a collection, item, or action.

## Collections In A Named Database

`Hilos::$db` remains the public door. The database follows the
[Entity's declaration](entity.md#the-database-an-entity-lives-in), not a connection
chosen by a page, table, or agent. Key lookup, lazy loading, `queryPage()` /
`loadByColumn()`, counts, bulk writes, and source changes follow that Entity's
binding. `Objects::getDatabase()` returns its binding for a DB-backed collection
and `null` for a manual collection such as `initEmpty()`; a `FilteredCollection`
delegates to its source. `getTableName()` remains the bare table name. Do not
add a repository, service, or context per database.

The binding's `schemaIndex` identifies the physical schema; its
`connectionIndex` routes ORM SQL and row memory. This applies to primary Entities
too, regardless of the ambient raw SQL connection. A named transaction uses the
binding's row connection, while raw SQL still defaults to the current connection
unless its caller supplies an explicit index. A transaction, its memory rollback
and `afterCommit()` queue, and the SQL session variable `@hilos_receipt` belong
to a row connection. Schemas sharing that row connection share those effects;
different row connections do not share a transaction or snapshot. Reads across
connections are allowed, but an ORM write to another connection is refused while
an application transaction is open, before SQL or collection membership changes.
There is no cross-connection atomicity. Journal triggers remain limited to
source tables in the primary physical schema; the derived change-log schema is
on the primary server and uses row connection 0. Named remote databases do not
get generic journal trigger installation. See the
[transaction rule](transactions.md) for the named callback API, hook indexing,
and rollback details.

A DB collection written by triggers has no application writer. Its mounted Entity
declares `_externalWriter = true`; direct ORM writes and database truth-source
registration or claims refuse with `ExternalWriterException`, before SQL or registry
and collection-membership changes. Readers declare ordinary interest, which is not
permission to write. This DB declaration does not change RT ownership. See
[A Collection Written Outside The Application](../architecture/truth-source.md#a-collection-written-outside-the-application).

The six journal Object collections are mounted only under `CHANGE_LOG`, with
`Objects::LAZY_STRATEGY_KEY`. `Objects::CACHE_ROWS` defaults to `true`, independently
of the lazy strategy; all six journal Object collections set it to `false`. A new
bounded key or page read queries the database and returns a fresh snapshot. A snapshot
already handed to a caller does not refresh. The Object collection retains no positive
key result, negative miss or completeness flag between reads. Bounded page results
become their View wrappers directly, without a SELECT per row. `count()` and bounded
count queries use SQL counts without hydrating rows. A manually selected bounded
result can be walked.

Whole-set reads, preloads, collection walks and serialization, an unbounded page query,
and Object collection loaders whose matching rows are not capped, including
`loadByColumn()`, refuse with `UnboundedCollectionReadException`. These collections do
not use DB forget/rehydrate, TTLs, or RT copies for freshness; freshness comes from the
next bounded read. Trigger inserts produce no ORM sync frames, and reader interest
alone does not make a row cache current.

## Finding Existing Logic

Before writing DB-backed code:

1. Find the app context: search for `extends HilosDbContext` or the collection
   constant in `ChatDbContext`.
2. Check `setRepresent()` to locate the View collection, collection actions, and
   item actions.
3. Inspect the View collection for existing array/magic access contracts and
   lookup methods such as `offsetGet()` or `findByToken()`.
4. Inspect the Object collection for DB-loading/query helpers.
5. Inspect collection actions for create/register/add operations.
6. Inspect item actions for update/delete operations on one loaded item.
7. Only then add the smallest missing method to the owning layer.

## Reads

Use `Hilos::$db->{collection}` from agents, pages, and handlers. Read a required
row directly; the guards below are for callers that permit absence:

```php
Hilos::$db->users[$userId]->name; // Required row
Hilos::$db->sessions->findByToken($token);

if (!isset(Hilos::$db->settings[$key])) {
    return;
}

Hilos::$db->settings[$key];

if (!isset(Hilos::$db->users[$userId])) {
    return;
}

Hilos::$db->users[$userId]; // DB item by documented collection key

foreach (Hilos::$db->events as $event) {
    // $event is a DbItem wrapper.
}
```

Follow [required and optional DB View reads](accessor-contracts.md#db-view-required-and-optional-reads):
use `[$id]` for a required row, `isset($collection[$id])` before a read that
permits absence, and `$collection[$id] ?? null` for a nullable item value or
bridge. `isset` and `??` already support absent and `null` keys; they do not
suppress DB or configuration errors. Direct DB View `[]` returns an item or
throws an exception from the `DatabaseException` family for a missing or `null`
key. Unset with `null` remains a no-op.

Put reusable lookups on the collection layer instead of rebuilding the same
filter in pages or tables. Example: `Sessions::findByToken()` delegates to the
Object collection and returns the matching `DbItem`.

`whereColumnIs()` / `whereColumnIn()` use `Objects::loadByColumn()` for
ordinary collections (`DbCollection::validatesHeldItemsOnRead() === false`)
and `Objects::loadViewColumnKeys()` when a collection overrides
`validatesHeldItemsOnRead()` to `true` (such as `I18nCatalogUpdates`): in that
validating mode a full Object collection settles `isAvailableForRead()` before
matching held values. In both modes a partial lazy collection uses SQL, a
collection that promised the whole table loads it on its first nonempty read,
and the result is a new typed manual selection containing the matching View
items. A null `whereColumnIs()` value or no `whereColumnIn()` values returns
an empty selection without loading. See
[the Object collection read contract](object.md#choosing-memory-or-sql) for
manual sets, column validation and the limits of scalar matching.

Do not put read-only helpers under `->actions`. Actions are write APIs; using
them for reads hides ownership boundaries and makes call sites look like they
mutate state.

For direct relation properties on View items, read
`docs/agents/orm/db-item-bridges.md`. For choosing between `[]`, magic/item
properties, result accessors, and `findBy*()` methods, read
`docs/agents/orm/accessor-contracts.md`.

## A Concrete Collection Names Its Item

A concrete View or Object collection names its own item in the readers it
inherits. PhpStorm does not substitute `T` from
`@extends DbCollection<Item, ObjectCollection>` or
`@extends Objects<ObjectItem>` into those readers; it falls back on the native
base type (currently `?DbItem` / `?Object_`), and a property read by key —
`Hilos::$db->users[$userId]->name` — is flagged "Potentially polymorphic call".
The collection names the item once, in its own docblock, and every caller reads
it typed.

The readers to name, by layer:

- a View collection: `getObjectCollection()` to the class in
  `OBJECT_COLLECTION_CLASS`; `first()`, `last()`, and `offsetGet()` to the class
  in `DB_ITEM_CLASS`;
- an Object collection: `first()`, `last()`, `get()`, and `offsetGet()` to the
  class in `OBJECT_CLASS`.

The class-level `@method` blocks live in
`framework/backend/Database/View/Collection/Users.php` and
`framework/backend/Database/Object/Collection/Users.php`.
The View example below documents a nonnullable `offsetGet()` result.
View `first()`, `last()`, and `getObjectCollection()` keep their nullable
results, as do the Object readers, including `get()` and `offsetGet()`.

```php
/**
 * @extends DbCollection<User, ObjectUsers>
 * @method ObjectUsers|null getObjectCollection()
 * @method User|null first()
 * @method User|null last()
 * @method User offsetGet(mixed $offset)
 */
class Users extends DbCollection
{
    public const string DB_ITEM_CLASS = User::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectUsers::class;
```

A real method with the narrow native return type counts the same and is the
shape when the reader also changes behavior. In
`framework/backend/Database/View/Collection/Languages.php`, the corresponding
View override is `offsetGet(mixed $offset): Language`. The item type is exactly
the class the constant names, with nullability governed by the reader's layer and
contract:
a base class, a foreign class, or an extra union branch does not narrow.
`current()` is not required. An abstract base that does
not declare the constant, or leaves it empty, names no item and is not judged;
the concrete collection that sets the constant is. A runtime state collection
narrows with real methods instead — see [rt-state.md](../runtime/rt-state.md).
Checked automatically: `COLLECTION-ITEM-NARROWING`, see
[automated-checks.md](../code-style/automated-checks.md).

## Collection Actions

Collection actions are for writes that create rows or affect the collection as
a whole: register a user, add an event, delete all rows, import a batch, or
perform a real bulk transition.

```php
Hilos::$db->users->actions->register($sessionToken);
Hilos::$db->events->actions->add($type, $userId, $payload);
```

A collection action receives the `DbCollection`, can use its `objectCollection`
shortcut, should call `ensureCanCreate()` or `ensureCanWrite()` when mutating,
and should keep the in-memory object collection synchronized after DB changes.
`ensureCanWrite()` takes the operation the action performs
(`TruthSourceOperation::Add` for an insert in bulk through the whole table,
`::Update` or `::Remove`) and has no default.
A bulk write cut by one set — the rows of one person — calls
`ensureCanWriteSet($setKey, $operation)` instead, which asks for that set and
not for the whole table, with the operation named the same way. Creating one
row of a table cut by a set calls `ensureCanCreateInSet($setKey)` with the
value the row will carry in its `_setVia` column, and `ensureCanCreate()` stays
for a table cut by none.

Do not put update/delete operations for one known collection item behind a
collection action that accepts the item's key:

```php
// Wrong: key identifies one settings item.
Hilos::$db->settings->actions->update($key, $value);

// Correct: load the item by key, then mutate that item.
if (!isset(Hilos::$db->settings[$key])) {
    return;
}

Hilos::$db->settings[$key]->actions->updateValue($value);
```

## Item Actions

Item actions are for writes on a single loaded `DbItem`, including update and
delete operations when the caller already has the collection key:

```php
if (!isset(Hilos::$db->settings[$key])) {
    return;
}

Hilos::$db->settings[$key]->actions->updateValue($value);
// or:
Hilos::$db->settings[$key]->actions->delete();
```

Use item actions when the operation naturally belongs to an existing item and
needs that item's object state. Do not put update/delete logic in a page handler
when an item action should own it.

For a selected account-merge row, the scoped item action is called inside
`AccountMergeTransfer::run()`, for example
`Hilos::$db->identities[$id]->actions->transferForMerge($transfer)`; see
[The Transfer Right](../architecture/account-operations.md#the-transfer-right).
This entry does not widen ordinary item `Update`.

## Accessors And Settings

The settings collection is available through `Hilos::$db->settings`.

```php
if (!isset(Hilos::$db->settings[$key])) {
    return;
}

Hilos::$db->settings[$key]->value;
```

If a collection explicitly supports array-style, magic, or result access, use
that collection API rather than duplicating lookup logic:

```php
if (!isset(Hilos::$db->users[$userId])) {
    return;
}

Hilos::$db->users[$userId]; // DB item by documented collection key

if (!isset(Hilos::$db->settings[$key])) {
    return;
}

Hilos::$db->settings[$key]; // If settings support key-based access
```

Array-style access is collection-specific. Prefer `Hilos::$db->settings[$key]`
when the settings collection documents the setting key as its offset. If the
target collection does not support that key, use the existing named accessor or
add a typed collection method instead of relying on an unstructured array
convention.

## Choosing Where New Logic Belongs

| Need | Put it in |
|---|---|
| New DB table or column | Migration plus matching Entity update |
| Raw row mapping | Entity item/collection |
| Derived display data or enriched state | Object item |
| DB-backed lookup or query helper | Object collection plus View collection wrapper |
| Direct relation from one loaded View item | View item bridge property |
| Caller-facing read transformation | View item or View collection |
| Create/register/add operation | Collection actions |
| Delete all rows, import a batch, or mutate a batch | Collection actions |
| Update/delete one item when its key is known | Item actions |
| Page response assembly | Page handler, using existing DB APIs only |
| Table query/result shaping | Table layer, delegating DB behavior to collections/actions |

For a typed filter that belongs to every page query of one DB-backed Object
collection, override its protected `searchCondition(TableQueryDTO)` and call
`parent::searchCondition()` before adding bound `SqlParam` values. The shared
`queryPage()` and `containsRow()` readers both use this predicate, so window
membership stays aligned with the filter. `StatusSubscribers` uses this seam
for its strict boolean `confirmed` filter, shared by windows, facets and row
membership; see [the Status Subscribers table](../architecture/status-page.md#admin-pages).

## Anti-Patterns

Do not introduce Repository or Service classes on top of `DbCollection`:

```php
// Wrong.
final class EventRepository
{
    public function add(string $type): void
    {
        Hilos::$db->events->actions->add($type);
    }
}
```

Call the collection or action directly:

```php
Hilos::$db->events->actions->add($type);
```

Do not add raw SQL, entity mutation, or duplicate filtering logic to page/table
layers just because it is local to one screen. Page/table code should orchestrate
existing typed DB APIs; the DB layer should own persistent data behavior.

Do not add read-only methods to actions. Put reads on `DbCollection`, `DbItem`,
Object collection/item helpers, or typed read payload APIs.

Do not change which rows an object store holds by writing `$this->objects` inside a
concrete collection. The store's membership announcement invalidates the
wrapper cache at the mounted address and reaches the other mirrors. The
announcing roads and the silent road a load takes are in [object.md](object.md).

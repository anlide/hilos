---
name: hilos-orm
description: Work with Hilos ORM entities, Object/View layers, DbCollection queries and actions, migrations, seeds, schema consistency, persistence, Hilos::$db and accessor contracts. Use when changing an Entity, Object, collection lookup or DB action; storing a moment or changing its schema, writer, reader or project storage representation; declaring which column partitions an entity into owner sets; extending a framework table through its whole subclass chain and mounting it under the framework key; opening a transaction or scheduling work after commit; declaring a journaled Entity or writing under a change-log receipt. Transactions never nest, end inside their opening handler, and release announcements at commit.
---

# Hilos ORM

Use this skill for database-backed Hilos work and for any code that reads or
writes through `Hilos::$db`. Start with `agents.md`, then read
`docs/agents/orm/README.md` and follow its mandatory reading matrix for the
touched ORM surfaces.

## Read First

- Internal entity references, action targets, external code boundaries and
  delete/recreate review: `docs/agents/orm/entity-references.md`.

- ORM document index and mandatory follow-up matrix:
  `docs/agents/orm/README.md`
- `Hilos::$db`, `DbContext`, `DbCollection`, `DbItem`, actions, and examples:
  `docs/agents/orm/db-collection.md`
- Direct relation bridge properties on `Database/View/Item/*` and their
  collection contracts: `docs/agents/orm/db-item-bridges.md`
- Magic, array, result, and finder selection:
  `docs/agents/orm/accessor-contracts.md` or `$hilos-accessor-contracts`
- Entity classes and DB table mapping: `docs/agents/orm/entity.md`
- Extending a framework Entity (the whole chain, the links, the mount, the start
  guard): `docs/agents/orm/inheritance.md`
- Database table names (entity-first, bridge ordering):
  `docs/agents/code-style/table-names.md`
- Object layer and view transformations: `docs/agents/orm/object.md`
- Migrations and seeds: `docs/agents/orm/migrations.md`
- Storing a moment or changing its schema, writer, reader or project storage
  representation: `docs/agents/architecture/time-zones.md#database-moment-storage`;
  for migration planning, also `docs/agents/architecture/moment-storage.md`.
- A declared table order needs an index matching it in both columns and
  directions, the primary key last: `docs/agents/frontend/table-sort-orders.md`
- A new table needs a `_pii` verdict on its Entity, an empty column map included,
  and a new column needs naming in `_pii` or `_piiNotPersonal`:
  `docs/agents/architecture/backup-anonymization.md` or
  `$hilos-backup-anonymization`
- A table under the change log — the label on its Entity, the place of each
  column, the trigger files a migration regenerates, the receipt a write runs
  under, a project's own trigger and the column it writes:
  `docs/agents/architecture/change-log.md`
- Records that only make sense together, written by work over several ticks:
  `docs/agents/signals/work-in-portions.md`
- A new table also needs to say whose set it is part of, in `_setVia` and
  `_setRoot` on the same Entity (a column carrying the top of the set tree may
  be named in the optional `_setShortPath`); a node refuses to start without
  them: `docs/agents/orm/entity.md`
- Whether the root of a new set tree needs an agent per instance:
  `docs/agents/architecture/instance-owners.md`
- Repository/service anti-pattern: `docs/agents/antipatterns/no-repository-service.md`
- Test commands: use `$hilos-testing-cli`
- Declaring what an agent owns and what it reads, the operations a claim
  carries, and why the `_setVia` of a new Entity decides which rows an agent may
  own as its set rather than the table whole (*A Claim Over A Set*):
  `docs/agents/architecture/truth-source.md`

## Mental Model

- `Hilos::$db` is the typed database context entry point for the current app.
- A project `DbContext` registers object collections, then exposes typed
  `DbCollection` wrappers such as `Hilos::$db->users` or
  `Hilos::$db->settings`.
- `DbCollection` is the read/query facade for a table-backed object collection.
  Use `[$id]` for a required DB View row, `isset` before an optional read, and
  `?? null` for a nullable item value or bridge; follow
  `docs/agents/orm/accessor-contracts.md`. Object-layer `get()` stays separate.
- `DbItem` is the read-only item facade returned from a `DbCollection`.
- Entity classes mirror raw DB rows; Object classes hold enriched or transformed
  view data; View collection/item classes expose the app-facing DB API.
- Collection actions handle create/register/add and true collection-wide or
  bulk writes.
- Item actions handle update/delete writes for one loaded item.
- Read helpers belong on `DbCollection`, `DbItem`, Object helpers, or typed
  read payload APIs, not on `actions`.

## Workflow

1. Read `docs/agents/orm/README.md` and every document required by the
   touched-surface matrix.
2. Find the existing `DbContext` collection constant and `setRepresent()` entry
   before adding new data logic.
3. Inspect the matching View collection/item, Object collection/item, Entity, and
   Actions classes.
4. Decide whether the change belongs in an Entity, Object, View collection
   method, collection action, item action, migration, or caller code.
5. Use existing `Hilos::$db` access paths and accessor contracts directly from
   callers:
   `Hilos::$db->users`, `Hilos::$db->users->actions->register(...)`,
   `$user->actions->update(...)`.
6. Prefer documented array/magic/result accessors before adding or calling a
   redundant finder. Use named finders for business-key or complex queries when
   the collection does not document matching array access.
7. Put direct relations from loaded DB items on View item bridge properties;
   keep parent View items limited to their own scalar fields plus bridge
   properties. Do not add pass-through bridges through another bridge item.
   Document collection offset semantics when a bridge uses `[]`. A nullable
   DB item bridge reads `Hilos::$db->collection[$key] ?? null`; retain each
   RT bridge's own contract.
   For direct one-to-one DB/RT overlays, add both View-item bridge directions
   immediately. If the overlay/status model starts with the parent model name,
   name the reverse bridge by the remaining semantic suffix, such as
   `$bot->agentStatus` for `BotAgentStatus`.
   Do not create temporary id or foreign-key aliases inside bridge `__get()`
   methods when the alias only feeds relation lookups.
8. Put new DB writes in collection actions or item actions, not in page/table
   handlers.
9. When updating or deleting one DB item and the collection key is known, load
   the item and call `$item->actions->...`; do not add collection actions that
   accept the item key for that one-item write.
10. Put read helpers and lookup methods on the existing collection/item layer
   before introducing new API surface. During transparent data-shape refactors,
   keep simple field checks explicit unless a new method was approved by name.
11. Add migrations for schema changes and update Entities to match schema; name
   new tables entity-first per `docs/agents/code-style/table-names.md`.
12. Run schema/test validation through composer scripts, never direct host
   phpunit.

## Examples

```php
Hilos::$db->sessions->findByToken($token);
Hilos::$db->users->actions->register($sessionToken);

if (!isset(Hilos::$db->settings[$key])) {
    return;
}

Hilos::$db->settings[$key]->actions->updateValue($value);
```

When a collection supports array-style access, prefer the collection API instead
of rebuilding queries in a page:

```php
if (!isset(Hilos::$db->users[$userId])) {
    return;
}

Hilos::$db->users[$userId]; // DB item by documented collection key

if (!isset(Hilos::$db->settings[$key])) {
    return;
}

Hilos::$db->settings[$key]; // If the collection supports key access
```

Use the named finder when the offset contract does not match the business key:

```php
Hilos::$db->sessions->findByToken($token);
```

## Hard Rules

- Never run `git commit` or `git push`.
- Never add Repository or Service classes on top of `DbCollection`.
- Never bypass the DB layer with raw SQL or manual mutation logic in page/table
  layers when a collection/item/action exists or should own the behavior.
- Never add a `findById()` or caller-local helper when the collection already
  documents `[$id]` or a typed item/result accessor for the same value.
- Do not add DB View `get()` or `require*()` wrappers, or use `instanceof`
  narrowing for standard key reads; follow the required/optional canon.
  This does not forbid Object-layer `get()`.
- Never replace a named finder with `[$key]` unless the collection documents
  that offset as the same key.
- Never use `actions` for read-only helpers; actions are write APIs.
- Never rebuild direct DB item relation lookups in pages, tables, agents, or
  signal handlers when a View item bridge property should own the relation.
- Never flatten scalar fields from related detail rows onto a parent DB View
  item; callers must read those fields through the bridge item.
- Never expose pass-through DB View bridges that only forward through another
  bridge item.
- Never create pass-through id or foreign-key aliases inside bridge `__get()`
  methods only to shorten relation lookups.
- Never leave a direct one-to-one DB/RT overlay one-sided; expose both
  View-item bridge directions even if one side is not currently used.
- Never repeat the parent model name in a reverse overlay/status bridge when
  the related model name is the parent plus a semantic suffix; use the suffix
  in `lowerCamelCase`.
- Never add reverse one-to-many View item bridges just because the schema can
  be traversed; require a direct key plus a caller-facing domain or payload
  contract.
- Never update or delete one known DB item through collection actions that
  accept that item's key; use the loaded `DbItem` actions.
- Never put business logic or DB queries inside Entity classes.
- Never map a nullable property over a NOT NULL column with a DB-level `DEFAULT`;
  such a value has exactly one owner, and `docs/agents/orm/entity.md` decides which.
- Only the truth source agent writes to its owned DB/RT collection, and only the
  operations its claim covers: a claim carries a list of `TruthSourceOperation`,
  and the right to create is that list with adding alone over no rows at all.

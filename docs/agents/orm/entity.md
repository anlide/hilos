# ORM: Entity

Entity is the **database row** representation. It maps directly to a DB table.

## Location

`backend/Database/Entity/Item/MyEntity.php`

## Structure

```php
class MyEntity extends Entity {
    public const string id = 'id';
    public const string name = 'name';
    public const string createdAt = 'createdAt';
    public const string _table = 'my_table';

    // DB column fields (typed)
    public int $id = 0;
    public string $name = '';
    public int $createdAt = 0;

    // Table name
    public static function getTableName(): string { return self::_table; }

    // Primary key column
    public static function getPkColumn(): string { return self::id; }
}
```

## Rules

- One MOUNTED Entity class = one DB table. A node refuses two mounted chains for
  the same physical table. A project's subclass of a framework
  Entity maps the same table and is mounted in place of the base, as one link of
  the whole subclassed chain, and a node refuses to start over two mounted chains
  of one table; see [inheritance.md](inheritance.md), *What Refuses The Start*
- Field names match DB column names exactly
- Types must be strict: `int`, `string`, `float`, `bool` (no mixed)
- Do not add business logic to Entity — it's a data container only
- Do not add methods that query the DB inside Entity

## External Database Writer

`Entity::_externalWriter` is a `public const bool` declaring that rows are written
outside the application. Its metadata key is `Entity::META_EXTERNAL_WRITER`, and the
base value is `false`. A mounted Entity that sets it to `true` refuses direct ORM writes
and database truth-source registration or claims with `ExternalWriterException`, which
extends `WriteNotAllowedException`, even if a grant already exists. The refusal
precedes SQL and registry or collection-membership changes. This is a DB declaration:
it does not grant reads, relax other write guards, or change RT ownership.
See [A Collection Written Outside The Application](../architecture/truth-source.md#a-collection-written-outside-the-application).

## The Database An Entity Lives In

An Entity declares the logical database name in `_database`, identified by
`Entity::META_DATABASE`. It is a string and defaults to
`DatabaseNames::PRIMARY`; it contains no server address or credentials. A
projects register each additional name with
`Database::registerDatabase(string $name, int $schemaIndex, ?int $connectionIndex = null)`
after configuring those indices. `Database::getDatabase($name)` resolves it to
an immutable `DatabaseBinding`: `schemaIndex` selects the physical database
configuration, while `connectionIndex` selects the connection used for ORM
rows and transactions. Omitting the row connection uses the schema index.

The built-in `primary` binding uses schema and row connection 0. The built-in
`change_log` binding uses schema 1 and row connection 0, with its physical name
derived from the configured primary name for each installation or test piece;
see [Where The Journal Lives](../architecture/change-log.md#where-the-journal-lives).
Invalid, empty, and unregistered names fail instead of falling back to primary.
Primary metadata is available before database configuration through
`Entity::getDatabaseName()` and `Entity::getDatabase()`; physical accessors such
as `DatabaseBinding::getDatabaseName()`, `getSqlTableName()`, and `getIdentity()`
require their connection configuration. The table-name helper returns the
backtick-quoted physical schema and table.

A physical identity consists of endpoint (host, port, and socket) plus schema,
not the logical alias or credentials. A row connection can serve a schema only
when its configured host, port, and socket match; the resolver does not guess
that different host strings are DNS-equivalent. A project alias can use its own
host, port, socket, user, and password through its own row connection.

ORM SQL, including reads and counters for primary Entities, follows the
Entity's binding even when the ambient raw SQL connection points elsewhere. An
ordinary unjournaled Entity may use a remote database. Journaled Entities remain
supported only on the primary physical schema and row connection 0: generated
journal triggers and the receipt path are still primary-only, and startup
refuses other journal topologies. A named database does not install generic
remote triggers. See
[Collections In A Named Database](db-collection.md#collections-in-a-named-database)
for row routing and transaction behavior.

## Entity vs Object

| | Entity | Object |
|---|---|---|
| Source | Database | Aggregated/transformed |
| Contains | Raw DB columns | Enriched data for views |
| Created by | DB query results | Object layer |

## Schema consistency

Entity fields must match the DB schema. Migrations are the source of truth: edit the
Entity's `_columns` / `_types` / `_indexes` / `_foreign` metadata in the same commit as
the migration that changes the schema. A mismatch between the two is a bug to fix, not a
condition to diagnose at runtime.

The audit compares an Entity with the table in its declared database, including
table coverage, rather than assuming every Entity belongs to primary.

At daemon startup, `EntityDatabaseStartupGuard` validates mounted bindings
before the constant-only guards, then audits each mounted table in its declared
schema and probes `SELECT * ... LIMIT 0` through its row connection before the
daemon manager and event loop are built. This is a mounted-table audit, not a
full audit of every live table. A missing optional primary framework table is
skipped and does not enable its feature; a mounted secondary table must exist
and be readable. A same-named primary table does not satisfy a secondary
Entity's schema check or anonymization coverage.

For framework Entities this drift is caught by `EntitySchemaConsistencyTest` (framework
integration suite): it applies the migration stubs and audits every Entity against the
live schema through `Hilos\Database\Schema\EntitySchemaAudit`, comparing the declared
`_types` against the raw column type via `PhpType::forMysqlType()`. Add both migration
stub files (`create_<table>.sql` and its `_down`) when adding a framework Entity.
For a framework table change, append the immutable catalog delta and update the current
stub pair once; `db:framework:pull` creates the numbered project copies. Follow
[migrations.md](migrations.md#framework-tables-in-a-project-hil-1326) for schema units,
origin coverage and activation. Entity metadata, personal-data verdicts and generated
journal trigger files still change with the schema.

An index declaration names the **direction** of each of its columns. An element of
`_indexes[<name>][Entity::INDEX_COLUMNS]` is either a column name, which declares that
column ascending, or an `[Entity::INDEX_COLUMN => <column>, Entity::INDEX_DIRECTION =>
SqlSortDirection::DESC]` pair. A pair naming anything but `ASC` or `DESC` is refused
where it is read rather than turning into a finding about the database.

An index definition may also name its **type** via `_indexes[<name>][Entity::INDEX_TYPE]`,
written using `Hilos\Database\SqlIndexType` constants (`BTREE`, `FULLTEXT`, `HASH`, `RTREE`).
The key sits on the index itself, not on a column. Omitting `INDEX_TYPE` defaults to
`SqlIndexType::BTREE`, which is what a declaration written before the key existed meant. An index written as
`SPATIAL` in DDL is declared here as `RTREE` because that is the name `information_schema.STATISTICS.INDEX_TYPE`
reports. Unknown index type values are refused by `Entity::indexType()`.

The audit holds those types and directions against the live index the same way it holds
columns and uniqueness: `Hilos\Database\Schema\EntitySchemaIndexAudit` reads
`information_schema.STATISTICS.COLLATION` (`D` is descending, anything else including NULL
is ascending) and `INDEX_TYPE`, reporting any divergence on the `INDEX` axis. Non-BTREE
types are spelled in uppercase in the report — e.g. `FULLTEXT(message)` or `unique HASH(a)` —
while plain BTREE indexes remain unadorned, and only descending columns are spelled with
`DESC` (`(channel,created_at DESC)`), so an all-ascending BTREE index reads exactly as it
always did. Holding the direction is what closes the hole a `DESC` written straight into a
migration used to fall through: the audit compared columns only, so the direction vanished
the next time the index was rebuilt from the declaration and nothing said so.

An index whose type cannot answer an equality lookup by value (such as `FULLTEXT` or `RTREE`)
does not count as the leftmost column of an index for browser table joins: a join column
led only by such an index is refused at startup by
`TopologyValidator::validateBrowserJoinColumns()`.

The audit also reads the **typed property** behind each mapped column, because that is
the shape hydration writes into, and its nullability is a claim about the column:

- a nullable property (`?int`, `mixed`, or untyped) over a NOT NULL column is a finding —
  `saveInsert()` may send the NULL the column refuses;
- a non-nullable property over a NULL-able column is a finding in the other direction —
  hydrating a stored NULL is a `TypeError`;
- `AUTO_INCREMENT` is the single exemption, which is why `?int $id = null` over an
  auto-increment primary key is the correct declaration: `saveInsert()` omits a null
  primary key from the statement instead of sending it. A `DEFAULT` does not exempt
  anything — see below. A `GENERATED` column needs no exemption: MariaDB refuses a
  `NULL` / `NOT NULL` attribute on one, so it is always NULL-able and the second rule
  above already asks for the nullable property;
- a column in `_columns` with no instance property to hydrate into is a finding of its own.

So a NOT NULL foreign key column is declared `public int $user_id;` — no `?`, no default.
The property then throws on save if nobody set it, instead of quietly inserting NULL.

Projects and demos wire their own Entities into the same auditor from their integration
suite (see `demo/*/tests/Integration/EntitySchemaConsistencyTest.php`). For a framework
table whose DDL the project carries in its own migrations, the INDEX axis is not
checked: a project may add an index of its own for its own queries. It may extend the
schema, not diverge from the metadata. The framework Entities a project audits are not
listed by hand: `EntitySchemaAudit::frameworkEntities()` discovers them all, and the one
whose table this project never creates is skipped against
`EntitySchemaAudit::liveTables()`. `EntitySchemaAudit::discoverEntities()` takes a
**project's** directory and refuses the framework namespace, naming
`frameworkEntities()` as the replacement. A framework Entity the project has
extended is audited as the mounted subclass — `EntitySchemaAudit::mountedClassOf()`
answers it — and the project's columns are its columns; see
[inheritance.md](inheritance.md).

The audit runs in **both directions**, and the second one is what a hand-written list
cannot give. `EntitySchemaAudit::auditTableCoverage()` asks the opposite question: every
`BASE TABLE` of the live schema must be the table of an audited Entity, or a table
declared to have none. The framework declares its own in
`Hilos\Database\Schema\FrameworkTablesWithoutEntity`. These include `migration`,
the raw analytics facts, the visit input marks and the
[proven progress](../architecture/analytics.md#proven-progress-of-a-journal) of each
node's analytics journal. The
[visit result tables](../architecture/analytics.md#visit-storage) have the Entities
listed in `AnalyticsTables::VISIT_ENTITIES` and share the analytics stub pair. Framework Entities map the six journal tables and the
batch table in the built-in `change_log` binding (schema index 1, row connection 0).
Their full collection chains mount under `HilosDbContext` only when `CHANGE_LOG` is enabled.
Their exact collection, Entity, and table names are listed in
[Where The Journal Lives](../architecture/change-log.md#where-the-journal-lives).
An unmapped table's provider also carries its personal-data verdict, for the reason
the next section gives. A project table that does the same
is named in the `$allowedTablesWithoutEntity` argument; anything left over is a finding
on the `table_unmapped` axis. Without this direction a table nobody mapped passes the
suite in silence, which is exactly what it used to do (HIL-605).

### Persisted moments

For a persisted moment's type, unit, null semantics, writer and project storage
choice, follow [Database Moment Storage](../architecture/time-zones.md#database-moment-storage).
An Entity declares its physical table's absolute moments with
`Entity::META_MOMENTS` (`'_moments'`) and `public const array _moments`: a
`list<string>` of column names. Include DB-only columns that are absent from
`_columns`; this declaration describes the physical table, not ORM hydration.
An absent `_momentStorage` entry means the column must use signed `BIGINT`
epoch milliseconds. It does not assert that a legacy column already has that
type.

`Entity::META_MOMENT_STORAGE` (`'_momentStorage'`) and
`public const array _momentStorage` are an `array<string, string>` of explicit
project-owned exceptions, keyed by declared moment column. Each value describes
the representation and why the project keeps it. Leave standard storage out of
the map. A subclass composes both declarations:

```php
public const array _moments = [...parent::_moments, self::created_at];
public const array _momentStorage = [
    ...parent::_momentStorage,
    self::created_at => 'Legacy SQL DATETIME retained until this project migrates the column',
];
```

`MomentColumns::forEntity(string $entityClass)` returns an
`array<string, MomentColumn>` keyed by column. Each final readonly
`MomentColumn` exposes `column`, `frameworkOwned`, `mapped`, and nullable
`projectStorage`; null means the required signed-`BIGINT` millisecond default,
and a non-empty string carries the declared project exception. `mapped` is
derived from the requested Entity's `_columns`; it is false for a DB-only
moment, which remains declared without adding an ORM property, `_types` entry,
or mapped column. The metadata reader does not inspect the physical schema.
`EntitySchemaAudit::auditMoments()` checks every declared Entity moment,
including DB-only columns, and reports missing columns as
`moment_column_missing`; standard storage also reports wrong physical types as
`moment_type` and SQL current-time defaults or `ON UPDATE` as
`moment_auto_write`. A project storage exception still requires the physical
column to exist. See
[Moment Storage Checks](../code-style/automated-checks.md#moment-storage-checks).

`MomentColumns::forProvider(string $providerClass)` reads a
`TablesWithoutEntityProvider` directly and returns an
`array<string, array<string, MomentColumn>>` keyed by table and column. Every
table in `tables()` has an entry in `moments()`, including an explicit empty
list; `momentStorage()` contains only that provider's project-owned exceptions.
The framework provider supplies the framework-owned baseline. A project
provider that names a framework table keeps its framework moments and cannot
override their storage; added moments are project-owned. All provider
descriptors have `mapped === false`. Neither reader needs an initialized
database context; `forProvider()` reads the provider it receives, and the
caller retains connection and schema identity. Both readers reject malformed
lists/maps, duplicate or empty names, and storage entries without a declared
moment and non-empty explanation. Invalid declarations raise
`InvalidMomentDeclarationException`, an `HilosException`. The opt-in
`EntitySchemaAudit::auditProviderMoments()` validates the provider and checks
all declared moments in its tables that exist on the selected schema
connection; the caller separately proves that required activated tables exist.

The shared normalizer preserves inherited moment semantics and refuses a
framework-owned moment's removal or project storage exception, and rejects a
project storage entry for any framework-owned moment. The framework extension
guard reports invalid Entity declarations through its existing findings.
The separate `MOMENT-WRITE` source guard rejects
second-based and SQL-datetime writes only at proven moment sinks; it does not
infer arbitrary integer dataflow or claim to find every writer. The broad
integer-family audit is not a physical moment check. See
[the source and schema guard boundaries](../code-style/automated-checks.md#moment-storage-checks).

### Who owns the value of a column with a DB-level DEFAULT

A column with a DB-level DEFAULT has two ownership shapes, and picking between
them is one question: **does the application need to read the value?** The
`TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP` examples below describe existing
moment implementations awaiting their named migrations. They are not storage
options for new moments; the general mapping, hydration, nullability and DEFAULT
rules still apply to other fields.

- **The application owns it.** The column is in `_columns`, its property is non-nullable
  and carries no initializer (`public int $created_at;`), and the writer sets it before
  `sync()`. Hydration then fills the property on every read, so the value is available to
  the object and view layers. `hilos_session.created_at` is the moment example: a signed
  `BIGINT` with no DEFAULT at all, which its creating code stamps itself.
  The notification tables' moment columns also use signed `BIGINT` epoch milliseconds,
  with application writers stamping their values.
- **The database owns it.** For a column the application does not need to read, leave it
  out of `_columns`; the ORM neither writes nor reads it, and the DEFAULT is its only
  writer. This shape remains available for other DB-only columns.

The criterion is not taste: hydration walks `_columns` (`Entity::fromRow()`), so leaving a
column out of it makes the value invisible to the ORM. Need to read it — first shape; do
not — second.

The third shape, a **nullable** property mapped over `NOT NULL DEFAULT ...`, is what the
audit reports. It looks like "let the database decide" and is the opposite on the wire:
`saveInsert()` enumerates every mapped column, so the property's null goes out as an
explicit `NULL` and the DEFAULT never gets a chance to apply. MariaDB 11.4 tolerates that
for TIMESTAMP columns and substitutes `CURRENT_TIMESTAMP`; MySQL 8.4 rejects it with
`ERROR 1048` (measured 2026-08-03 on `mariadb:11.4.12` and `mysql:8.4.11` — whether Hilos
promises MySQL 8 is a v1 question, not one this rule settles). The shape is wrong on
either engine, because on the tolerant one it silently depends on the engine's mercy.

`ON UPDATE CURRENT_TIMESTAMP` creates no third shape. It is the database's backstop for
rows written around the ORM, not a second owner: `updated_at` is set by PHP on every path
that writes the row, exactly like `created_at`.

Ordinary mapped columns still go into the insert, even if they have a database default.
The schema audit holds the mapping rule. The exception is a mapped column listed in an
active custom trigger's `writes` declaration. The ORM omits that property before reading
it, so it may start uninitialized. After obtaining any generated key, the ORM reads the
union of the omitted mapped columns and the mapped `writes` of active BEFORE INSERT
triggers on that physical table. One read by the full primary key on the insert
connection fills those values before the first snapshot and creation announcement.
The insert and its read share a [transaction](transactions.md).

One member of the same family the audit cannot see, because the property is non-nullable:
a **stub default impersonating DDL**, such as
`public string $timestamp = 'current_timestamp()';`.
Nothing expands that string — it reaches the column as a literal. Catching it by machine
would mean comparing the initializer against `COLUMN_DEFAULT`, pulling the DDL back into
PHP again, so it stays a rule for whoever writes the Entity: a property initializer is a
PHP value, never a piece of SQL.

## The personal-data verdict

An Entity also declares what of its table is personal data, in two constants beside
`_indexes`:

- `_pii` — a column-to-`AnonymizationStrategy` map, or `AnonymizationStrategy::PURGE`
  for a table a restore empties whole;
- `_piiNotPersonal` — the columns looked at and found to hold nothing personal. Absent
  on a purged table, where no row survives to hold one.

The verdict lives here rather than in a registry of its own so that a migration adding a
column is classified in the file the column was added to. Every column of the *live*
table belongs to one of the two lists — including a column outside `_columns`, which the
ORM does not map but a restore still rewrites. A table with no Entity says the same two
things in a `TablesWithoutEntityProvider`. A project's subclass of a framework Entity
declares the verdicts on its own columns and inherits the base's; see
[inheritance.md](inheritance.md).

At backup and restore, `PiiRegistry` places the Entity's verdict under its
binding's `schemaIndex`, independent of the row connection and ambient database
index. The verdict itself does not name a connection index. Seven verdicts are
collected from mounted Entities at schema index 1. The archive's unmapped return
chunk table also has a verdict at index 1 through `ChangeLogArchiveTablesWithoutEntity`.

The change-log database Entity verdicts are:

| Entity | `_pii` | `_piiNotPersonal` |
|---|---|---|
| `ChangeLogTable` | `[]` | `id`, `name` |
| `ChangeLogField` | `[]` | `id`, `table_id`, `name` |
| `ChangeLogReceipt` | `actor_user_id`, `subject_user_id`, `session_id`: `AnonymizationStrategy::NULLIFY`; `agent`, `source`: `AnonymizationStrategy::MASK` | `id`, `created_at`, `channel`, `action`, `open_handovers` |
| `ChangeLogEntry` | `record_key`: `AnonymizationStrategy::MASK`; `record_key_hash`: `AnonymizationStrategy::NULLIFY` | `id`, `created_at`, `receipt_id`, `table_id`, `mutation_type` |
| `ChangeLogChange` | `old_value`, `new_value`: `AnonymizationStrategy::MASK` | `id`, `created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present` |
| `ChangeLogValue` | `old_value`, `new_value`: `AnonymizationStrategy::MASK` | `id`, `created_at`, `change_id` |
| `ChangeLogBatch` | `[]` | `month`, `state`, `protected_from_night`, `entries`, `database_bytes`, `file_bytes`, `file_version`, `file_sha256`, `open_receipts`, `return_refusal`, `return_manifest_sha256` |

How to choose a strategy, and what the gates of a restore and of a startup refuse
on:
[../architecture/backup-anonymization.md](../architecture/backup-anonymization.md).

## Whether the table is journaled

An Entity also declares whether its table goes under the change log with
`_journaled` (default `false`). `_journalSecrets` lists columns whose values and
changes stay out; `_journalNoise` maps each excluded column to a non-empty reason
for the screen. Take the mode of an ordinary personal column from `_pii`. On a
`PURGE` table, all other non-key, non-secret, non-noisy columns are personal. A
non-personal binary column goes in only as a fact, and the live primary key
identifies the record separately. A column of a journaled table left without a
mode keeps a node from starting, including DB-only columns.

For a personal column a custom trigger writes, use the special journal mode and
record only the fact that it changed, as described in
[The Journal Sees What It Writes](../architecture/change-log.md#the-journal-sees-what-it-writes).

An explicit insert or update that names a trigger-owned column is refused before the row write.
`saveDiff()` refuses a changed value for such a column and skips an unchanged one.
After executing an update, the Entity reads only the mapped `writes` of active BEFORE
UPDATE triggers on that physical table. The read uses the full primary key on the write
connection and locks the current row even when the update changed zero rows. The
Entity fills those values before saving its snapshot. An empty projection needs no
read or local transaction. See [ORM transactions](transactions.md) for rollback and
announcement timing.
See [One Writer Per Column](../architecture/change-log.md#one-writer-per-column) for the
trigger declaration and write rules.

The rule and its reasons: [../architecture/change-log.md](../architecture/change-log.md).

## Whose set the table is part of

An Entity also declares which larger set its rows belong to, in two more constants
beside `_indexes` and an optional third:

- `_setVia` — the column the table's set is cut by (`Identity` names `user_id`,
  `EventMessage` names `event_id`), or `Entity::SET_STANDALONE` when its rows belong to
  nobody's set;
- `_setRoot` — whether other tables may hang their sets off this one;
- `_setShortPath` — optional: another column that carries the key at the top of the
  set tree directly, so the right reads it off the row instead of walking up; declared
  only where that column is kept true.

Two constants and not one, because a table is often both at once: `hilos_notification`
is cut by `user_id` and is itself the root `hilos_notification_delivery` hangs on.

**A nullable column is not an owner.** A row that can fall out of the set was never in
it, so a table whose owner column is nullable declares `SET_STANDALONE` —
`hilos_session` and `hilos_user_verification` both do, because they exist before there is
an account to belong to. The machine does not check this: nullability is a fact of the
live schema, not of a constant, and the rule is applied by whoever writes the Entity.

The declaration names the column and not the parent class, because the column is what the
row carries; who stands behind it is said by `_foreign` where there is one, and the right
climbs along it to the top of the set tree. Framework Entities hang on the person by a
foreign key onto `hilos_user` (HIL-1202). A soft reference — a column with no `_foreign`
entry — is the top of its own tree, and it is kept only where it has a reason of its own:
a delivery points softly at its notification because the two are pruned independently
(`create_hilos_notification_delivery.sql`), the verifier circle points softly at a way in
because the pair is named before it has to exist (`create_hilos_verifier_circle.sql`), and
an account-deletion request keeps the number of the erased person as a durable trace
(`create_hilos_account_deletion.sql`). The rule "framework stubs never FK across the
framework/project boundary" was revoked by the owner on 2026-09-24: it followed from the
person table being the project's, and that premise is gone. HIL-1202 removed its
sentence from the existing migration stubs; do not copy it into a new stub.

Both constants are mandatory on every Entity of a mounted collection. A node refuses to
start over a table missing either of them (`SetOwnershipGuard`), because the gap is born
on the day of a migration and a refusal at the read would surface it on the day somebody
opened a page.

The declaration is not a fact of the schema alone. The right to write is cut by it: the
set an agent may claim is the one declared here — the rows whose set tree ends at the
agent's set key — and the agent does not choose the cut. So think of the owner when
naming the column: a table that has to be owned along another one changes its `_setVia`,
for every reader at once, and a table that declares `SET_STANDALONE` leaves no set to
claim. The width itself:
[../architecture/truth-source.md](../architecture/truth-source.md), *A Claim Over A Set*.

For the root of a new set tree, ask whether it needs an agent per instance:
[Does A New Entity Need One](../architecture/instance-owners.md#does-a-new-entity-need-one).

## Who erases a person's rows of the table

A new project table answers one more question when it is mounted: when a person
erases their account, who deletes their rows of it. Either an owner in the
project's `AccountDataOwnerDirectory` covers its collection, the directory
names it in `personal()` as a set the person's own agent holds and deletes in
the person's part, or the directory leaves it out with a reason
(`AccountErasureExemption`). A table that does none of the three keeps the node
from starting (`AccountErasureCoverageGuard`), and so
does a directory naming a collection the installation does not mount — the gap
is born with the table, not on the day somebody asks to be forgotten. The
framework answers for its own tables. What an owner does and when:
[../architecture/account-operations.md](../architecture/account-operations.md#erasure).
If a merge has to move the loser's rows of the table, the class of its owner
implements `AccountMergeProjectOwner`; an owner whose class does not keeps the
merge waiting while the loser still has rows there
([../architecture/account-operations.md](../architecture/account-operations.md#merge)).
A table named in `personal()` is joined into the survivor's by the person's
agent's subclass through `AccountMergePersonalJoin`, and without that contract
its rows stay with the loser.

## Settings Entity (special case)

`Entity/Item/Setting.php` — key/value store for app-level runtime settings.
Accessed via `Hilos::$db->settings`.

# Change Log (The Database Writes It, The Entity Declares It)

Read this before declaring a table journaled or placing a column of a journaled
table; writing to the database from a new channel — a page action, an agent
without a person, a CLI command, a scheduled job or a migration — or handing a
write to another agent; changing how a node installs triggers or adding a trigger
of any kind; touching the backup dump or the restore order; reading the journal
for a screen; or moving journal months to the archive or back or changing the
journal's retention.

The change log lets an administrator see who did what. It is not a store of
personal data. Phase 1 is HIL-351. Phase 2 covers two epics. HIL-1413 is governed
by [The Archive](#the-archive), and HIL-2388 by
[Custom Project Triggers](#custom-project-triggers).

Phase 1 is being built by HIL-1445 through HIL-1465. A sentence whose behavior is
not built yet carries the marker of the leaf that will land it. That leaf clears
the marker in the same commit, by
[A Rule Written Ahead Of Its Code](../rule-authoring.md#a-rule-written-ahead-of-its-code).
The archive transfers journal months and lets administrators return batches or
send them back. Custom project triggers are in the code, including their
delivery on a cluster to the owner of the touched row.

Four shared names are contracts here: the receipt variable, the journal database
name, the trigger file format and the channel values. The owning leaf's interview
may rename one and must update this page in the same commit. All other names
belong to their leaf, not to this page.
The trigger file format includes a custom trigger's file and header, whose shape
the owning leaf names in [The File And Its Header](#the-file-and-its-header) in
the same commit that introduces them.
A leaf whose interview changes a rule in [The Archive](#the-archive) or
[Custom Project Triggers](#custom-project-triggers) updates that section in the
same commit.

## Core Rule

`JournalTriggerGenerator` generates service triggers — `AFTER INSERT`,
`AFTER UPDATE` and `AFTER DELETE` on each journaled table.
`JournalTriggerInstaller` installs them at node startup after migrations.

The Entity declares which tables are journaled; nobody switches them on or off.
The screens only show what is declared.

For attribution a journal row carries only the receipt number; the receipt says
who acted, on whose behalf and through what.

The journal lives in its own derived database on the same server. Its six tables
are framework Entities in the `change_log` binding and mount with their full
collection chains when `CHANGE_LOG` is enabled. The binding uses schema index 1
and row connection 0; see [The Database An Entity Lives In](../orm/entity.md#the-database-an-entity-lives-in).
Triggers write five of them, including both dictionaries; the framework writes
the receipt in the process executing the action.

Triggers are files, and the database holds exactly what those files say.

## What An Entity Declares

`Entity::_journaled = true` puts its mounted table under the journal. The inherited
default is `false`. `Entity::_journalSecrets` is a list of column names, and
`Entity::_journalNoise` maps each column to a non-empty reason the screen shows.
Each live column of a journaled table has exactly one mode:

| Mode | What is written | Where it comes from |
|---|---|---|
| Value | Old → new | Explicitly in `_piiNotPersonal` and not binary |
| Personal | Only the fact that it changed, no value | The Entity's `_pii`; all remaining columns of a `PURGE` table |
| Secret — hashes, keys, codes | Nothing, neither value nor fact | `_journalSecrets` |
| Noisy — last activity, sign-in time, counters, the `updated_at` stamp | Nothing; an update touching only noisy columns is not written at all | `_journalNoise`, with a reason for each column |
| Binary | Only the fact | SQL `binary`, `varbinary`, `blob` or `bit` family, after a non-personal verdict |
| Written by a custom trigger | Old → new; only the fact for a personal or binary column | The header of the custom trigger that writes it |
| Record key | The row's identity in the journal, not a field of it | The live primary key |

A column left without a mode keeps the node from starting, naming the table and
column, just as the personal-data coverage gate does. The same refusal catches a
missing primary key, a personal/secret/noisy key, an unknown secret or noise column,
their overlap, or an empty noise reason. It reads the live SQL schema, including
columns the ORM does not map, when the journal connection is configured. A table
with no Entity cannot opt in through this declaration.

The framework tables under the journal are `hilos_user`, `hilos_identity`,
`hilos_second_factor`, `hilos_setting`, `hilos_moderation_rule`,
`hilos_contact_block` and `hilos_contact`. A declared table the project's
database does not have is skipped: the coverage gate and the generator judge
only live tables, so `hilos_moderation_rule` is journaled only where a project
has taken `MODERATION`, and `hilos_contact_block` and `hilos_contact` are
journaled only where a project has taken `CONTACTS`. A secret is declared
separately from its anonymization strategy: `NULLIFY` can describe data that is
not a secret, and `hilos_second_factor` is purged whole. Its key still
identifies a row, while every non-key, non-secret, non-noisy column is journaled
only as a fact.

In a demo, journal what a person changes by a decision, not the stream.
A demo that declares `HilosFeature::CHANGE_LOG` journals every framework table
above that its database holds — `hilos_moderation_rule` arrives only with
`MODERATION`, and `hilos_contact_block` and `hilos_contact` arrive only with
`CONTACTS` — and each of its own tables whose Entity sets `_journaled = true`,
such as chat's `bot`. The demo's README describes which tables it journals.
`JOURNALED_TABLES` in its `ChangeLogActivationIntegrationTest`, where the demo has
one, holds the same list. This document keeps no per-demo inventory.
Messages, events, attachments, guests and rename histories stay outside the
journal. Quotes and votes are streams, not decisions.

What `HilosFeature::CHANGE_LOG` requires — its pages, browser tables and
page-table bindings, the section agent, its CLI command and the journal's
schema unit — is `ChangeLogFeature::requirements()`. Startup refuses a missing
page, table, binding or agent; the project's topology test checks the command
and the schema unit. The activation steps are *change_log — the Change Log
section* in [admin-feature-scaffold.md](admin-feature-scaffold.md). It mounts
no runtime state and depends on no Backup feature. Its derived schema follows
the primary migration track. The schema check looks for the six journal tables
and the batch table in the derived database.

## What A Trigger Writes

- An insert records the fact that the row was created; its values are in the row
  itself.
- An update records only columns that actually changed, old → new; a personal
  column contributes only the fact, a secret contributes nothing, and an update
  of noisy columns alone produces no journal row.
- A delete records a snapshot without personal or secret values, keeping the
  column modes above.
- Values follow the real column type in the live database — the ORM does not
  know lengths: numbers, short strings and dates fit in the journal row; long
  text and JSON go into a neighboring journal table.
- A field-change row can carry the exact, case-sensitive name of a custom
  trigger in `custom_trigger_name`. A missing name is stored as `NULL`.
- A bridge insert or delete is a create or delete in the bridge table's own
  history. Showing a link in the history of both ends is deferred until the
  first leaf that introduces a real journaled bridge table (owner, 2026-10-13;
  HIL-1453 interview). That leaf implements it; HIL-1453 introduces no such table.
- A write without a receipt is allowed and produces a journal row with a NULL
  receipt number. The feed read returns one row per changed record and table
  history includes it. The feed's core view model labels its actor “Unknown”
  and explains “Changed past the application — no receipt” without a channel
  or an action.

The journal row commits and rolls back with the write it describes: a trigger
runs inside its statement's transaction, and both databases are on the same
server.

## The Receipt

One action has one receipt: who is at the keyboard, on whose behalf, the session,
the channel, the action, the agent, the source and the time. The framework
creates it in the process executing the action, before the handler or migration
SQL file; creation is not handed to the journal agent. The receipt collection
creates the row during that action, on the web, agent, CLI, cron, MCP and migration
channels. `JournalReceiptScope` writes no journal-row SQL of its own. It calls
the receipt actions `createReceipt`, `adjustHandovers`, `deleteIfEmpty` and
`deleteEmptyMigrationReceipt`.
A receipt INSERT that fails with a lost link is resolved by looking up the row
by the values it sent. Any other INSERT failure refuses the operation at once,
with no lookup and no retry. One row found is the receipt, and the operation
goes on. No row found is taken to mean the INSERT has not landed: it is sent
once more over the new link. That retry is the only one: if it loses the link
or fails too, the operation is refused. Two identical rows, or a database that
does not answer the lookup, fail the operation without running the work. One
remainder stays: an INSERT the server commits after the lookup leaves an empty
receipt behind. A receipt that writes a local hold also leaves that hold, and
nothing releases it; a migration receipt writes none.

Under impersonation the administrator is at the keyboard and the session's
person is the one on whose behalf the action runs. That is already the session's
answer: `Session::userAtKeyboard()` in
`framework/backend/Database/Object/Item/Session.php`.

| Channel value | Who | Agent | Source | Implementation |
|---|---|---|---|---|
| `web` | The person; both people under impersonation | The page's agent; the agent that wrote, when the page handed the write over | The session | `PageSignalRouter` around the accepted synchronous handler |
| `migration` | Empty | None — the migration runner | The migration file | `Migration` around one SQL file |
| `agent` | Empty, shown as “System” | The initiating agent; the actual writer after handover | The initiating agent's id | Explicit `JournalReceiptScope::run()` around one autonomous operation |
| `cli` | Empty | The executing agent | The command's name and its declared address fields; never a value it was given | `WorkerManager` around the agent's `onSignalCommand()` |
| `cron` | Empty | The initiating agent; the actual writer after handover | The rule name and its schedule expression | Worker CRON dispatch and explicit scopes around local scheduled work |
| `mcp` | The person, or empty for a guest | The operation's executor; the actual writer after handover | `tool` and the operation's name, or `tool run_change` / `tool run_delete` when it went through that runner | `McpOperationDelivery` around one admitted change or deletion. See [Site MCP](site-mcp.md#the-change-receipt) |

The CLI command channel has no person by design; see
[Who may call a command — nobody is asked](command-server.md#who-may-call-a-command--nobody-is-asked).

A CLI receipt scope opens in the worker once the command payload is parsed, and
covers one `onSignalCommand()` call. Its action is the command's wire name, and
its source is the command's name plus any receipt address fields declared by the
command's topology (`AgentCommandConfigKey::ADDRESS`, see
[Wiring a command](command-server.md#wiring-a-command)); by default it carries
only the command name. The source never carries a value the command was given to
write, and is truncated to 512 characters. A command handed on to another agent
stays under that one receipt (join). Commands the master answers itself,
`cli-offline-write` commands and `daemon-spawned` children write without a `cli`
receipt; migrations write under a receipt of their own.


The action is the name the server knows — `bot.update`, `settings.set` — not the
button's label.

Set `@hilos_receipt` before the write and clear it afterward:

```sql
SET @hilos_receipt = <number>;
-- The write runs here.
SET @hilos_receipt = NULL;
```

A worker shares its connection among agents and reconnects silently. Leaving a
receipt number on it would attribute the next write to the wrong person. An
empty variable means an empty receipt number in the journal. `Database::connect()`
also installs the active number on a replacement primary link before a replayed
statement; it never sets it on the journal connection. A failed clear closes
the primary link, so the next handler cannot inherit its value.

Every application `JournalReceiptScope::run()` inserts its receipt with one
local hold before calling the handler. When the callback exits, the scope
restores the surrounding receipt stamp and applies one atomic delta to the
stored counter, adding outgoing handovers and releasing the local hold. The
outgoing frames leave the queue after this close. Each recipient releases its
incoming hold when its handler finishes. A local cron attempt holds its receipt
until its last part has returned. Empty receipts are deleted only once their
holds are released. A lost frame, worker or failed conclusion can leave a hold
behind under the existing orphan policy. The Feed requires at least one journal
entry.

The collection layer owns atomic changes to `open_handovers` and deletion
conditioned on both no journal rows and no holders. The counter changes by a
SQL expression on the stored column; do not write back a counter computed from
a process's cached receipt. An empty receipt is removed by one conditional
DELETE.
This preserves the join, local hold and completion rules, and that SQL lives in
the ORM; it does not turn a receipt into a transaction.

A web scope starts after the action guards and ends before the success or deferred
ack. It stores the acting administrator and impersonated person separately, and
stores only the session number as source. A migration scope covers one up, down
or retry SQL file. Files before the receipt table exists run without one. A file
that creates, drops or replaces that table also runs without one, including a retry
of its partially applied creation. Files also run without a receipt while that
table's `created_at` is not yet `BIGINT`: the current writer cannot stamp a legacy
`DATETIME` row. A file cannot create a receipt in a table it is building, replacing
or removing. The migration's failed marker stays outside the scope.

The application uses `Hilos::$db->changeLogReceipts`. Before the facade is
initialized, a migration takes a separate instance of that same collection,
`ChangeLogReceipts::forMigration()`, for the one call. The factory does not
call `Hilos::init` and does not assign `Hilos::$db`. Offline migration scopes
insert without a local hold and their empty-receipt cleanup does not name
`open_handovers`, which is absent from early schemas. When the journal is
configured, `Hilos::$db` is null and the channel is not migration,
bookkeeping throws `DatabaseException`; the migration factory does not stand
in for a business channel. When the journal is not configured, the scope calls
the callback at once.

A page action whose write is handed to another agent keeps one receipt with the
person and the writing agent. Its number travels in `AgentSignalData` as `receipt`;
the recipient handles the frame inside `JournalReceiptScope::join()`. The journal
database is shared, so the same number applies when the recipient is on another
node. Only a write during the handed-over frame belongs to the person's receipt.
`JournalReceiptScope::runExistingReceipt()` reads the stored receipt for its
hold lifecycle, but neither counts journal rows nor attributes the writer. On
completion it applies only the net handover delta — outgoing frames minus one
when `join()` releases the incoming frame — under the scoped runner, then keeps
the existing cleanup. `runPart()` does not consume the local hold. The conditional
`NOT EXISTS` in empty-receipt deletion remains a lifecycle check, not attribution.

Business-row frames for created, updated and deleted rows carry `receiptId` and
`writerAgentId`. `receiptId` is the current journal receipt or null outside one;
`writerAgentId` is the current agent ID under that receipt, or null when there
is no receipt or active agent. Both values are captured as the ORM queues the
frame, before `afterCommit()`, and that snapshot is preserved through commit
and peer forwarding. The writer ID names the agent active at the write, not the
frame emitter or its recipient.
This is the ORM change frame, distinct from the existing
`AgentSignalData::receipt` handover field; it is delivered only to subscribers,
without a broadcast.

`AbstractHilosChangeLogAgent::readDbCollections()` adds every mounted journaled
business collection to its inherited reads through `JournaledTables::mounted()`.
The worker registers that computed interest before creating the agent; see
[Who Reads The Declaration, And When](truth-source.md#who-reads-the-declaration-and-when).
The agent's `onSignalDbSyncCreated()`, `onSignalDbSyncUpdated()` and
`onSignalDbSyncDeleted()` share `recordWriterFromDbSync()`. It accepts only a
positive `receiptId`, a nonempty `writerAgentId` and a collection whose mounted
Entity is journaled. Missing metadata, unmounted or nonjournaled collections,
all six journal collections themselves, clear and rehydrate produce no
attribution. The writer comes from the payload, never the transport source,
emitter or receiving agent. An `HilosException` is logged once for that delivery;
this best-effort bookkeeping does not change the completed business result.

When `CHANGE_LOG` is enabled, the framework requests the registered
`HILOS_CHANGE_LOG` agent from the leader's singleton hook. The hook queues the
existing `INITIAL_AGENTS_START` signal, then directly requests the journal before
the queued bootstrap signal is routed. This path applies only to an agent
registered as `CLUSTER` + `LEADER`, and its daemon requires a monopolistic worker.
The worker registers the computed database read interest before creating the
agent and reports `agent_started` after that registration, so the master treats
the successful start as ready to receive eligible database sync. A thrown
lifecycle start failure is logged and contained as `AGENT_START`; the request
still goes through the ordinary start gates. This path adds no replay or
delivery/order guarantee, and journal bookkeeping does not change the completed
business result.

The receiver calls
`Hilos::$db->changeLogReceipts->actions->recordWriter(int $receiptId, string $writerAgentId): void`
under its `Update` claim. This is the narrow exception to the known-key
item-action rule: indexing this cacheless collection would SELECT the receipt,
while attribution must not read it. The collection action and its Object
collection both guard `Update`; the SQL stays inside the existing ORM chain,
not in an agent or a service. This is receipt attribution only, not a general
`updateById` API or an alternative for other entities' known-key item actions.

The Object collection checks `Database::assertCanWrite()` and executes one
parameterized UPDATE on its binding's row connection, using the mounted Entity's
table and column constants. It sets only `agent`, by the global receipt id,
with a null-safe inequality and `tryReconnect: false`. There is no SELECT or
INSERT: a missing receipt or an equal writer affects no row and returns without
an announcement. The action changes neither `created_at`, the handover counter
nor any other column, and does not rewrite previously returned cacheless snapshots.

A changed receipt publishes one existing `DB_SYNC_UPDATED` and one
`SourceChange::dbUpdated`, with `idString = (string) $receiptId`,
`row = ['agent' => $writerAgentId]` and `previous = []`: the former value was not
read. Both follow normal after-commit and rollback behavior. Mutation origin and
request id, and the DB-sync receipt and writer metadata, come from the current
execution context; the incoming business fact's metadata is not copied. With no
current receipt the outgoing receipt and writer metadata are null. The receipt
update cannot feed back into attribution because its Entity is not journaled.

Attribution follows delivered facts, with no retry, deduplication or global write
order guarantee. A lost frame can leave the initiating agent on the receipt.
Raw SQL and migrations produce no new ORM notification. A vanished receipt stays
absent. The attribution agent calculates no journal row numbers or times;
the feed reads those rows from the database. Both former journal `COUNT` queries
and the `countEntries`, `concludePart` and `concludeSql` attribution methods are
gone (HIL-1618).
For a committed ORM write that fires a custom trigger, see receipt attribution in
[The Owners Of The Rows It Touches](#the-owners-of-the-rows-it-touches).

An agent that writes later on its own uses its own receipt with the `agent`
channel for a concrete autonomous operation, such as sending a completed bot
result. A tick or timer by itself assigns no channel; work started by a fired
cron rule uses `cron`, including a rule the agent checks locally. Wrap the
concrete autonomous work in `JournalReceiptScope::run()` with
`JournalReceiptData::agent($action, $this->getId())`, not every tick or the wait
for an asynchronous result. The action is the autonomous operation's code name,
such as `bot_message`; actor, subject and session stay NULL. The source stays
the initiating agent's id when work is handed over, while the agent becomes the
writer reported by delivered journaled business-row facts. BotAgent opens its
scope only for a ready, nonempty message sent to ChatAgent. The message stream
stays outside the journal. When the recipient closes the handover, delete the
receipt only if it is empty and all holds have been released. When ChatAgent
inserts the bot's message, the counter trigger increments `bot.message_count`.
The journal records the increment under the original `bot_message` receipt,
which survives the handover.

### One Scheduled Attempt Across Parts

`JournalReceiptData::cron($ruleName, $cronExpression, $initiatorAgentId)` assigns
the `cron` channel with actor, subject and session NULL. The action is the rule's
name; the source is `ruleName (expression)`, captured when the attempt starts.
The daemon supplies the expression that fired in `CronSignalDTO::cronExpression`.
A legacy payload may omit it or carry NULL: then the source is only the rule
name, with no inferred schedule. Job parameters, user numbers and secrets do not
belong in the source. `created_at` is the receipt's creation time, and the agent
follows delivered journaled business-row facts from recipients and local parts,
under the best-effort rules above.

The worker parses the CRON payload before opening one scope around its cron
hook, the agent handler and the page dispatch. Their synchronous writes and
outgoing agent frames share that receipt. The daemon creates no receipt.
Local rules wrap only the scheduled operation. Different rules on the same
agent have separate attempts; a backlog continues its existing attempt rather
than starting another when the schedule matches again. A schedule edited between
parts does not change the source of the attempt already in progress.

For work spanning ticks, `JournalReceiptScope::start($data)` creates the receipt
with one local `open_handovers` hold. `runPart($id, $agentId, $callback)` installs
it in the scope stack and on the primary connection only while the part runs,
then restores the previous receipt and active connection index. It accounts for
outgoing frames without consuming the local hold. The caller keeps the id in
memory and calls `finish($id)` once on completion, failure or stop, then clears
its field. When `finish()` meets a dead primary link, the hold stays; finish
does not open a new link to apply the decrement. Each part's business
transaction ends inside its handler; the receipt neither extends a transaction
across ticks nor makes the whole attempt atomic.

An accepted scheduled backup CREATE already inside the worker's CRON scope uses
`retainCurrent()` to hold that same id for its later parts. The hold is published
when the retaining dispatch closes, so release it only after that scope has
returned. Backup polling likewise closes its `runPart()` before releasing the
hold or starting a queued manual CREATE. Manual CREATE, RESTORE, shipping,
directory checks and operator work do not inherit the scheduled attempt's id.
The external backup children receive no receipt through arguments or environment;
their migrations keep their own migration receipts. Log rotation uses `cron`
only when its cron axis fires; size or age alone assigns no cron receipt.
File-only work produces no journal row and no visible receipt.

After a failed attempt the next attempt gets a new id. A backup supervisor tick
that throws releases its receipt hold but keeps the accepted CREATE's rule and
expression while its child remains active. The worker keeps that agent, so its
next poll opens a new receipt with that original cron source before continuing
the same child. A failed receipt creation does not run the poll. This does not
replay earlier writes or restart the child. Completing or stopping the run
forgets its cron origin; an error after the run was reset creates no new attempt.
A restart forgets the id and origin; there is no persistent resumption,
deduplication or exactly-once guarantee.
Without a configured journal connection, the callback still runs, `start()`
returns NULL and `finish(NULL)` does nothing. These scopes add no tables or
columns and do not make the files, verification, sessions or access-log tables
journaled: their writes are attributed only if the existing entity policy calls
for journal rows.

When a person has been erased, the soft reference keeps their number. Receipt
and history snapshots return the current name when the row still exists and
`Deleted user #N` when it does not. The screen presents that label with an
explanation that the receipt keeps the deleted person's number.

## Where The Journal Lives

The journal has its own database on the same MariaDB server — a trigger cannot
write to another server.

Its name is the main database's name plus `-change-log`: `hilos-demo-chat` becomes
`hilos-demo-chat-change-log`, and `hilos-framework-test-1` becomes
`hilos-framework-test-1-change-log`.

The name cannot be one constant shared by all installations: integration tests
have [a database per piece](../testing/full-run.md), named by
`scripts/framework-pieces.php`. The separator is a hyphen because an underscore
in a database name in `GRANT` is a wildcard for one character.

The journal has no foreign keys onto data rows: otherwise deleting a row would
either be refused or erase its history. The four append-only tables have monthly
partitions over signed `BIGINT` epoch-ms `created_at`, with numeric boundaries
at the next month's start in UTC and `p_future` catching writes after the
prepared window. The project migration creates `p_future`; before `Hilos::init`,
a journal-enabled project's Docker bootstrap extends the current month and the
following 24 under the primary database's `hilos_migration_claim`, through its
`postMigration` hook. It runs no DDL when the window is
already complete. A node that runs past it keeps writing to `p_future`; its next
bootstrap reorganizes that partition and moves those rows into their months.

A receipt refers to a person softly, without a foreign key. MariaDB 11.4 does
not allow foreign keys on partitioned tables, and a batch brought back from
the archive could name a person who has been erased. See
[Foreign Keys Onto The Person](people-table.md#foreign-keys-onto-the-person).

The six tables are two stable dictionaries (`hilos_change_log_table`,
`hilos_change_log_field`) and four append-only tables: receipts
(`hilos_change_log_receipt`), one row per changed record (`hilos_change_log`),
one row per changed field (`hilos_change_log_change`), and long values
(`hilos_change_log_value`). The latter four have composite physical `PRIMARY KEY
(id,created_at)`. Their Object collections still use the numeric `id`, as a
string, for the logical Object key. No foreign keys point at a partitioned table.
The field dictionary alone has a foreign key to the table dictionary. The receipt
carries soft actor, subject and session numbers; the log carries a canonical
record key and nullable hash. Field rows distinguish inline, fact-only and long
values; their presence flags distinguish an absent side from SQL NULL.

The archive's batch table shares the derived database. It is unpartitioned,
unjournaled, and keyed by UTC receipt month in `YYYY-MM` form. Its collection
uses the ordinary ORM row cache and supports whole-set reads.

The framework collection keys, Entities, Object collections and physical tables
are:

| `HilosDbContext` key | Entity / Object collection | Physical table | `_externalWriter` |
|---|---|---|---|
| `changeLogTables` | `ChangeLogTable` / `ChangeLogTables` | `hilos_change_log_table` | `true` |
| `changeLogFields` | `ChangeLogField` / `ChangeLogFields` | `hilos_change_log_field` | `true` |
| `changeLogReceipts` | `ChangeLogReceipt` / `ChangeLogReceipts` | `hilos_change_log_receipt` | `false` |
| `changeLogEntries` | `ChangeLogEntry` / `ChangeLogEntries` | `hilos_change_log` | `true` |
| `changeLogChanges` | `ChangeLogChange` / `ChangeLogChanges` | `hilos_change_log_change` | `true` |
| `changeLogValues` | `ChangeLogValue` / `ChangeLogValues` | `hilos_change_log_value` | `true` |
| `changeLogBatches` | `ChangeLogBatch` / `ChangeLogBatches` | `hilos_change_log_batch` | `false` |

The batch columns `file_version` and `file_sha256` record the active file's
version and its SHA-256 digest in 64 lowercase hexadecimal characters. Version
`0` means the batch has never had a file, and a `NULL` digest means it has no
active file. `open_receipts` holds the receipt numbers whose `open_handovers`
was positive in the batch snapshot, in ascending order. It defaults to an
empty JSON list.

`return_refusal` holds the code for a refused return, one of `file_missing`,
`file_damaged`, `file_schema` or `database`. `return_manifest_sha256` holds the
SHA-256 of the published list of return keys. A `NULL` digest means there is no
published list.

The journal database also holds `hilos_change_log_batch_return_chunk`, an
unpartitioned InnoDB table keyed by `(month, file_version, chunk_number)`.
Each chunk has ordered `(table, id, created_at)` keys in `keys_json` and the
SHA-256 of the corresponding file rows in `rows_sha256`. The table names come from
`ChangeLogPartitions::TABLES`. Both numbers in a key are exact decimal strings
in JSON. The full digest covers the month, version, active file SHA-256, chunk
count and the ordered chunk numbers, keys and checksums. The stored keys
identify journal rows and carry no row contents or person IDs. The delta's
rollback checks for a published list before dropping any return storage.

The cluster `change_log_archive` directory holds batch files named
`<YYYY-MM>.v<N>.jsonl.gz`. The month is in UTC, and `N` is the positive
file version for that month. A write uses the same name with `.part` appended
in the same directory. Publishing a finished file uses an exclusive link.
Each new version has its own filename, so earlier versions remain intact.

The gzip stream contains one JSON object per line. The header records the
`hilos-change-log-batch` format, format version `1`, month, file version and
`writtenAt` in Unix epoch milliseconds. Each table line names the physical
table and carries every live column by name. The four tables are
`hilos_change_log_receipt`, `hilos_change_log`, `hilos_change_log_change`, and
`hilos_change_log_value`. SQL nulls and integers use JSON nulls and numbers.
Text stays a string, and the binary `record_key_hash` uses lowercase
hexadecimal. An unsigned key above `PHP_INT_MAX` is written as an unquoted
decimal integer and read as an exact decimal string for SQL. The final `end`
object records the count for each of these tables, including zero counts.

Receipts appear in `(created_at, id)` order. Each receipt is followed by its
journal entries. Each entry is followed by its fields and each field by its
long value, when present. Entries without receipts follow all receipt groups
in `(created_at, id)` order, with the same field and value layout. A field
belongs to an entry by `(log_id, created_at)`, and a long value belongs to a
field by `(change_id, created_at)`.

All seven Entities declare `_journaled = false` and `_setVia = Entity::SET_STANDALONE`.
The five trigger-written collections refuse ORM writes; the receipt is written by
the framework. The aggregate `change_log` schema unit uses
`FrameworkSchemaCatalog::CHANGE_LOG_TABLES`, which lists the six journal tables
in creation order followed by the batch and return chunk tables. The aggregate
DDL stubs keep the four partition declarations on the journal tables. Each
Entity carries its personal-data verdict under schema index 1. The unmapped
return chunk table carries its verdict there through
`ChangeLogArchiveTablesWithoutEntity` when the journal is mounted. See
[The personal-data verdict](../orm/entity.md#the-personal-data-verdict).

A project carrying `CHANGE_LOG` provisions the derived database and grants the
app access to it before starting. Its `Database::openConnections()` configures
and connects index 1 through `ChangeLogDatabase` after the primary connection,
and `Database::initialize()` reads the primary schema only after both
connections, before the `if ($initHilos)` branch. Only the primary schema is
initialized, and the primary connection stays active. This ordering also covers
a direct CLI or worker entry, since both go through `initialize()`, so Hilos
sees the journal configuration when it checks column coverage.

Every demo's fresh local volume, test tmpfs or cluster data directory runs
`init-change-log.sh` and grants the app access to exactly the derived database;
on a Galera cluster only the first data node's directory does, and the second
receives the journal by copy.
The binance-btc-tracker, ecommerce-shop and online-testing cluster stands each
use one ordinary MariaDB 11.4 server, holding both primary and journal.
Before updating an existing ordinary MariaDB data
directory, run its repeatable root provisioning script. Provisioning
creates a missing database and grants access without clearing existing data.
It uses the same `MYSQL_DATABASE`, `MYSQL_USER` and `MYSQL_ROOT_PASSWORD`; no
journal-specific environment keys are needed. First run `up -d` for the MariaDB
service from the new release: a container created before the script was mounted
does not have it, and `up -d` recreates the container with the mount on the same
data directory. From the repository root, chat is:

```bash
docker compose -f demo/chat/docker/docker-compose.local.yml exec mysql-local \
  /usr/local/bin/provision-change-log.sh
```

For each other demo, use `demo/<demo>/docker/docker-compose.local.yml` and its
service key, `<demo>-mysql-local`. Local volumes stay in place; the test
database remains tmpfs. Dev compose with an external database adds no MariaDB
service.

The binance-btc-tracker, ecommerce-shop and online-testing cluster compose
files mount the same pair of scripts at
`/docker-entrypoint-initdb.d/init-change-log.sh` and
`/usr/local/bin/provision-change-log.sh`. Use the cluster compose file and
`<demo>-cluster-mysql` service for binance-btc-tracker, ecommerce-shop and
online-testing. Repeating provisioning and restarting on the same ordinary
MariaDB directory preserve both databases. Stop an older cluster compose
without `--volumes` before replacing it, so removed replica/proxy/member
containers do not remain. Online-testing starts on a new disposable directory;
its old Galera directories stay untouched, with no automatic transfer or reuse
as ordinary MariaDB data. Exact paths and commands are in the demo READMEs.

On Galera and primary/replica, create the journal database, its grant and
triggers once through the replicating path, not through independent
`CREATE`/`GRANT`/`TRIGGER` statements on every server. Roblox's two-data-node
Galera follows this path: the journal database and its grant are created by the
initialization of the first data node alone, and the second receives them with
its full copy (SST); an existing catalog gets them from
`provision-change-log.sh` run on one data node, which Galera replicates.
File-gallery-manager's primary/replica follows it. Its primary alone runs
`init-change-log.sh` on a fresh data directory and
`provision-change-log.sh` for an existing catalog; the journal database and
application grant replicate to the read-only replica. Concert-tickets'
three-data-node Galera follows this path: galera1 alone creates them, galera2
and galera3 receive them with their full copy.

When binary logging is enabled, the application user can install journal
triggers only with `log_bin_trust_function_creators=1`; without it, MariaDB
refuses `CREATE TRIGGER` with error 1419.

An external MariaDB operator does the same two statements, with the actual
main name, app user and host. Escape `_` and `%` in the database part of the
`GRANT` identifier because MariaDB treats them as patterns there:

```sql
CREATE DATABASE IF NOT EXISTS `<main>-change-log`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
GRANT ALL PRIVILEGES ON `<escaped-main>-change-log`.* TO '<app-user>'@'<app-host>';
```

Without the schema or its grant, connection 1 refuses startup and names the
needed database. For catalog-initialized projects, run `db:framework:pull` and
apply its generated pairs through the primary project migrator, following the
[migration canon](../orm/migrations.md#framework-tables-in-a-project-hil-1326).
The `change_log` unit keeps the aggregate `create_hilos_change_log.sql` and its
down file intact, using `{{change_log_database}}` for the derived schema.
The earlier primary migrations already brought that six-table form:
039 in binance-btc-tracker, 038 in ecommerce-shop, 051 in tasks, 038 in
online-testing and 051 in polls. Each creates the same six tables, including
`open_handovers`, and its down file refuses any nonempty journal table. There
is no second migration journal or bookkeeping table on connection 1.

Migration 085 in chat's primary track creates the six tables in that schema
and drops the April tables from the primary database only when all four are
empty; down checks every new table before restoring the April form. Applied
migration 016 stays unchanged.

The framework's `test:db:reset` checks the TestOnly guard before any DDL. For a
facade declaring `CHANGE_LOG`, it validates the derived name, recreates both
databases on its existing server-level connection before applying primary
migrations, applies seeds, then configures and connects the journal and prepares
partitions through `ChangeLogPartitions::ensure()`. An empty primary env name
uses the command's existing test default before deriving the journal name.
The command finishes with the primary connection active. A facade without the
feature resets only the primary database and leaves every secondary database
untouched; no project reset subclass is needed. Database DROP/CREATE stays in
this existing offline command, outside the Entity/DbCollection row API.
By default the journal stays in the database forever. See [The Archive](#the-archive)
for the retention term and the rules for moving months out and returning them.
`test:db:reset` empties the archive directory before it drops the pair (the batch
rows go with the journal database), keeps `.gitignore`, `.gitkeep` and the cluster
directory marker, and refuses before the DROP on a missing FS context, a missing
or `NODE` registration, or a path it cannot remove.

The backup creator dumps both configured connections. It records the primary
migration level for the derived journal connection as well: asking the migrator
for a level on connection 1 would create its framework tables there. Restore
imports the pair and migrates only the data database: its primary track also
moves the journal schema. An installation with the journal refuses an archive
without connection 1 before the first import, because the journal must roll
back with the data.

Partitions, provisioning, schema DDL, trigger generation and installation,
reset, dump/import, the primary migration chain, and archive month transfer
remain infrastructure outside the Entity/DbCollection row API. Trigger-owned
journal rows have no application writer; receipts move through the same archive
path, which admits only the archive batch owner. Named-database collections do
not replace these mechanisms or change the data-plus-journal backup pair and its
restore gates.

The `hilos_change_log` section agent remains one cluster agent in a monopolistic
worker. With `CHANGE_LOG` enabled, the framework's leader lifecycle starts the
`CLUSTER` + `LEADER` registrations for the section agent and the
`hilos_change_log_archiver` archive owner directly. Both start outside the
project's `INITIAL_AGENTS_START` list. Change Log pages and tables read through
typed collection APIs on `Hilos::$db`, including the overview, table
catalog/detail, history, feed and receipt/entry reads below. The separate
database is not a permanent reason to bypass the ORM.

**The April placeholder is not the model.** The applied
`demo/chat/backend/Database/Migration/Schema/016_create_hilos_change_log.sql`
remains as history. Its temporary personal-data verdicts on connection 0 are
gone: archives from before migration 085 lack connection 1 and are refused,
and 085 refuses nonempty April tables before removing them.

That shape describes a person number on every row, retention cleanup,
`track_values`, foreign keys, and an administrator's dry run. It is superseded,
not a worked example to copy. The framework stub now holds the six-table form;
the receipt scope replaces the old attribution shape.

## The Archive

By the owner's decisions of 2026-11-22 and 2026-11-29, keep the journal in the
database forever by default. See [Retention](#retention) for keeping rows for a
term, [Moving A Month Out](#moving-a-month-out) for archiving older months, and
[Returning A Month](#returning-a-month) for bringing them back on request.
Here “the archive” means the journal's archive, and a backup's file is a “copy.”

### Retention

- The journal has one setting for its retention term and defaults to forever.
- Apply the current retention term on every node through ordinary settings
  synchronization, without a restart.
- Switching to forever stops new nightly transfers and keeps all batches already
  in the archive listed and available to return.

### A Batch Is The Month Of Its Receipts

A receipt's `created_at` is the moment it opens in `JournalReceiptScope::run()`
or `JournalReceiptScope::start()`. A change's `created_at` is the moment its
trigger fires, as generated by `JournalTriggerRenderer`. A scheduled attempt
across parts, a handover, or a write across midnight can put a receipt and its
changes in different months. See
[One Scheduled Attempt Across Parts](#one-scheduled-attempt-across-parts).

The transfer reads one repeatable-read snapshot on the journal's ORM row
connection. It selects receipts opened in the named UTC month and all entries
under them, including entries written in another month, with their changes and
long values. Entries with no receipt number and entries naming an already
archived open receipt are selected by their own UTC moment. A receipt still in
the database keeps its entries together. The same snapshot records the ids
whose `open_handovers` is positive, even if a handler releases a hold while
the file is being written. The batch records these ids in ascending numeric
order. A held receipt outside the PHP integer range refuses the transfer before
publication because the batch metadata holds a list of PHP integers. The value
scan pages keys in snapshot order and fetches each matching `LONGTEXT` row by
its unique `(change_id, created_at)` key. Its payload memory scales with the
largest individual value row.

The entry count is the number of `hilos_change_log` rows. The estimated database
weight uses each table's selected row count times its average data and index
bytes per row. When its row estimate is zero, use the selected values' bytes.

### The Owner And Its Directory

- The archive owner runs once per cluster in a
  [monopolistic worker](../agent-system/monopolistic-agent.md). The framework's
  leader lifecycle starts it alongside the section agent and handles each start
  failure independently.
  A transfer can block for minutes, so running it in the section agent would
  leave the section's pages unanswered.
- Each transfer portion takes a separate worker watchdog declaration through the
  archive owner's long operation executor. Each SHA-256 pass updates one digest
  in declarations that read up to 4 MiB of compressed bytes. Listing interrupted
  months takes its own declaration before the recovery scan.
  Return verification and cleanup, insertion, and undo also use separate
  watchdog declarations for each portion.
- In a project with the journal, register the archive as a `$fs`
  [cluster directory](filesystem.md#node-or-cluster) and refuse startup if it is
  missing or configured as a node directory.
- On an installation with a registered archive directory, a restore uses it
  for the copy's active archive and keeps a sibling `superseded/` directory for
  displaced entries. No archive process reads or cleans `superseded/`, so its
  entries remain there. A restore cannot proceed when an entry to move already
  has a name in `superseded/`.
- The journal database stores one batch row per UTC receipt month taken for
  transfer. With no row, the month is wholly in the database and has never been
  archived. A row holds its state (moving to the archive, in the archive,
  returning, or returned), the night-transfer protection flag, the journal entry
  count, the weight in database bytes, and the archive file size once present.
  A full backup carries those rows in the journal database's SQL.
  See [In A Backup](#in-a-backup).
  For a returned batch's protection, see [Returning A Month](#returning-a-month).
- The section agent reads the batches. It serves the Archive tab. The archive
  owner is their only writer.
  Its `OWNS_DB` claim grants `Add`, `Update`, and `Remove` and provides its reader interest.
- Every change of a batch's state passes one cross-process boundary: a
  transfer, accepting a return, attempting a return, recovery, changing night
  protection, and the test-only forget. The owner holds it from the first
  state read to the last write of each operation. A full backup holds it while
  it reads the batch list and takes the journal's SQL. An exclusive holder can
  find a persisted `returning` request awaiting work or a transitional state
  left by an interrupted attempt.
  The boundary is never waited for inside an agent. When another process holds
  it, the change does not start, the month keeps its state, and the caller
  tries again later; this is not a failure of the month. The test-only forget
  answers such a request with the refusal
  `Change log archive boundary is held; try again`, and the e2e cleanup asks
  again.
  The boundary is an advisory lock on a service file in the cluster archive
  directory, released with its descriptor on every outcome and when the process
  dies, so the shared volume must carry `flock` between nodes
  ([One Disk In This Version](filesystem.md#one-disk-in-this-version)).
- Before a `FULL` copy takes the journal's SQL, the backup asks the owner to
  bring the archive to a whole state. The owner runs its recovery of both kinds,
  reads the batches afresh, and answers the attempt: `ready` when no batch is
  left moving, or `stuck` with the first UTC month this recovery established it
  cannot finish and the read still finds moving — a transfer whose file cannot
  be read. A month left moving for any other reason — another process holds
  the boundary, the return is to be retried, or the database failed for now —
  gets no answer while the attempt can still wait, and the backup asks again
  with the same request at a fixed pace. Such a cause can last: a return has no
  final outcome of its own (one whose file cannot be read is refused back to
  `archived`), yet its retry can fail the same way on every pass. So once the
  attempt's deadline — the start its id carries plus `BACKUP_TIMEOUT` — is
  closer than two of those intervals, the next request would come too late, and
  the owner answers `stuck` with the first UTC month still moving. When the
  fresh read fails or the deadline cannot be read, the owner does not answer.
  It answers each request afresh, keeping nothing between them.
- Keep archived batches indefinitely, with no deletion through retention or a
  button. Only the test-only
  [`test:change-log:forget`](../cli/commands.md#change-log-month-forgetting-command)
  removes batch rows, behind the non-production gate. It cleans up one past UTC
  receipt month, including its live entries and archive files.

### Moving A Month Out

The archive owner transfers a named month earlier than the current UTC month.
An empty snapshot produces no batch row or published file. A new transfer
writes a temporary file from the rows in the snapshot and closes the snapshot.
It hashes the temporary file, verifies its structure, row counts and live
columns, and compares its digest again before publishing it under its versioned
name without replacement. It records
that version, digest, weights, entry count and open receipts on a batch row in
`transferring`. Until that row is recorded, all selected rows remain in the
database. Retrying an unrecorded version discards its temporary or orphaned
file. A later transfer of an unprotected returned month publishes the next
version and retains the previous file.

The published digest is checked against the batch row before deleting any
keys. A deletion transaction removes only the recorded `(id, created_at)`
keys. An operation that fits in one portion commits whole. A larger operation
can span portions and keeps each parent until its children are removed. The owner marks the batch `archived` after the last commit.
These deletes leave the partition layout to `ChangeLogPartitions::ensure()`.

Physical file transfer is infrastructure outside row-level ORM, like backup.
Trigger-owned journal rows have no ORM writer. Before deletion the mover
checks the owner's `Update` right on batches and the journal connection's write
gate. Batch metadata uses ordinary ORM actions and DB sync.

Until the first deletion commit, the month remains whole in the database. After
a deletion commit, the `transferring` row and verified file support recovery.
A retry verifies structure and digest and reapplies the same keys safely. It
accepts the same previous column set as a return. If
recovery finds the file absent or damaged, deletion for that month does not
proceed: the batch stays `transferring`, and the archive owner logs the month
and reason before continuing with the remaining batches. The owner's first tick
makes one recovery pass after each start. When a nightly transfer fails, any rows
still in the database remain there. The owner logs the month and reason on its
node and retries the month the next night. The Daemon section's Cron table shows
the rule's last and next runs. Transfer failures appear in the node log, available
in the Logs section.

Entries committed after the snapshot stay in the database at their own moment.
In Vue, React and Angular, Feed, table history and entry detail identify a later
change whose receipt is in the archive.

### The Nightly Transfer

- The archive owner holds one framework [cron rule](daemon-lifecycle.md#cron)
  per cluster. `hilos_change_log_transfer` uses `30 4 * * *`, which runs at 04:30
  in the project time zone. If return work crosses that minute, the owner
  still opens one nightly pass after the return attempt.
- Eligibility uses UTC month boundaries. With a one-year term, November 2025
  becomes eligible on December 1, 2026 at 00:00 UTC.
  `ChangeLogNightlyTransfer::firstDueMonth()` stops reading the journal at the
  first eligible month. `dueMonths()` reads the full list for the retention
  preview described in [What The Screens See](#what-the-screens-see), using
  the same rule.
- The first tick of a nightly pass resumes interrupted transfers under any
  retention term, including forever. Once the interrupted batches are listed,
  an ordinary batch failure is logged with its month and reason and recovery
  continues with the remaining batches. A wiring refusal propagates, and a
  failure reading the list ends recovery for that tick.
  A batch behind a held [boundary](#the-owner-and-its-directory) is not a
  failure: later ticks never select a month in transfer, so it waits for the
  next recovery — after a start, on a later night, or for a full backup's
  prepare request.
- Later ticks move at most one eligible month each, oldest first. The owner
  rereads retention and batch facts before selecting each month, skips months
  that failed in this pass, and closes the pass when retention is forever or
  no eligible months remain. The next night retries failed transfers.
  A month the pass selected and found behind a held
  [boundary](#the-owner-and-its-directory) is not a failure either: the pass
  closes, and the next night tries the month again. The line that closes it is a
  warning. A full backup holding the boundary for the journal's SQL at the time
  of the nightly pass keeps the months from leaving that night; with a schedule
  that does so every night they never leave, so the backup schedule and the pass
  must not overlap.

### Returning A Month

- The Archive page accepts a tracked `hilos_change_log_batch_return` action
  with `{month}` in UTC `YYYY-MM` form. It checks the current batch and the
  months in transit before sending the request to the archive owner. The
  owner repeats the check under the archive boundary. Both use the following
  refusal messages.
  - `Month {month} is not in the archive`
  - `Month {month} is moving to the archive`
  - `Month {month} is already returning to the database`
  - `Month {month} is already in the database`
  - `Month {other} is still on its way: return another month when it is done`
- Accept one month at a time. The owner sets `returning`, clears the previous
  refusal and leaves the manifest digest null in one write. It answers the
  page with `Month {month} is returning to the database`, which confirms
  acceptance. If a copy holds the boundary, the reply is
  `The archive is being backed up: return month {month} when the backup is done`.
  A database failure in acceptance yields
  `Month {month} could not start returning to the database: try again`, and the
  owner logs the cause.
- The worker dispatches the acceptance and DB sync before the owner can start
  recovery, return work or a nightly step. A backup preparation request in
  the same message batch uses the accepted month to decide whether to wait or
  report it as stuck. After dispatch, the owner processes the return before
  the nightly step. A temporary failure or held boundary leaves the return
  pending. The owner logs the cause and schedules another attempt after 60
  seconds. At the retry it checks the persisted state under the boundary, so
  a month settled by backup preparation keeps that outcome.
- Verify the active compressed file against the batch digest, month, version,
  entry count and live columns. The scan verifies the gzip trailer and all four
  table counts. Each table uses one column set throughout the file. Field change
  rows may use the previous set without `custom_trigger_name`. The scan saves
  each portion's ordered keys and content digest from the fields in the file.
  Once the entire scan succeeds, publish the manifest digest while the batch
  stays `returning`.
- Compare each file portion with its published keys and content digest before
  inserting its missing keys in one transaction. Each row keeps its original
  timestamp and partition placement, including changes in the following month.
  A field change from the previous column set gets the SQL default of `NULL` for
  `custom_trigger_name`. The original file and its published hashes stay valid.
  One transaction covers each operation that fits in a portion. Feed and history
  read the rows again as they return, and the archive file stays in place.
- Once the number of present rows matches the file count for each table, mark
  the batch returned, clear the manifest digest and protect it from the nightly
  transfer in one write. Sending it back lifts that protection. Returning it
  again restores protection.
- The Archive page accepts the administrator's tracked action
  `hilos_change_log_batch_send_back` with `{month}` in `YYYY-MM` form. It checks
  the persisted batch before asking the archive owner:
  - “Month {m} is not in the archive”
  - “Month {m} is moving to the archive”
  - “Month {m} is already in the archive”
  - “Month {m} is returning to the database: send it back when it is returned”
  - “Month {m} has already been sent back”

  The owner lifts night protection under the archive boundary in one write
  and replies during the request. The write needs no background work. If the
  backup holds the boundary, the owner says “The archive is being backed up:
  send month {m} back when the backup is done”. If the batch is no longer
  returned, it says “Only a returned month can be sent back”. If the write
  fails, it logs the cause and says “Month {m} could not be sent back: try again”.
  On acceptance the page's toast reflects the retention rule at submission,
  evaluated for the next nightly run:
  - “Month {m} leaves for the archive tonight”
  - “Month {m} leaves for the archive once it is older than the retention”
  - “Month {m} stays in the database while the journal is kept forever”
- Once protection is lifted, move the batch on the next nightly run for which
  the whole month is older than the retention term, leaving it in the database
  while retention is forever.
- After trying interrupted transfers on its first pass, the owner sweeps
  unpublished portions and resumes interrupted returns. A `returning` batch
  without a digest starts from file verification. A batch with a digest uses
  its verified manifest and original portion boundaries, skipping exact keys
  already present. Months still returning get another attempt after 60 seconds.
  A failed retry gives the next persisted month a turn.
- A refusal before publication leaves the archive rows untouched. A refusal
  after publication verifies the entire manifest against the active batch
  before deleting its exact keys in reverse portion order, with children before
  parents. The manifest suffices even when the file is lost. After successful
  undo, mark the batch archived, record the refusal code and clear the manifest
  digest in one write. A failed undo keeps the publication and returning state
  for another attempt. Unpublished portions are removed in bounded groups.
  The batch row carries the server's refusal words and the node log records
  the underlying failure.

### What The Screens See

- Feed, table history, entry and receipt details, and the Overview counters read
  directly from the database. Each Feed or history window shares a journal
  snapshot with its count and row position, and each detail shares a snapshot
  across its related reads. An open Feed or history window then takes the rows
  of later writes under a receipt live, from the journal agent; the details and
  the Overview counters are read again only when asked
  ([Reading The Journal](#reading-the-journal)).
- The journal snapshot supplies the archive batch map, the receipt's presence,
  and the change itself. A live receipt takes precedence, including during
  transfer and after return. If the receipt is absent and the batch lists it
  as open, the reader exposes the change with a null receipt ID and the batch's
  calendar month. Feed includes that change at its own time and excludes it
  from person and channel filters. A fresh request sees the committed facts
  without waiting for DB sync.
- In Vue, React and Angular, show a later change under an archived receipt in
  Feed and table history at the change's own time. Omit the receipt control and
  label the change with the archived receipt's month. In the entry detail
  modal, give the bare change an archived-receipt title and explain which
  month left for the archive.
- Use a standard Hilos table for the batches. Place it on the section's Archive
  tab. In an unfiltered window, show the empty-archive message only when there
  are no batches, including when retention is forever. Search or the returned-
  batches filter can produce the usual empty result.
- In the batches table, put `Weight` (`databaseBytes`) before `File size`
  (`fileBytes`); show an em dash (`—`) for File size until the file exists.
- Under the returned badge of a sent-back batch, show that it leaves for the
  archive when the retention rule allows it. Omit the send-back button.
- The Archive tab does not read the retention rule.
  Use the same two numbers in the Overview's “In archive” tile.
- Give the Overview an “In archive” tile and the retention rule.
  In the retention modal, use the nightly transfer's own rule to count the
  batches leaving tonight. The Overview's data carries that count for each
  finite term, taken as of the next nightly run (`dueMonthsByRetention` at
  `nextRunMs`), so the modal reads it without asking the server.
  Saving a new term writes `change_log.retention_months` through the settings
  library, which judges the value; the Overview is sent again with the new rule.
- Follow [What A New Admin Section Owes](admin-view-mode.md#what-a-new-admin-section-owes)
  for viewers in admin view mode. Refuse a viewer's retention change.
  Refuse a viewer's request to return a batch.
  Refuse a viewer's request to send a batch back.

### In A Backup

- In a `FULL` copy, carry the archive files and each batch's state as the copy's
  SQL sees it. The copy's SQL holds each in-transit batch whole on one side of
  the move. The copy carries the exact file version the SQL names for each
  archived month, under `journal-archive/`, and checks the bytes it placed
  against the SQL's digest; a returned month has nothing to place, its rows are
  in the SQL. The backup agent places the files itself, one batch per tick,
  between the copy's dump child and its pack child; a copy taken by hand places
  them in its own process. Files that will not fit the free space fail the
  attempt before the first one is placed, and a file the copy could not write
  fails it too.
  Wait for the owner's answer before taking the journal's SQL. The owner's
  preparation resumes every `returning` batch, including a request whose
  manifest has yet to be published. Take the SQL and
  the batch list inside the archive boundary, and let it go before copying
  files and packing the copy. Fail the attempt with the month the owner names as
  stuck — one it cannot finish, or one still moving when the attempt is too
  close to its deadline to ask again — or with the first month the backup itself
  finds still moving under the boundary. This check also catches a return
  accepted after the owner said `ready`. An attempt that has not got past the
  boundary within `BACKUP_TIMEOUT` of its acceptance fails without a month only
  where nobody could name one: the owner did not answer at all, or the boundary
  stayed held. The first answer to the attempt is taken; a repeated one, and one
  that comes after the wait ended, is dropped. A failed attempt publishes
  nothing. A copy taken by hand with `backup:run` takes the same boundary and
  the same check without asking the owner. The boundary relies on the same
  `READ_AFTER_WRITE` as every other read of the journal
  ([Database Guarantees](../app-topology.md#database-guarantees-hil-1206)).
- If a batch is broken or missing, publish the `FULL` copy without that batch,
  mark its month as not taken in the copy's batch list, and name the month in a
  warning in the copy's metadata. Name it alongside the copy in the Backups
  section too: the copy's history row carries each such month with its reason
  (`journalArchiveOmissions`), and the copy keeps its success status.
  The archive keeps batches indefinitely. Requiring every batch would let one
  broken batch block every later full copy of the database.
- Restore the journal batch rows from the copy's SQL with their saved states.
  On an installation with a registered archive directory, restore the exact
  file versions the copy's list marks `included`. Before the first import,
  compare the packed and sidecar lists and verify each included file against
  its source SHA-256. For an anonymized restore, read and verify each source
  batch, rewrite its rows in the private restore work directory with the same
  rules and parameters as the SQL anonymizer, and verify the resulting file.
  Use the output digest and compressed size to plan reuse and placement.
  Refuse before import if an included file is missing or broken, preparation
  fails, or an included batch has no registered archive directory. The old
  SQL and active archive files are still in place at that point. Hold the
  archive boundary from plan preparation through application.
  The mandatory `FULL` restore operation log lists every omitted month and its
  reason from the selected copy in the preparation record.
- After import and settlement of pending deliveries, compare the restored
  journal rows with the prepared copy list before moving any archive files.
  Refuse if the restored months, states, file versions, or source digests
  disagree with the copy list. For anonymized outputs, also compare the
  entry counts with the batch rows and check the columns against the restored
  journal schema.
  A batch marked `not_taken` is optional. Before confirmation, the CLI
  prints each omitted month as `Will not be restored: <description>`. After
  either cold or hot restore succeeds, the CLI prints `Not restored: <description>`
  for every omitted month. The success notification uses the same wording for
  the first 12 omitted months. If there are more, it gives their count and
  directs the reader to the backups page for the full list.
  The description is the copy's omission reason:
  `journal archive month <M> not taken into the copy: <reason>`.
- Move every existing top-level file, symlink, or directory in the registered
  archive directory into `superseded/`, except the cluster marker, the archive
  boundary lock, the existing `superseded/` directory, regular top-level
  `*.part` files, and regular files that already match an included file's
  name and expected SHA-256.
  An anonymized restore matches against the prepared output, so a same-name
  raw batch with a different digest goes to `superseded/`. Remove the stale
  `*.part` files, then publish the remaining included files through verified
  `.part` files. Refuse if a name to move is already present in
  `superseded/`. A restore from `SCHEMA_ONLY`, `SCHEMA_SEED`, or a `FULL` copy
  made before the archive has an empty active archive.
- Once every anonymized file has been published or verified in place, record
  the output SHA-256 and compressed size for every included batch in one
  journal transaction. Keep each returned batch in SQL exactly once and
  preserve its protection. A batch returned from an anonymized archive after
  restore already contains the anonymized rows.
- If publication stops after placing some files, the restored SQL still
  carries the source SHA-256 and size. Keep the cluster closed after a failure
  past the start of import ([protected mode](protected-mode.md)). Retry from
  the same original copy. Restore prepares the outputs again, verifies and
  keeps matching files already published, and records their output SHA-256
  and size along with those of the newly published files.

By the owner's decision of 2026-11-22, a `FULL` copy grows with the retained
history, as do copy time, restore time, and temporary space.

### One Archive Per Cluster

- The Binance cluster scenario proves that the archive rule runs only on its
  owner node (firing it on another node is refused), one month is archived as a
  single version 1 batch readable through every node, and a return started
  through one master appears in the open Archive, after a fresh Archive visit,
  and in fresh Change Log feed reads through every master. It does not enumerate
  archive files or change leaders.
- `ChangeLogArchiveTransferIntegrationTest` verifies that an interrupted
  transfer resumes with the same file version, including on the first tick of
  a newly created archive owner. At startup, the cluster checks that its nodes
  see the same archive directory, as described in [The Guard](filesystem.md#the-guard).

### In Tests

- Age the journal by test command so an e2e can move a month without waiting for
  the night or shortening a timer.
  On request, age a receipt into one month and its changes into the next
  ([commands](../cli/commands.md#change-log-aging-command)).
- Fire the nightly rule with
  [`test:cron:fire hilos_change_log_archiver/hilos_change_log_transfer`](../cli/commands.md#daemon-node-report-and-cron-firing-commands).
  Follow [Time — a command brings the moment to now](../frontend/testing-strategy.md#time--a-command-brings-the-moment-to-now).
- For the reset that empties the archive, see [Where The Journal Lives](#where-the-journal-lives).
- The [batch state command](../cli/commands.md#change-log-batch-state-command)
  lists all archive batches and the past UTC months with live journal operations.
- The shared `leaveMonthInArchive(cleanup, expect)` fixture requires an empty
  archive and no live journal operations in the target UTC month or earlier,
  including the following month to allow for a UTC month boundary at the server.
  It pauses scheduled transfers before borrowing two example settings and the
  retention setting. It changes both example settings under one receipt, then
  ages the receipt and its two entries into adjacent UTC months. It sets
  retention to three months, explicitly fires the transfer rule, and waits
  until the receipt's month is archived.
- The fixture's third argument accepts `{ host }`. In a cluster test this is
  the node that owns the archive; pausing and firing the nightly rule happen
  only on that node.
- Cleanup waits for the last aging request. If that request returns no success
  reply, cleanup repeats it to obtain the month from the server. If the receipt
  is still open, there is no aged month to forget. Cleanup forgets the reported
  month and checks that it is absent from both lists. It restores the three
  borrowed settings in reverse order and cancels the scheduled transfer pause last.

### An Installation From Before The Archive

At Chat migration #178, the upgrade test places several logical months in the
first physical partition. A closed receipt falls on the last millisecond of an
expired UTC month. Its entry, change and values fall on the first millisecond
of the retained month, in the next partition.

- Updating an installation whose journal predates archive storage preserves its
  historical rows and partitions. Retention defaults to forever, so the nightly
  rule leaves every month in the database until a finite retention is chosen.
- With a three-month retention, the nightly rule archives expired receipt months
  as separate batches. An operation spanning the partition boundary moves and
  returns as a whole, without duplicate rows; a returned batch is protected from
  later nightly transfers.
- A FULL backup made before archive storage contains both database dumps and the
  old metadata format, with journal partitions and history but no archive state
  or batch files. Restoring it upgrades to the current schema, restores its
  history, defaults retention to forever, and leaves the batch and return-chunk
  tables empty. A later archived batch is moved to `superseded` with its file
  intact.
  For a copy made before the archive, see [In A Backup](#in-a-backup).

### What The Archive Leaves Out

- Keep the archive indefinitely.
- Backups of other `$fs` directories and recovery of an intact batch from an
  earlier copy are separate work.
- Custom project triggers — [Custom Project Triggers](#custom-project-triggers).

## Reading The Journal

Journal reads still require declared reading; no agent reads the journal by
default. The serving agent's existing claim covers the five trigger-written
collections; its receipt `Update` ownership claim carries its reader interest
for receipts.
Do not repeat journal SQL in a page, table or agent; missing reads belong on the
owning ORM layer. Feed windows and counts use
`Hilos::$db->changeLogReceipts->feedWindow()`, `feedCount()` and
`feedCountBefore()`. Receipt summaries and headers use `sectionReceipt()`,
`sectionReceiptsByIds()` and `sectionHeadersByIds()` on that collection.
Receipt portions and complete entry reads use
`Hilos::$db->changeLogEntries->receiptEntries()`, `sectionEntry()` and
`sectionEntriesByIds()`.
Feed windows and receipt portions are dense ordered lists; selected receipt,
header and entry maps keep their integer ids as keys. These methods return
`ChangeLogReadCollection<T>` snapshots with iteration, `first()`, `last()` and
`get()` access. The local snapshot type adds no mounted collection and does not
change scalar Entity offsets or the page/action contract. View methods delegate
to their typed Object collections; Object SQL uses its Entity binding's
explicit connection index, leaves the active connection unchanged, and does
not retain trigger-written rows in the ORM cache or RT.

`Hilos::$db->changeLogTables` exposes `sectionOverview(): ChangeLogOverview`,
`sectionTables(): ChangeLogReadCollection<ChangeLogTableSummary>`,
`sectionNoisyColumns(): ChangeLogReadCollection<ChangeLogNoisyColumn>`,
`sectionTable(string $name): ?ChangeLogTableDetail`, and
`sectionIdByName(string $name): ?int`. `Hilos::$db->changeLogEntries` exposes
`oldestCreatedAt(): ?DateTimeImmutable`,
`historyWindow(string $table, ChangeLogHistoryFilter $filter, bool $newestFirst,
?ChangeLogHistoryAnchor $anchor, TableAnchorDirection $direction, int $limit,
int $skip = 0): ChangeLogReadCollection<ChangeLogHistoryRow>`,
`historyCount(string $table, ChangeLogHistoryFilter $filter,
int $ceiling = TableConstants::COUNT_CEILING): int`, and
`historyCountBefore(string $table, ChangeLogHistoryFilter $filter,
bool $newestFirst, ChangeLogHistoryAnchor $anchor,
int $ceiling = TableConstants::COUNT_CEILING): int`.

Collection reads return immutable typed snapshots. Journal-row queries are
fresh bounded database reads, not reads from a warmed ORM cache or RT; history
windows cap at 50 rows and counts stop at the table ceiling plus one. Metadata
methods that inspect the live schema restore the caller's active connection
afterward, including when a read fails. Journal queries use their Entity
binding's explicit connection index and leave the active connection unchanged.
The overview's `ChangeLogDatabase::approximateBytes()` value sums the data and
index bytes of the six physical journal tables, excluding the batch table. The
freshness and bounded-read contract is in
[DbCollection](../orm/db-collection.md#collections-in-a-named-database). The
ORM emits no sync frames for trigger inserts.

Reads return typed values, not browser frames. Feed returns nonempty receipts
and one row for every journal entry whose receipt is absent from the database:
it either never had a receipt, or its receipt left for the archive while still
open. Table history includes both. Windows use a complete time-and-row anchor
and carry at most 50 rows.
Counts stop at the table count ceiling plus one, so a caller can show a bounded
count without scanning an unbounded result into memory.

The Overview and Feed pages each answer their subscription with an overview
snapshot in the opening `page_response` (`changeLogOverview`): journal
entries, journal database weight, the oldest entry time, alphabetized names of
live journaled tables, and the total number of live tables. It is not sent
again. The table names become the Feed's Table filter choices. The Feed's first
`hilosChangeLogFeed` window arrives in that same response, so direct entry and
F5 do not depend on opening Overview. If the overview cannot be read, either
subscription is refused with `internal_error`.

`historyWindow()` selects journal row ids, then hydrates the bounded selection
and receipt headers through `sectionEntriesByIds()` and
`sectionHeadersByIds()`. History person-name filters resolve ids through
`Hilos::$db->users->idsMatchingName()`; receipt headers resolve current names
through `namesByIds()` and retain the numeric id or `Deleted user #N` fallback.
These fresh scalar projections do not depend on warmed User wrappers and do
not join the primary and journal databases. Table metadata comes from
`sectionTables()`, `sectionNoisyColumns()` and `sectionTable()` without
exposing journal dictionary row numbers. The table snapshots read trigger
headers from the files at the latest applied migration. The table list counts
custom triggers on a table and those on other tables that declare it as a
write target. Each trigger counts once per destination table across updates,
inserts and deletes. The column snapshot applies the custom write declarations
after the Entity's journal policy. A column written by a custom trigger has
mode `trig` and keeps its underlying storage policy, including fact-only
storage for personal columns. History and receipt field changes carry the
custom trigger name when the journal attributed the change to one.

Feed and receipt person search and current names use
`Hilos::$db->users->idsMatchingName()` and `namesByIds()` without SQL joining
the primary and journal databases. These fresh scalar projections do not
depend on warmed User wrappers.
The soft person number, `Deleted user #N` fallback, filters and personal-data
masking in admin view mode remain unchanged.

The Feed page owns the two reading actions that open details on intent:
`hilos_change_log_receipt_read` answers with a complete `receipt` header,
`entries` (at most 50), and `nextAfterEntryId`; `hilos_change_log_entry_read`
answers with one complete `entry` that has no receipt. The receipt header keeps
the actor and subject numbers, current labels, channel, literal action, source,
actual writer and total entry count. A continuation cursor is the last entry
of the portion and must belong to that receipt. Entries arrive in ascending
time and id order, with full long values and distinct absent, NULL and empty
sides. Creation is a fact, deletion is the saved snapshot, and personal fields
carry a fact without a value; the current record is never read to rebuild it.

The Vue, React and Angular feed's actions cell opens the wide read-only modal
in both the table and its narrow-screen cards. A receipt larger than 50 shows `Shown N of M` and
`Show more` at the end of `What changed`. Each press appends at most 50 entries.
After expansion, `Hide` restores the first portion, its count and cursor,
clears a continuation refusal, and returns focus and scroll to the block's
heading; it remains available after the last portion and during another read.
Receipts of 50 or fewer and bare entries have no pagination controls. A failed
read offers `Retry`, preserving visible entries on a continuation failure.

Closing, reopening, leaving the page, replacing its identity or resetting its
scope discards the detail snapshot and invalidates pending replies. Details
are read afresh on reopening, independently of the feed filters. There is no
polling, automatic continuation or live delivery into an open modal.

The framework tables `hilosChangeLogFeed` and `hilosChangeLogHistory` serve
the feed and one table's history from fresh collection snapshots. A filter,
search, sort, page change, or reopening the page asks for a fresh window. An
open window is live by the general table rule: neither table has a DB or RT
source, so the journal agent publishes their rows through
`publishTableMutations`, and the window's own classifier places each row —
an announcement above a newest-first window, an append at the end of an
oldest-first window on its last page, a `row_updated` in place, and the count.
`containsRow()` keeps the window's filters: the Feed asks `feedHolds`, the
history asks `historyHolds`.

- What wakes it: a committed write under a receipt — the DB-sync fact of a
  journaled collection, or `CHANGE_LOG_CUSTOM_TRIGGER_FIRED` for a write made
  by a project's own trigger.
- What it costs: the agent notes the receipt only while its worker serves a
  Feed or table history page (`Hilos::$sr->getAcceptKeysForPage`). With no
  open window nothing is read or kept. The worker publishes after a pass has
  handled its incoming frames and delivery outcomes
  (`WorkerManager::publishChangeLogWindows`): a noted receipt goes out once
  every `CHANGE_LOG_CUSTOM_TRIGGER_ROWS` it sent has an outcome and no
  `CHANGE_LOG_CUSTOM_TRIGGER_FIRED` frame of it is still held or parked in the
  worker; until then it waits, and the worker keeps its idle wait short. The
  flush reads the published receipts' new entries with `receiptEntries`, every
  portion of a receipt within one flush; a pass without a note reads nothing.
  The read runs inside the build of the first window and serves every window
  of the flush; the histories of one table share one read of their rows. A
  receipt whose new entries take more than one portion is read whole and
  published into every window as the agent's declared `longOperation()`, so
  the worker is not replaced for its silence.
- What it publishes: the Feed gets the receipt's row, or a bare entry's row,
  placed newest first by its lossless key (moment in milliseconds, kind, id).
  The history gets a Create for each entry of its own table.
- What it remembers: per receipt, the last entry it published and the tables
  its published entries touched, for up to 1024 receipts, the least recently
  written forgotten first. A receipt it does not remember is a Feed Create and
  is announced. A remembered one is an Update in place, without an
  announcement, except in a Feed window cut to one table that this write is
  the first to touch: the receipt has just entered that window's set, and
  there it is a Create. An empty read past a remembered entry that has left
  the journal (Clear, `test:change-log:age`) forgets the receipt and reads it
  once more from its start; an empty read past an entry still there, as after
  a write of noisy columns alone, publishes nothing. The memory is a field of
  the agent instance, not `Hilos::$rt`: one monopolistic worker in the cluster
  serves these windows and receives the frames, and a restart lawfully clears
  it.
- What a failure costs: a failed read reaches every window through the build
  that asked for it, and each window freezes with the bar that says since when
  it has not updated; the receipt is logged once, is not remembered, and the
  next write under it reads again from what was published. Neither the
  writer's attribution nor the forwarding of trigger rows to their owners
  depends on it.
- What stays out: a write without a receipt, the receipt and entry modal, and
  rows leaving a window — archiving, `test:change-log:age`, Clear — reach an
  open window only when it asks for a fresh one.

A period starts at the time the server reads the request. Both tables hide
person names from an admin-view mode viewer and search only by person number
there. Numbered pages skip from
the nearer edge of an exact set, while a count above the ceiling can only skip
from the start. Their inline row slots have a `rowKey` but no `id` field: an
`id` would make the frontend normalizer mistake the slot for an entity and
lose the other row fields.

The framework table `hilosChangeLogTables` serves every live table of the
primary database from `changeLogTables->sectionTables()`. It holds the complete
set in memory and
reports an exact count, searches by table name, filters the journal label by
`tracked` or `untracked`, and sorts by name, writes in the last 24 hours, or the
last change. Non-null ordering keys put untracked tables at the bottom when
activity or last-change order descends, and at the top when it ascends. This is
a frozen window: only a person's window request or reopening reads the list
again. Its row key is the live table name, which is also the `name` field of its
inline `table` slot; the slot carries neither `id` nor `rowKey`, and no journal
dictionary number appears in the browser row. The core formats column-mode
counts for the view, combining personal and binary columns as facts and
omitting zero parts.

The Tracked tables page opens with its `hilosChangeLogTables` viewport and the
column-mode reference. It does not include noisy-column data. Vue, React and
Angular mount `HilosChangeLogTablesPage` with the project's
`HilosChangeLogContext`, outside the context-free default admin view map. Each
demo binds it through its own Change Log context on its own frontend. The page
draws the viewport and the core's column-mode reference. Viewport filters do not narrow
the reference list. An untracked table carries its explicit no-label note and
dashes for journal facts.
In Vue, React and Angular, the **Custom triggers** column shows `on` for
triggers that fire on writes to the table and `into` for triggers on other
tables that write into it. Zero counts are omitted. An em dash marks a row
with both counts at zero. The note under the table explains these counts and
the exclusion of journal service triggers. `Open` links to the live table name
when the detail route resolves. It is available for journaled tables and for
untracked tables with a custom trigger on them.

The standalone Noisy columns page (`/hilos/change-log/noisy`) answers in its
first `page_response` with the compatible snapshot in
`data.changeLogNoisyColumns` and the first `windows.hilosChangeLogNoisyColumns`
viewport. The snapshot covers live journaled tables and has each column's live
`table`, `column` and non-empty `reason` from `_journalNoise`, in table-then-column
order. These are schema metadata, declared `WireField::notPersonal()`; an admin
and a view-mode viewer receive the same data. A valid empty list means no noisy
columns are declared; absent or malformed data is not an empty result. The
snapshot is read at subscription; each viewport is read for its window request.
The compatible payload and core reader remain. Vue, React and Angular read and
draw the standard server window. There is no polling, cache, source-driven
update or live mutation.

The `hilosChangeLogNoisyColumns` table reads
`Hilos::$db->changeLogTables->sectionNoisyColumns()` into windows of 25, ordered
by table and column. Its row key and `columnKey` are `table.column`; the
`noisyColumn` slot contains only `{columnKey, table, column, reason}`, with no
entity `id` or nested `rowKey`. All four fields are `WireField::notPersonal()`.
The ordinary count, anchors and window apply; the view offers no search,
filters or row actions. It draws `Column` (the qualified `table.column`) and
`Why noisy`, and the existing page and table gates still apply.

The `hilosChangeLogBatches` table reads every batch through
`Hilos::$db->changeLogBatches->queryPageItems()` into windows of 25, ordered
by month descending. Its row key is the UTC receipt month; the `batch` slot
contains `{month, state, entries, databaseBytes, fileBytes, protectedFromNight,
canReturn, canSendBack, returnRefusal}`, with no nested `rowKey`. `month`, `state`,
`entries`, `databaseBytes`, `fileBytes` and `protectedFromNight` are
`WireField::column()` of `changeLogBatches`. `canReturn`, `canSendBack` and
`returnRefusal` are `WireField::notPersonal()`. `returnRefusal` is the
server's wording for an archived batch with a refusal code and is null
otherwise. `month`, `entries`, `databaseBytes` and
`fileBytes` each sort by themselves, and a null file size stays last in
either direction. Search matches a substring of the `YYYY-MM` month. The
`returned` filter shows every batch when the key is absent or false, and
only batches whose state is `returned` or `returning` when it is true.
`canReturn` is true for `archived`; `canSendBack` is true for `returned`
while night-transfer protection holds. Live mutations follow DB sync of
`changeLogBatches` from the archive owner. The page binding is the Archive tab.

The nine Change Log page routes are `/hilos/change-log`,
`/hilos/change-log/feed`, `/hilos/change-log/tables`,
`/hilos/change-log/noisy` and `/hilos/change-log/archive`; the table owner uses
`/hilos/change-log/table/{tableId}`, `/hilos/change-log/table/{tableId}/columns`,
`/hilos/change-log/table/{tableId}/triggers` and
`/hilos/change-log/table/{tableId}/history/{record?}`. `tableId` is the live
table name. Only History accepts the optional record key; composite key parts
are encoded, comma-joined and encoded as one route segment. The plural `/tables`
address remains the list page.

The Tracked table Overview answers in its opening `page_response`, and again on
`page_update_subscription`, with `payload.data.changeLogTable`: the table's
name, owner, journal label, writes in the last 24 hours and last change, its
columns in live-schema order with their SQL type, journal mode and storage, and
the trigger declarations for the table. The three service triggers of a
journaled table come first, followed by custom triggers on the table and custom
triggers on other tables that write into it. Each custom group follows filename
order. A trigger on the table that also writes into it appears once. The
section is schema metadata, declared `WireField::notPersonal()`, so an admin and
a view-mode viewer receive the same one. An unknown name is refused as not
found; an untracked table answers with `journaled` false, no modes and no service
triggers. It carries any custom triggers declared on it.
Overview draws the table details without a list window. The Triggers tile
counts service and custom triggers, and when custom triggers on other tables
write into this table, a note names each trigger and explains why the table
stays journaled and how the rows they touch reach the table's owner.

The Vue, React and Angular table shells supply the shared entity head and its
row: journaled tables show Overview, Columns, Triggers and History; untracked
tables show Overview and Triggers. The Tracked tables list opens a journaled
table, or an untracked table with a custom trigger on it, at its Overview
address. Angular's internal `HilosChangeLogTableShell`
renders `#pageBody` via `NgTemplateOutlet` with the `Injector` of its real
`HilosAdminPage`, so body controls retain admin view mode and tables receive
the h1 for their accessible name.

Columns and Triggers read their standard server windows only for the matching
permitted page, scope, context and table address; cleanup clears their current
answer and the views rebind when those inputs change. History reads a
`hilosChangeLogHistory` window for the table and optional record, only for a
journaled table, and rebuilds it when the address changes. The History row's
unmasked record key links to the record-filtered History route; its `×` clears
the filter to History without a record. The page declares no action of its own:
its receipt modal reads through the Feed-owned
`hilos_change_log_receipt_read`, which is addressed by name and needs no Feed
subscription.

In the receipt modal — on the Change Log and in History — an unmasked `table
#key` entry links to that table's record-filtered History route and closes the
modal. A key with any masked part stays text. History renders inline values in
the row, marks fact-only fields without personal values, and summarizes long
values without their bodies. The receipt detail shows complete long values
through the long-text reader and keeps personal values out of the DOM. Angular's
History and receipt component tests cover these renderings in
`framework/frontend/angular/test/HilosChangeLogTableHistoryPage.test.ts` and
`framework/frontend/angular/test/HilosChangeLogReceiptModal.test.ts`.

The shared receipt and history scenarios remain in roblox-game-server (Vue),
file-gallery-manager (React) and concert-tickets (Angular), using a person's
block receipt and checks
from `framework/frontend/e2e/changeLog.ts`. roblox-game-server additionally
checks the adopted Vue section head, overview tiles, navigation with Back, and
direct Feed and Noisy columns entry with a complete first answer through F5.
Its nightly-transfer scenario uses `leaveMonthInArchive` to age a receipt and
its entries into adjacent UTC months and run the nightly rule. The administrator
sees one batch on Overview and the receipt month marked `In the archive` on
the Archive tab, with the full record count including the entries from the
following month. The fixture removes the batch and restores its borrowed settings.
File Gallery Manager checks the React section head through the shared
owner-page helper.
Concert Tickets covers the Angular section and table routes, including direct
table-route entry, reload/F5, Back and Forward, and checks the Noisy page,
block and registration receipts, record-history links, the record-filter clear
link and the old address refusal. Chat's `change-log-bot.spec.ts` checks full
long-text values (HIL-1464).

## Triggers Are Files

As with procedures in hleb's `main/App/Routines`, each trigger has its own file
with the latest body; its history is the file's `git blame`.

Name the service triggers `hilos_cl_<table>_after_insert`,
`hilos_cl_<table>_after_update` and `hilos_cl_<table>_after_delete`. Name each
service trigger file `<trigger name>.sql`, such as `hilos_cl_hilos_user_after_update.sql`.
With this pattern, MariaDB's 64-character identifier limit leaves 42 characters
for the table name. The longest table name with an Entity today is
`hilos_second_factor_backup_code`, at 31 characters.

Start each service trigger file with `-- valid from migration #<N>`, where N
is the migration from which its body is valid.
When a table leaves the journal, keep a tombstone — the same file, the same
header and `DROP TRIGGER IF EXISTS`.

In the body, use `{{change_log_database}}` for the journal database name; do not
spell out one installation's name in the SQL. The installer substitutes the
quoted derived database name only for execution and live-catalog comparison.

The files live in the project's `backend/Database/Migration/Triggers` directory,
including triggers on framework tables. `JournalTriggerGenerator` reads the Entity
chain mounted by the project and its database's real column types; the migration
number belongs to the project. `db:framework:pull` delivers framework SQL as
numbered project migration pairs; it does not generate trigger files. A framework
table change still needs its immutable catalog delta, current stubs, Entity and
personal-data metadata, and each affected project's current generated triggers.

Only `db:change-log:generate` writes service trigger files. Run it after applying
project migrations; it refuses pending or failed migrations, a mismatched live
schema, missing journal tables and unsupported column types. It writes changed
files atomically and leaves unchanged files, including their older valid-from
headers, alone. It does not install SQL in the database.

Every demo that declares the journal configures the journal connection and uses
`DockerApplication`'s same startup sequence before starting a daemon, worker or
socket. It commits three generated triggers for each journaled table — insert,
update and delete, named as above — under its
`backend/Database/Migration/Triggers`.
Generation runs through the existing test CLI after migrations, and a repeat
leaves matching files untouched.

Startup then follows these steps:

1. Connect the databases and take the primary `hilos_migration_claim`.
2. Apply project migrations.
3. Run the project's `postMigration` hook to prepare journal partitions through
   `ChangeLogPartitions::ensureUnderClaim()`, without taking the claim again.
4. Initialize Hilos so the generator reads the project's mounted Entities.
5. Read the [custom trigger files](#custom-project-triggers) and check their statements
   on the installation session. Apply the journal rule to that same set of files,
   render the service trigger plan, and validate the service trigger files against it.
6. Read every trigger in the primary database, reconcile it and verify the result.
7. Release the claim, including on failure, then start the daemon watchdog loop.

`JournalTriggerGenerator::plan()` is the standalone generation entry point.
It reads the custom files' shape and headers and applies the same journal rule
before rendering the service trigger plan.

`Migration::migrateUp(afterRollout: ...)` holds that one claim through steps 3–6
even with no pending migrations. Callers without the hook keep their existing
no-pending fast path. Projects without the journal connection check for custom
trigger files before migrations. The claim is described in
[Nodes that start together](../orm/migrations.md#nodes-that-start-together-hil-1228).

Before any trigger DDL, the installer checks all files. For service trigger
files, it checks the complete three-event set and tombstones, exact names, the
first-line header with N no later than the applied migration level, and the exact
generated CREATE or DROP statement. An unchanged body may keep an older N. The
header does not make it drift. The installer never rewrites source files. It
refuses a missing required SQL file, an unrecognized SQL file, a service trigger
body that differs from the generator's plan, or any live primary-database
trigger without a file. It names the offending files or triggers.

Admit a custom trigger's file under
[The File And Its Header](#the-file-and-its-header).
Before trigger DDL, resolve its `ON` table against the primary schema's base
tables using the server's table-name case rules. Only the primary session's
`PREPARE` determines whether the file holds one `CREATE TRIGGER` statement.
The installer reports any error MariaDB returns for that `PREPARE` as a problem
of the file, in MariaDB's own message with its error code, beside the file's
other problems. Only a client-side failure of the session during prepare or
release aborts preflight.
The installer releases each prepared statement without executing it.
After reading the initial trigger catalog, confirm that session and keep it
through all trigger DDL and the final catalog read. A new installation attempt
preflights the files and reads the actual catalog again.
For every active custom trigger file, after its existing file and lexical checks,
resolve the `ON` table and require a successful primary-session `PREPARE` before
checking the body against the header under
[The Header Is Checked Against The Body](#the-header-is-checked-against-the-body).
The body check runs even when the live definition and its saved creation context
already match the file. A malformed statement keeps MariaDB's `PREPARE` refusal.
A failure of the primary session during prepare or release remains a session error.
After the source checks, preflight derives the effective `CREATE TRIGGER` and
prepares it on the same session if the body changed. Installation executes this
effective statement with zero parameters.

A matching live trigger stays untouched. An absent trigger is created, a changed
one is dropped and recreated, and a tombstone removes its old trigger if present.
The comparison reads the name, table, event, timing and verbatim `BEGIN` … `END`
body from `INFORMATION_SCHEMA.TRIGGERS`. For custom triggers, installation and
verification compare that body with the same canonical effective body.
Service triggers use AFTER timing. Custom triggers use BEFORE or AFTER timing.
The comparison ignores server-added DEFINER and SHOW CREATE formatting.
For custom triggers it compares the saved `SQL_MODE` as a set of flags and
`CHARACTER_SET_CLIENT` exactly. A difference in either context value recreates
the trigger. The same comparison applies to the final catalog read after
installation. The installer parses the source body under the current primary
session's context and uses the saved context to decide whether a live trigger
still matches.
A final catalog read must match the active definitions exactly and contain none of
the tombstones. MariaDB does not roll back trigger DDL. A failure names the trigger
and refuses startup. The next start safely completes the set.
The unused `Migration::applyRoutines()` and its path configuration are removed;
existing Routines files are not executed by this mechanism.

A migration changing a journaled table regenerates that table's trigger files
in the same commit; otherwise the node refuses to start. For incompatible DDL,
including dropping or renaming a journaled column, place all migration DML on
that table **before** the DDL, while its old triggers still work. Do not write
that table again in the migration batch before final trigger installation. The
new files target the completed schema. A DML statement that reaches a broken old
trigger fails the migration and startup normally; do not disable the journal to
let it through. A migration with journaled DML carries a receipt naming that file.

## Custom Project Triggers

By the owner's decisions of 2026-09-29, 2026-11-22 and 2026-11-29, a project may
[install triggers](#installing) for its own application logic. Keep those writes
in step with the owners of the rows they touch through five safeguards listed in
[The Header Is Checked Against The Body](#the-header-is-checked-against-the-body),
[The Journal Sees What It Writes](#the-journal-sees-what-it-writes),
[One Writer Per Column](#one-writer-per-column),
[A Substituted Row Is Read Back](#a-substituted-row-is-read-back) and
[The Owners Of The Rows It Touches](#the-owners-of-the-rows-it-touches).
Chat installs `chat_bot_message_count` on `event_message` to count each bot's
messages and `chat_bot_message_count_reset` on `event` to reset nonzero
`bot.message_count` values to zero when a `chat_cleared` event is inserted.
The ecommerce-shop demo installs `shop_product_stock_units_after_insert`,
`shop_product_stock_units_after_update` and `shop_product_stock_units_after_delete`
on `product_warehouse_stock` to maintain each product's total across warehouses
in `product.stock_units`.

### The File And Its Header

- Write each custom trigger by hand in its own file in the project's
  `backend/Database/Migration/Triggers`, beside the service triggers.
  `db:change-log:generate` writes only service trigger files, named
  `hilos_cl_<table>_after_<event>.sql`.
- Name the file `<name>.sql` with the trigger's exact name and a lowercase
  suffix. The name matches `[A-Za-z_][A-Za-z0-9_]{0,63}`. Reserve the `hilos`
  prefix in any letter case for the framework, by the owner's decision of
  2026-11-29.
- Keep one custom trigger per table, timing and event. A tombstone does not
  count. The reader compares table names without regard to case for this rule.
- The installer refuses executable comments `/*! … */` and `/*M! … */`.
  Lowercase `/*m! … */` is an ordinary block comment.
- The installer refuses parameter markers, including numeric and named
  markers in Oracle mode. Oracle references to `NEW` and `OLD` fields follow
  MariaDB's field-reference grammar.
- Use LF line endings and end the file with one newline. The first line gives
  the migration from which the body is valid. Write `N` as a nonnegative
  decimal integer without leading zeros, no later than the applied migration
  level.
- Write declaration lines in any order, one line per table for each declaration
  kind. List each column once in its `writes` line. Use table and column names
  without backticks or a database name. The declarations refer to the primary
  schema. With no declaration lines, the header declares that the trigger
  writes nothing. The first line without a `--` prefix starts the statement.
  Every `--` line before the statement must match one of the header forms below.
- Write table names, in `ON` and in the declarations, exactly as the table is
  named in the database. On a server that folds table-name case
  (`lower_case_table_names` other than 0), preflight refuses another spelling
  and names the live one; without folding another spelling is not a base table.
- Keep the file as a tombstone when removing a custom trigger. Keep only the
  migration line in its header and use ``DROP TRIGGER IF EXISTS `<name>`;`` as
  its statement.
- Read the files' shape and headers through `CustomTriggerFiles::readAll()`.
  Only the installer parses the body and proves on its own session that the
  file holds one statement.
- When the session interprets backslashes as string escapes, preflight refuses
  literal spellings that the MariaDB catalog rewrites, including escaped quotes
  and escaped backslash pairs. The catalog drops the backslash before a quote
  and doubles the quote when it matches the string delimiter. It collapses
  escaped backslash pairs.
- Preflight also refuses supplementary Unicode characters in string literals
  whose bytes MariaDB decodes as UTF-8 on the path to `ACTION_STATEMENT`.
  This covers unintroduced text and national string literals on a `utf8mb4`
  client, and ordinary text tokens MariaDB reads with a `_utf8`, `_utf8mb3` or
  `_utf8mb4` introducer. MariaDB replaces these characters when rendering the
  catalog body as `utf8mb3`.
- Ordinary text decoded as `latin1`, from the client charset or a `_latin1`
  introducer, must fit the catalog's `utf8mb3` buffer. MariaDB sets the limit to
  twice the unescaped input byte length and counts any output quote and control
  escapes against it. Preflight refuses text that would be truncated. The
  installer compares admitted bodies byte for byte.

```sql
-- valid from migration #<N>
-- writes <table>: <column>[, <column>...]
-- inserts into <table>
-- deletes from <table>
CREATE TRIGGER `<name>` BEFORE|AFTER INSERT|UPDATE|DELETE ON `<table>`
FOR EACH ROW BEGIN
    ...
END;
```

### Installing

- Install custom triggers with the service ones through the same installer at
  [startup after migrations](#triggers-are-files) and at the restore's
  [`installing-triggers` step](#backup-and-restore), keeping an unchanged trigger,
  recreating a changed one and dropping one with a tombstone. The installer
  applies service triggers in generator order, then custom triggers in filename order.
- Keep the source body and declarations in the custom file. The installer checks
  that source before adding the SQL that carries field attribution. The effective
  definition is canonical and shared by preflight, installation and catalog
  verification. A repeat with matching definitions completes through preflight
  and catalog verification alone.
- MariaDB fires triggers of one table, timing and event in creation order and
  moves a recreated trigger to the end. With one custom trigger per group, a
  custom AFTER trigger beside the service trigger can neither change the row
  nor write its own table.
- A node without the change log refuses to start while its `Triggers` directory
  holds a custom trigger file.
- Between migrations the old body stays live, as a service trigger's does.
- `JournalTriggerInstaller` keeps the node from starting when a live trigger
  has no file.

### The Header Is Checked Against The Body

The declaration lines in a custom trigger header have exactly these meanings:

```text
-- writes <table>: <column>[, <column>...]
-- inserts into <table>
-- deletes from <table>
```

`writes` declares the table-and-column pairs assigned by `UPDATE` or by
`SET NEW.<column>`; each listed column is a column the body writes. `inserts`
and `deletes` each declare only the table on which the body performs that
operation. The columns named by an `INSERT` statement's column list are not
`writes` declarations. Omitting a declaration line means that its set is empty.
These declarations describe operations in the body, not the trigger's own event
or timing.

The checker accepts one complete compound body from `BEGIN` through `END;`.
Nested blocks and `IF` / `ELSEIF` / `ELSE` branches are allowed; the possible
writes, inserts and deletes are the union of every branch, without evaluating
its conditions.
`DECLARE` of a simple scalar variable (`INT` or `TEXT`), `SET` of a declared
local variable, and `DO` with an allowed expression do not write rows. In a
`BEFORE INSERT` or `BEFORE UPDATE` trigger, assigning `SET NEW.<column>` counts
as a write to the trigger's resolved `ON` table.

The admitted row operations are `UPDATE` of one base table with an explicit
assignment list and an optional simple `WHERE`, `DELETE FROM` one base table
with an optional simple `WHERE`, and `INSERT INTO` one base table with an
explicit column list and `VALUES`. An `UPDATE` contributes every assigned
column to `writes`; an `INSERT` contributes its table to `inserts`, and a
`DELETE` contributes its table to `deletes`. Repeated writes or operations
collapse to one set entry.

Expressions may use constants, parentheses, arithmetic, comparisons, logical
operators, `IS [NOT] NULL`, `CASE WHEN ... THEN ... ELSE ... END`, `NEW` / `OLD`
fields, declared local variables, and—inside ordinary DML—columns of its target
table. The trigger's `ON` name must match the live table's spelling exactly
(see [The File And Its Header](#the-file-and-its-header)); body DML targets
still resolve by the server's table-name case rules and must resolve to base
tables in the primary schema, not views or tables in another schema. A body
column name must exactly match its header name;
the journal rule separately checks header column spelling against the schema.
SQL operator names are case-insensitive, and quoting and comments follow the
same session context as `PREPARE`.

The parser consumes every statement, expression and the rest of the body. It
does not search for DML keywords or accept unchecked trailing text. Calls to
procedures or functions, session-variable writes, subqueries, view targets,
cross-schema writes, and mixed write forms in one statement are unsupported;
this includes `INSERT ... ON DUPLICATE KEY UPDATE` and `REPLACE`. A form outside
the stated grammar is refused. The parser reports the first unsupported
construct, before comparing any partial write sets. Positions start at the
body's `BEGIN` (line 1); columns are one-based byte positions. For example, the
reason for a `CALL` is `CALL is not supported`. It does not include raw body text.

After the entire body parses, compare the direct body writes and operations with
the header in both directions. The sets must match exactly: no undeclared body
operation and no declaration the body does not perform. An extra write
declaration would mislead the [Triggers tab](#what-the-section-shows) and cause
the ORM to [leave the declared column alone](#one-writer-per-column). The common
refusal prefix is `Trigger preflight failed: Custom trigger files refused: <file>:`.
For a recognized body, all differences are reported in stable order—writes,
inserts, deletes, then names—and reasons for one entry are joined with a comma
and a space:

```text
body writes <table>.<column>, but the header does not declare it
header declares a write to <table>.<column>, but the body does not write it
body inserts into <table>, but the header does not declare it
header declares inserts into <table>, but the body does not insert into it
body deletes from <table>, but the header does not declare it
header declares deletes from <table>, but the body does not delete from it
```

An unsupported body has one refusal at the first construct's starting position,
in this form:

```text
unsupported custom trigger body at body line <line>, column <column>: <reason>
```

An unsupported target is reported as `<table> is not a primary-schema base
table`. Invalid SQL retains MariaDB's `PREPARE` message, and session failures
remain session errors. The comparison attributes only direct row operations
expressed by this trigger body; journal-trigger records and other effects
created by the database are outside its sets.

In this illustrative `BEFORE INSERT`, assigning `NEW` declares a write to the
`ON` table:

```sql
-- writes purchase_line: line_total
CREATE TRIGGER `purchase_line_total` BEFORE INSERT ON `purchase_line`
FOR EACH ROW BEGIN
    SET NEW.`line_total` = NEW.`quantity` * NEW.`unit_price`;
END;
```

Chat's counter trigger declares the column its `UPDATE` assigns:

```sql
-- valid from migration #183
-- writes bot: message_count
CREATE TRIGGER `chat_bot_message_count` AFTER INSERT ON `event_message`
FOR EACH ROW BEGIN
    UPDATE `bot` SET `message_count` = `message_count` + 1 WHERE `id` = NEW.`author_bot_id`;
END;
```

### The Journal Sees What It Writes

- By the owner's decision of 2026-11-22, journal every table a custom trigger
  writes into and let the table it hangs on be untracked.
  Require the journal for a custom trigger because it needs a journaled target.
- Hold a table a custom trigger inserts into or deletes from to the same rule
  as one it writes.
- Refuse startup and name the reason when a trigger writes into a table without
  the journal label or into a secret or noisy column.
- Name tables and columns in the header exactly as the primary schema spells
  them. Refuse a table the schema lacks or a column the table lacks.
- Refuse a custom trigger that writes a record key because the journal identifies
  the row by it.
- Refuse a custom trigger that writes to the target Entity's `_setVia` or
  `_setShortPath` column. The create guard checks row ownership before INSERT.
- Use the mode *written by a custom trigger* in
  [What An Entity Declares](#what-an-entity-declares) for each column it writes,
  including a counter that would otherwise be noisy.
  By the owner's decision of 2026-11-29, admit a personal column a custom
  trigger writes and journal only the fact of its change.
- Use the same journal rule for generation, startup, and restore. Installation
  reports file and statement errors before checking the journal targets.
- Store the exact ASCII trigger name in `hilos_change_log_change.custom_trigger_name`
  on the existing fact for a changed UPDATE field. The name preserves case and
  stays with that fact when a trigger is renamed or dropped. A personal field
  carries the name on its fact with `NULL` for both values.
- Scope the source of a custom UPDATE to that statement's physical schema,
  table and assigned columns on its SQL session. Restore the outer context
  after a nested UPDATE and on a statement error. A BEFORE UPDATE substitution
  takes precedence for a field when the final NEW differs from the NEW that
  entered the trigger. The service AFTER consumes the row marker and
  disregards a marker whose BEFORE trigger has been removed. The field stores
  `NULL` for the name when neither source applies. An unchanged field produces no fact.
- Store the field in its Entity's usual journal mode. Generate service trigger
  files independently of the names in the active custom files.
- The custom trigger's write fires the target table's service trigger inside
  the same statement, so the journal row carries the receipt of the write that
  fired the custom trigger.

### One Writer Per Column

- Treat the columns in an active custom trigger's `writes` declaration as
  read-only in application code. The ORM omits them from implicit inserts and
  updates. The ORM sends no UPDATE when every column is excluded.
- An explicit column list on insert or update is refused in full at the first
  trigger-owned column. An accepted insert list states write intent, and the
  ORM still inserts all eligible mapped columns. A diff is refused if it
  changes a trigger-owned value relative to its snapshot. An unchanged value
  can be stale and still allows edits to ordinary columns.
- After an insert that omitted mapped columns, the ORM reads their stored
  values once by the full primary key on the insert connection, in the same
  transaction. The first snapshot and creation announcement carry those values.
- A configured primary trigger source without a verified catalog blocks ORM
  inserts, updates, and deletes. The confirmation applies to the physical
  primary schema, including aliases to it.

### A Substituted Row Is Read Back

After an ORM insert or update, the Entity reads the mapped columns in the
verified `writes` of active BEFORE triggers for that event on the same physical
table. An insert adds the mapped columns it omitted to that projection. A
nonempty projection takes one read by the full primary key of the written row
on the write connection, within the same transaction. The Entity fills those
values before taking its saved snapshot. Creation announces the full mapped
row. An update announces the values that differ from the prior Object snapshot
and their previous values under the same keys. An empty difference produces no
update announcement. See [ORM transactions](../orm/transactions.md) for rollback
and announcement timing.

### The Owners Of The Rows It Touches

- The framework brings custom trigger changes to the owner of the touched table.
  The owner rereads and announces the new values so open screens can update.
- The journal agent attributes the receipt to the writer on the committed
  source frame when the receipt has a journal entry in a declared direct target
  table. A bot reply in chat keeps the bot as its source and records the chat
  agent as its writer.
- On a cluster, a committed ORM write under a receipt delivers affected row
  keys to the touched table's whole-collection owner wherever it is placed. The
  owner rereads each row and announces the mapped change through DB sync; this
  reread and announcement do not join the source receipt. The framework uses
  confirmed inter-node signals and their normal outcomes and logging. The
  guarantee covers a successfully delivered receipt-backed write; there is no
  separate journal retry.
- For a successful ORM write under a receipt, `CustomTriggerWriteColumns::touchedBy`
  checks the source table and SQL event against the trigger's `writes`,
  `inserts into` and `deletes from` declarations
  ([The Header Is Checked Against The Body](#the-header-is-checked-against-the-body))
  for direct targets based on the write intent, regardless of how many rows
  the statement matched. Delivery does not follow cascading trigger effects.
  The source write runs no additional SQL for delivery. Trigger verification
  also confirms the ordered physical primary keys and their column definitions
  from the existing schema reads. The target key verdicts belong to the same
  physical primary database and expire with the verified trigger catalog.
  `Object_::queueCustomTriggerFired` hands the committed write to the
  `JournalReceiptScope` frame of its receipt. That frame sends the journal
  agent one `CHANGE_LOG_CUSTOM_TRIGGER_FIRED` per source collection, event and
  writer when it ends — `run`, `join` or `runPart`, also when it ends with an
  exception. A commit with no open frame of that receipt sends at once. The
  payload carries the source collection, event, receipt number and writer.
  The announcement leaves at the end of the handler, so a worker killed
  between the commit and that moment loses it. The source table can be
  unjournaled, as with a bot's message in chat.
- `CustomTriggerDelivery::forward` reads the receipt's rows in the selected
  tables once through `ChangeLogEntries::receiptTouches`. The projection
  reports whether any target entries exist before key filtering and returns
  the deliverable keys by table. Matching uses the receipt ID and table, so
  entries from other writes under a mixed receipt can match the same query.
  Attribution runs once per matching frame before delivery, with a positive
  receipt ID and a nonempty payload writer ID. It uses the same `recordWriter`
  action as DB sync. The journal agent logs an attribution failure and
  continues delivery. Attribution works even if every key is skipped or no
  owner can reread the target rows.
  Delivery groups the keys by table and recorded mutation and keeps a key
  under each kind it appears under. The receipt reader accepts exact integers
  in the PHP integer range and exact UTF-8 strings from confirmed physical
  types. Fractional numeric types, binary types, BIT, YEAR, ZEROFILL and
  unknown forms are excluded.
  Text, ENUM, SET, dates and times must arrive as strings. The catalog
  counts column checks for the exact table and reads their owning columns
  and complete expressions from `SHOW CREATE TABLE`. This still finds a
  check whose constraint name survived a column rename. A root
  `JSON_VALID` gives its own field JSON semantics. A comparison using
  `JSON_VALID` and a table-level CHECK leave the field's text semantics.
  An unconfirmed check or owner excludes any text key it may affect.
  ENUM and SET require losslessly read, nonempty labels that remain
  distinct under the column's collation. SET labels must also be
  unambiguous in the comma-separated form. All three installed services
  must preserve each string component through `JSON_ARRAY` and their
  local variable to the physical journal schema, resolved using MariaDB's
  identifier case rules. Both ORM reads must preserve UTF-8.
  For an InnoDB CHAR key in a confirmed character set, both the journal
  reader and owner require the exact declared width in characters and a
  final character other than the padding space. Such a value reads the
  same with either `PAD_CHAR_TO_FULL_LENGTH` mode, including on other
  holders and replacement sessions. A failed CHAR reread reaches the SQL
  failure boundary before any replay.
  Boolean keys require a validated declaration confirming that the
  stored domain is 0 and 1. The reader logs each skipped entry with its
  table, receipt and reason and continues reading.
  `CustomTriggerRowsPortions::cut` sends a table's keys once: an exact repeat —
  the same key under the same mutation — is dropped, and every mutation of
  one key travels in the same `CHANGE_LOG_CUSTOM_TRIGGER_ROWS` portion, so a
  deletion and a recreation of a key arrive together. Portions follow the
  first touch of each key, and the order between keys is not kept. A portion
  holds at most `CustomTriggerRowsPortions::MAX_KEYS` (128) keys and
  `MAX_KEY_BYTES` (256 KiB) of keys, measured as on the worker line: the JSON
  of each key once per list it stands in. A portion always holds at least one
  key; an InnoDB primary key is never longer than 3072 bytes, far below the
  byte limit. Each portion carries the primary key values in their declared
  order, as stored in the journal, and the journal agent counts every
  portion's send number, so the receipt's live windows wait for the outcome
  of each. `WholeCollectionOwner::typeOf` addresses every portion to the sole
  owner with `Update` over the whole collection. A creator with only `Add` does
  not count. The usual agent route can start the recipient. Both signal
  envelopes leave the receipt empty, so rereading and announcing a change
  do not join the source receipt.
- `CustomTriggerRowsReread::apply` requires the recipient to declare
  `Update` over the whole collection. Before reading a touched row, it checks
  the complete primary key against the verified physical key and the Entity's
  declared columns and types. The Object, full and partial loads, any enabled
  lazy lookup and DB sync must use the same address, including when a load
  delegates to the Entity collection or Entity. Each concrete mount supplies
  its lexical class name, its confirmed strategy and its address calculation
  through `declareCustomTriggerRowAddress`, including mounts with the stock
  single-integer loader. The shared validator checks both the exact class
  and the actual strategy of the current DB mount, including after a remount.
  A mount without that agreement skips the row before business reads.
  A single-column text key can contain a colon. A composite key can contain a colon inside a
  component only when at most one column is non-integer. Integer parts use
  canonical decimal text in the Object and DB-sync address, including `0`.
  The owner checks that the calculation returns a native string, then
  checks that the address is nonempty and can travel unchanged in DB sync.
  A single empty text key or boolean false has an empty standard address.
  The owner reads each accepted key once using the original typed
  values in primary-key order. The returned row must carry those same key
  components, with mapped booleans compared as 0 or 1. An SQL-equal result
  under another exact address counts as absence at the requested address.
  A recorded deletion can then remove the old address while the new address
  receives its own announcement.
  For a held row, `Object_::acceptStoredRow` applies
  and announces the changed values. For a cold update, the owner reads the
  row without retaining it and emits `DB_SYNC_UPDATED` with only mapped
  columns declared by the triggers and an empty `previous`. A process that
  already holds the row receives the current values even when the owner holds
  no copy.
- Raw SQL inside the application does not start delivery on its own. If an
  ORM write under the same receipt starts delivery to the same table, its
  journal query also picks up rows recorded there by the raw SQL. Writes
  without a receipt supply no keys for this delivery. Writes past the
  application, including database clients, `cli-offline-write` commands,
  `daemon-spawned` children and commands the master answers itself, do not
  start delivery ([The Receipt](#the-receipt)).
- Each unusable key or address is logged without its raw value and skipped for
  a create, update or delete, even when the owner holds no copy. The owner
  skips before selecting the row, accessing an Object or publishing a source
  change or DB sync. The database write and journal entry remain, and open
  screens can keep a stale value. The remaining usable keys are delivered.
- Delivery stops for a table without a single updating whole-collection
  owner or when a frame is lost. A technical reread failure is logged and
  stops the rest of its portion; the other portions are reread. Earlier
  announcements remain in effect. The journal keeps the changes, under the
  active receipt or with a NULL receipt number
  ([What A Trigger Writes](#what-a-trigger-writes)), and cached rows and open
  screens can stay stale. A Bots page in chat reads from its bot owner's View
  copy and remains stale until an update reaches that copy.

### What The Section Shows

- By the owner's decision of 2026-09-29, keep the body out of the section's
  snapshots. The trigger interface names its owner, source table, event,
  timing, valid-from migration and declared write targets. Targets come in
  header order by statement kind: updates with their columns, then inserts
  and deletes with empty column lists. Service triggers have an empty target
  list. The Triggers window and Overview snapshot carry the same metadata.
- The Tables tab in Vue, React and Angular counts custom triggers on each
  table and into it. A custom trigger on an untracked table makes its detail
  link available when the route resolves. The shared table head shows the
  missing journal label, and the Overview explains that the project's triggers
  on the table are still visible.
- In a table's Triggers tab, list custom triggers on the table and into it, and
  in Overview show when a custom trigger writes into the table.
- Show the mode of a column a custom trigger writes, and mark the field the
  trigger changed in the receipt and history. The field badge uses the trigger
  name saved with that change. The column mode comes from the declared schema.
- Vue, React and Angular behave the same way with custom triggers on Tracked
  tables, Overview, Columns, Triggers, History and the receipt. In React, the
  ecommerce-shop `change-log-stock.spec.ts` checks the installed warehouse
  triggers and the mode of `product.stock_units`. It sets stock from 0 to 7 and
  opens the receipt from the matching History row. Both views show the saved
  insert trigger name, and the receipt shows the stock action and the values 0
  and 7. Angular covers the snapshot rendering in component tests because the
  Angular demos have no tables of their own.

### The Demo Triggers

- Exercise the mechanism with the [chat and ecommerce-shop triggers](#custom-project-triggers).
- Chat migration 183 initializes `bot.message_count` from stored
  `event_message` rows grouped by `author_bot_id`, with zero for bots that
  have no messages. This runs before the new trigger files are installed.
  The Bots page reads that count from the bot owner's View copy on open and
  creation. The first new message a bot sends adds one and journals the
  increment under its `bot_message` receipt. Receipt-backed DB deltas update
  the copy through `message_count`, including when the new value is zero. RT
  status changes keep their existing partial update path. Existing PHP coverage
  and two browser scenarios exercise this behavior.
- Chat history cleanup inserts `chat_cleared` under the `cleanup_history` cron
  receipt. `chat_bot_message_count_reset` on `event` resets nonzero
  `bot.message_count` values to zero, the journal records those updates under
  that receipt, and custom-trigger delivery brings the zeros to the bots owner.
  ORM inserts into `event` and `event_message` in one receipt frame send one
  `CHANGE_LOG_CUSTOM_TRIGGER_FIRED` per table and event when the frame ends.
  Both triggers write `bot`, so a bot message still brings its key in two
  `CHANGE_LOG_CUSTOM_TRIGGER_ROWS`.
- Ecommerce-shop migration 139 fills `product.stock_units` with the sum of each
  product's warehouse units, using zero for a product with no stock rows.
  The catalog seed recomputes the totals after inserting its stock rows because
  seeding runs before startup installs the triggers. The admin products table
  reads units and availability from `product->stockUnits` in the product
  owner's copy. A stock change produces a separate warehouse fact that redraws
  a unique piece and its storage location. If that fact arrives first, the
  piece can briefly show the previous total; the new total arrives with the
  product fact. The public stock-total calculation remains unchanged. The table
  names the warehouse of a unique piece when its total is positive and it has
  exactly one stored stock row.
- The live cluster scenario in
  `demo/ecommerce-shop/tests/e2e/cluster/live/catalog-admin.spec.ts` checks the
  owner-copy path. It places `stock_library` and `products_library` on different
  nodes; two windows connected to different masters keep their original
  WebSockets and show the same product row change from 130 to 137. The
  `product_stock_set_units` receipt identifies `stock_library` as the original
  writer. Because the writer and product owner are on different nodes and the
  windows do not reconnect, this observation shows the product fact reaching
  the remote owner's copy over the live subscription.

### What Custom Triggers Leave Out

- Keep the admin section to the [trigger's interface](#what-the-section-shows)
  by the owner's decision of 2026-09-29.
- A live custom trigger in an Angular demo is separate work.
- Repeats across frames and parts of one receipt (`runPart`, hand-overs) and
  across different source pairs of one frame remain: each sends its own
  `CHANGE_LOG_CUSTOM_TRIGGER_FIRED`, and the keys it finds travel again. The
  journal agent reads a receipt's touches whole, without paging.
- For journal archiving, see [The Archive](#the-archive).

## Backup And Restore

Every mysqldump pass uses `--skip-triggers`, so no `db-<index>.sql` carries
triggers that could fire during the import or the anonymizer's rewrites. The
journal travels as the second database and rolls back with the data; otherwise
it would describe rows that are no longer there. An installation with the
journal refuses an archive without connection 1 before the first import:
`connection 1: the archive carries no change-log database; the journal cannot
roll back with the data`.

A full copy also carries the journal's archive.
Before the first import, restore verifies the included files and prepares any
anonymized outputs in its private work directory. After SQL anonymization and
settlement of pending deliveries, it announces
`RestorePhase::RESTORING_JOURNAL_ARCHIVE` (`restoring-journal-archive`).
At that phase it checks restored batch metadata and verifies the prepared
outputs against the restored journal schema before changing the active archive.
After publication, it records the output SHA-256 and size in the journal,
including for matching outputs retained from an earlier attempt with the same
copy. See [In A Backup](#in-a-backup) for the refusal and retry rules.

Restore order is **archive preparation → import → migrations → SQL
anonymization → pending deliveries → journal archive → installing-triggers →
rehydrating → verification window → unfreeze**.
`BackupRestorer` imports every connection, but never runs the migrator on the
journal connection: the primary track owns its schema. This also leaves a
schema-only restore with six empty journal tables and an empty batch table, without
the migrator's bookkeeping tables. The journal dump carries no migration-level
marker, because that marker is an `ALTER TABLE migration` statement and the
journal has no such table. Restore resolves the primary dump's marker and does
not ask the journal dump for one; its sidecar still records the primary level.
Migrations precede anonymization because the anonymizer needs the schema the
code knows.

After the journal archive is restored, the engine announces
`RestorePhase::INSTALLING_TRIGGERS` (`installing-triggers`).
It takes the primary schema rollout claim again, installs the service and custom
triggers from the project's files through `JournalTriggerInstaller`, and releases
the claim on success or failure, restoring the caller's connection. Installing
the custom triggers at this step prevents them from firing on the restore's writes.
The step's position after every restore write keeps those writes out of the
journal. Trigger installation failure names the offending trigger or file and
reports that the database has already been touched. The hot restore then
rehydrates the running processes and enters the verification window; opening
the system remains an explicit operator action ([protected-mode.md](protected-mode.md)).

## On A Cluster

The binance-btc-tracker, ecommerce-shop and online-testing cluster stands each
use one ordinary MariaDB server with the primary and derived journal
provisioned before nodes start (HIL-1453).
Startup prepares journal partitions and installs triggers under the existing
primary schema rollout claim.

The roblox-game-server cluster stand runs a Galera of two data nodes: the
journal is prepared on the first data node and reaches the second as a copy, as
[Where The Journal Lives](#where-the-journal-lives) describes. The
file-gallery-manager primary/replica prepares the journal once through the
same replicating path. Concert-tickets' three-data-node Galera prepares the
journal once through that path too: galera2 and galera3 receive it from galera1
with their full copy.
On this stand the Galera members set `log_bin_trust_function_creators=1`
(`framework/docker/galera/galera.cnf`): a Galera member counts as a server with
binary logging on and refuses `CREATE TRIGGER` to a user without SUPER (error
1419), while the program installs the journal triggers under the application's
user.

Scenario 40 in `framework/docker/cluster/scenarios.py`, carried by online-testing,
checks the exact live trigger set against the project's active SQL trigger
files: names, tables, events, `AFTER` timing and the derived journal address.
On the fresh stand, global DDL counters require one `CREATE TRIGGER` statement
per active trigger file and exactly as many `DROP TRIGGER` statements as the
historical migration of the online-testing track that the scenario counts, and
the rollout claim is empty. An ordinary kill/start of an
existing non-leader container must leave the full trigger catalog, including
bodies, and both counters unchanged, with no claim left behind. This proves the
DDL outcome and startup idempotence; it does not force a scheduler race or prove
claim ownership through installation by itself. `MigrationClaimIntegrationTest`
and `JournalTriggerStartupIntegrationTest` cover that claim boundary.

`demo/binance-btc-tracker/tests/e2e/cluster/live/change-log.spec.ts` is the
existing HIL-1465 live scenario, expanded under HIL-1621 to prove the cold
bootstrap and collection-based journal reads through every master. Before the
first Change Log open, it reads the leader's actual Workers page and observes a
known node report, then the full roster with `hilos_change_log` started on its
monopolistic worker. If the first Workers window predates the known node report,
the scenario makes one fresh Workers navigation after that report and then
applies the same full roster checks. This independent daemon-page read does not
warm the journal.

The person's real `started` `hilos_user:<id>` placement is checked on a slave
before and after the block, away from the leader serving the card through
`hilos_index`. Only after the block does the scenario first open Change Log. It
pins the receipt and its `rowKey` before repeated reads. Through each master's
fresh socket and filter, the same receipt and its single entry must agree on
actor, action, writer, `block` values `0` → `1`, and the full attribution header,
including When and Source. The shared
`expectFreshChangeLogReceiptWriter` helper reopens that pinned receipt under the
normal assertion budget until the expected writer appears; a refusal or error
fails the assertion. The leader and term stay unchanged. Attached success or
failure evidence records bootstrap, worker and writer placement, leader/term,
the pinned receipt, and each master's read. This proves the observed path; it
does not promise replay or global order, lossless delivery during a crash or
election, or coverage of writes before the subscriber is ready.

Peer forwarding preserves the business-row frame's `receiptId` and
`writerAgentId` snapshot.
The journal agent applies attribution through that frame path under its declared
`Update` operation (HIL-1618).

The owner's decision of 2026-10-14 took the primary/replica and Galera
topologies off the earlier stands, and they have returned since:
roblox-game-server (Galera) and concert-tickets (Galera) carry scenario 26, and
file-gallery-manager (primary/replica) carries 31; concert-tickets carries
scenario 27's full loss/return cycle. The shared harness keeps their
shape guards; the carriers are in
[The cluster stands](../testing/cluster-stands.md#the-cluster-stands--six-demos-six-shapes).
This leaf (HIL-1621) does not establish non-duplication on Galera or trigger
behavior on a replica; those guarantees needed carriers of their own as well as
journal scenarios, and scenario 50 below carries them.

Every Galera data member and replica holds the same schema, grants, trigger
definitions, journal partitions and logical set of journal entries; physical
copies of one entry on different servers do not count as duplicates. Scenario
50 in `framework/docker/cluster/scenarios.py` proves it on file-gallery-manager,
a primary and its replica reading the ROW binary log, and on
roblox-game-server, a Galera of two data nodes and `garbd`. It writes the
settings library's example settings through `test:settings:write`, in
confirmed batches with a refused one between them, and holds every server to
one catalog and one journal: one receipt with one write per pair for each
confirmed batch, none for the refused one, and no entry of a copy's own
triggers. Concert-tickets carries no scenario 50: its three-data-node Galera
replicates by the same mechanism as roblox-game-server's, and the same oracle
holds its three servers in the proof below that a member is lost and returned
in scenario 27. An ordinary restart of a node is scenario
40's, on online-testing.
Roblox proves the journal after a Galera data node is lost and returned:
scenario 27 writes journal batches through the oracle while the fault lasts
and holds both data nodes to one journal once the member is back.
Scenario 27 proves it on concert-tickets in one full loss/return cycle: it writes
journal batches through the oracle while a member is down and holds the three
servers to one journal once it returns. Scenario 55 proves it on
file-gallery-manager: its primary and then its replica are lost and returned, and
the same oracle holds both servers to one journal.
These proofs do not promise exactly-once business operations when a reply is lost.

The archive is one per cluster. See
[One Archive Per Cluster](#one-archive-per-cluster) for what a cluster proves.
Cluster delivery of a custom-trigger row to the node holding its owner is
described in [The Owners Of The Rows It Touches](#the-owners-of-the-rows-it-touches);
the live cross-node observation is in [The Demo Triggers](#the-demo-triggers).

## What Phase 1 Leaves Out

- Archive, retention, and the Archive screen — phase 2, [The Archive](#the-archive).
- Custom project triggers, their column mode and the demo triggers — phase 2,
  [Custom Project Triggers](#custom-project-triggers).
- The [Site MCP change receipt](site-mcp.md#the-change-receipt) — added after phase 1.
- A field's history in the edit modal and “what this person changed” on the
  account card — later, separate work.
- The account access log — [access-log.md](access-log.md).
- Roles — HIL-306.
- An administrator's switch for journaling a table — never; the Entity owns the
  declaration.
- Recording “who invoked the action” once across the receipt and
  `hilos_analytics_user_action` — HIL-1402 decides that boundary.

## Anti-Patterns

- `SET @hilos_user_id` before a write and a person number on every journal row
  copy the April shape; use the receipt instead.
- Leaving a number in `@hilos_receipt` after a write gives a later write the wrong
  attribution; clear it after the write.
- A foreign key from the journal onto a data row endangers the history; keep a
  soft reference.
- Putting the journal in the main database loses its separate storage boundary;
  use the database named from the main one.
- Regenerate and commit service trigger files, and edit custom triggers in
  [their own files](#the-file-and-its-header). Handwriting a service trigger or
  editing any trigger in the database bypasses its source file.
- Spelling a database name in a trigger body ties it to one installation; use
  `{{change_log_database}}`.
- A personal value or a secret in the journal violates its column modes; keep
  only a personal change's fact and nothing of a secret.
- Giving an administrator a “journal this table” switch moves the declaration
  out of its owner; put it on the Entity.
- Adding a new journal query directly in a page, table, or agent duplicates the
  ORM's reads and their bounds; use typed `Hilos::$db` collections with declared
  reading. Feed, receipt/entry, overview, table metadata and history reads use
  those collections.
- Using the April stub as a worked example revives a rejected design;
  follow this page instead.
- Naming here what a leaf introduces — Entity constants, journal tables and
  columns, the agent or the command — preempts its interview. This page states
  the rule; the leaf states the name.
- Group each receipt and all its changes in the
  [batch for the receipt's month](#a-batch-is-the-month-of-its-receipts).
  Cutting by each row's own month leaves a tail that Feed and history cannot
  show as part of the whole operation.
- Never delete an archived batch. Deletion through retention or a button
  loses history the journal promises to keep.
- Register the archive as a [cluster directory](#the-owner-and-its-directory).
  A node directory hides it from the next leader.
- Move months through the [archive's own agent](#the-owner-and-its-directory)
  in a monopolistic worker. Moving months from the section agent leaves its
  pages unanswered for minutes.
- Show an empty archive only when it has no batches, as specified in
  [What The Screens See](#what-the-screens-see). Treating forever as the empty
  condition hides batches moved earlier.
- Follow [In Tests](#in-tests) to age the journal by command and fire the rule
  with `test:cron:fire`. Waiting for the night or shortening the cron timer
  ties the test to the clock.
- Write a column a custom trigger maintains only from that trigger. Writing it
  from code creates two writers. See [One Writer Per Column](#one-writer-per-column).
- Journal the table a custom trigger writes into. A target outside the journal
  or a noisy or secret column hides the write from every screen. See
  [The Journal Sees What It Writes](#the-journal-sees-what-it-writes).
- Declare in the header exactly what the body writes. An incomplete or excessive
  declaration misleads the Triggers tab and the ORM. See
  [The Header Is Checked Against The Body](#the-header-is-checked-against-the-body).
- Name a custom trigger for the project. A name starting with `hilos` takes
  the framework's prefix. See [The File And Its Header](#the-file-and-its-header).
- Put a custom trigger in its file and let the node install it. Creating it from
  a migration or by hand in the database bypasses the file. See [Installing](#installing).
- Show only the trigger's interface in the admin section. See
  [What The Section Shows](#what-the-section-shows).

## Related

- [people-table.md](people-table.md) — the person and soft references.
- [backup-anonymization.md](backup-anonymization.md) — the personal-data verdict.
- [../orm/entity.md](../orm/entity.md) — the Entity's declarations.
- [../orm/migrations.md](../orm/migrations.md) — schema rollout and its claim.
- [../orm/inheritance.md](../orm/inheritance.md) — the project's mounted chain.
- [analytics.md](analytics.md) — analytics and the action record.
- [command-server.md](command-server.md) — the CLI channel without a person.
- [logs.md](logs.md) — the node's operational logs.
- [protected-mode.md](protected-mode.md) — the restore's freeze.
- [access-log.md](access-log.md) — the account access log.
- [../rule-authoring.md](../rule-authoring.md) — clearing markers when code lands.
- [../testing/full-run.md](../testing/full-run.md) — the database per integration piece.
- [filesystem.md](filesystem.md) — the archive's cluster directory.
- [../agent-system/monopolistic-agent.md](../agent-system/monopolistic-agent.md) — the archive owner's worker.
- [admin-view-mode.md](admin-view-mode.md) — what a viewer is refused.
- [time-zones.md](time-zones.md) — the moment and the month boundary.

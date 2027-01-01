# ORM: Transactions

Read this before opening a database transaction, before writing code that must
run only once a write commits, before keeping memory of your own that has to go
back when a write does not stand, before a framework method needs the caller's
transaction, and when the `NESTABLE-TRANSACTION` guard fails. The mechanism is
`Hilos\Database\Database`; this document is the rule it enforces.

## Core Rule

A transaction is opened, and then closed by exactly one successful commit or one
rollback, inside the handler that opened it. The pair is always the same shape,
and the commit is the last statement of the `try`:

```php
Database::transactionStart();
try {
    // writes
    Database::transactionCommit();
} catch (HilosException $failure) {
    Database::transactionRollback();
    throw $failure;
}
```

Cleanup that must not replace the failure the caller already holds calls
`Database::transactionRollbackSilent()`. What the caller raises again is their
own failure. A `HilosException` from the rollback is logged as an error and
dropped. A step that failed while putting memory back has already been logged,
so the same failure can be recorded a second time. A rollback that succeeds,
and a call with no transaction open, writes nothing.

```php
} catch (HilosException $failure) {
    Database::transactionRollbackSilent();
    throw $failure;
}
```

One transaction covers the database and the memory of this process — the row
cache and the runtime. While it is open, the announcements of its writes wait.
The outermost commit releases them in write order. A rollback or a confirmed
commit failure drops them and restores the earlier memory. A lost commit
reply for catalog history has its own recovery path below.

## Named transaction entry point

`Database::transaction(string $database, Closure $operation): mixed` runs one
ordinary application transaction on the named database's `connectionIndex` and
returns the callback's value after commit. The callback takes no arguments. It
does not nest: a start on a connection with an open application transaction is
refused. If the callback throws, the method silently rolls back its own level
when that level is still open, preserves the original failure, and restores the
previous transaction scope in `finally`. The method commits immediately after
the operation returns successfully.

The named scope does not change `Database::getCurrentIndex()` or the default for
raw `Database::sql()` calls. `sql()`, `affectedRows()`, `lastInsertId()`, and
connection-specific result methods accept an explicit connection index where
their signatures provide one. Transaction start/commit/rollback and
`afterCommit()` / `onRollback()` default to the named scope's index while the
callback runs; an explicit index takes precedence. A `ResultSetCollection`
remembers the connection that produced it, so later result-set traversal,
collection, and affected-row reads stay on that connection rather than following
a changed ambient index. The connection index stays local to ORM and source
routing; DB sync frames do not carry it as a field.

For related nonlocking reads on the same connection, use
`Database::readSnapshot(string $database, Closure $read): mixed`. It follows
the same named transaction and cleanup rules. At the first query it applies
`REPEATABLE READ` for that transaction alone, even when the session uses
`READ COMMITTED`. Ordinary transactions keep their session default. The
synthetic rollback root uses the same one-shot isolation when it opens so a
snapshot savepoint can share it after earlier fixture SQL.

The transaction belongs to a row connection, not to a schema name. Different
schemas on one row connection share its transaction, in-memory rollback journal,
runtime changes, and deferred announcements. A read through another connection
is allowed but has no snapshot in common with the open transaction. An ORM write
to another connection is refused while any foreign application transaction is
open, including a failed or lazy-start level, before SQL or collection
membership changes. This does not provide a distributed commit. In particular,
the built-in `change_log` binding uses schema index 1 with row connection 0, so
it shares the primary row connection's transaction and receipt session state.

## What waits for the commit, and what does not

Two announcements wait, for a row and for a runtime state alike:

- the sync frame to the other processes of the node and the cluster
  (`db_sync_created`, `db_sync_updated`, `db_sync_deleted`, `db_sync_cleared`,
  `rt_sync_created`, `rt_sync_updated`, `rt_sync_deleted`); a dropped frame
  leaves nothing awaited: a receiver tells its own echo by the `emitter` stamp;
- the fact on the source bus for every subscriber that is a *reaction* — the
  log level, the setting presets, the analytics of setting changes, the legal
  acceptance projection, the outgoing RT sync, a project's own subscriber.

Two things do not wait:

- a *mirror* of this process's memory — a subscriber marked
  `SourceMirrorSubscriberInterface`: the view cache, the memory of an account's
  standing, the legal admin audience. It repairs the memory the code inside the
  transaction reads through, so it hears the write at once, a runtime write
  included; deferred, a read inside the transaction would answer with a row the
  transaction has already deleted. A rollback tells it what it put back, as a
  fact of its own;
- a signal the caller queues itself — to a user, a group, an agent. That is a
  message of the caller's, not an announcement of a change; the framework's own
  such messages are sent after the commit by their callers.

`Database::afterCommit(Closure $announce, ?int $index = null)` is the one door:
it runs the closure at once when no transaction is open on the selected
connection, and holds it on the innermost open level otherwise. With no explicit
index it follows the named transaction scope, or the current connection when no
scope is active. Use it for anything of your own that must happen only if the
writes stand — never for something that has to happen whether they stand or not.

`Database::onRollback(Closure $undo, ?int $index = null)` is its pair: "put this
back unless it commits". It keeps the closure on the innermost open level, and
with no open level it keeps nothing — outside a transaction a write stands the
moment it is made. With no explicit index it follows the named transaction
scope, or the current connection when no scope is active. The write doors of the
ORM and the runtime use it for the memory they change; use it for memory of your
own that a write inside a transaction changes:

```php
Database::transactionStart();
try {
    $previous = $this->countsByUser[$userId] ?? null;
    Database::onRollback(function () use ($userId, $previous): void {
        $this->countsByUser[$userId] = $previous;
    });
    $this->countsByUser[$userId] = $count;
    Hilos::$db->users[$userId]->actions->rename($name);
    Database::transactionCommit();
} catch (HilosException $failure) {
    Database::transactionRollback();
    throw $failure;
}
```

## A lost commit reply for catalog history

An application transaction can include several catalog history writes. A
savepoint release hands the parent the ordered witnesses and the original
source reactions and DB sync frames with them. A normal commit still uses the
ordinary queue once. Only an uncertain reply to a physical commit that
included these writes gives the caller a
`CatalogHistoryCommitUnknownException`. Its `commit` retains that group's
history facts across memory undo and removal of the failed root.

Keep the same `CatalogHistoryCommit` outside the primary transaction.
`isCommitted()` checks the original witnesses. A complete match proves commit,
and a competing first witness can rule out the group. Missing or contradictory
evidence and failed reads leave the result open. `settle()` can also try to
append a barrier at the original group's first assigned number when the
witness read is empty and the predecessor still matches. The barrier checks
the grants for each original write. For an item update, it uses the history key
saved with the witness, which survives ORM undo. The barrier publishes no
history change. After the barrier attempt, `settle()` reads the original group
again. If the barrier loses its COMMIT reply, subsequent calls on the same
object wait for that barrier's outcome at that same number.
After an exact match the caller must still let the ORM read current history
on the primary. It reads each distinct history key before changing any of the
retained rows or releasing any facts. The waiting object captures the
writers' Objects and their available cache addresses before undo, including
a held Object and its cached View at the global address used by the mirror
subscriber. Capturing a held pair uses memory and leaves a cold key cold.

A later change wins in memory. Confirmed absence drops known membership and
makes separately held references unavailable. The release repairs mirrors
and restores surviving wrappers before handing original facts to the
transport queue and source reaction dispatcher in write order. For an
insertion the returned View has priority. For an update the candidate comes
from the cache of the retained Object. Restoration checks the owning View
collection, key and current Object after mirror repair.

A subscriber failure follows the usual announcement failure rules. The
commit still stands and a repeat on that waiting object sends nothing again.
Delivery to an individual subscriber can be interrupted by a subscriber
failure or by process loss. A mixed transaction's caller reconciles its other
collections before continuing. Do not replay the transaction callback or
unrelated announcements.

## Nesting

A plain `Database::transactionStart()` never nests. Called while a transaction
is open on the connection, it refuses with `NestedTransactionRefusedException`
before any SQL is sent; the open transaction is untouched and is rolled back by
its own caller's catch. This is the guard against the MySQL behavior the rule
replaces: a second `START TRANSACTION` silently committed the first one.

A transaction nests only when every level of the chain — the outermost and the
new one included — was opened with `Database::transactionStartNestable()`. The
nested level is a savepoint named by its depth. Its commit releases the savepoint
and hands the announcements it held and its memory journal to the level under
it; they leave when the outermost level commits. Its rollback undoes its own
writes alone, puts back its own memory alone and drops its own announcements
alone. One level in the chain without the mark refuses the nested start.

**The framework never marks a transaction nestable.** The owner's words: the
framework may know how to nest, and may never do it. A framework method that
needs the caller's transaction joins it with a method that neither starts nor
commits — `LegalAcceptanceCommands::record()` is the shape: called inside the
registration landing's transaction, it writes and returns, and `accept()` is the
same work wrapped in a transaction of its own for a caller that has none. A
project may mark its transactions; the `NESTABLE-TRANSACTION` guard reads
`framework/backend` alone and refuses the mark there, with no list of exceptions
([../code-style/automated-checks.md](../code-style/automated-checks.md)).

An explicitly marked integration case has one test-only exception: its synthetic
rollback root is neutral, so the first application transaction start becomes a
savepoint under that root. Later plain application starts still refuse. The
application commit releases its savepoint into the root; it cannot commit the
root. This does not mark any framework transaction nestable or change the
`NESTABLE-TRANSACTION` guard. The harness owns this lifecycle; see
[Rollback-scoped integration tests](../testing/integration-tests.md).

## The transaction ends with its handler

Work that outlives one handler keeps everything tied to one item in one portion
→ [work-in-portions.md](../signals/work-in-portions.md).

A handler is one unit of a worker's tick — a daemon message, the project's tick,
an agent's tick together with its stop, the signal dispatch, the analytics tick —
or one CLI command. It is declared, not inferred: `Database::handlerStart()`
opens it and `Database::handlerEnd()` closes it and hands back everything it
owes. Three kinds of caller open and close the pair — every unit of the worker's
tick, the CLI command, and the integration test bases around each case — and a
new kind of handler is bound to do the same.

What a handler owes comes back from `handlerEnd()` in one order: first the
`AnnouncementFailedException` of every commit whose released announcement failed,
one per commit, in the order of the commits (see the edges below); then, when a
transaction was left open, `TransactionLeftOpenException` — the framework rolls
that transaction back and drops its held announcements. In a worker each item is
contained as a failure of that very unit, after the unit's own failure, on the
same card and with the same project hook as a failure the unit raised itself; in
the CLI each one fails the command with the error exit code, after the command's
own failure too. The test bases do the same right after the test body and fail
the case for any item, so one case that forgets its rollback does not refuse
every case after it a start; a case that needs the failure takes it with
`handlerEnd()` itself. The worker's shutdown is outside this: the stop hooks it
runs on the way out are no unit of a tick, what one of them leaves open dies
uncommitted with the process, charged to nobody, and a failed announcement of a
commit made there reaches the stop hook at once.

This is what gives the picture the rule was written for: while a transaction
runs, whoever is outside it sees the old value; after the commit, everyone sees
the new one; after a rollback, nobody ever saw anything. The other way round
holds too, with no code of its own: a change another process made while the
transaction ran is applied by a unit of this worker's tick of its own — the
daemon message that carries it — and the transaction does not outlive its unit,
so the code inside the transaction works with the old value and the change is
applied after it ends.

## The MySQL part opens at the first query

A start sends no SQL and needs no connection. The first query on the connection
sends `BEGIN`, then a `SAVEPOINT` for every nested level started since, in
order. A confirmed refusal reaches the caller of the query and leaves the
affected level unopened. An uncertain reply to `BEGIN` or `SAVEPOINT` retires
the session and fails the stack on that connection. A transaction that touches
only the runtime commits and rolls back without SQL.

An acknowledged `BEGIN` binds the root to its session before transaction
diagnostics run. A successful empty diagnostic or a confirmed unavailable
instrumentation table leaves the root usable; without a Performance Schema
event, a catalog-history transaction fails closed on a later lock timeout or
savepoint failure, while an ordinary transaction checks session variables
(`@@in_transaction` / `@@innodb_rollback_on_timeout`) before keeping its
connection. A diagnostic failure that leaves the original `BEGIN` in doubt
retires the session before application SQL can run. When a physical root drops
its link — immediately on `2006`/`2013` for catalog-history transactions, test
rollback scopes, no-retry read boundaries, and rolling-back snapshots, or at
failed commit/rollback for ordinary transactions that retain the dead handle —
it and its children fail. The connection cannot be reopened while that root
stands, including through every undo step and until its caller closes it.

## What a rollback restores

A rollback puts back the memory the transaction's writes changed through the
doors, step by step in the reverse order of the writes, and then sends the SQL:

- **the object of a row** — an edit goes back to the values last saved before
  it, in the same entity instance and still tied to its row, so the next save is
  an `UPDATE`; an insert goes back to a new object without the key the table
  gave it; a delete is tied to its row again, with the row's values;
- **the membership of a collection** — a key put, dropped or read inside the
  transaction holds what it held before, the very instance a caller or a View
  wrapper still points at, or nothing; a collection cleared, re-read or loaded
  whole holds its rows and its completeness flags again;
- **rows read inside the transaction are forgotten** — they may carry what the
  transaction wrote past the doors, so the next read takes them from the table;
- **the runtime** — a state added, removed or wiped is back where it was, and a
  state's own edit (`sync()`, an edit by diff) goes back through `applyDiff()`
  with its sync baseline. A state that does not override `applyDiff()` is not
  rolled back, exactly as it takes no foreign edit;
- **the mirrors** hear what was put back — created, deleted, the update undone —
  and repair themselves by the same facts they repair on at a write. The
  reactions and the other processes hear nothing: they never heard the change.

The moment is the one the rows go back at: a rollback, a commit that fails, a
connection closed under the transaction, a handler that left it open. Code
running between the failure and its catch already reads memory that matches the
table, and the caller's rollback of a failed level only closes it. A step that
fails stops neither the other steps nor the SQL — memory half put back is worse
than any error; the SQL's failure is raised if there is one, otherwise the first
failed step's (`MemoryRollbackFailedException` around anything outside the Hilos
tree), and the rest are logged with the connection and the level.

The level stays on its stack until its rollback ends and owns its connection
that long. A step's own SQL runs while the original session is still usable.
A step cannot start or end a transaction on that connection. A start is refused
with `NestedTransactionRefusedException`, a commit with
`TransactionNotOpenException`, and a rollback does nothing. A connection lost
on the way does not cut the journal short. The level already rolling back
finishes its whole journal first and the levels under it then fail, innermost
first. During cleanup after a loss, the top caller's level stays on the stack
through all journals on that connection.

**Write through the doors.** Raw SQL, ordinary direct Entity saves and RT field
edits without `sync()` leave no undo step. The rollback still forgets rows read
after such a write inside the transaction.

An Entity INSERT that reads back trigger-owned columns registers its own undo.
It restores the draft's mapped fields and generated key on rollback even for
a direct save.

## A connection lost outside a transaction

The next statement reopens a lost connection, even after earlier reconnect attempts
failed. Inside a statement, reconnect waits out temporary connection failures for
the policy's window; a final failure reaches the caller immediately. A link closed
by hand with `Database::close()` stays closed until `Database::connect()` is called.
The new session receives the same charset and collation setup as the first one.

After reconnect, the statement is sent again, as before. A write that sets values
or deletes by key is safe to repeat; refusing it could leave this process's memory
apart from the table. A write that adds a database-numbered row or adds to a value
may stand twice if its first send reached the server. Each resend of a statement
other than `SELECT` or `SHOW` leaves a warning with the query template, never its
parameter values. Inside a transaction, the rule below applies instead: the lost
link is not reopened after `BEGIN`.

**When the current read must fail on the first lost connection**, scope that
synchronous read to `Database::withoutReconnectRetries($read, $index)` on the
physical connection the query uses. For SQL on the current index, pass
`Database::getCurrentIndex()`. Let the failure reach the caller as a read
error. A later successful read could describe a different state.

On that index the driver skips the reconnect delay and replay of the failed
statement. A new statement in such a scope may still open an empty slot once
if the usual connection and transaction rules allow it. The scope restores
the previous policy on exit. Explicit `Database::connect()` calls keep their
own policy.

## The edges

- **A commit with no open transaction** is refused with
  `TransactionNotOpenException`: the caller believes its writes are saved, and
  they either went out one by one or vanished with a closed connection.
- **A rollback with no open transaction** does nothing, like `ROLLBACK` in
  MySQL. After a commit made outside any handler whose released announcement
  failed, the caller's catch rolls back a transaction that already stands, and
  loses nothing by it.
- **A known failure at the commit boundary** rolls its own level back, puts
  its memory back, drops what the level held and leaves the level standing as
  *failed*. This includes an error draining the preceding SQL before `COMMIT`
  or `RELEASE SAVEPOINT`. The caller's rollback closes the level without SQL,
  and a second commit of that level is refused. Keeping the level lets the
  caller close it without rolling back its parent. After physical rollback,
  application SQL on a retained failed root is refused until the caller closes
  it, even when the connection is still live.
- **A released announcement that fails** does not fail the commit. The commit
  returns and the caller goes its success path. Every failed announcement of that
  commit, wrapped in one `AnnouncementFailedException` — a Hilos exception too, so
  the card says the data stands — is held for the end of the handler and charged
  there: a card of the worker's unit, the CLI command's error exit, a failed test
  case. Nothing is logged at the moment of the failure. Outside a handler there is
  nobody to hold it for, so it reaches the caller of the commit at once —
  swallowed, it would be a sync that vanished without a trace.
- **No reconnect inside a transaction.** A query on a connection that lost its
  link is not retried on a new one once the transaction has sent its `BEGIN`:
  the new session would know nothing of the transaction, the remaining writes
  would autocommit, and the commit would release announcements of rows the
  broken transaction never wrote. The query fails to the caller, whose catch
  rolls back. Closing the connection by hand under such a transaction leaves the
  level failed the same way, with its memory already put back. A level bound
  to a session by a confirmed `BEGIN` or `SAVEPOINT` or a disputed `BEGIN`
  holds its connection until the level leaves the stack, including during undo
  and while failed. `Database::connect()` throws `DatabaseConnectionException`
  before opening a replacement. A rollback step may use the original live
  transaction for SQL. After a lost link, the query is refused while the level
  still owns the connection.

## Anti-Patterns

```php
// Wrong: a second start inside an open transaction. Refused before any SQL.
Database::transactionStart();
$this->recordConsent($userId);   // opens a transaction of its own inside

// Right: the inner step joins the caller's transaction.
Database::transactionStart();
$this->legalAcceptanceCommands()->record($userId, $revisions);
```

```php
// Wrong: the announcement is made whether the write stands or not.
Database::transactionStart();
Hilos::$sr->sendToUser($userId, ...);   // a message of the caller's, sent now

// Right: what must happen only on a commit is handed to afterCommit().
Database::afterCommit(fn () => $this->rebuildIndexFor($userId));
```

```php
// Wrong, in framework/backend: the mark. NESTABLE-TRANSACTION refuses it.
Database::transactionStartNestable();
```

```php
// Wrong: memory put back by hand after the rollback. The rollback already put it
// back, and more exactly - the rows that were there, not an empty collection.
} catch (HilosException $failure) {
    Database::transactionRollback();
    $this->objectCollection->clearInMemory();
    throw $failure;
}
```

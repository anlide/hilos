# CLI Commands

From a demo root, run `php backend/Bootstrap/cli.php <command> [options]`.
The examples using `php cli.php` run from `backend/Bootstrap/`.

`--help` / `-h` after the command print its help and run nothing. An option the
command has not declared is refused with exit 2, before the daemon is asked and
before the database is connected.

Every command below carries a **site**: the process its work actually happens in. `daemon`
is the rule and needs no explanation; the other four are departures, each with a written
reason in its `execution()` declaration. See
[command-execution.md](command-execution.md) for the rule, the guard behind it, and why a
`cli-offline-write` command refuses to start while a daemon is running.

## Migration commands

| Command | Site | Description |
|---|---|---|
| `db:framework:baseline` | `cli-source-write` | Write one composite framework baseline pair for the current project's new, empty Schema track; does not apply SQL |
| `db:framework:pull [--projects=<path>]` | `cli-source-write` | Copy missing framework SQL pairs into versioned project tracks without applying SQL or contacting a daemon |
| `db:migration:up` | `cli-offline-write` | Apply all pending migrations |
| `db:migration:down` | `cli-offline-write` | Roll back last applied migration |
| `db:migration:status` | `cli-read` | Show applied / pending migrations |
| `db:migration:retry` | `cli-offline-write` | Retry a failed migration |
| `db:migration:release` | `cli-offline-write` | Release a schema rollout claim a dead holder left |

`db:framework:pull` defaults to the current project's configured Schema track and facade.
`--projects=<path>` reads an explicit JSON object with a `projects` list of `root` and
`facade` strings. Each root is relative to the registry file and names a project directory;
its Composer `autoload.psr-4` paths load the facade without installing dependencies,
reading `.env`, initializing a database, or switching the active facade. The repository's
`composer db:framework:pull` uses `scripts/framework-migrations.php`, the same CLI manager
and command, and `framework-projects.json` to address all demos listed in
`framework-projects.json`.

`db:framework:baseline` takes no options or positional arguments. It uses only the current
project's configured Schema track and facade, and writes its single initial
`001_framework_baseline.sql` / `_down.sql` pair from the framework units selected for that
facade. Run it for a new project, commit the pair, then apply it through the ordinary
`db:migration:up` command. It prints the actual files created and their paths; a verified
baseline is skipped on repeat with advice to use `db:framework:pull` for later updates. An
interrupted pair is completed only from an exact matching half. Other occupied tracks are
refused. Failures go to stderr with a nonzero exit and report any partial result. The
command does not initialize the application or database, contact a daemon, or apply SQL;
use `db:framework:pull` for later framework updates.

The pull command supports origin-aware tracks. It does not infer provenance from an unknown
legacy track. It checks every target before publishing, then rechecks under each track's
source lock. It prints created files or skipped targets on stdout and failures on stderr;
any failure returns nonzero. Publication is per file, not a transaction across projects:
after an I/O failure, keep the reported files and repeat to complete a valid partial pair.
Commit the generated SQL before deploying and applying migrations through the existing
offline path. No presence address is needed to generate these source files.

## Schema / Entity commands

| Command | Site | Description |
|---|---|---|
| `db:schema:status` | `cli-read` | Check DB schema vs expected structure |
| `db:change-log:generate` | `cli-offline-write` | Generate changed journal trigger files from the applied schema; refuses a live daemon |

## Seed commands

| Command | Site | Description |
|---|---|---|
| `db:seed:apply <n>` | `cli-offline-write` | Apply seed number N and the files it carries |

## DB utility commands

| Command | Site | Description |
|---|---|---|
| `test:stand:reset` | `cli-offline-write` | Reset the whole test stand in order: logs → backups → published files → database; stops at the first failure |
| `test:files:reset` | `cli-offline-write` | Empty the published files directory (test env only); no-op when FILES is not declared |
| `test:db:reset` | `cli-offline-write` | DROP and recreate the database → migrate → seed with its files (test env only); for ANALYTICS, first clears this environment and node's journal scope; for CHANGE_LOG, first empties the change log archive — runs before the database exists, but needs the server up |
| `test:orm:forget daemon` / `test:orm:forget worker <workerId>` | `daemon` | Forget loaded ORM state in one live process; test-only use and owner restriction: [Forgetting loaded ORM state](../testing/orm-forgetting.md#forgetting-loaded-orm-state) |
| `db:wait` | `cli-read` | Wait until MySQL is accepting connections — runs while the server is still down |

`test:stand:reset` runs the offline reset of every kind of stand state in sequence:
`test:logs:reset`, `test:backup:reset`, `test:files:reset`, and finally `test:db:reset`
(the database reset runs last because database seeding populates test files through
the storage door). The chain stops at the first step that does not succeed and returns
its exit code. Stand state managed outside the stand chain includes the Analytics
queue and the Change Log journal database and its archive (all reset inside
`test:db:reset`), `test:throttle:reset` (which requires a live daemon), and
transient temporary files under `files/tmp`.

For a project with `ANALYTICS`, `test:db:reset` calls `Hilos::initFs()` and
empties `AnalyticsJournalDirectory::currentNodePath()` before connecting or
dropping the database. It clears only the registered `analytics_journal` scope
for the current `APP_ENV` and node. A missing scope directory or an already
empty scope succeeds. A null FS context, missing registration, `CLUSTER`
ownership, inaccessible scope, or deletion failure refuses the reset before
DROP; `failed()` reports the paths and the command exits without printing its
final `Done`. `TestPathSweeper` records a directory-enumeration error as a
failed path instead of treating the directory as empty. `test:logs:reset` and
`test:backup:reset` propagate that failure through their existing `failed()`
handling; no second traversal was added. Existing test-only,
`DatabaseFreeCommand`, and `cli-offline-write` gates remain, as do migrations,
seeds, and the `CHANGE_LOG` reset pair. The command name and options are
unchanged; projects without `ANALYTICS` do not initialize or require an FS
context.

For a project with `CHANGE_LOG`, `test:db:reset` calls `Hilos::initFs()` and
empties `FsContext::CHANGE_LOG_ARCHIVE` before connecting or dropping the
database. It accepts only `CLUSTER` scope for the archive directory. A missing
archive directory or an already empty archive succeeds. A null FS context,
missing registration, `NODE` ownership, or deletion failure refuses the reset
before DROP; `failed()` reports the paths and the command exits without printing
its final `Done`. Projects without `CHANGE_LOG` do not search for or require the
archive directory.

## System commands

| Command | Site | Description |
|---|---|---|
| `daemon:status` | `daemon` | Show daemon status (uptime, node cores, daemon and machine load, memory against the ceiling, workers) — over the command channel; exits 0 when no daemon answers, non-zero when one answers late or refuses |
| `daemon:monitor` | `daemon` | Live monitoring of daemon (continuous blocking watch — use `daemon:status` for a one-shot check, not for an AI agent) |
| `daemon:ping` | `daemon` | Probe the command channel itself |
| `agent:restart <agentId> [--node=<nodeId>]` | `daemon` | Stop one running agent and start the same instance again; the daemon reports the result |
| `cluster:cordon <nodeId>` | `daemon` | Ask the current cluster leader to block new placements on one node through the [closed command port](../architecture/command-server.md#cordon-at-the-command-port); running work stays in place |
| `cluster:uncordon <nodeId> [--cancel-drain]` | `daemon` | Ask the leader to lift the placement block and report readiness through the [closed command port](../architecture/command-server.md#uncordon-at-the-command-port) |
| `cluster:join <nodeId>` | `daemon` | Ask the leader to admit a prepared node through the [closed command port](../architecture/command-server.md#join-at-the-command-port) and report its readiness for work |
| `cluster:vote:grant <nodeId> [--change=<number>-<identifier>]` | `daemon` | Ask the leader to give one master a vote through the [closed command port](../architecture/command-server.md#vote-at-the-command-port) and report the accepted voter set with its majority |
| `cluster:vote:revoke <nodeId> [--change=<number>-<identifier>]` | `daemon` | Ask the leader to remove the vote of one master through the [closed command port](../architecture/command-server.md#vote-at-the-command-port) and report the accepted voter set with its majority |
| `help` | `cli-read` | List available commands — runs while the server is still down |

`cluster:cordon` prints `Node <nodeId>: placement blocked (revision <revision>)` on
stdout and exits 0 only for a correlated reply with exactly the expected placement-result
fields, for the requested node, with `result` `applied`, `confirmed` true, mode `blocked`
and an integer revision of at least 1. A daemon `error` reply with one nonempty message
is reported as a refusal on stderr with exit 1. An applied reply with `confirmed: false`
and otherwise valid mode and revision
reports `Node <nodeId>: placement block applied, placement mode unconfirmed`; malformed
or other unexpected replies report `Node <nodeId>: placement outcome unknown`, also with
exit 1. A mismatched reply correlation gets its own channel diagnostic and the placement
outcome remains unknown (exit 1). Missing or blank node id, an extra
argument or an option exits 2; missing or invalid command-channel configuration exits 3.
The CLI waits up to 15 seconds. If the outcome is unknown and the block is still needed,
repeat the command manually with the same node id; the CLI does not retry automatically.
Disconnecting does not cancel accepted work, and the current leader checks the mode again
and returns the existing revision for an already confirmed block. See
[the operator command description](../architecture/daemon-lifecycle.md#r4-operator-and-administrator-actions).

Run `php cli.php cluster:uncordon s1` through the closed command port of any
cluster node, including in production. Supply one case-sensitive node id. The
CLI trims surrounding whitespace and sends one request without a confirmation
prompt. Use bare `--cancel-drain` to consent to ending an unfinished drain or
one whose record could not be read.

```text
Node s1: placement open (revision 8) drain=none work=ready browsers=open
```

`drain` is `none`, `complete`, `canceled` when this invocation ended a known
unfinished drain, or `unknown` when the record could not be read. Work readiness
and browser readiness are independent. `work=no_declared_capacity` means the
node is open and declared no slots for placed work.

- Exit 0 prints that line on stdout when the reply confirms `open` at a
  nonnegative revision and reports `browsers=open` or `browsers=none`.
  `none` is the CLI reading of a null entrance in a confirmed applied reply.
- Exit 1 prints the same line on stderr when the browser entrance is `starting`,
  `leaving` or `closed`. Refusals, applied changes with unconfirmed mode, and
  unknown outcomes also exit 1 with their respective diagnostics on stderr.
- Exit 2 reports a missing, blank or extra id, an unknown option, or an option
  value such as `--cancel-drain=false` or `--cancel-drain=`.
- Exit 3 reports missing or invalid command-channel settings.

The CLI waits up to 15 seconds. After an unknown outcome or while the browser
entrance is unavailable, repeat the command manually with the same id. The
leader reads an already open node at its existing revision and reports current
readiness. Disconnecting leaves accepted work in progress.

Run `php cli.php cluster:join s1` on any cluster node, including `s1` itself.
Supply one case-sensitive node id. The CLI trims surrounding whitespace,
sends one request and waits up to 15 seconds for the reply. When the leader
accepts a ready node, the CLI prints one line on stdout and exits 0.

```text
Node East (s1): admitted start=S1 role=slave vote=no work=ready
```

The leader reports `admitted`, `already_admitted` or `rejoined`. With
`work=ready` the node can participate in placement with its declared capacity.
A specific agent may still have no free slot. For `waiting_placement_mode`,
`placement_blocked` or `no_declared_capacity`, the CLI prints the same fields
on stderr with the reported `work` value and exits 1. The admission stands.

The following outcomes also exit 1 on stderr.

- `pending` ends the call while the handshake is in progress.
- `unknown` means the CLI lacks a valid confirmation for this target. A
  channel failure prints its diagnostic first.
- `Refused: <message>` relays the daemon's reason. Correct the reported
  problem before retrying. Check the target node's log for a handshake
  reason if the leader reports `unknown_node` or `node_offline`.

After `pending` or `unknown`, repeat the command manually with the same id.
Compare the id and `start` (`acceptedStart`) with the target's current run.
A repeat checks readiness again, and a new leader may report `admitted` again.

A missing, blank or extra id or an undeclared option exits 2. Invalid
`HILOS_DAEMON_HOST` or `COMMAND_PORT` (TCP range 1–65535) exits 3 before
connecting.

Run `php cli.php cluster:vote:grant m4` on any cluster node, including in
production, to give the running master `m4` a vote. Supply one case-sensitive
node id. The CLI trims surrounding whitespace and asks for no confirmation. It
reads the current voter set, asks for the vote once, and prints one line on
stdout.

```text
Node m4: vote granted. Voter set 2: m1, m2, m3, m4 (majority 3)
```

- Exit 0 also covers a master that has its vote already:
  `Node m4: already has a vote. Voter set 2: m1, m2, m3, m4 (majority 3)`.
- Exit 1 reports on stderr that no vote was confirmed, in one of the forms below.
- Exit 2 reports a missing, blank or extra id, an undeclared option, or a
  `--change` without a value or in another form.
- Exit 3 reports missing or invalid command-channel settings.

`Refused: <message>` relays the reason. When the leader judged the change against
the voter set that stays in force, the message names that set. `not_leader`,
`leader_unconfirmed` and `change_in_flight` name none, the last one even while
the former voter set still stands. Correct the reported problem, then give the
command again. The node has to run as a master, to have saved the current voter
set, and to be linked to every voter and to every live master the leader is
linked to. While any voter is offline, no vote can be given to a new master;
first remove the vote of a voter that is gone with `cluster:vote:revoke`. The
reasons are explained in
[R7](../architecture/voter-set-change.md#r7-when-a-change-is-refused).

`Node m4: the voter set could not be read, no vote was requested` means that
the first reading got no usable answer. Nothing was started. A channel failure
prints its diagnostic above this line.

If the reply to the request is lost or leaves the end open, the CLI reads the
outcome [once a second for up to 30 seconds](../architecture/command-server.md#vote-at-the-command-port).
Reading starts nothing. It ends in one of four ways:

- the change is accepted, with the same line and exit 0 as above;
- `Node m4: vote not granted. …` with the voter set that stays in force. The
  reason did not reach the CLI, and the repeat shows it;
- `Node m4: the voter set has changed since this command. …` with the voter set
  of now. Whether this change was part of the way there is no longer known. Look
  at the voters, and give a new command if the vote is still missing;
- `Node m4: vote outcome unknown`. A refused or failed request prints its
  reason first.

After `vote not granted` and `vote outcome unknown` the CLI prints the line to
run next:

```text
To check or finish this change: php cli.php cluster:vote:grant m4 --change=1-9f2c0a7be4d1c35e
```

`--change` names the voter set number the change starts from and its identifier.
The command then sends the same request again without reading the voter set
first. For an accepted change it prints
`Node m4: change 1-9f2c0a7be4d1c35e is accepted. …` and exits 0. If that change
gave the vote to another node, it says that `m4` is not in the voter set and
exits 1. When the repeated request is refused, the CLI reads the outcome before
it prints the refusal, because the first request could have started the change.

Disconnecting or Ctrl-C does not cancel a change that has started. Repeating the
command by name alone is safe too: the voter set holds a name once, so the node
cannot get a second vote.

Run `php cli.php cluster:vote:revoke m4` on any cluster node, `m4` itself
included, and in production too, to remove the vote of the master `m4`. That
master can be down. The command takes its arguments, reads the voter set, sends
its request once and reads a lost outcome as `cluster:vote:grant` does, with the
same exit codes. It prints one line on stdout.

```text
Node m4: vote removed. Voter set 3: m1, m2, m3 (majority 2)
```

The node stays in the cluster without a vote. The command moves no work off it
and does not remove it; `cluster:cordon` blocks new placements there.

**A name the voter set does not hold is a success too**, with exit 0:
`Node m4: has no vote, nothing was removed. Voter set 3: m1, m2, m3 (majority 2)`.
The command prints it when the leader answers so. It also prints it when the
reply to the request was lost, the change turns out not to have started and the
name is not among the voters. An unknown name, a misspelled one or one in another
case gets the same line and the same exit code, so check the voters in it.

`Refused: <message>` relays the reason here as well.

- `acting_leader`: a leader does not remove its own vote. While the other voters
  have a majority of the voter set without it, restart its daemon so that another
  master takes the lead, then repeat the command. Without that majority a restart
  stops the work of the cluster. If a voter is gone, bring it back or remove its
  vote first. If no more than two voters are left, first give a vote to another
  master with `cluster:vote:grant`.
- `last_vote`: the master is the only voter. Give a vote to another master first.
- `no_majority`: too few of the voters that remain are linked to the leader.
  Restore their links, or first remove the vote of a voter that is gone.

Without a majority of the voters there is no leader, and no vote can be removed.

When no removal is confirmed, the lines are those of the grant in the words of a
removal: `no removal was requested`, `vote not removed` and
`vote removal outcome unknown`. The last two are followed by the line to run next:

```text
To check or finish this change: php cli.php cluster:vote:revoke m4 --change=2-9f2c0a7be4d1c35e
```

For an accepted change `--change` prints
`Node m4: change 2-9f2c0a7be4d1c35e is accepted. …` and exits 0. If that change
was about another node and `m4` has its vote, the command says that `m4` is still
in the voter set and exits 1.

The two repeats differ once the vote has been given again. Repeating the command
by name touches no other vote, but it removes the vote that `m4` has now, even a
new one. `--change` speaks only of its own change: after another accepted change
it says that the voter set has changed, exits 1 and removes nothing.

## Account and session commands

Every one of them is `daemon`: the CLI sends a request and prints the reply, because what
they change lives where the accounts and the sessions do. The first six are the framework's since
HIL-729, and all six are answered by the sessions library in every project, because each of
them ends in a session being told who it is now — the merge by consequence, since a folded-away
account's open tabs have to be signed out before the merge is true. Whether the takeover is
allowed is the framework's own judgement over the people table and the impersonation settings
(HIL-1197, HIL-1170); what a project is asked is the merge's seam — whether these two accounts
may be merged at all plus what this project keeps for a person. A project that wires no merge
refuses it rather than falling silent. The seventh, `second-factor:unlock` (HIL-1285), is answered
by the users library instead: it coordinates the second factor, and the person's agent lifts the
lock on the person's row on its frame (HIL-1406) ([../architecture/second-factor.md](../architecture/second-factor.md)).

| Command | Site | Description |
|---|---|---|
| `admin:grant <userId>` | `daemon` | Grant a user the Hilos admin flag |
| `admin:revoke <userId>` | `daemon` | Take the Hilos admin flag away from a user |
| `admin:create <sessionToken>` | `daemon` | Make a browser session an administrator, minting its user when it has none |
| `impersonate:start <sessionToken> <userId>` | `daemon` | Make an admin session act as another user |
| `impersonate:stop <sessionToken>` | `daemon` | Return an impersonating session to the administrator behind it |
| `account:merge <survivorId> <loserId> [--password=…]` | `daemon` | Fold one populated account into another |
| `second-factor:unlock <userId>` | `daemon` | Lift a person's second-factor app-code lock |

`admin:create` remains a daemon command answered by the sessions holder. The
users library creates a person when the session has none; the holder authorizes
the operation and binds the session (HIL-1898). If no reply arrives within
`AGENT_WAIT_SECONDS`, the holder refuses the waiting command; a later successful
reply can still bind the still-anonymous session. The command's usage, reply and
behavior for a session that already names a person stay the same.

`account:merge` reports what moved as a map rather than a count: the framework moves the
sign-in identities itself and asks the project to move the rows only it knows about, so the
reply carries the project's own tally under the project's own names — in chat, `messages`.
It also has a second way in, as `impersonate:start` and the grant pair do: an admin table
submits the same merge as the `hilos_user_merge` action on the single-user page, the page
forwards it to the library on `hilos_account_merge`, and the outcome comes back to that
page on `hilos_account_merge_done` so the tracked action is completed where it began. That
second way in asks what the command does not: an active administrator and their fresh
confirmation of the merge (the step-up operation `merge_accounts`, see
[step-up.md](../architecture/step-up.md)) — the operator at the console has nothing to
confirm with.

Under the detailed [merge canon](../architecture/account-operations.md#merge-cutover-and-observation),
`account:merge` distinguishes preparing, wait, refusal and end, with the chosen
fates, through the daemon channel. The command sends start or observe
from the form that was typed, holds an open merge until the caller's deadline,
and does not block the event loop. A channel disconnect is neither cancellation
nor success: the outcome is unknown, and the merge is observed again. An open
snapshot exits 6. Success means durable end. A start of a pair whose latest
merge completed answers that saved end; after not_started it opens a new
operation. HIL-1999 connected this command
to the live operation path; an open or unknown outcome remains observable by
operation id.

`impersonate:start` is judged by the same `assertImpersonationAllowed()` as the person's
card, the impersonation settings included (HIL-1170,
[people-table.md](../architecture/people-table.md)): it is refused while impersonation is
switched off, and for a blocked person, a frozen person or another administrator whose
switch is off, in the card's words on the error reply. It asks no step-up — the card's
`impersonate` operation is the browser's alone.

## Settings commands

| Command | Site | Description |
|---|---|---|
| `settings:set <key> <value>` | `daemon` | Set a settings value |
| `settings:reset <key>` | `daemon` | Reset a settings value to its catalog default |

Equal to the general settings screen: catalog, type, key rule; without step confirmation.

## Protected mode commands

| Command | Driver | What it does |
|---|---|---|
| `protected-mode:inspect` | daemon | reads current freeze state, phase, operation, and active passes |
| `protected-mode:pass` | daemon | mints an operator pass during verification window of restore |
| `protected-mode:open` | daemon | operator window entry |
| `protected-mode:close` | daemon | operator window exit |
| `maintenance:enable` | daemon | index agent manual maintenance entry into verification window |
| `maintenance:disable` | daemon | index agent manual maintenance exit to inactive |
| `maintenance:pass` | daemon | index agent manual maintenance pass minting |

## Test-only commands

Some operations are irreversible (deleting an orphan settings row) or time-delayed
(an account deleted N days after a request). To set up or tear down such state for a
test, do **not** engineer idempotency into the test — use a **test-only CLI command**.

These extend `Hilos\Core\CLI\Commands\TestOnlyCommand`, whose `final execute()` refuses
to run unless `APP_ENV` is non-production (same guard as `Seed::isProduction`). Subclassing
is the marker: a reader sees `extends TestOnlyCommand` and knows the command must never run
on prod. Subclasses implement `run()`.

### Catalog update due moment

| Command | Site | Description |
|---|---|---|
| `test:i18n:catalog:due` | `daemon` | Bring the catalog update agent's due moment to now |

```text
test:i18n:catalog:due
```

The command takes no arguments or options. It is available in `test`, `dev` and
`local`. The CLI sends an empty request to the catalog update agent and prints
the reply; it does not start an update. Success prints one JSON line:
`{"previousDueAt":null,"nextDueAt":1761899999000}`. Both values are epoch
milliseconds. `previousDueAt` is the due moment before the command, or `null`
when none was set. `nextDueAt` is the due moment after the command. A missing
or future moment moves to now; one that has already arrived stays, so a later
call returns both moments equal to that same `nextDueAt` while the due moment
stays. An extra argument prints `Usage: test:i18n:catalog:due` and
exits 2. A refused environment, a missing owner, a dropped or timed-out reply,
or an invalid success reply exits 1. Missing channel configuration exits 3.

**The socket refuses a test-only command too, and a handler must not repeat it** (HIL-566).
The CLI class guards the CLI process, but a stray caller does not use the CLI: the command
socket authenticates nobody and the routes exist in every project. So `CommandClient` asks
`NonProductionGate::admitted()` before it branches at all — above both the commands the
master answers itself and the ones it parks for an agent — and answers a refusal with the
same sentence the CLI class raises (`TestOnlyCommandOnProductionException::message()`). The
connection stays open: the gate judges the command, not the caller. Why it authenticates
nobody, and why nothing will be built to change that, is settled in
[../architecture/command-server.md](../architecture/command-server.md#who-may-call-a-command--nobody-is-asked).

**Declaring a test-only command is naming it `test:` — that is the whole declaration**
(HIL-742). `TestOnlyCommandRegistry::isTestOnly()` reads the prefix, and it is still the only
thing the gate asks; there is simply nothing behind it to join any more.

It used to be three declarations: the prefix, an `AgentCommandConfigKey::TEST_ONLY` flag in
the agent's `AGENT_COMMANDS` entry, and a `CommandConstants::MASTER_TEST_ONLY_COMMANDS` list
for the commands the master answers itself — sewn together by two guards that between them
never looked at the `cli-offline-write` role. Both commands living in that gap were named
without the prefix and nothing said so. The prefix is the one kept because a flag is
invisible to whoever reads a name in a log line, a compose file, or a review diff, which is
exactly where both holes were eventually found.

Dropping the flag also made the answer installation-independent: under it, a name was
test-only only where an agent declaring it was registered, so the same name could be gated in
one project and open in another.

What still has to be checked is the other direction — a class that refuses on production must
be named `test:`, and a name saying `test:` must have a class that refuses. That is one unit
guard over the command registry, `framework/tests/Unit/Core/CLI/TestOnlyNameContractTest.php`,
reading `CliManager::commandClasses()`. A wire name the registry never sees — the restore pair
has no terminal half — is held where it goes on the wire, by the latch in
`AbstractCommandChannelTestCommand::sendCommand()`.

A project registers its own commands by subclassing `CliManager` and overriding
`registerProjectCommands()`, calling `addCommand()` for each; the project's `cli.php` then
names the project manager instead of `CliManager`:

```php
final class ProjectCliManager extends CliManager
{
    protected function registerProjectCommands(): void
    {
        $this->addCommand(new ReindexCatalogCommand());
    }
}
```

Use this seam for a test-only command over a feature owned by one project. Commands over
framework-owned state stay in `framework/backend/Core/CLI/Commands/`, even when one
project is their only current consumer.

### Cluster Site MCP reply gate

```text
php cli.php test:cluster:mcp:gate arm <token> <target>
php cli.php test:cluster:mcp:gate <status|release|cancel> <token>
```

Run the command against the local daemon's command socket on the node whose
peer server sends the operation reply. The node must run in a cluster with
`APP_ENV` recognized as `test`, `dev` or `local` by the standard environment
parser, including their aliases, and a registered Site MCP worker.
To arm it, the local peer loop must be attached, the slot must be free, and
`target` must name a declared application Site READ operation.

The command socket accepts a token of 1–64 ASCII letters, digits, underscores
or hyphens. The CLI handles arguments such as `--stock` as options and `-h`
as help before sending a request. For example, run
`php cli.php test:cluster:mcp:gate arm stock-1 shop_check_availability`.
Use the same token for the commands that act on that slot.

The gate can hold one matching successful reply before peer admission for
up to 20 seconds from `arm`, measured on the sending node's monotonic clock.
Site has its own 30-second budget from the operation send. `status` reports
`phase` and `token`. In `held`, `nodeId` names the destination Site node and
`callId` is Site's server-side correlation id.

`release` requires a held reply and resumes its original send once through
ordinary peer admission. `released` confirms that the hold ended and retains
the coordinates. Delivery is confirmed through the ordinary peer outcome.
`cancel` and expiry also resume an already held reply and leave the slot
`canceled` with no reply coordinates. Peer detach or shutdown clears the
status and finishes a reply still held before admission as `NotDelivered`.

A successful action prints one JSON line on stdout and exits 0. Bad
arguments, environment or local gate refusals, and channel failures report
to stderr and exit 1. An unknown option exits 2. A handled command-channel
configuration error exits 3. `--help` prints usage before any action runs.

### Analytics browser entry count

Run `php cli.php test:analytics:browser-entry '<request JSON>'` in `test`, `dev`
or `local` with the analytics section agent running. The CLI takes one JSON
object and sends it to the daemon without opening a database connection.
Supply `entryKeys` as a list of 1–16 lowercase 32-character hexadecimal keys,
including any repeats in the limit. Include all six source fields:
`referrerDomain`, `utmSource`, `utmMedium`, `utmCampaign`, `utmTerm` and
`utmContent`. Use the exact stored string or `null` for each absent value.

The daemon counts loaded entries that match a supplied key and all six source
fields. Each distinct key counts at most once. Success prints one `{"count":N}`
line to stdout, including `{"count":0}` when nothing matches. The result
contains only the count. A read failure produces an error on stderr.

### Account operation probe

| Command | Site | Description |
|---|---|---|
| `test:account:operation-probe <agentId> <action>` | `daemon` | Control a bounded, worker-local account-operation frame probe for an existing local agent |

```text
test:account:operation-probe <agentId> arm --frame-kind=ask|answer|handover [--operation-id=<positive id>] [--stage=<stage>] [--assignment-id=<positive id>]
test:account:operation-probe <agentId> inspect
test:account:operation-probe <agentId> release
test:account:operation-probe <agentId> discard
test:account:operation-probe <agentId> replay --frame-json=<captured full envelope> --copies=1|2
test:account:operation-probe <agentId> expire-idle
test:account:operation-probe <agentId> clear
```

`arm` requires `--frame-kind=ask|answer|handover`. Its optional selectors are a
positive `--operation-id`, `--stage`, and a positive `--assignment-id`. The
`handover` kind means `HILOS_USER_ACCOUNT_MERGE_HANDOVER` carrying the standard
merge copy for the loser in `AccountMergeHandoverSignalData`. The envelope
and its inner signal source must both name the canonical personal agent of
the loser in that copy. The assignment is the survivor's receive assignment.
The project `AccountMergePersonalHandoverSignalData` follows its own route.
Only `arm` accepts selectors. `replay` requires both `--frame-json` and `--copies=1|2`.
The JSON envelope must be a complete typed account-operation ask, answer, or
handover from the addressed source. All other actions accept no options.
Hydration preserves its fields and nested metadata, and replay sends the
envelope through the ordinary worker sender while bypassing capture.

The command is database-free and test-only. The CLI sends it through the local
master to the worker that currently runs `<agentId>`; it does not start or
place an agent, and it cannot arm a future source or a later rebind. `arm`
holds at most one matching frame from that source incarnation. Each
successful action prints one JSON state with `armed` (boolean), `matched`
(captures since `clear`), and `held` (the complete envelope or `null`).
`inspect` is non-consuming. For an existing local personal agent, it can also
report `profileSubscribed` when the serving worker has a subscription mirror.
`true` means exactly one matching profile subscription is admitted to receive
page answers and has already received its first answer. `false` means no
match. The field is omitted when the observation is unavailable or
indeterminate, including an unready or inadmissible match or multiple matches.

`release` sends the held envelope once through the ordinary sender; `discard`
drops it; `clear` also resets the capture count.
`expire-idle` ages
the declared idle window of an existing personal agent. Its next ordinary tick
still applies the subscriber, work, and freeze guards.

The production refusal is enforced by the test-only CLI command and checked
again at the master and worker. The worker acknowledgement uses the existing
`AGENT_WAIT_SECONDS` deadline (13 seconds); the command channel retains its
15-second caller wait and 30-second held-command deadline. If the original
worker goes away before acknowledging, the command is refused. The capture is
worker-local and is lost when that worker process dies. A held envelope can be
released only while the original source incarnation is still current; if it
has stopped or been replaced, `release` discards the envelope and refuses.
External `replay` instead requires a current live local source whose `agentId`
matches both the outer envelope and its inner `SignalSource`. It accepts a
complete valid envelope without proving that the external frame came from
the same earlier source object. This address check promises no delivery
across source death or replacement.
`inspect` reports the worker-local snapshot and does not promise immediate
cleanup on source stop or a lifecycle barrier. If the CLI caller disconnects,
the master abandons its reply wait; the probe is not durable or automatically
rebound.

### Analytics sessionless request probe

| Command | Site | Description |
|---|---|---|
| `test:analytics:sessionless-request <probeId> <expectedIpSha256>` | `daemon` | Compare one sessionless HTTP request with a probe-bound client address digest |

```text
test:analytics:sessionless-request <probeId> <expectedIpSha256>
```

The command accepts exactly two positional arguments: a 32-character lowercase
hex `probeId` and a 64-character lowercase hex `expectedIpSha256`. It is
test-only, available in `test`, `dev` and `local`, and sends the probe to the
Analytics agent; the CLI does not read analytics rows. See the [sessionless HTTP
request example](../architecture/analytics.md#2-four-http-requests-without-a-session-token)
for the request setup, digest, observation results and errors.

### Analytics setting change count

| Command | Site | Description |
|---|---|---|
| `test:analytics:setting-changes <settingKey>` | `daemon` | Count loaded setting changes for one test key |

`settingKey` accepts exactly `example_string`, `example_integer` or `example_boolean`. The command is available in `test`, `dev` and `local`.
Success prints `{"count":N}`. A read failure reports `Refused: Cannot read analytics setting changes` on stderr without JSON.

### Fixture account and session commands

| Command | Site | Description |
|---|---|---|
| `test:user:create` | `daemon` | Create a verified fixture user and identity through the users library |
| `test:session:bind` | `daemon` | Bind an idle anonymous fixture session to an existing user through the sessions library |

```text
test:user:create <email> <passwordHash|none> [--phone=<E.164>] [--theme=light|dark|system] [--language=<code>] [--locale=<code>]
test:session:bind <sessionToken> <userId>
```

`test:user:create` accepts a recognized password hash, or `none` for a magic-link identity.
The optional phone creates a verified SMS identity; the account theme defaults to `null`.
--language and --locale give the account its language and region by code (ru, ru-UA); a
locale needs its language; the same checks and words as a person's own choice.
The user, identity and current legal acceptances are written in one transaction, and the
users-library hook runs after commit. It creates a new fixture rather than upserting an
existing identity. Success prints JSON with `userId`, `email` and `name`; it does not print
the password hash.

`test:session:bind` accepts only an existing idle anonymous session and an active,
unblocked user. It refuses a session with an owner, impersonation state, pending
registration or second-factor state, a pending acknowledgement, or a blocked-user marker.
It binds through the ordinary session authentication path and records the sign-in without
rotating the session token or sending a registration acknowledgement. Success prints JSON
with `sessionId` and `userId`; it does not print the session token. It refuses an already
authenticated session rather than taking it over.

### Contacts fixture commands

| Command | Site | Description |
|---|---|---|
| `test:contacts:block:create` | `daemon` | Create a contact block fixture through the contacts library |
| `test:contacts:block:clear` | `daemon` | Clear a contact block fixture and its contacts by id or exact title |
| `test:contacts:contact:create` | `daemon` | Create a contact fixture inside an existing block through the contacts library |
| `test:contacts:contact:clear` | `daemon` | Clear one contact fixture by id through the contacts library |

```text
test:contacts:block:create <title> [--description=<text>] [--position=<N>]
test:contacts:block:clear <id> | --title=<title>
test:contacts:contact:create <blockId> <type> <value> [--label=<text>] [--visible=0|1] [--position=<N>]
test:contacts:contact:clear <id>
```

All four commands extend `AbstractCommandChannelTestCommand`, implement
`DatabaseFreeCommand`, and are answered by `ContactsLibraryAgent`
(`HILOS_CONTACTS_LIBRARY`), the single writer of `hilos_contact_block` and
`hilos_contact` ([contacts.md](../architecture/contacts.md)). They refuse on a
production-like environment.

- `test:contacts:block:create` creates a contact block with a required non-empty `<title>`,
  optional `--description=<text>` (defaults to `null`), and optional positive integer
  `--position=<N>` (appends after the current last block when omitted). Success prints one
  JSON line: `{"id":1,"title":"Support","description":null,"position":1}`.
- `test:contacts:block:clear` takes either a positive integer `<id>` or a non-empty
  `--title=<title>` (strictly mutually exclusive; giving neither or both prints usage and
  exits 2). Clearing by `<id>` deletes that block and its contacts; clearing by `--title`
  normalizes the title and deletes every block whose title matches exactly, together with
  its contacts. Both forms are idempotent when no matching block exists. Success prints one
  JSON line: `{"deletedIds":[1]}` (or `{"deletedIds":[]}` when already absent).
- `test:contacts:contact:create` creates a contact inside an existing positive integer
  `<blockId>` with a closed `<type>` from `ContactType` and a `<value>` normalized on the
  server, plus optional `--label=<text>` (defaults to `null`), `--visible=0|1` (defaults to
  `1`), and optional positive integer `--position=<N>` (appends inside the block when
  omitted). Success prints one JSON line:
  `{"id":10,"blockId":1,"type":"email","label":null,"value":"support@example.com","position":1,"visible":true}`.
- `test:contacts:contact:clear` deletes a single contact by positive integer `<id>`
  (idempotent when absent). Success prints one JSON line: `{"id":10,"deleted":true}` (or
  `false` when already absent).

**Ownership and cleanup.** A test removes rows created through `create` by their committed
primary `id`, never with a blanket clear. When adding a block through the UI is itself the
subject under test, reserve its unique test-owned title with `--title` before and after the
UI step so teardown removes only blocks matching that title without touching unrelated
blocks. The intro-line setting (`contacts.intro_line`) is written through `settings:set`
and restored from a captured snapshot via `framework/frontend/scripts/settings.mjs`. The
shared Node wrappers live in `framework/frontend/scripts/contacts.mjs`, and the Playwright
test-scoped fixture lives in `framework/frontend/scripts/contactsFixtures.mjs`
([Preconditions — test commands with owned cleanup](../frontend/testing-strategy.md#preconditions--test-commands-with-owned-cleanup)).

### Status moment and settings write commands

Three Status commands bring a production-clock moment to now, so a spec waits for no
production clock (HIL-1856). They follow the per-feature shape of
[Time-based features](#time-based-features-no-universal-clock): the CLI sends the request
and prints the reply, and the agent that owns the state does the work. A fourth Status
test-only command removes one owned, closed silence period after the spec has recovered.
`test:settings:write` remains the separate settings-library write example.

| Command | Site | Description |
|---|---|---|
| `test:status:heartbeat:stale` | `daemon` | Publish the Status heartbeat aged past the reader's stale limit, and hold the owner's publication |
| `test:status:heartbeat:now` | `daemon` | Release that hold and publish a heartbeat now |
| `test:status:work:start` | `daemon` | Move an announced maintenance work's start to now, by its public id |
| `test:status:silence:remove` | `daemon` | Remove one named closed test-owned silence period after its absence is published |
| `test:settings:write` | `daemon` | Write example settings keys through the settings library, one write per pair, in order |

```text
test:status:heartbeat:stale
test:status:heartbeat:now
test:status:work:start <publicId>
test:status:silence:remove <publicId>
test:settings:write <key>=<value> [<key>=<value> ...]
```

The three moment commands are answered by the Status owner (`HILOS_STATUS`, one per cluster),
which alone publishes the public files and writes the announcements. Their behavior and the
reason the owner holds publication after `stale` are in
[status-page.md](../architecture/status-page.md#test-only-moments). Each prints one line with
its moment in epoch milliseconds and exits 0:

```text
Aged the Status heartbeat: alive at epoch ms <aliveAt>, silence <silencePeriodId>
Published a Status heartbeat now: alive at epoch ms <aliveAt>
Started maintenance announcement <publicId>: starts at epoch ms <startsAt>, version <version>
```

The two heartbeat commands take no argument. `test:status:heartbeat:stale` refuses with
`No public Status pair is published yet.` (exit 1) when the owner has no coherent pair to age.
Its reply carries the owned `silencePeriodId` as well as `aliveAt`; repeating `stale` in the same
hold returns the same ID and start. Its other explicit refusal texts are
`Another Status publication command is still pending.`,
`Silence recovery is still in progress. Try again shortly.`, and
`An existing silence is still awaiting publication. Try again shortly.`
`test:status:heartbeat:now` also refuses with that sentence
before the first coherent pair. Otherwise it releases the hold and advances the ordinary
bounded publisher. If a full pair is still being built, the owner keeps one pending correlation
and answers only after a real publication receipt or an error; it does not build the pair in a
synchronous loop or report success early. The owner has a bounded four-second deadline, and the
`statusMoments.mjs` helper retains its existing five-second command-channel budget. Other exact
owner replies include `Another Status publication command is still pending.`,
`Status silence recovery is unavailable. Try again shortly.`,
`Status publication is unavailable. Try again shortly.`,
`Status publication did not complete within its command budget.`, and
`The Status owner stopped before publication completed.` The missing-pair sentence is not the
only failure. The command works under freeze, where the publisher reads detached data and does
no DB work.
`test:status:work:start` refuses a blank or missing public id itself, with usage and exit 2, and
the owner refuses in the administrator's words: the announcement no longer exists; it was
canceled, started or expired; the new window would overlap another announcement; or Status
changes are unavailable during maintenance.

`test:status:silence:remove <publicId>` accepts one positional public ID. Missing, blank or
extra arguments print `Usage: test:status:silence:remove <publicId>` and exit 2. On success it
prints `Removed closed Status silence period <publicId>` and exits 0 only after the owner has
published the period's absence. A host/port configuration refusal exits 3; a daemon refusal or
channel failure exits 1. A successful daemon reply without the same ID prints
`Command failed: the reply carries no matching public id` and exits 1. The owner refuses during
freeze or unavailable DB access, while
publication is held or another command is pending, while silence recovery is incomplete, or
while the target is still open. If matching closed transit exists, it imports the exact facts
and removes that transit before deleting the DB row in its own transaction. The owner then
rebuilds the public projection and replies with `{publicId}` once that ID is absent. This is
single-ID cleanup, not a bulk clear; the CLI only parses, sends and prints through the existing
command channel. Its explicit refusal texts are `Name the closed silence period by its public
id.`, `Status changes are unavailable during maintenance or while runtime state is unavailable.`,
`Status publication is held or another command is still pending.`,
`Silence recovery is still in progress. Try again shortly.`, and
`This silence period has not completed publication.`

**A spec that ages the heartbeat owns the release and exact cleanup.** It stores the returned
`silencePeriodId` for cleanup, calls `test:status:heartbeat:now` first to release the hold, runs
its existing maintenance cleanup and lift, waits for recovery, then calls
`test:status:silence:remove` for that ID
([Preconditions — test commands with owned cleanup](../frontend/testing-strategy.md#preconditions--test-commands-with-owned-cleanup)).
The standalone stop/start journey keeps its existing start/release flow, then beats and removes
the same owned ID. The e2e helpers are `staleStatusHeartbeat`, `beatStatusHeartbeat`,
`removeStatusSilencePeriod` and `startStatusWork` in
`framework/frontend/scripts/statusMoments.mjs`, each with an optional `{host}` and the
existing five-second command-channel budget. A missing-pair refusal from `now` remains valid
before the first coherent pair; later publication failures remain bounded errors.

`test:settings:write` is answered by the settings library, the one writer of settings. Each
argument is split at its first `=`, so a value may itself carry `=`, and the pairs travel
in the order given. The library judges the batch whole before the first write:
1 to 32 pairs of two strings, and only the catalog's example keys `example_string`,
`example_integer` and `example_boolean`. Then each pair is written by the path the settings
screen's add takes, so a pair is one transaction and one table change of its own, and the
first refused write ends the batch: the refusal names the pair's number and why, and the pairs
before it stay written. The successful command-channel reply carries `receiptId` alongside
`writes`. It is the integer journal receipt ID shared by all writes in the batch, or
`null` when journaling is disabled. Success prints one line per pair, so a spec can line
what it sees up with when each write happened:

```text
Wrote <key> = <value>, accepted at epoch ms <acceptedAt>
```

A foreign key is refused with `Only the example settings keys can be written by this test
command.` and an empty, longer or malformed batch with `A test settings write carries 1 to 32
key and value pairs.` — in both cases before anything is written. The policy keys — the
second factor, its trust term, impersonation — are not let in: they answer through the
library's own settle path, with a deferred answer and installation-wide frames, which a batch
does not repeat. The e2e helper is `writeSettings` in
`framework/frontend/scripts/settingsWrites.mjs`; `writeDeliverySettings` in
`framework/frontend/e2e/deliverySettings.ts` wraps it for the delivery window specs and times
each write on the runner's clock.

### Daemon node report and cron firing commands

Two commands bring the Daemon section's own waits to now, so a spec sits out neither a node
agent's reporting interval nor a cron schedule (HIL-1857). Each is the per-feature shape of
[Time-based features](#time-based-features-no-universal-clock): the CLI sends the request and
prints the reply, and the daemon does the work — the master and its node agent for the report,
the master or the worker running the agent for the rule.

| Command | Site | Description |
|---|---|---|
| `test:daemon:node:report` | `daemon` | Have this node's Daemon agent publish its picture now, with fresh master frames |
| `test:cron:fire` | `daemon` | Fire one cron rule once now by its ordinary path; leave its expression unchanged |
| `test:cron:pause` | `daemon` | Pause natural checks on one current rule; an explicit test fire still runs |
| `test:cron:cancel-pause` | `daemon` | Cancel one exact schedule pause without running the rule |

```text
test:daemon:node:report
test:cron:fire <owner>/<rule>
test:cron:pause <owner>/<rule>
test:cron:cancel-pause <id>
```

`test:daemon:node:report` takes no argument. The master raises every frame it owes its node
agent — the set the node agent is sent when it starts: processes, cron, standing, HTTP and
measurements — waits until its process roster has gone out, and only then asks the node agent
(`HILOS_DAEMON_NODE`) to publish its picture at once, past its change throttle; the next change
waits the throttle counted from this report. So the answer says that the report has left and
carries everything the master knew when it was asked; the collector's fan-out to open pages
follows it. Where that report sits in the node's circulation is in
[daemon-section.md](../architecture/daemon-section.md#the-circulation).

`test:cron:fire` takes one argument, cut at its first `/`, so a rule name may carry `/` itself.
The owner is `daemon` for a rule of the daemon itself, sent as no agent on the wire, or the id
of the agent that holds the rule. A daemon rule is fired by the leader's master at once. An
agent's rule is armed by the worker running the agent and fires at the agent's next check; the
answer leaves after that tick's cron report, so the node agent is sent the new run before the
console has its answer. Only a rule the agent returns from `cronRules()` — the set the Cron page
shows — can be armed. Either way the rule runs by the path its schedule takes: its expression
stays unchanged and the schedule does not fire it again in the same minute
([daemon-section.md](../architecture/daemon-section.md#the-schedule)). Each report calculates
`nextRunAt` from that expression and the report time, so a later report may carry a later
`nextRunAt` without another run.

The report and firing commands ask the node whose command socket they reach: the report is
that node's; a daemon rule fires there only if that node is the leader, and an agent's rule only
if the agent runs there.
Each prints one line with the moment, in epoch milliseconds, and exits 0:

```text
Reported node <nodeId>: at epoch ms <reportedAt>
Fired <owner>/<rule>: ran at epoch ms <firedAt>
```

An argument given to the report, or a firing argument with no owner or no rule, is refused by
the command itself, with usage and exit 2. The daemon refuses the report with
`No Daemon node report during protected mode.` while the node's freeze holds,
`The Daemon node agent is not running on this node.`,
`The node could not build its process roster: <problem>` and
`The Daemon node agent did not report in time.` when the roster has not gone out within the
agent's window (`CommandChannelWindows::AGENT_WAIT_SECONDS`). A daemon rule is refused where its
schedule would not run it either: `The daemon has no cron rule <rule>.`,
`Daemon cron rules run on the leader; this node is not the leader.` and
`The daemon's workers are not ready yet.` An agent's rule is refused with
`No agent <agentId> runs on this node.` by the master, `No agent <agentId> runs on this worker.`
and `Agent <agentId> holds no cron rule <rule>.` by the worker, and with
`Agent <agentId> did not check cron rule <rule> in time.`,
`The worker running agent <agentId> went down before the rule fired.` or
`Agent <agentId> stopped before the rule fired.` when it was armed but never fired. Every
refusal exits 1.

The e2e helpers are `reportDaemonNode`, `fireCronRule`, `pauseCronRule` and `cancelCronPause` in
`framework/frontend/scripts/daemonMoments.mjs`, each taking an optional `{host}`.
`fireCronRule` and `pauseCronRule` take the `<owner>/<rule>` key; `pauseCronRule` returns the id
that `cancelCronPause` removes. Which helper a spec calls, and when it repeats the report, is in
[The Daemon section](../frontend/testing-strategy.md#the-daemon-section--names-and-checks) of the
testing strategy.

For a cluster clock-offset spec, set the measured node's probe-answer shift with
`test:cluster:clock:shift --ms=800` (or a negative value); omit `--ms` to reset it to zero.
The command changes only the master's in-memory `peer_clock_reply` wall time, and the shift
lasts until reset or master restart. On the current leader, fire
`test:cron:fire daemon/hilos_cluster_clock_check`, then use
`test:daemon:node:report` on that leader to carry the fresh `standing.clock` through the
existing picture chain. This is a controlled probe answer, not a clock override: browser and
system clocks do not change. The command refuses on production, outside a cluster, for a
non-integer `--ms`, or when its absolute value exceeds 86,400,000 milliseconds.

For a test-only single-link failure, run `test:cluster:link:cut <nodeId>` on the node whose
peer link should be cut. The command schedules closure of that node's working link to the
named peer as a transport failure would; an `ok` reply means the cut was ordered, not that it
has completed. Its JSON payload contains the peer and session id, for example
`{"nodeId":"m2","sessionId":"<16 hex>"}`. The command refuses on a production-like
environment. The master also returns `Missing nodeId` when the request value is absent, empty
or not a string, `This node is not in a cluster: there is no peer link to cut` when cluster mode
is disabled or the peer-session port is absent, and `No working link to <nodeId>` when that peer
has no session with a working connection.

Check completion with `test:cluster:inspect`. Its `peerSessions` array has the live session
for each peer, and `endedPeerSessions` has the latest ended session for each peer. Each row
reports `nodeId`, `sessionId`, `linked`, `linkLosses`, `sent`, `acknowledged`, `resent`,
`duplicatesDropped` and `endReason`. A live row has `endReason: null`. Its `linked` field
reports whether a connection is attached and can be `false` while the session waits to
reconnect. An ended row has `linked: false` and an `endReason` of `resend_buffer_full`, `silence`,
`new_start`, `peer_ended` or `left`. The send counters describe this node's sends, while
`duplicatesDropped` counts duplicates it received. After the link returns, confirm the same
`sessionId` is linked again and `linkLosses` has increased.
When the cluster is disabled, inspect still returns only `{"enabled":false}`; when the
cluster is enabled but its session port is not registered, both session arrays are empty.

#### Pausing a cron schedule while its test checks the rule

The pause and cancellation commands are test-only and refuse on a production-like node.
The `test:cron:pause` owner and address checks match `test:cron:fire`:
`daemon/<rule>` addresses a daemon rule, and `<agentId>/<rule>` addresses a rule held by that
agent. The address is split at its first slash, so the rule name may contain further slashes.
A daemon rule is changed by the leader's master after its workers are ready; an agent rule is
changed by the current worker running that agent.

`test:cron:pause <owner>/<rule>` applies a pause to that current rule instance and prints:

```text
Paused <owner>/<rule>: pause <id>
```

`test:cron:cancel-pause <id>` removes only the pause identified by that id and prints:

```text
Canceled pause <id>
```

An unknown or already canceled id is refused with the reason `No pause <id>`. Each successful
pause or cancellation is logged by the daemon.

While any pause id remains on a rule, natural schedule checks skip it without marking a run
or remembering a missed match. An explicitly armed `test:cron:fire` run is checked before the
pause and still runs by the ordinary path. A spec whose checks could be changed by the rule's
own natural firing pauses it before arming that run, then cancels its id in awaited `finally`
cleanup. Cancellation removes only its own id and does not run the rule; after the last id is
removed, later ordinary checks follow the expression without a catch-up run. The pause belongs
to the current rule instance and disappears when that instance is replaced. The pause itself
changes neither the expression nor run history. Reports keep the ordinary expression and
`lastRunAt`; `nextRunAt` is recalculated from the expression at each report and may advance as
time passes without a run.

### Change log aging command

| Command | Site | Description |
|---|---|---|
| `test:change-log:age` | `daemon` | Move named journal receipts with all their changes into a past UTC month; with --split, a receipt into one month and its changes into the next |

```text
test:change-log:age <receiptId> [<receiptId> ...] --months-ago=<N> [--split]
```

The journal section agent answers. Month M is the current UTC month minus N, and N is an
integer of at least 1. Without `--split` the receipt is placed at 12:00:00.000 UTC on the
15th of month M, and a change at moment t moves to R' + (t - R), where R is the receipt's
moment before the move and R' is its new moment. With `--split` the receipt is the start of
month M+1 minus 1 ms, and each change is the start of month M+1 plus max(0, t - R). Success
prints one line per receipt:
`Aged receipt <id> into <month> at <ISO-8601 UTC with ms>; its <entries> entries into <changesMonth>`.
A parse error prints
`Usage: test:change-log:age <receiptId> [<receiptId> ...] --months-ago=<N> [--split]`
and exits 2: no receipt ids, an id that is not an integer greater than 0, or `--months-ago`
missing or not an integer of at least 1. The action refuses with `No journal receipt <id>`,
`Journal receipt <id> is still open` and `Journal aging is test-only`. A foreign command name
answers `Unknown command: <name>`. A request of another type, an instant that could not be
read, or a nested transaction answers `Change log age did not receive an age request`,
`Change log age could not read the current instant`, or that transaction's own text.
Aged rows land in the journal's first partition, which takes every moment before its upper
bound; the command runs no DDL, and ChangeLogPartitions::ensure() accepts the shape unchanged.
Nothing is announced: the command moves journal rows rather than writing a journaled table under
a receipt, so the journal agent has nothing to publish, and an open Feed or table History shows
the move only when it asks for a fresh window.

### Change log batch state command

| Command | Site | Description |
|---|---|---|
| `test:change-log:batches` | `daemon` | Print archive batches and past UTC months with live journal operations |

```text
test:change-log:batches
```

The archive owner answers — one per cluster, on the leader, so the command from any node routes to
it. Success prints one JSON line with both lists ordered by month ascending.

```json
{"batches":[{"month":"2026-08","state":"archived","protectedFromNight":false,"file":"2026-08.v1.jsonl.gz"},{"month":"2026-09","state":"returned","protectedFromNight":true,"file":"2026-09.v1.jsonl.gz"}],"liveMonths":["2026-07","2026-09"]}
```

Each entry in `batches` carries `month` (`YYYY-MM` UTC receipt month), `state` (`transferring`,
`archived`, `returning`, or `returned`), `protectedFromNight` (`true` or `false`), and `file`
(`<YYYY-MM>.v<N>.jsonl.gz`, or `null` when file version is 0; a returned batch keeps its archive
file name). `liveMonths` lists the `YYYY-MM` months before the current UTC month whose operations
are still in the journal database. It uses the
[nightly transfer's month membership](../architecture/change-log.md#a-batch-is-the-month-of-its-receipts),
so entries under a live receipt follow the receipt's month. Returned months with live operations
appear in `liveMonths`. Either list is `[]` when empty. A report with neither archive batches nor
past live operations prints `{"batches":[],"liveMonths":[]}` and exits 0. Any argument prints
`Usage: test:change-log:batches` and exits 2. Refusals print
`No agent in this installation answers test:change-log:batches` when the journal is not enabled, or
`Unknown command: <name>` for a foreign command name. A reply must contain a `batches` list and a
`liveMonths` list of strings and be encodable as JSON. Otherwise the command prints
`Command failed: the reply is missing a field` and exits 1. The archive owner answers between
calls. If it is busy, the command waits within the command channel's reply deadline. When that
deadline expires the command reports the channel failure. Read the report after the operation
finishes when a test needs its final state. Nothing is written and nothing is announced.

### Change log month forgetting command

| Command | Site | Description |
|---|---|---|
| `test:change-log:forget <YYYY-MM>` | `daemon` | Forget one past UTC month of the journal and archive |

The cluster's archive owner answers requests from every node.
The request carries `{"month":"2026-08"}`. An example success reply is
`{"month":"2026-08","entries":4,"files":2,"batch":true}`. The command prints
`Forgot 2026-08: 4 entries, 2 files, batch removed` and exits 0. The entry
count uses the affected row counts of the call's `hilos_change_log` deletes. The file
count covers the files removed by the call. When there is no batch row, the
reply carries `"batch":false` and the output ends with `batch absent`.

After validating the environment and month, the owner checks the `Remove` claim
on `changeLogBatches` before reading the batch or changing rows or files.
It reads and removes inside the
[archive boundary](../architecture/change-log.md#the-owner-and-its-directory). When
another process holds it — a full backup taking the journal's SQL — the
command is refused with `Change log archive boundary is held; try again`,
nothing is removed, and the request can be repeated.
It deletes the month's journal rows in bounded portions using
the [archive's month membership](../architecture/change-log.md#a-batch-is-the-month-of-its-receipts).
The open receipt map covers every batch, including receipts archived under a different month.
It then removes every version of that month's `.jsonl.gz` file and its
`.part` files. Finally it removes the batch row through an ORM action that
announces the deletion. A retry removes whatever remains. A month with no rows,
files or batch succeeds with zero counts and `batch absent`. Unpublished return manifest
chunks are cleaned up when returning the same month and on archive owner startup.

Giving zero arguments or more than one prints
`Usage: test:change-log:forget <YYYY-MM>` and exits 2. The archive action
refuses on a production-like environment with `Change log forgetting is test-only`.
The current UTC month or a future month gets
`Only a past month can be forgotten: <month>`. An invalid month gets the
parser's reason, `Expected a change log month in YYYY-MM form` or
`Cannot parse the change log month`. A foreign command name gets
`Unknown command: <name>`. With the journal disabled, the channel replies
`No agent in this installation answers test:change-log:forget`. The shared
command channel printers handle refusals and channel failures.

### Time-based features: no universal clock

There is deliberately **no injectable clock, `now()` override, or global time-mock** in the
framework, and we do not add one. A single knob that fast-forwards time — "purge the account
in 5 seconds instead of 21 days" — is exactly what must never be reachable on prod, and a test
cannot test its own harness, so the only guard is discipline: keep the capability small and
per-feature so it is obvious in review.

So each time-based feature gets its **own** narrow test-only command that brings its moment to
now. Time-based is any wait a feature owns, not only a stored timestamp: a grace period or an
expiry, a scheduled round or a cron rule, a delivery window, a polling or reporting interval, a
heartbeat and the threshold that calls it stale, a cooldown or a rate limit, a rotation by age,
a delay before an answer. The command ages the one moment the feature reads — or releases what
it holds — so the logic fires now. For example `test:account:force-purge` initiates and prints;
the live sessions holder moves the request's moment to now and runs the existing erasure.
In the split erasure, the same command triggers the live owners, which write and move the
moment, and reports the actual outcome without a direct CLI database write: "Erased" only
for a completed erasure, the stage reached with exit code 6 for one not yet begun or not
finished, and an unknown outcome when no reply arrives; running it again watches the same
erasure. The outcomes are listed in the
[erasure canon](../architecture/account-operations.md#erasure-cutover-and-observation).
Its live entry uses the same durable operation as due erasure from HIL-1952.
Write these per-feature and carefully; never generalise them into a shared time-travel
utility. The Status heartbeat and
its stale limit, and an announced maintenance start, have theirs, with a batch of settings
writes beside them: see
[Status moment and settings write commands](#status-moment-and-settings-write-commands). A
Daemon node report and a cron rule's run have theirs in
[Daemon node report and cron firing commands](#daemon-node-report-and-cron-firing-commands).
The change log journal's months have theirs in
[Change log aging command](#change-log-aging-command).
The catalog update agent's due moment has its own in
[Catalog update due moment](#catalog-update-due-moment).
Running a rule once is not a time machine: `test:cron:fire` serves every cron rule, yet it runs
the one rule now by its ordinary path without changing its expression. A reported `nextRunAt`
is calculated from that expression at the report time and may advance as time passes without a
run. When the test's own assertions can be changed by that rule's natural firing, use its
test-only schedule pause and cancel it in awaited cleanup
([Pausing a cron schedule while its test checks the rule](#pausing-a-cron-schedule-while-its-test-checks-the-rule)).

**The command also stamps the moved moment where its reader reads it.** A browser counts down
from the moment the server sent it, and a pause shortened in advance kills the very state the
test has to see. So `test:verification:end-pause` ages the address's resend gate *and* stamps
that browser's line at now, changing neither the production cooldown nor the cap (HIL-1186,
[../architecture/verification-codes.md](../architecture/verification-codes.md)). Try this
shape first whenever a test meets a timer.

Use the feature command by default. The canonical
[Time rules](../frontend/testing-strategy.md#time--a-command-brings-the-moment-to-now)
also allow a setup that catches the same regression without waiting for the clock and a
narrow temporary e2e real-wait exception; follow their conditions. Real-clock waits outside
that exception, including every such PHP-test wait, and any shortening of a production
timer through test env or a compose overlay need the owner's approval in the leaf's contract
([../../../agents.md](../../../agents.md#contract-approval-gate-hard-stop)). A smaller
stand timer changes the clock for every spec on that stand.

A production value is not proved by waiting it out: the default or the constant is a unit
test's assertion.

Where the period itself is the behavior under test — the cadence of a delivery window — the
test observes a few real periods at the value the product runs with, and a command drives the
source instead of a slow UI; it does not stretch or shrink the period to fit. Those real
waits follow the same exception and approval boundaries in the canonical Time rules.

**A test-only command is not a production lever.** It extends `TestOnlyCommand` and is refused
on production and on the socket (above), so a plan does not rule one out as "a new CLI" or "a
new production action". The feature command needs no approval under the time gate.

Specs written before this rule still wait one clock: the OAuth agent's request deadline, waited
out through a stand gateway delay or hold. It is debt, not a pattern to copy.

## Database-free commands

The CLI bootstrap connects the database before running a command. A command that must work
when there is no database to connect to declares that itself, by implementing the empty
marker `Hilos\Core\CLI\Commands\DatabaseFreeCommand` — the same "implementing it is the
whole declaration" shape as `TestOnlyCommand`, and a project command declares it the same
way. `CliApplication` asks `CliManager::requiresDatabase()` and skips the connect; an
unregistered command name skips it too, so a typo answers `Unknown command` instead of a
connection failure.

Marked today: `db:framework:baseline` and `db:framework:pull` (write versioned source files
without reading a database),
`db:wait` (its poll *is* the connect, and it has to run before the server
answers), `agent:restart` (the master coordinates the stop and start over its command
socket, and the CLI process has no database work), `cluster:cordon`, `cluster:uncordon`,
`cluster:join`, `cluster:vote:grant` and `cluster:vote:revoke` (the CLI asks the cluster
leader over the command socket and does no database work),
`test:orm:forget` (only the addressed
live process forgets ORM state; see [the test-only canon](../testing/orm-forgetting.md#forgetting-loaded-orm-state)),
`test:stand:reset`, `test:files:reset`, `test:logs:reset`, `test:backup:reset`,
`test:db:reset` (when `ANALYTICS` or `CHANGE_LOG` is declared, it initializes
only the filesystem and clears the journal scope and the change log archive first;
then it opens its own server-level connection because it drops and recreates the
database `DB_DATABASE` names),
`help` (prints the registry it was handed),
`test:cluster:inspect` (talks only to the local command socket, so the multi-node harness
can inspect a network-partitioned node that cannot reach MySQL either), the cluster client
family `test:cluster:client:attach` / `:detach` / `:send` / `:fanout` and the three drills
beside it, `test:cluster:link:cut`, `test:cluster:db:announce` and
`test:cluster:agent:place` (same reason: the
master answers them out of memory, and a partitioned node is exactly where they are worth
running), `test:cluster:agent:cancel` (the master answers it out of memory too, but only
on the leader: any other node refuses),
`test:cluster:db:session` and `test:cluster:db:query` (the CLI talks only to the
local command socket; the node's probe agent uses its application connection, and both
commands print JSON), `test:cluster:signal:send` (the CLI talks only to the local command
socket, and the node's sender probe replies when it queues the ping),
`test:cluster:signal:gate <arm|status|release|cancel> <token>` (the local peer server
holds one resolved probe request for up to 120 seconds from arm, using monotonic time.
The JSON reply gives `phase` and `token`, with `nodeId` and `sendId` once held.
Release opens a request for the same send and adds its admission `sessionId`, which
can be `null`. Status then returns `released` with the actual `requestId`, or
`settled` with the same coordinates and `accepted`, `outcome`, and `reason`.
`accepted` records whether the peer callback finished the original send. A
suppressed callback still supplies its outcome and reason for diagnosis.
The release evidence stays readable until cancel for its token, the next successful
arm, peer detach, or shutdown. Available on non-production cluster nodes with both
signal probes registered),
`test:cluster:page:gate arm <token> <sessionTokenHash> <page> <kind> <nodeId>` and
`test:cluster:page:gate <status|release|cancel> <token>` (the local command socket
on the non-production cluster master serving the test tab. Arm selects the only
indexed live tab for the lowercase session hash and the live logical session
of the named remote node. Kind is `page_subscribe` or `page_update_subscription`.
The slot lasts up to 120 seconds from arm. Successful commands print JSON with
the phase and token. The matching original POLICY page attempt pauses before
peer send. After capture, the receipt gives its page, kind, node and the
socket's attempt sequence as a string in `deliveryId`.
Release while armed refuses. Release of a live attempt continues its original
send once. `released` means transport took responsibility for the send,
including when it queues the frame for later numbering. If transport refuses
before taking responsibility, release and subsequent status or release calls
for that token return a command error. The browser receives the usual answer
or refusal. An obsolete attempt is `retired`. Cancel and expiry free the slot
and continue a held attempt if it still owns the delivery),
[`test:cluster:mcp:gate`](#cluster-site-mcp-reply-gate) (the CLI talks to the
local command socket and the node's peer server owns the hold),
`test:notification:emit`, `test:user:create` and `test:session:bind`
(the CLI sends each to its owning library and prints the reply; database work stays in the daemon),
`test:contacts:block:create`, `test:contacts:block:clear`, `test:contacts:contact:create` and
`test:contacts:contact:clear` (the CLI sends each to the Contacts library and prints the JSON reply;
database work stays in the daemon),
`test:status:heartbeat:stale`, `test:status:heartbeat:now`, `test:status:work:start`,
`test:status:silence:remove` and `test:settings:write` (the same shape: the Status owner or the
settings library answers and writes, and the CLI process has nothing to read or write —
HIL-1856 and HIL-1886),
`test:account:force-purge`, `test:account:operation-probe` (the master routes it
to the worker running an existing local agent; the CLI does not read or write
database state), `test:analytics:sessionless-request` and `test:analytics:setting-changes` (the CLI sends each to
the Analytics agent; database reads stay in the daemon), `test:verification:sweep`,
`test:legal:hold` (the users library creates the held acceptance if missing without publication,
then the personal owner removes later rows; the library checks the result before publishing),
`test:i18n:language:on <code>`, `test:i18n:language:off <code>`,
`test:i18n:language:delete <code>`,
`test:i18n:locale:on <code>` (a countryless locale or a language-COUNTRY pair),
`test:i18n:country:off <code>`, `test:i18n:country:on <code>` and
`test:i18n:country:set <code> <on|off> <defaultLocale|none>` (every row they cause is written by
the agent that answers them, so the CLI process itself has nothing to read or write),
`test:i18n:connection-country <country|none>` (the sessions library answers it and holds the
substitute in the country lookup object, so the CLI process itself has nothing to read or write),
`test:i18n:catalog:due` (the catalog update agent answers it and holds the due moment,
so the CLI process itself has nothing to read or write),
`test:connection:liveness` (the master answers it out of memory, from the browser sockets
it holds, and the flag it may cause is written by the owner of the connections collection,
so the CLI process has nothing to read or write either — HIL-1860),
`test:daemon:node:report` and `test:cron:fire` (the master, its node agent and the worker
running an agent answer them, and whatever a fired rule writes it writes in the daemon, so the
CLI process has nothing to read or write either — HIL-1857),
`test:table:lag` (the master answers it out of memory and writes its own node's lag row,
so the CLI process has nothing to read or write either — HIL-1020), `test:table:refuse`
(the same shape: the master answers it out of memory and writes its own node's refusal row
— HIL-1131), `test:admin-view-mode` (the master answers it out of memory and writes its
own node's admin view mode row — HIL-1249; refused on a node of a cluster — HIL-1274),
`protected-mode:inspect` (reads in-memory state and has to answer on a frozen node, which
is exactly where a connect would hang), the operator family `protected-mode:pass` /
`:open` / `:close` (the backup agent answers them and drives the freeze, so the CLI
process writes nothing), the manual maintenance family `maintenance:enable` / `:disable` /
`:pass` (the index agent answers them and drives the freeze, so the CLI process writes
nothing), the protected-mode drive family `test:protected-mode:enter` / `:leave` / `:open`
/ `:pass` / `:close` (the drive commands write nothing from this process, and the rows the
mint and the close move are the agent's) and the account and session family `admin:grant`
/ `:revoke` / `:create`, `impersonate:start` / `:stop` and `account:merge` (same reason as
`test:notification:emit`: every row they cause is written where the account lives),
`settings:set` / `settings:reset` (every row they cause is written by the library), and
the cluster TLS family `cluster:tls:ca` / `:issue` / `:trust` (they need no database at
all: they issue the certificates of a cluster that may not exist yet, print PEM and
nothing else, and are run exactly where there is no installation to connect to —
HIL-1034). Everything else keeps the full connect plus `Hilos::init()`.

Because the whole registry is now constructed *before* the connect, a command constructor
must not touch the database or Hilos state. Do that work in `execute()`.

## Typical development flow

```bash
# After changing DB schema (add column, new table):
php cli.php db:migration:up

# Reset test database:
php cli.php test:db:reset
```

## Declaring a new command

Four declarations, all made by the command about itself, all read by the spine:

1. **the site** — `execution()`, always; a departure from the daemon rule carries its
   reason ([command-execution.md](command-execution.md));
2. **the database** — implement `DatabaseFreeCommand` when the bootstrap must not connect
   (above);
3. **test-only** — extend `TestOnlyCommand` and name the command `test:*` (above); the
   prefix is the declaration, and the guard fails if the two disagree either way;
4. **the options** — `OPTIONS` names every option that `execute()` or its helpers and
   parents read. Read an option by name (a constant or a literal), not through a
   variable. Do not hand `$options` to another class. An option the command has not
   declared never reaches the command.

Checked automatically: `CLI-OPTIONS-DECLARED`, see
[automated-checks.md](../code-style/automated-checks.md).

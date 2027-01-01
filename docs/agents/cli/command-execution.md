# Where a CLI command's work happens

One rule, and every departure from it is written down in the code.

> **The daemon does the work. The CLI process initiates it and prints the answer.**

Read this before adding a CLI command, before moving work between a command and an agent,
and before writing anything from a CLI process that a running daemon also writes.

## Why the rule exists

A Hilos installation has one owner per piece of state: an agent owns its catalog, the
master owns its runtime, the daemon owns the database it holds connections to. A CLI
process that does the work itself becomes a second owner for as long as it runs. Nothing
detects that, and the damage does not surface as an error — it surfaces later as data
nobody can account for.

Doing the work in the daemon also means the work happens where the state already is: the
backup agent rescans its own storage after a change, the index agent announces a
re-decision to the pages that show it, the master closes the connection it holds. A CLI
process that edited the same files or rows would leave every one of those follow-ups
undone.

## The five sites

A command declares exactly one, through `CommandInterface::execution()`:

| Site | What it means | Owes a reason |
|---|---|---|
| `daemon` | The rule. The CLI sends a request and prints the reply. | no |
| `daemon-spawned` | A child process the daemon starts itself; no operator at its entrance. | yes |
| `cli-read` | Work in the CLI process that changes nothing. | yes |
| `cli-offline-write` | Work in the CLI process that WRITES state; admissible only while no daemon runs. | yes |
| `cli-source-write` | Writes versioned project sources before deployment; no running daemon owns these files. | yes |

A `daemon-spawned` declaration is the entrance of a child the daemon already starts; it is not a licence to move new long work into one — see [../antipatterns/child-process-for-long-work.md](../antipatterns/child-process-for-long-work.md).

The reason is a sentence in the declaration, not a comment near it:

```php
public function execution(): CommandExecution
{
    return CommandExecution::cliOfflineWrite(
        'the schema the daemon boots on is applied before it starts, from the container'
        . ' entrypoint and composer test:db-prepare',
    );
}
```

`daemon` owes nothing because it is the rule rather than an exception to it;
`CommandExecution::daemon()` takes no argument, and its `reason` is null. The four
departures cannot be built without one — the argument is required by the factory, and a
reason that is blank fails `CommandExecutionRoleTest`.

A `daemon` command's journaled writes go under a `cli` receipt opened by the worker;
a `cli-offline-write` or `daemon-spawned` command's writes carry none — see
[change-log.md, The Receipt](../architecture/change-log.md#the-receipt).

## The transport is not the site

`backup:restore-request` sends one frame over the command channel and an agent does the
work; a `cli-offline-write` migration writes the schema from the CLI process itself, even
though a socket is opened in front of it — the presence probe below. Both declarations
describe *which process does the work*, and neither is about the socket: the site never
answers *which transport carries the request*, nor whether one was opened at all.

The rule was written with `daemon:status` as its example, back when that command read the
HTTP status endpoint and was `daemon` all the same. HIL-749 moved it to the command
channel — its declaration did not move with it, which is the rule holding rather than
lapsing.

## Writing beside a live daemon is refused

`cli-offline-write` is the one site the CLI spine acts on. Before such a command starts,
`CliApplication` asks `DaemonPresenceProbe` whether anything answers on
`HILOS_DAEMON_HOST:COMMAND_PORT` — one short TCP connect, no request and no reply, because
an accepted connect already answers the only question.

| Presence | What happens |
|---|---|
| nothing listening | the command runs |
| a daemon answers | refused, `ExitCode::ERROR` |
| the channel address cannot be formed | refused, `ExitCode::CONFIG_ERROR` |

**The third row is fail-closed on purpose.** Not knowing is not permission. The two
mistakes cost differently: a wrong refusal costs an operator one message, and a wrong
admission costs a database with two writers. The consequence is real and worth stating —
an environment that names no command channel cannot run migrations at all, so a container
that runs them has to be told the address even when no daemon exists there yet.

The other four sites are never probed. `daemon-spawned` least of all: a restore child
writes to the database *while the daemon is up*, legitimately, under protected mode, and
there is no operator in front of it to read a refusal.

## The guard

`CommandExecutionRoleTest` (framework) reads `CliManager::executions()` — the registry
answers for itself, framework and project commands alike, because collecting the
declarations any other way would mean walking the class tree with Reflection, which this
project forbids (HIL-538). Asking the registry is also what lets one guard reach a registry
the framework does not own, so a project that adds commands of its own is covered by it
without writing a second guard.

It fails when a command departs from the rule without a stated reason. It cannot fail for a
*missing* declaration, because `execution()` is a contract method: a command without one
does not compile.

The project guard that watched the temporary local writes for `HIL-729` was deleted with
them; project commands remain covered by the framework guard through the shared command
registry. A test-only command over a feature owned by one project belongs in that project.
Commands over framework-owned state stay in the framework even when one project is their
only current consumer. Temporary exceptions name the ticket that ends them, so an
exception cannot outlive its plan silently.

`TestOnlyNameContractTest` (framework) stands beside it and reads the same registry through
`CliManager::commandClasses()`, for the other rule a command declares about itself: a
command is test-only when it is named `test:*`, and that name has to agree with what the
class does (HIL-742). It fails in both directions — a `test:*` name whose class does not
refuse on a production-like environment, and a class that refuses under a name without the
prefix. Before it there were two half guards, one over agent-owned commands and one over
the channel family, and neither ever looked at `cli-offline-write`; both commands that lived
in that gap were misnamed, which is how the gap was found.

What neither guard covers is a wire name no registry holds — `backup:restore-request`,
`backup:restore-status` and `cluster:vote:status` have no terminal half at all. Those are refused where they go on the
wire, by the latch in `AbstractCommandChannelTestCommand::sendCommand()`.

## Today's departures

**`cli-read`** — `help` (the registry is already in this process), `db:wait` (polls a
database that is still coming up), `db:migration:status`, `db:schema:status` and
`llm:ping` (they answer about an installation whose daemon did NOT start, which is when
the answer is wanted), `backup:verify` (hashing gigabytes must not run inside the
monopolistic backup agent's loop), `cluster:tls:ca`, `cluster:tls:issue` and
`cluster:tls:trust` (they issue key material for a node that may not run yet and print it;
nothing the installation owns is read or written, and where the file goes is the operator's
to decide — one reason, declared once on `ClusterTlsCaCommand::EXECUTION_REASON`, HIL-1034).

**`cli-offline-write`** — `db:migration:up` / `:down` / `:retry` / `:release`, `db:seed:apply`,
`test:stand:reset`, `test:files:reset`, `test:logs:reset`, `test:backup:reset`,
`test:db:reset`, `test:user:seed`, `test:verification:expire`, `test:session:expire`,
`test:orphan:create` / `:delete` and `test:setting-override:create` / `:delete`. All of them
prepare the schema and the fixtures the daemon later boots on, from the container
entrypoint and from `composer test:db-prepare` — except the `test:setting-override:*` pair,
which nothing calls automatically; it stands as a worked example of the mechanism, run by
hand.

**`daemon-spawned`** — `backup:run` and `backup:restore-run`, both spawned by the backup
agent (HIL-729 brought them in from chat; before that the framework had none).

**`cli-source-write`** — `db:framework:pull` writes versioned project migration sources
before deployment and declares `CommandExecution::cliSourceWrite()` with the reason
`writes versioned project migration sources before deployment; no running daemon owns these files`.
`db:framework:baseline` writes one new project's composite framework baseline to its
configured Schema track before deployment. It uses `Migration::trackPath()` and
`Hilos::appClass()`, takes no options or positional arguments, and does not apply SQL. It
declares `CommandExecution::cliSourceWrite()` with the reason
`writes a composite framework baseline into versioned project sources before deployment; no running daemon owns these files`.
Both commands are database-free and need no command-channel address or presence probe. This
site does not admit writes to installation state: migrations, seeds and fixtures retain
their existing `cli-offline-write` gate.

## When a command's daemon half is missing

Reaching a daemon that answers nothing is not the same as reaching no daemon, and the CLI
says so in two sentences rather than one:

- `Cannot reach the daemon command channel at <host>:<port>`
- `The daemon did not answer <command> within 15s`

Both come from `CommandChannelClientTrait::channelFailureText()`, which is the only place
either is written; a command prints its own SUCCESS, because that is its to word. Both
answer `ExitCode::ERROR`.

The budget in that sentence is not the trait's own. It is the MIDDLE of three nested waits
declared together in `Hilos\Constants\CommandChannelWindows`: the agent gives up first and
says why, the CLI gives up next with the sentence above, and the channel drops a held request
last of all. Change one of the three there, not here — the innermost is derived from this one
so that the order cannot be got wrong.

## When the daemon has nobody to hand the command to

A name that reaches the daemon and finds no agent behind it used to read as the timeout
above: the router returned an empty destination list, nothing answered, and the operator
waited out the whole CLI budget to be told the daemon was silent — which it was not. The
daemon knows, at the moment it happens, that the work will not be done, so it says so
(HIL-730). Three sentences, one per way it knows:

- `No agent in this installation answers <command>` — no entry in
  `Hilos::getCommandAgentRoutes()` for that name. One sentence covers both a command that
  does not exist and a command whose feature this installation never activated: telling
  them apart needs the CLI registry, and the master deliberately does not hold it.
- `No node of this cluster runs the agent that answers <command>` — nothing placed the
  owning agent anywhere.
- `The node running the agent for <command> is unreachable` — the node is known and the
  link to it is not. Worded apart from the one above it because the two are fixed apart.

A fourth silence stays: a handler that neither threw nor replied is still waited out, and
nothing on the path knows it happened. What is no longer silent is a handler that threw —
its `AgentException` becomes `<command> failed: <reason>`, the same relay the payload check
beside it already did. The command port is closed, so the reader is the installation owner.

A request carrying no correlation id is logged and left alone in all three daemon cases:
nothing is held for it, and a reply addressed at nobody is a delivery that fails later and
further away than the drop it replaced.

## Which stream a command writes to

A command's SUCCESS goes to stdout, because that one is the result. Everything else — the
two transport sentences above, and any refusal the daemon answers with — goes to stderr
through `CommandChannelClientTrait::printRefusal()` / `printChannelFailure()`, which relay
the daemon's reason as `Refused: <message>` and answer `ExitCode::ERROR`.

A command does not word a refusal itself, for the reason it does not word a transport
failure: thirty-five of them used to, and twenty-seven called it `Command failed` while
eight called it `Refused`, for one and the same reply. A command that has a FACT beyond the
refusal — `backup:restore` knows the run may still be going, and that there is a `--cold`
road — writes it as a second line in the same stream, under the shared one. It does not get
a parameter on the shared printer: two facts are two lines, not one sentence with a slot.

The wording and the writing are separate methods on purpose. Nothing in this repository can
read stderr back — PHPUnit's output expectations see stdout only — so the sentences are
returned by `channelFailureText()` / `refusalText()` and pinned there, and a test double
stands in for the stream by overriding `printToStandardError()`.

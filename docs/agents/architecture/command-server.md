# Command Server (CLI ↔ Daemon Control Plane)

Operator commands (e.g. granting a user admin) reach the running daemon over a
**dedicated socket control plane**, not over HTTP. A web protocol is deliberately
kept out of the control plane: the command channel is its own server alongside
the HTTP-status and WebSocket servers.

- `CommandServer` / `CommandClient` — newline-delimited JSON framing.
- `AsyncCommandClient` — the outgoing client a CLI command uses (PHP has no
  outgoing WS client, only server-side representations — hence a purpose-built
  socket).
- `COMMAND_HOST` / `COMMAND_PORT` env (catalog defaults, so projects that do not
  use commands need no env changes). The default host is `127.0.0.1`: out of the
  box the channel is bound to the loopback, and a stack that needs it over the
  network names the address itself, the way every demo does.

**This page is the transport.** Which process a command's work happens in is a separate
question with its own rule — the daemon does the work, the CLI initiates it — and its own
page: [../cli/command-execution.md](../cli/command-execution.md). The two are independent
on purpose: `backup:restore-request` reaches the daemon over this channel and hands the
work to an agent, `cli-offline-write` does its work in the CLI process without opening a
socket at all, and the presence probe in front of that write opens a socket here without
ever speaking the protocol above.

## Who may call a command — nobody is asked

The framework does not check who calls a command, and it will not. Not because it
delegates the check to the project — there is nothing to check. A shared secret or an
address list duplicate a closed port; mutual TLS is not code but network configuration;
and per-operator rights rest on an identity a CLI caller does not have — no session, no
user, only an open socket. Two things do the work instead, and both are in place: the
environment gate refuses destructive `test:` commands on a production-like node, and
binding the port closes access. The second is not advice but a condition of a correct
installation: `admin:grant`, `admin:revoke` and `admin:create` ride this channel and the
environment gate does not stop them, so the command port is never exposed where a
stranger can reach it.

**A shared secret differs from a closed port in exactly one scenario** — the one where
the port is reachable by strangers over the network. There it does not cure anything, it
substitutes for the cure. A single key per installation sits in the env of every
container and in every compose file, it hands out the feeling of protection, and it takes
away the operator's reason to close the port — while the closed port protects strictly
more.

**The environment gate judges the environment, not the caller.**
`NonProductionGate::admitted()` (`framework/backend/Environment/NonProductionGate.php`) is
fail-closed, and on this socket `CommandClient`
(`framework/backend/Socket/Client/CommandClient.php`) asks it above every branch of the
parse, so a stray caller meets it as surely as the CLI process does. What it reaches,
though, is only the names that say `test:` — which is the whole test-only declaration
(HIL-742). `admin:grant`, `admin:revoke` and `admin:create` do not say it, and their classes
match: `framework/backend/Core/CLI/Commands/AbstractSetAdminCommand.php` and
`framework/backend/Core/CLI/Commands/AdminCreateCommand.php` are both declared
`implements CommandInterface, DatabaseFreeCommand` and neither extends `TestOnlyCommand`, so
all three pass the gate on any node at all. The bound port is what stands between them and a
stranger.

**The project owns the perimeter, not an authorization layer.** Whoever needs to know the
caller puts that in front of the door: a port that is not published, a network policy, a
separate entrance of their own for operators. The framework declares no extension point
inside the channel.

**The CLI has one door, and this is it (HIL-749).** `daemon:status` and `daemon:monitor`
used to be the exception: they read the HTTP status endpoint instead of this channel. Both
now send `CliCommands::DAEMON_STATUS` here — the command through
`CommandChannelClientTrait`, the monitor through an `AsyncCommandClient` it holds itself,
because a five-second round-trip would freeze a screen that repaints once a second. So
there is one port to close and one place the "nobody is asked" rule has to hold.

**The endpoint itself stays, and is no longer a CLI door.** `GET /status` serves the
preview stand, which publishes each demo's status port under a subdomain of its own
(`framework/docker/caddy/Caddyfile`), so it is an outside observation surface with a live
consumer. What changed is that the framework registers it once, in `DaemonManager::boot()`
next to the root hint that promises it, instead of each project repeating the line —
and that both doors read the master's last measurement through
`DaemonStatusSource::daemonStatusSnapshot()`
(`framework/backend/Core/Daemon/DaemonStatusSource.php`).

## Request / reply DTOs

```php
new CommandRequestDTO(correlationId: 'ab12…', command: 'admin:grant', payload: [...]);
CommandReplyDTO::ok($correlationId, $payload);
CommandReplyDTO::error($correlationId, 'No such user: 7');
```

Both implement `SignalDataInterface`; `SignalDTO` serializes `dataType =
get_class($data)` and restores via `::fromArray`, so no separate signal-data
classes are needed.

`CommandReplyDTO::error()` is the whole shape of a refusal, whoever builds it — an agent
that refused the work, or the daemon that found nobody to hand it to (HIL-730). There is no
second status and no second key: `STATUS_ERROR` with the sentence under `FIELD_MESSAGE`.

## Flow

1. **CLI** opens an `AsyncCommandClient`, sends a `CommandRequestDTO`, and polls
   `tick()` / `hasResult()` until `consumeResult()` (with a wall-clock timeout; `cluster:join`
   and the vote commands measure it by a monotonic clock).
2. **Master** — a health command like `ping` is answered synchronously in the
   master. An agent-owned command **parks**: the master holds the client connection
   under a fresh opaque `signal.meta.commandAttemptId`, queues a `COMMAND_REQUEST`, and stops
   parsing that socket until the reply. A master-owned command that finishes later,
   such as `agent:restart` or a [leader command](#leader-commands-at-the-command-port),
   holds the connection and calls its master entry directly, without a `COMMAND_REQUEST`.
3. **Routing** — `SignalRouter` resolves `COMMAND_REQUEST` to an `AgentDestination`
   via `Hilos::getCommandAgentRoutes()[command]`; the worker delivers it to the
   agent's `onSignalCommand()`.
4. **Agent** calls `replyToCommand(CommandReplyDTO)`. The worker binds the
   request's attempt to this agent for the duration of the handler, including
   payload validation and refusals. The reply carries the same metadata and
   keeps the external `correlationId` as its signal name. A deferred handler
   retains both identifiers until it answers. A delegate receives the attempt
   explicitly on its `AGENT_SIGNAL` and passes it back on the result, or
   answers the console directly. Independent signals carry their usual metadata.
5. **Master** routes `COMMAND_REPLY` to a `CommandReplyDestination{correlationId}`
   → resolves the exact agent-command attempt, or sends `peer_command_reply` to its originating node
   → the CLI's `hasResult()` turns true.

**For agent-owned commands, steps 3 and 4 can fail; then the master answers
instead of the agent** (HIL-730). An empty destination list, missing placement
or an immediate peer refusal queues a correlated `CommandReplyDTO::error()`.
An accepted request can wait in its peer session across a link cut. If the
session ends before a writer takes it, the master queues the same unreachable
error once. A handler that throws an `AgentException` gets its error reply
from the worker. Each refusal keeps its journal entry.

Once a writer has taken the request, session end alone cannot establish
whether the command ran. The connection stays parked until a reply or the
caller's timeout and is forgotten on close. A retry can reuse the external
correlation while both sockets are live. Each close or deadline withdraws
only its own queued and held work. A late reply to a retired attempt is
logged with its original correlation. The socket directory belongs to the
master process and survives a change of reader on the dispatch FIFO.

## Across nodes

The daemon that accepts a command stamps its own node id on the request, replacing any
value the caller sent. The agent-command attempt identifies the originating node and is unique across
master instances. The transport carries it in the signal metadata of
`daemon_agent_message`, `agent_message`, `peer_signal` and `peer_command_reply`.
The answering node can route a delegated result using this identity alone.
The origin writes the reply to its exact held connection. Refusals follow the
same route. The CLI request, reply and tracing fields keep their external form.

For `agent:restart`, the accepting master sends a `peer_agent_restart` request
to a remote replica's master or to the leader for a cluster-scoped agent. For
an in-place POLICY restart, the leader may send the same request to the current
host. The receiving master returns `peer_request_outcome` after handing the
request to its restart handler. On `done`, the command continues to wait for
the master that finishes the restart to send `peer_command_reply`. A negative
peer outcome is turned into a correlated command error by the sender of that
hop, using the original node and correlation id. This includes `unknown` when
a request handed to a writer outlives its session. The caller receives the
error over the sender's route to the original node.

The CLI waits 15 seconds for the command reply and prints its usual timeout if
the window closes first. The server holds the command channel for 30 seconds,
and starting the agent has its own 13-second window. The peer request carries
a separate 30-second deadline. The receiving node checks it at admission,
including on release from the RT claim refusal queue, and returns `expired`
if it is due. The forwarding master logs
one warning before sending the command error, even if the caller has left.
The warning records the agent, correlation, original command node, destination
and in-place flag. The command channel logs a reply for which it no longer has
a waiting client.

`peer_command_reply` is reliable. During a link cut, the original node session
holds the reply and sends it when that session resumes. A replacement writer
queues the reply behind prior RT writes. If the peer send is refused, the
answering node logs a warning. The caller's own deadline still applies.
The reply frame was introduced in peer protocol version 14.
See [The node session](transport.md#the-node-session).

## Leader commands at the command port

`cluster:cordon`, `cluster:uncordon`, `cluster:join`, `cluster:vote:grant`,
`cluster:vote:revoke` and `cluster:vote:status` use the closed command port,
including in production. The accepting master reads the operator's
`correlationId` and `payload.nodeId`. It trims the id and preserves its case. A
missing, non-string or blank id is refused as `invalid_node_id`. A standalone
daemon answers `cluster_disabled`. When the cluster has no ready command entry
or known leader, the answer is `no_leader`.

For these commands the CLI checks the host and TCP port before connecting.
It waits up to 15 seconds for one complete reply line. EOF before the newline
fails the channel immediately. An open socket with no data stays pending.
Before interpreting either `ok` or `error`, the CLI compares the external
`correlationId` with the request's. A mismatch prints
`The daemon reply did not match the <command> request`. A channel failure
prints its diagnostic before the command reports an unknown outcome. The
readings that follow a [request to change a vote](#vote-at-the-command-port) can
wait for less and print no diagnostic.

The accepting master issues an internal attempt and parks the socket before
calling the leader entry. It computes an absolute UTC deadline from the standard
30-second peer request window. The entry calls the local leader or sends one
request to the known leader for its current term. The accepting master consumes
the terminal outcome and delivers it to the exact held attempt. The caller's
correlation is echoed on that socket. The leader, term, request deadline and
return route are chosen by the daemon. See
[The outcome a sender is owed](transport.md#the-outcome-a-sender-is-owed).

A proved refusal uses `error` with a `message` naming the target and the reason,
including `not_delivered` or `expired` when the request never entered the
leader's decision. Three refusals of the [vote
commands](#vote-at-the-command-port) are an `ok` answer instead. The master
publishes an inline result after the call returns successfully.

The command channel holds for 30 seconds. Expiry releases the exact attempt
and answers `unknown` on its socket with its original target and correlation.
Disconnect releases the attempt while the operation continues. A late outcome
cannot answer a subsequent request that reused the external correlation.

## Join at the command port

Send `cluster:join` with `payload` containing the target's string `nodeId`.
The [leader command entry](#leader-commands-at-the-command-port) works on
any node, including a slave or the target itself. Only the leader needs
quorum and a direct observation of the target to accept it.

- An acceptance uses `ok` with `nodeId`, `result` (`admitted`, `already_admitted`
  or `rejoined`), `name`, `role`, `acceptedStart`, boolean `hasVote` and
  `workReadiness`. The [peer reply](transport.md#the-outcome-a-sender-is-owed)
  defines the readiness values and the check against a directly known start.
- A handshake in progress or a lost confirmation uses `ok` with just `nodeId`
  and `result` (`pending` or `unknown`). Each ends its attempt.
- A refusal uses `error` with one `message`. The leader can report `not_leader`,
  `no_quorum`, `unknown_node`, `node_offline` or `handshake_refused`. The last
  includes the reason observed at the leader.

The [CLI](../cli/commands.md#system-commands) checks the exact target and the
fields of the reported result. Only a complete acceptance with `ready` exits 0.
Other readiness values preserve the acceptance on stderr. A refusal needs a
single nonblank message. An unexpected status, incomplete or contradictory
payload or different target reports `Node <nodeId>: admission outcome unknown`.

## Cordon at the command port

For `cluster:cordon`, the [same entry](#leader-commands-at-the-command-port)
waits for the placement decision. A placement refusal includes the mode and revision
when the leader has confirmation. The `ok` payload carries `nodeId`, `result`
(`applied` or `unknown`), `mode`, `revision` and `confirmed`. An applied
result can have `confirmed: false`. An unknown delivery or an unexpected
failure after possible execution uses `unknown`; absent readings use
`mode: null`, `revision: null` and `confirmed: false`.

After a channel diagnostic the CLI prints
`Node <nodeId>: placement outcome unknown` and exits 1.

## Uncordon at the command port

Send `cluster:uncordon` with `payload.nodeId` and boolean `payload.cancelDrain`.
Omitting `cancelDrain` at the port means false. Any other type, including null,
is refused as `invalid_cancel_drain` before calling the leader. The CLI sends
an explicit boolean, true for the bare `--cancel-drain` flag.

An `ok` reply carries `nodeId`, `result` (`applied` or `unknown`), `mode`,
`revision`, `confirmed`, `drain`, `workReadiness` and `browserEntrance`.
`drain` is the record's status before the order (`none`, `complete`,
`in_progress`, `partial` or null when unread). An already open node returns
`none` without an order. Readiness and browser entrance come from the leader's
view at the end of an applied change. `browserEntrance` may be `open`,
`starting`, `leaving`, `closed` or null. An `unknown` result from the leader
can carry known `mode`, `revision` and `drain` readings. Its `confirmed` flag
reflects whether the mode is confirmed. For any `unknown` result,
`workReadiness` and `browserEntrance` are null. If the hold expires before a
result arrives or the leader's result is lost before reaching the entry
master, the reply is `unknown` with null readings and `confirmed: false`.

An `error` reply has a single `message`. A confirmed mode adds the placement
mode and revision. `drain_active` also names the unfinished drain's status.
`drain_unconfirmed` means the leader could not read the record. Both refusals
point to `--cancel-drain` for an operator who consents to reopen anyway.

The [CLI](../cli/commands.md#system-commands) exits 0 for a complete applied
reply that confirms `open` with an open or absent browser entrance. An `ok`
reply can also report an unknown outcome, an applied change with an unconfirmed
mode or an entrance still unavailable. These exit 1. The CLI waits up to 15
seconds and any repeat is a new manual invocation. The original socket attempt
is held under its own identifier for up to 30 seconds. Disconnecting releases
that attempt without cancelling accepted work, and its reply cannot answer the
repeat.

## Vote at the command port

Three commands are about one change of the
[voter set](voter-set-change.md#r8-recognizing-a-repeated-command).
`cluster:vote:grant` asks the leader to give a master a vote, and
`cluster:vote:revoke` asks it to remove one. `cluster:vote:status` reads how
either change stands and starts nothing. It is a name of the port alone: no
terminal command carries it, and the CLI halves of the other two send it.

Each takes the target's string `nodeId` and these two fields in `payload`:

- `voterSetNumber` is the number of the voter set the change starts from, an
  integer of at least 1. A reading that has chosen no number says so by an
  explicit `null`. A missing key is refused.
- `changeId` is the identifier of the change, 16 lowercase hexadecimal
  characters. Every repeat of the command carries the same one.

Any other form is refused as `invalid_change` before calling the leader.

An `ok` reply carries exactly `nodeId`, `result`, `voterSet` and `quorumSize`.
The voter set is the accepted record with its `term`, `number`, `voters` and
`changeId`, and `quorumSize` is its majority threshold.

| Command | `result` with the accepted voter set | `result` with `voterSet` and `quorumSize` null |
|---|---|---|
| `cluster:vote:grant` | `accepted`, `already_voter` | `in_flight`, `unknown` |
| `cluster:vote:revoke` | `accepted`, `not_voter` | `in_flight`, `unknown` |
| `cluster:vote:status` | `accepted`, `not_started`, `stale_number` | `in_flight`, `unknown` |

In these rows `already_voter`, `not_voter` and `stale_number` are refusals of
the leader that come as an answer, because the CLI reads the voter set from
them. Any other refusal, `stale_number` of a grant or a removal included, is an
`error` with one `message`: the target, the reason and, when a leader gives it,
what the operator can do. When the leader judged the change against its accepted
voter set, the message names that set as well. `not_leader`,
`leader_unconfirmed` and `change_in_flight` name none. An answer that a change
is on its way, `in_flight` or `change_in_flight`, never names a voter set: not
even while the candidate is only being asked and the accepted record still
stands. `candidate_not_linked` names the masters the candidate is not linked to.

A grant or a removal is answered once its change is refused or accepted, and it
can be answered earlier. A repeat of a change that the leader still has on its
way gets `in_flight` at once. When the leader loses its leadership after it has
written the record, the answer is `unknown`, and the next leader completes or
cancels the change. When the hold or the request deadline ends first, the answer
is `unknown` too, and the change can still go on.

**What the CLI does with them.** It reads with a null number, takes the number
of the voter set in the answer, and sends the grant or the removal once. A first
reading without a usable answer ends the command before it asks for a change,
and a refusal or a channel failure is printed as its reason. When the reply to
the request does not arrive, is `in_flight` or `unknown`, or does not fit the
request, the CLI reads the change by the same number and identifier. It reads
once a second for up to 30 seconds from the start of the first of these
readings. Each waits up to 15 seconds, and no longer than what is left of the
30.

- `accepted` and `stale_number` end the readings. `not_started` ends them when it
  comes twice in a row: the request and one reading can wait for the same busy
  master, and the request is carried out after that reading.
- A refusal, a channel failure, `in_flight`, `unknown` and a reply that does not
  fit are followed by another reading. Their texts are not printed.
- A refusal of the request itself is printed at once and is final when the
  identifier is new. With `--change` an earlier request could have started the
  change, so the CLI reads the outcome before it prints the refusal.

A reply fits when it has the four fields and no other, names the requested node,
and carries a valid record with the threshold of that record. `accepted` also
requires the requested `changeId` in the record. For a new identifier it
requires the node among the voters after a grant and its absence from them after
a removal. `already_voter` always requires the node there, and `not_voter` its
absence. `not_started` and `stale_number` must agree with the requested number,
and their record does not carry the requested change. See [the
command](../cli/commands.md#system-commands) for what it prints.

## Wiring a command

A command is routed by whoever names it: the route is computed from the `AGENT_COMMANDS` of
every registered agent, so declaring the name on the agent that answers it is the whole
wiring. The name itself is one string — the CLI name and the wire name are the same, and
`ProjectCommandConstants` below stands for wherever the project keeps it:

```php
final class CatalogAgent extends AbstractAgent
{
    public const array AGENT_COMMANDS = [
        ProjectCommandConstants::CATALOG_REINDEX,
    ];

    // …
}
```

A command may also declare a receipt address with `[AgentCommandConfigKey::ADDRESS => ['field']]`:

```php
final class SettingsLibraryAgent extends AbstractAgent
{
    public const array AGENT_COMMANDS = [
        CliCommands::SETTINGS_SET => [
            AgentCommandConfigKey::ADDRESS => ['settingKey'],
        ],
    ];

    // …
}
```

When an address is declared, the change log receipt's `source` carries the command name
followed by the values of those payload fields separated by spaces. By default, the receipt
source carries only the command name. The value that the command writes is never declared
as an address.

Check a read command's guarantees along its whole path.

- If it must fail on the first lost database connection, check the reader's
  [reconnect policy](../orm/transactions.md#a-connection-lost-outside-a-transaction).
  The driver can replay a single `SELECT`.
- If it must make no database writes, check how `WorkerManager` dispatches it
  with Change Log enabled. Omitting `ADDRESS` leaves the command name in
  [the receipt](change-log.md#the-receipt) when the worker opens one. Even a
  receipt deleted on return required a write before the handler ran.

Handle it on that agent and always reply (ok or error), on every path:


```php
public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
{
    if ($data->command !== ProjectCommandConstants::CATALOG_REINDEX) {
        $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));

        return;
    }

    $catalog = Hilos::$db->catalogs[(int) $data->payload[ProjectCommandConstants::FIELD_CATALOG_ID]] ?? null;
    if ($catalog === null) {
        $this->replyToCommand(CommandReplyDTO::error($data->correlationId, 'No such catalog'));

        return;
    }

    $catalog->actions->reindex();
    $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $data->payload));
}
```

Write the CLI caller by mirroring `AbstractSetAdminCommand`: `use CommandChannelClientTrait`
→ build the payload → `sendCommand()` → print the success yourself, and hand a failed
round-trip to `printChannelFailure()`. The round-trip is not written per command; the trait
is the one copy of it, and the wait budget is not a thing a command has an opinion about
(HIL-728).

## Worked example — `admin:grant` / `admin:revoke`

The grant itself is an **ordinary user action**, not a bespoke signal: the sessions
library checks the request and sends `hilos_user_admin_command` to the person's
agent, whose `writeAdminFlag()` calls `setAdmin($bool)` on the person's `hilos_user`
row (HIL-1404); the row persists and `sync()`s, and the existing browser source
fan-out pushes the changed user to everyone viewing the users list. The agent
answers on `hilos_user_admin_command_done` carrying the request back, and the
library answers the parked command from it. The command channel only carries the
request and the outcome (success / "no such user" / already-set). The
two `AbstractSetAdminCommand` subclasses (`admin:grant`, `admin:revoke`) are real
operator commands — not `TestOnlyCommand`. `admin:revoke` refuses to remove the last
active administrator, using the same guard as the admin account card.

It is answered by the **sessions library**, beside `admin:create` and for the same
reason (HIL-729): the flag changes what a browser may open, so the library restates
the user's sessions after the agent answers. It sends frames for sessions in its
connection copy first, then adds every unexpired stored session not already named;
a session with no sockets in that copy still gets a frame with `acceptKeys: []`.
The project resolves that list against its own connection register, which can
already know a replacement socket the library has not learned about. The returned
`announcedSessions` count includes only sessions with accept keys in the library's
copy, so it can be zero even when the frame updates a tab; `announced` can still be
true. The agent writes nothing but the flag. Before that merge each demo carried its
own copy of the re-greeting, and the two that were not chat had lost fields from it.
A revoke on its way to the agent counts against the last active administrator until
it is answered, so two revokes crossing each other cannot both pass.

This is what makes a `BrowserGuardType::ACCESS` gate usable against guest auth:
identity is a persistent httpOnly cookie, so **one browser is a stable user**.
Register as user X (cookie) → `admin:grant X` → X is admin → the gated pages open,
in the tab that is already open. See
[page-access-control.md](page-access-control.md) for the gate the grant unlocks,
and [../signals/routing.md](../signals/routing.md) for how `COMMAND_REQUEST` /
`COMMAND_REPLY` are routed.

### `admin:create` — the first administrator (HIL-609)

The grant needs a user row that exists, and a fresh installation has none: the
admin pages are shut, so there is nothing to register through and no id to name.
`admin:create <sessionToken>` addresses a **session** instead — the value of the
session cookie, read in DevTools — and makes it an administrator, minting the user
row when the session carries none. The cookie's name is the installation's own
(`SessionCookieName::resolve()`: `hilos_session_token_` and a hash of the database
name, unless `HILOS_SESSION_COOKIE_NAME` sets it), and the command's help prints it. Its two halves are
`AdminCreateCommand` on the CLI and
`AbstractSessionsLibraryAgent::handleAdminCreateCommand()` on the sessions holder.
For an anonymous session, the holder sends `hilos_user_admin_create` to the users
library, which creates the `hilos_user` row and answers with
`hilos_user_admin_create_done`; the holder then binds the session. If no reply
arrives within `AGENT_WAIT_SECONDS`, the holder refuses the waiting command,
though a later successful reply can still bind the still-anonymous session. A
session that already carries a person has that person flagged by their own agent,
and the session is bound on its answer (HIL-1404).

A session whose expiry has passed is dropped by the same door a handshake goes
through (`resolveHandshakeSession()`, the HIL-398 rule), so the user it carried is
unbound before the write is asked: the administrator is a NEW user rather than the
one a stale cookie still names, and the reply carries `expired` so the operator
knows why the id is one he has never seen (HIL-700).

It routes to the **sessions library** (`hilos_sessions_library`), where the grant
now lands too: the operation ends in a session bind, and the session row is the
library's. That is also why no reconnect is needed — the bind ends in a
`hilos_session_state` frame, and the shared owner of the project's connection rows
on the far side of it (`AbstractSessionConnectionsAgent`) re-points the session's
live sockets and re-sends them the handshake response, so the admin entry appears
in the open tab.

**Every project that registers the library answers this command, and answers it
the same way,** because the mount stands on the abstract class (`AGENT_COMMANDS`)
rather than being named per project and the write is the framework's over
`hilos_user` (HIL-1197). The chat demo is no exception although it has a login of
its own: the command is the one way out of an installation whose every sign-in
method is switched off (`AuthMethodsDisabledRule`), so no project may be without
it. Until HIL-1197 the chat answered a refusing default instead, and before HIL-710
the name was carried by whichever agent chose to, so a project that did not carry
it left the socket silent, which reads as a hang.

Since HIL-730 the daemon closes that gap from its own side as well: a name no agent of the
installation owns is refused by the master rather than left to the client's timeout. So an
agent answering `no` is no longer the only thing between an operator and a hang — but it
is still the better answer of the two, because the agent knows WHY and the master only
knows that nobody is there.

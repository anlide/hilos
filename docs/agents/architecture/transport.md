# Transport: Delivery Classes, The Node Session And The Outcome A Sender Is Owed

Read this before sending anything across a process boundary — a frame between
two nodes, a message between a master and its worker, a signal from one agent
to another that travels through either — before adding a frame, message or
signal type, before writing code that waits for another process to answer, and
before deciding what a sender does when no answer comes. The code it governs is
`framework/backend/Cluster/Peer/` (the link between two nodes),
`framework/backend/Runtime/Stream/` (the RT stream),
`framework/backend/Socket/Worker/` and `framework/backend/Socket/Client/` (the
channel between a master and its workers).

## What This Page Decides

Delivery across a process boundary is declared by a delivery class. An
`unguaranteed` frame is best-effort: a link that closes discards what it had not
written and what it had not read. The other classes carry the guarantees
described below. Two nodes share one TCP connection, and a frame is a line of
JSON.

This page defines one rule, in three parts:

- Every message that crosses a process boundary — node to node, master to
  worker, an agent's signal through both — belongs to a delivery class declared
  on its type:
  - a frame between nodes on its peer frame type, through `PeerDTO::delivery()`
    and, for signal frames, `frameDelivery()`,
  - a message between a master and its worker on its message type, through
    `WorkerDTO::delivery()`,
  - an agent's signal by its payload declaration: confirmed by default, or
    unconfirmed when the payload implements `UnconfirmedSignalData` (see the
    [signal DTO convention](../signals/dto-convention.md#declaring-a-signal-types-delivery)).
- A sender whose class owes it an outcome gets exactly one outcome:
  - a node that sends a request to another node receives the recipient's
    outcome or settles the wait at session end or at its own wait limit,
    as defined in [The Outcome A Sender Is Owed](#the-outcome-a-sender-is-owed);
  - a master that admits a confirmed signal for a worker receives the worker's
    report, `refused/busy` when the declaration prevents admission before the
    deadline, `not_delivered` if the unwritten delivery expires or recovery
    ends, or `unknown` if the link closes after its first byte with the report
    still outstanding;
  - a master whose worker no longer hosts the addressed agent receives
    `refused/agent_stopped`. The master returns local refusals to the sending
    agent's worker, which delivers the outcome to the original sending instance
    in its agent execution context;
  - an agent that sends a confirmed signal receives one terminal outcome on its
    sending worker. An unconfirmed signal has no outcome;
  - a master that orders its worker to start or stop an agent receives the
    worker's lifecycle report. Loss of that worker ends the wait for its report;
- The framework repeats nothing on a sender's behalf, and whether to send again
  is the sender's decision, made from the outcome it was told:
  - the resends a subsystem makes after a replaced link are gone;
  - an agent may send a confirmed signal again based on its outcome. An
    unconfirmed signal has no outcome and is not retried by the framework.

A signal payload declares unconfirmed delivery by implementing
`UnconfirmedSignalData`; otherwise it is confirmed. The class of every message
type of the master-worker channel is listed in
[Delivery Class Of Every Message](#delivery-class-of-every-message).

Read it when you add a type to either channel, when you write code that acts on
what came back from another process, and when you build a leaf of the two
epics this page specifies: HIL-2348 (the session under every peer frame and the
outcome for every sender) and HIL-2387 (an outcome for every control exchange
and one rule for state).

The page is written ahead of that code, and it says which of its sentences are
true already:

- A sentence without a marker states what the code does today.
- A sentence that ends with `(not in the code yet — HIL-<n>)` states what the
  leaf `HIL-<n>` builds. One marker names one leaf.
- The leaf that lands the behavior clears its markers in the same commit, found
  by its key over the whole `docs/` tree; a leaf that lands part of a sentence
  splits it and re-aims the rest. The procedure is
  [A Rule Written Ahead Of Its Code](../rule-authoring.md#a-rule-written-ahead-of-its-code).
- A leaf that changes what the norm says — a new refusal reason, another class
  for a type, a timer — changes this page in the same commit.

## Vocabulary

These names are fixed here, so that the leaves that build the transport do not
coin their own. Write them on the wire and in the code exactly as they stand
here.

- **Delivery class** — one of four values of `DeliveryClass` — `unguaranteed` (without
  guarantees), `reliable` (a reliable frame), `request` (a request with an
  outcome), `state` (a state topic).
- **Lane** — `control` or `data` (`PeerLane`), declared on a peer frame type
  alongside its delivery class.
- **Outcome** — what a sender is told, exactly once: `done`, `refused`,
  `not_delivered`, `unknown`, `expired`. A placement recipient reports `done`, `refused`
  or `expired`. A confirmed signal returns the local delivery outcome from the
  receiving node, including an outcome relayed after a change of placement.
  A sending master can determine `not_delivered` or `unknown` on its own hop.
- **Refusal reason** — what comes with `refused`. The shared
  `DeliveryRefusalReason` vocabulary includes `no_agent`, `agent_stopped`,
  `start_refused`, `hold_full`, `not_leader`, `handler_failed`,
  `page_connection_closed`, `too_large`, and `busy`. A `DeliveryRefusal` pairs the reason
  with `until` in UTC epoch milliseconds for `busy` only. The master uses
  these reasons when it returns worker refusals to the local sender or
  refuses a signal early.
- **Peer refusal reasons** — `peer_request_outcome` carries any
  `DeliveryRefusalReason`. Only `busy` carries `until`.
- **Worker refusal reasons** — `handler_failed` when the handler threw or the
  signal arrived without its required agent-signal wrapper,
  `agent_stopped` when the worker no longer hosts the addressee, and
  `page_connection_closed` when closing a page connection discards its
  signal while it waits for sources.
- **Mark `after`** — the last RT position taken in the sending direction of
  the exact node session when the frame is packed for admission. The receiver
  waits for terminal results through that position. Zero means that direction
  has taken no RT operation.
- **Order group** — `agent`, `placement` or `protected_mode` (`PeerOrderGroup`).
  The receiver derives the groups and their keys from the frame and session.
  A held frame keeps later frames sharing any of its keys behind it.
- **Signal delivery** — what a signal payload declares: `confirmed`, the
  default, or `unconfirmed` through `UnconfirmedSignalData`.

Two plain words carry the rest of the page. A **link** is one TCP connection
between two nodes. A **session** is what two nodes keep above their links, so
that a link may be cut and dialed again without either node losing a frame or
taking the other for gone; [The Node Session](#the-node-session) defines it.

## Delivered

The word *delivered* has one meaning on this page: the recipient's handler
returned without throwing. Not that a link took the bytes, not that the
receiving master read the frame, not that a worker was handed it. This is the
most expensive meaning to report and the only one a sender can act on: every
earlier point leaves open whether the work was done.

- For a confirmed local agent signal the worker reports to its master how
  the agent or page handler ended.
- For a frame a master handles itself the handler is the master's own, and its
  return is what the outcome `done` reports.

For a confirmed agent send, the originating master returns a local or peer
outcome on the worker connection that submitted the send, behind preceding RT
writes. Success is silent unless the sending agent subscribed through
`SentSignalDoneListener`. The original instance receives failures through
`onSentSignalFailed()` in its execution context. The default hook writes a
warning to that agent's log. If the instance has stopped or been replaced, the
worker writes the failure to the original agent ID's log.

If a confirmed send ends before the master resolves its addressee, the master
returns one `not_delivered` on the original worker connection with the original
`sendId` and omits `addressee`. A resolved address accompanies the outcome.
An empty route returns `refused` with reason `no_agent`. If the original
connection is departing, the master logs the outcome it owes at `WARNING`
with the original `sendId` and sending `agentId`, including a subscribed
success. When there was no sending agent, the master handles the diagnostic itself.

## Four Delivery Classes

A type has exactly one class, and a frame that only carries a signal has the
class of the signal it carries. Choose it by what the sender needs to know, not
by how much the message matters.

**Without guarantees (`unguaranteed`).** The sign is that the next message of
the type replaces a lost one — including a message a person is looking at, such
as quotes on a chart. If losing one message leaves something wrong until
somebody notices, the type is not of this class.

- Such a frame carries no number, is never sent again and owes its sender
  nothing; it may vanish in silence.

**Reliable frame (`reliable`).** The sender needs the frame to arrive and has
nothing to do with an answer.

- `PeerSession` numbers outgoing payloads and records the last position accepted.
  The peer link carries those numbers and receipts for control frames between the masters.
- A link that was cut and dialed again carries what was not acknowledged, so
  the frame arrives once and in order within the session.
- When a session ends, `PeerServer::onSessionFrameOutcome()` reports each
  unacknowledged position to its listeners. A receipt removes the position
  from that suffix. The master uses a position's delivery certainty to
  [answer an existing waiter](#the-outcome-a-sender-is-owed).

**Request with an outcome (`request`).** The sender acts on how it ended.

- The sender gets exactly one of the five outcomes of
  [The Outcome A Sender Is Owed](#the-outcome-a-sender-is-owed).
- A request has a deadline: 30 seconds by default, with a type-specific
  override in `PeerFrameDelivery::requestDeadlineMs`.

**State topic (`state`).** The message is not an event but the current state of
a fact that has one owner.

- A topic is a picture with a version, kept by the owner of the fact: on a new
  session it travels whole, inside a session its changes travel in order, and
  the receiver always knows whether its copy is true as of version N or stale. A resumed session replays its missing suffix.
  A fresh session starts with the current snapshot, even for the same node start.
  The wire frames are `peer_topic_snapshot {topic, version, picture}` and
  `peer_topic_change {topic, version, change}`.
- Membership and announced RT claims are copied across the mesh. Any master
  may become leader and needs the claims at once, and a slave needs to know
  its leader. An addressed topic has one recipient per picture.
- A membership picture is `{nodes, leadership, leaving, placement, browserEntrance, voting}`:
  the nodes its owner knows, the owner's leadership claim, its announced departure,
  and three facts the owner states about itself. `placement`
  is `{mode, revision}`, its [placement mode](daemon-lifecycle.md#r4-operations).
  `browserEntrance` is `{state}`, the state of the port where it takes browsers:
  `starting` until the port first listens, unless a drain withdraws it before that,
  `open`, `leaving` after a withdrawal while browsers are still connected, `closed`
  after a withdrawal with none left. It is null for a node that has named no state.
  The `placement` and `browser_entrance` changes carry their fields beside the kind.
  The `voting` change carries the same fact as a snapshot under the `voting` key.
- A receiver relies on what a node states about itself only while it holds a fresh
  copy from that node's current session, with no leave announced on it. Otherwise
  the entrance reads as unknown, which is null as well. The last placement mode stays
  known then, without the node's confirmation.
- Only `hosted_agents` and `placement_view` repair a gap with a numbered
  `peer_topic_resync` and a correcting snapshot on the same live session.
  [Repair On A Live Session](#repair-on-a-live-session) specifies its version
  and admission rules.

The master publishes `source_interest` as one versioned pair of RT and DB
collection lists. A new session receives the whole picture. Each change
replaces both lists together. The source FIFO prepares and applies the version
in portions under the exact sending session. The first subscription addresses
its collections in the same FIFO before sending the picture, with a barrier
for first worker snapshots until addressing finishes. A gap leaves the copy
stale and removes both halves of the session's reader filter until a fresh
session starts.
Workers still report their interest to the master over IPC as `source_interest`.

The master publishes `rt_claims` from its immutable local source reports.
Its first known picture includes the empty list. Each change replaces the
owner's whole list. A fresh session takes its snapshot after membership.
Each publication carries the outgoing RT position for its exact recipient
session as described under [Lanes And The After-Write Mark](#lanes-and-the-after-write-mark).
The session keeps the snapshot and consecutive changes through a writer
replacement, including the time without a writer. A refused admission ends
the exact session. A version gap or session end withdraws that copy's
contribution to arbitration.

The source FIFO retains delivery across bounded passes over the original
session slots. A change has one version and one encoded frame. Each visit uses
the current exact session and skips a recipient whose snapshot covers the version.

The leader applies accepted versions in order while their exact copy is fresh.
A new leader first applies its local publication, then the fresh peer pictures
in order of acceptance, before subsequent versions. Each deferred application
checks the copy's freshness, and arbitration checks its term. Topic versions and
copies are protocol state owned by the master and the exact peer session. An
agent's rights and the application rows it holds remain with their RT owners.

The leader publishes `rt_claim_refusals` to each recipient in its term. Every
picture and change is the entire list for that recipient's process start.
The leader withdraws a decision when the claim or the accepted overlap ends.
A claim that lost never becomes a holding through that withdrawal. A resumed
session replays its missing versions. A fresh session of the same process
gets the current list, and a new process starts with an empty list until it
publishes its own claim. The exact session supplies the address.

A recipient applies refusals with fresh membership for their term and the
same authority check as a Stop. A follower master can take the picture before
it takes the heartbeat that establishes its consensus leader. Only a picture
compatible with the local term and known leader can hold a dependent order.
After transport dispatch, the master's source FIFO gives each picture and
dependent order its application position. A continuation can apply only its original picture and release only
its original prefix of orders. A replacement keeps the eligible remainder at
its new place in the FIFO and settles the remaining orders for the removed
targets. Preparation and release of retained pictures use the same bounded
steps as review and application. A step releases at most one received row key
or decision entry. Each dependent order checks the session, leave generation,
term and current decision. An independent order classified after preparation
continues on its original session and leave generation. A held Stop or Restart
keeps its original request answer across writer replacement and checks its
deadline again at handoff. A live request whose authority is lost receives
`refused/not_leader`. Failed preparation receives `refused/handler_failed`.
Once a Restart is admitted, its separate command result uses the original
return route of the operator.
A withdrawal clears the former decision from the applied history even when
the publisher has announced its leave before that withdrawal is processed.
An empty list clears the term's applied decisions, and a new term retires
the old history. A repeat of a continuously active refusal has no second
effect. The local leader reviews and applies a decision at the FIFO position
of its claim fold. A withdrawal that keeps the exact rejected claim and its
incumbent keeps the judgment available to that position. The next eligible
publication can attempt a judgment left unfinished by a failed or canceled
position. A changed basis takes its own position with the predecessors
already known at admission. A comparison visits one predecessor or one row
key per step. A withdrawn judgment that returns begins a fresh generation.
The leader installs the local picture and registers its retirement before
publishing to remote recipients. The local Restart door reads that picture
immediately.

The RT sink sets the worker's start prohibition before the dependent Stop.
The local history records the confirmed sink and the subsequent transfer of
the Stop to the placement executor. Authority and the current judgment are
checked before the sink and again before Stop. An admitted Stop keeps its
ordinary completion, including the worker connection and its RT write
barrier. Retirement releases former pictures and history in bounded steps.
If the parent fails or is canceled, the live dispatcher owns the remaining
retirement steps, including an unstarted cursor. During graceful drain,
detached bookkeeping still enters the cleanup queue while application
intake is closed.
The worker keeps the start prohibition after a withdrawal.

A fresh session receives the membership snapshot, then the freeze snapshot.
Resume replays the numbered suffix of both topics. The end of the exact
logical session retires its copies. A change of writer preserves the
session's versions and queued publications.

A slave remembers the highest term it has seen in a fresh membership copy
from a master. Its leader owns a fresh copy with `leads=true` in that term.
A version gap or session end makes that owner's copy stale. The observed term
continues to contribute to `knownTerm` in hello and welcome. Placement and
protected mode reconsider their work when authority changes. Masters get freeze
authority from consensus and check their current quorum.

A master's `voting` object gives its `fileId`, `initialVoters`, `state`,
`initialPairs`, `record` and `quorumSize`. The initial pairs are evidence
for first assembly when the saved author term is 0. Only a positive author
term supplies a transferable `record`. The object carries neither the
sender's current term nor its saved vote. The handshake advertises `knownTerm`
separately. A slave sends null in `voting`. Its recognized leader's positive
record must name the leader's exact pair and have an author term no higher
than the leadership claim. With a usable direct writer, the slave can take a
newer compatible record from the handshake before the topic catches up.
See [Delivery and catch-up](voter-set-change.md#r6-delivery-and-catch-up).

The freeze topic has independent `intent`, `applied` and `windowInput` facts in each
owner's picture. Each node retains its cumulative contribution for the installed
generation in `windowInput`, even with no recipient. The leader publishes its current
term, target, barrier roster and release evidence in one intent. The target carries the
accepted `window`, current `progressEpoch` and proven source positions in `progressSeen`.
Each node publishes its `applied` fact after its local effect. A complete publication
updates the owner's current version and snapshot.

A fresh session starts with the current snapshot and receives later changes. A resumed
logical session replays its numbered tail across writer handover; an application-version
gap leaves its copy stale until a new session supplies a fresh snapshot. Intent, applied
facts and window contributions share the exact session's ordered `protected_mode` turn.
A native ready owner sends waiting versions in order. The exact wire, replay, capacity
and acceptance contract is [Freeze Part Publications](#freeze-part-publications).

The topic's historical rosters, window facts and release evidence retire after their
last reader leaves. Each session slot visited, delivery completed and retired item
uses the shared [freeze dispatch budget](#freeze-dispatch-budget). A temporary loop
detach keeps retirement cursors with the live topic; rebind queues the next portion
in the new loop's FIFO, and a terminal topic releases its retirement registrations.
The exact session's fresh copy supplies window contributions and the leader's intent
and applied facts. The leader retains evidence that a generation took a position for
a peer even after that session ends. A follower checks the current leader and term
again before changing its local target, and a successor can republish previously
accepted release evidence. An earlier open full roster can omit a later addition,
even when the successor has every applied fact that roster names. See [Protected
Mode](protected-mode.md#the-freeze-topic-and-the-barrier) for the barrier and local
effects.

Protected-mode enable replies share the numbered session order. A replacement
writer can replay an outcome from an earlier term on the same logical session.
The follower keeps that request's reply slot reserved until its numbered
answer arrives, the exact session ends, or the sender's wait limit is reached.
Loss of authority can end the local wait while the outcome is still in flight.
While it holds authority, the leader can cancel an enable whose reply has
yet to take a position. It sends a refusal to the original session. If the
ready already has a position, the session delivers its numbered tail. The
initiator node checks the current closed generation and its own application
before handing a successful outcome back to the IPC request. Losing authority
between the peer's possible effect and local confirmation yields `unknown`.

During graceful drain an enable on the exact live session receives the
existing no-leader refusal. Numbered output and session acknowledgements
continue through their ordinary transport. A freeze applied fact can still
update the topic copy during drain.

**An obligation that must outlive a session is part of a topic, not an event.**
An event sent once is lost for a node that had no session at that moment, and
nothing sends it again. The master of each node owns that node's one
`browser_connections` topic. Its common version orders the current accept-key
index, open and closed keys, outstanding orders, and locally applied records:

```text
snapshot picture: {acceptKeys, orders, applied}
change: {opened, closed, putOrders, removeOrders, putApplied, removeApplied}
```

The fresh snapshot is the complete accept-key index, including when it is
empty; a resumed session replays its changes. A version gap or session end
withdraws the node's browser routes but does not clear order debt. Snapshots
list outstanding orders in publisher-issued id order, and actions by one
publisher against the same target keep their order through deltas and partial
execution.

Known recipients come from the node registry, including nodes temporarily
offline, and authenticated direct neighbors. A close for an addressed accept
key names its one master. An older key form is addressed to every remote
master then known. Reassessment is addressed to every remote node then known,
including slaves.

Only the socket master receives a group order, including a `leaveGroups`
cutoff. See [Group Operations On The Socket Master](#group-operations-on-the-socket-master).

A fresh snapshot presents open orders addressed to the recipient's node. A
resumed session uses ordinary replay. A gap or stale session does not start
work and cannot clear an applied record. When the recipient processes a
`close`, `releasePage` or group order on a direct session, the order's immutable
target start must match the recipient's authenticated process start for the
effect to run.
A mismatch completes as absent. The `applied` record carries an explicit
`absent` only for an order that requires a typed group result. Order sequencing
and partial execution can defer processing to a later session. Indirect
membership observations leave the order debt open.

The recipient records its outcome locally before publishing `applied`. A
resumed session can replay the publication. If the session ends first, the
same recipient process includes the record in its next snapshot without
repeating the effect. The publisher removes the numbered order after accepting
the matching applied record from the addressed node. The recipient keeps its
record until a fresh snapshot or change from that publisher confirms the order
is absent, or it authenticates a new start of the publisher. The authenticated
start selects the recipient's order numbers and applied records before the
first incoming picture, even while the local outbound freeze snapshot is still
in progress. A peer ACK covers the transport position. Link cuts, session ends,
timeouts and TTLs leave the order open within the issuer's process lifetime
(HIL-2349).

A matching close for a rotated session's sibling socket completes after
closing the exact physical socket or verifying its absence. A reassessment
keeps partial progress.
An open `reassessConnection` or `reassessUser` order continues in the current
process under the same order number after the restored RT copy becomes ready.
Its local completion requires the full frame and delimiter to be written to
the original worker links, or verified absence of the original IPC. The
recipient publishes `applied` only after its local effect is complete.

Reassessment snapshots and changes that add a reassessment order carry
`afterWrites`: the snapshot is marked when `orders` contains
`reassessUser` or `reassessConnection`, and a change is marked when
`putOrders` adds one. The index, close, group and `releasePage` orders, order
removals and applied-record changes have no mark of their own. A snapshot or
change carrying both a release and a reassessment still carries the
reassessment's mark. Keep versions of this topic in order. A newer version
waits behind a held earlier one. On a fresh session, confirm restored RT
readiness locally. Hold the reassessment until the local readers performing it
have their restored copy; if the initial RT snapshots are still in flight,
wait for their normal confirmation without delaying RT restoration. `after: 0`
is not proof that a missing write arrived.

A verification-window reassessment takes its publication turn after the
recipient's preceding RT writes. The sender reserves the freeze budget and
checks the original tab and window for each recipient before publishing its
order. A pending window check keeps that visit until the usual wake from
application or revocation. The walk uses the known node ids and authenticated
neighbors captured at issue time. When the start is still unknown at release,
the publisher keeps the debt and its window origin in the recipient's FIFO.
The first direct handshake reserves the cost of binding after preceding RT
writes. The publisher then assigns the order number and version before that
session's first snapshot. An ended session leaves a still-unbound order in
the FIFO. The original release decision stays in force through binding.

An addressed publication pays for preparation and release. A waiting visit
keeps its prepared body and fills the current version, order number and
authenticated start in their own fields. Each live recipient visit spends
from the shared allowance before taking a session position. That position
keeps its own RT mark and shares the body through write, replay and retirement.
A fresh session takes an ordinary snapshot at its own version.

The recipient applies a reassessment using its current access data. During
verification, the local order checks and the selection of worker deliveries
share the allowance. A delta updates the checked order index from its
additions and removals. A snapshot installs its complete checked index before
later versions advance. Route recovery starts as soon as the copy is accepted
and proceeds while reassessment waits for RT or worker capacity. Each worker
RT interest is checked under the phase at that step. The IPC turn and writer
also check the current phase. A line prepared earlier can enter the budget at
either point and retain its original storage and offset through short writes.
Completion is the transport's acceptance of the original line through its
delimiter. The budget also covers release of a line that entered accounting
after preparation.

When you add an obligation of that kind, put it into the state its owner hands
over; do not send it as a `reliable` frame and hope the session holds.

### Group Operations On The Socket Master

`requestSocketGroupOrder()` addresses each operation to one master `S`. A
cluster accept key carries its node. For an older key, a live local socket or a
fresh cluster connection index supplies the route. An unresolved route waits
for a route fact while the originating attempt is still current. A known remote
node without a witnessed start takes the unbound FIFO and binds to the first
suitable direct session. A browser subscribe handed off by a remote S already
supplies a witnessed start. Its first order uses that address, and a known
replacement ends the request with `absent` before numbering. Once bound,
`toStart` remains fixed throughout the wait and apply. When S is local, the
same checks and outcomes run in a local queue without a peer publication.

A remote order has the common fields `{id, to, toStart, kind, acceptKey}`.
The group fields are flat alongside them.

| `kind` | Additional fields | Recipient and effect |
|---|---|---|
| `joinGroup` | `group`, `params`, `membershipGeneration`, optional `family` and `groupJoinAttemptId` | Apply the exact pending browser attempt when its id is present. Record the full group and, with `family`, replace that family's selection. |
| `revokeGroupJoin` | `group`, `membershipGeneration`, `groupJoinAttemptId` | A asks S to retire that pending attempt on the exact socket. A join that S already applied keeps its membership. |
| `cancelGroupAdmission` | `membershipGeneration`, `groupJoinAttemptId` | S withdraws the unfinished admission at the original start of A, with the original `acceptKey`. |
| `updateGroup` | `group`, `params`, `membershipGeneration`, `groupOperationId` | Apply params to the exact entry through its prepared update. |
| `leaveGroupFamily` | `family`, `membershipGeneration` | Remove the current generation's memberships in that family. |
| `compareGroupFamily` | `family`, optional `group`, `membershipGeneration` | Compare the held selection to the desired full name. Omit `group` for an empty target selection. |
| `leaveGroups` | `throughMembershipGeneration` | Remove memberships and retire prepared operations through the cutoff on the socket. Later generations survive. |

A server-declared `family` matches a full name or its prefix followed by `:`.
The existing topic accounting charges for the order and result fields. Typed
validation checks that the fields and the outcome match the kind.
`peer_topic_snapshot` and `peer_topic_change` carry pending orders and their
results for the life of the debt. S keeps the membership registry locally.

Before applying a group operation that reads or changes a membership, S
checks the exact live socket and the confirmed RT generation. An unread,
stale or behind RT copy, or a live socket still waiting for its row, leaves
the order open. A readiness fact resumes it in portions,
with the original socket, order and start checked again. It holds that
publisher's later work for the same key in order while other keys can proceed.
There is no blocking wait or promise of applying in isolation before a
confirmed fact arrives. On a confirmed higher generation S retires the old
entries and prepared operations even if the `leaveGroups` order has yet to
arrive. A revocation only consumes a prepared attempt. It can apply while
the exact socket's RT row is held.

`ConnectionsApplied` carries `{originNodeId, originStart, id, groupResult?}`.
The typed group kinds, including both browser admission cancellations, require `groupResult`.
Older kinds, including `leaveGroups`, use the ordinary receipt with the field omitted.

| `groupResult` | Meaning |
|---|---|
| `applied` | The addressed mutation took effect, including withdrawal of an unfinished admission at A. |
| `same` | The live socket holds exactly the desired group of the family. |
| `different` | The live socket holds a different nonempty selection. |
| `empty` | The live socket holds no selection in that family. |
| `absent` | The exact recipient start, socket or required membership is absent. |
| `stale` | The generation or the prepared operation has expired. |

While both process starts and the debt are current, the same publisher start
and order `id` retain their terminal result across link replacement or a fresh
logical session. A repeat reuses the result and leaves the mutation applied
once. A new publisher start retires its previous order observations and
receipts. The peer ACK covers the numbered transport position. The applied
record pays the addressed order and settles the originating request while it
is live. S also settles `cancelGroupAdmission` as `absent` when an authenticated
new start of A confirms the old recipient has gone. The browser's physical
write happens separately after the owner builds a response.

## The Node Session

Two masters keep one node session across ordinary link cuts. The link discards
its pending bytes on close. The session retains guaranteed control payloads
until the peer acknowledges them and upload-family frames until the peer's
`uploadAck` covers them. Losing the working link is no departure of the node:
the node goes offline, and failover of its agents follows, only with the end of
its session.

**Protocol version.** Both `peer_hello` and `peer_welcome` carry
`protocolVersion`. The receiver requires exact equality with
`PeerProtocol::VERSION` (currently `74`) before activating the link. Version 47
introduced the two placement topics and their repair frame. Version 48 added
the receiver-side after-write mark on marked control. Version 49 made protected-mode enable and
disable numbered requests, with ready nested in the enable outcome; enable can
condition a legacy repeat on the closed generation observed by the caller.
Version 50 added multipart freeze publications carrying window facts. Version 51
carries typed orders and applied records in `browser_connections`. Version 52
adds the numbered `peer_request_working` notification for confirmed agent
signals. Version 53 adds transport byte limits to both handshake frames and
checks admission in both directions. Version 54 adds the link-local confirmation
and decision frames for resuming a live session without changing either
handshake frame's fields. Version 55 adds group orders addressed to one socket
master and their exact results to `browser_connections`, including the pending
browser join id on its order. Version 56 lets that topic revoke an unfinished
browser join by its attempt id. Version 57 adds `cancelGroupAdmission` from
the socket master to the original agent master. Version 58 lets
`peer_stop_agent` mark a planned stop, which its host may refuse as `busy`.
Version 59 adds the `releasePage` order format to both `browser_connections`
snapshots and changes.
The order names a page opening by `agentId`, `page` and `deliveryId`.
Version 59 also carries the socket master's node and process start on an
identity relay. The receiving master sends a direct `relayProbe` in
`peer_client_signal`. The socket master answers with `relayGranted` or
`relayRefused` in `peer_signal` on that session. Version 60 adds the required
`placement` part to the membership picture, the `placement` kind to its
changes, and the `peer_placement_mode` request with its nested
`peer_placement_mode_status` reply. Version 61 lets a placement refusal carry
the reason codes `placement_blocked` and `placement_mode_unknown`. Version 62
lets `peer_place_agent` name the order it restores on its source.
Version 63 adds `peer_leader_command` for cordon and its nested
`peer_leader_command_result` reply. Version 64 adds the join variant to
that request and reply. Version 65 adds the numbered `peer_node_drain` request
and its nested `peer_node_drain_status` reply. A drain's planned `peer_stop_agent`
carries the confirmed record coordinates in its `drain` condition, and its source
can refuse admission with `drain_mismatch`. Version 66 retains the drain exchange
and requires a host to confirm its worker order with the leader using
`peer_visit_claim` before installing the visit writer. Version 67 adds the
required, nullable `browserEntrance` part to the membership picture and the
`browser_entrance` kind to its changes. Version 68 adds the uncordon variant
to `peer_leader_command` and `peer_leader_command_result`, including the
request's explicit consent to cancel a drain and the reply's drain and readiness
fields. Version 69 adds the required, nullable `voting` field to `peer_hello`,
`peer_welcome` and membership snapshots, plus the `voting` membership change.
Version 70 adds the stage and the voter record to `peer_request_vote`, and the
stage, term and record version it answers to `peer_vote_reply`. It also adds the
numbered `peer_voter_record` request with its nested `peer_voter_record_status`
reply. Vote requests, vote replies and heartbeats stay `unguaranteed`.
Version 71 adds `translationRevision`, `translationGeneration` and
`translationVariantId` to connection RT. The browser's `handshake_response`
carries the accepted translation revision when present. Numbered page and
strings-group replies carry the revision of the decision they used. The socket
adds `translationOpening` to numbered page replies for its opening. The internal
`hilos_strings_refresh` request uses confirmed delivery (HIL-2994).
Version 72 adds the variants `cluster:vote:grant` and `cluster:vote:status` to
`peer_leader_command` and `peer_leader_command_result`. The request carries the
voter set number and the change identifier. The reply adds the leader's voter
record and the masters a candidate is not linked to.
Version 73 renames the `hilos_strings_refresh` request to
`hilos_translated_group_refresh`. It now also addresses `hilos_languages`,
whose replies carry the revision of the decision they used. The
`hilos_languages_state` publication of that group carries
`TranslatedGroupSignalData`, one edition per distinct list with its readers,
and each socket master sends a tab
[the edition it reads](browser-source-fanout.md#updates-written-for-each-reader)
(HIL-2995).
Version 74 adds the variant `cluster:vote:revoke` to `peer_leader_command` and
`peer_leader_command_result`. The request carries the fields of a grant. The
reply can refuse it as `last_vote`, `acting_leader` or `not_voter`.
Nodes with different protocol versions refuse each other's handshake.
Upgrade all nodes in the cluster together to the same protocol version.
The upgrade procedure belongs to HIL-2808.

**Exact page release.** The receiving master remembers the opening
at peer ingress, including the socket publisher and its process start. An
accepted current `releasePage` revokes an unwritten opening for that socket,
agent, page and token before deferred order processing. A current close from
the socket publisher revokes openings for that socket. A fresh complete
picture can confirm the disappearance of a previously witnessed socket. A
route withdrawn after session loss or a stale copy leaves closure unconfirmed.

The worker writer checks the opening immediately before its first byte,
including for a Maintenance subscribe released through local admission. That
byte records the opening on the original worker connection. The record
survives the page response and changes to placement. Once the subscribe has
started, its frame finishes on that IPC and an addressed unsubscribe takes
the same agent's turn there. A confirmed socket close and a matching order can
share the retirement write. Partial writes keep their progress on that IPC.
The recipient publishes `applied` after final cancellation before the
subscribe starts, verified absence of the original opening, or the full
retirement frame including its delimiter on the original IPC. Loss of that
IPC or a worker lifecycle report retiring the exact opening can establish
absence. The write receipt is available as soon as the full frame leaves
the master.

An in-place restart can retain the original identity mirrors. The worker's
STOP and START reports and a fully written DISCARD retire the affected
identity tokens. An ordinary subscription with a socket delivery token can
outlive those transitions on the same worker. The socket master publishes
one release at explicit unsubscribe or replacement of a recorded remote
opening, including a fresh token for the same page and parameters.

A placement relay checks the same attempt before taking a peer sequence
position. Revocation before numbering prevents admission. Once numbered, the
session sends and replays the original position in order. The first-byte
check still governs whether the recipient can start the opening on worker
IPC. An ordinary relayed opening returns to the socket owner for ordinary
page recovery.

**Relaying an identity handoff.** The receiving master has ten seconds
from receipt, including the wait for earlier RT writes, to start the opening
on the selected worker connection. Its question uses the socket address
observed by the original serving master, even during a gap in the connection
picture. A resumed session replays its position. A fresh session of the
same socket process needs a fresh challenge within the original deadline.

The recipient's `relayProbe` asks whether the opening still belongs to the
socket. Numbering a `relayGranted` moves its release address to the relay
recipient. Recovery still uses the original serving address. The recipient
rechecks the session, placement, execution, ingress deadline and revocation
before the first worker IPC byte. When the recipient owns the socket, it
checks the tab locally and records the local opening as the release address.

The worker then waits for the connection identity and asks its own `probe`
with a separate challenge. This second check confirms the same opening after
the worker is ready. A positive `granted` moves the serving address at
numbering when the holder changes, or at local admission when the holder is
local. The original socket deadline covers both checks. The worker writer
rechecks the exact attempt and placement before writing the worker's grant.

**The start number.**

- Both `peer_hello` and `peer_welcome` carry the required `start` field. The
  master generates one value per process start and sends the same value on
  all its links. Peers compare these values for equality.
- When a fresh handshake recognizes a different start from the node's session,
  that session ends with `NewStart` and the node departs with the end, even
  if its working link had already closed. The peer closes every
  authenticated link of that node and start. A link replaced earlier closes as
  every replaced link does: on the peer's close or on its own silence deadline.
  The old session's pending frames and answer waits end there. The project
  receives the first contained cleanup failure on the peer server's connection
  card even if scheduling the log summary fails. The new candidate waits for
  the old bindings to close before activating and publishing its join.
- On `NewStart` the peer server remembers the ended session's certified node id
  and start until the local peer server stops. Candidate admission uses that
  pair to refuse a delayed hello or kept welcome from the retired process
  before it can take the slot, during cleanup and after the new writer starts.
  The refusal also holds if the recognized candidate closes. Ordinary session
  ends such as `PeerEnded` and `Silence` leave that process eligible to dial
  again with the same start.

A restart takes the departure path of every other end of a session: the journal
reads `Peer restarted`, `Peer left: <node> (new_start)`, then `Peer joined`.
A second link continuing the same session follows the rule for a duplicate link below.

**Numbers and acknowledgments.**

- `PeerSession` (`framework/backend/Cluster/Peer/Session/PeerSession.php`)
  numbers each control payload, drops duplicate positions and includes the last
  accepted position in every outgoing numbered envelope. At the end of a read
  pass it can send a standalone receipt for a position still owed. The upload
  stream has its own positions and piggybacks its acknowledgment on its next
  outgoing frame.
- A receipt records admission to the receiving session's bounded hold or
  handoff to processing. It frees the acknowledged prefix of the sender's
  resend buffer. The request outcome is separate and can follow much later.
- Numbered control frames begin with two integer fields, `seq` ≥ 1 and
  `ack` ≥ 0, followed by the original frame fields. A reply can carry the
  receipt. At the end of the read pass, any receipt still due goes alone as
  `{"type":"peer_session_ack","ack":M}`, with integer `M` ≥ 1.
- Both handshake frames carry `session`. After transport readiness, the dialer
  sends its claim for the identified peer's live session, including its current
  `receivedThrough`, or null when no live session is available. A seed dial
  learns the peer's identity from its certificate after TLS; its address alone
  does not determine the claim. The acceptor's welcome always names a session.
  Both use the same object, `{"id":"<16 hex>","receivedThrough":N}`, with
  integer `N` ≥ 0. The acceptor mints the id for a fresh session. A fresh
  session uses the two-frame hello/welcome handshake. A refusal with
  `keepNew: false` also ends after those two frames.
- When `keepNew` is true and the welcome offers the dialer's still-live
  session, the dialer checks the exact attempt and sends one
  `peer_resume_confirm` on the same link with that id in `sessionId`. The
  acceptor checks that exact candidate and current session generation
  again, then sends one `peer_resume_decision` echoing `sessionId`; its
  `accepted` field must be a boolean. The decision is queued before replay and
  application output.
  The dialer changes its writer only after a positive decision for the
  expected attempt. Refusal, a stop before confirmation, or a stale or
  repeated frame from a displaced attempt does not transfer the writer. A
  displaced link stops reading before a late confirmation can reach the
  dispatcher.
- A matching session id and remote start continue a live session. Each peer
  replays only the outstanding suffix after the receive cursor carried by the
  other peer's handshake.

**Resend capacity and waiting control frames.** Size the resend buffer for the
control payload a node can send during the silence interval before its session
ends. `CLUSTER_SESSION_RESEND_WINDOW_BYTES` sets this per-node limit (default
64 MiB, `PeerSession::RESEND_LIMIT_BYTES`), which covers about 100 Mbit/s of
control traffic for five seconds at the default. It counts the original payload
bytes, before numbering and framing.

When the next payload from the active link's send path cannot fit, the same
session keeps it in send order. The waiting queue uses the same
`CLUSTER_SESSION_RESEND_WINDOW_BYTES` limit (default 64 MiB). This allows one
more window of traffic, including control frames generated by membership and RT
callbacks during redial. Together the two queues retain at most twice the
configured window (128 MiB by default) of payload per session.
A valid receipt or an agreed receive cursor at attach frees the acknowledged
prefix. The session admits as many consecutive waiting payloads as fit behind
the retained suffix. A smaller payload behind the first one still waiting
keeps its place. An ordinary cut or a writer replacement preserves both queues.

The current writer reserves the wire span of the admitted control range in its
FIFO, after the queued handshake prefix. Numbered bootstrap and other control
frames keep their session order there. RT and upload data remain
in their own session streams; the writer pulls from them only when its output
buffer is empty. The session owns each control payload until its receipt. A
position counts as handed to a writer when that writer takes the frame from
the range.

The freeze publisher records the original session slots and subscription
version of a full photograph when it queues the broadcast. A ready for one
of those sessions waits for its own photograph's position, including before
the publisher visits it. Each visit can put the photograph behind RT writes
or placement. A following verify or verifying intent keeps that order across
placement portions. Ready and raw verify require its successful position.
A verifying intent can still publish after the photograph's final refusal
so phase and code admission can catch up. The publisher's visit or completion
records no wire position. A replacement writer preserves the waits and
positions of its logical session. A new session starts with its own snapshot.
The receiving master applies a delivered photograph before relaying dependent
ready. A failed local write settles that request as `unknown`, including
when ready arrives on a replacement writer.

Peer-session work in one master turn is bounded independently of either
window's size. A valid receipt or attach commits both byte totals, the
admitted prefix and its FIFO position before an application callback runs.
Placement keeps each unfinished Stop by recipient and agent address.
A fresh session captures the Place and Stop issuance boundaries before join
callbacks can issue new work. After activation it visits that recipient's
outstanding Stops in bounded portions, checking the exact debt, authority and
session at each visit. Each eligible Stop uses its own numbered request.
The writer expands admitted control ranges in portions. Each writable portion
shares its 64 steps across numbered handoffs, ordinary lines and
skipped ranges, and can fill up to the link write buffer cap
(`CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES`, default 8 MiB) of native output. One larger frame keeps
its payload and byte offset between writes. A blocked socket resumes on write readiness. A receipt on either
reader frees session capacity. Bytes already handed to the FIFO keep their
place until transport removal, including across partial writes. Ordinary
output keeps that same write-buffer backpressure cap. The writer paces each oversized
numbered frame individually. On another replacement, the replaced writer writes nothing
more: what it still held, including a partly written frame, is dropped
(`PeerLink::markReplaced()`). The session's sole writer replays every numbered
control position after the one the peer's handshake says it received. The
upload stream separately replays its unacknowledged frames, including a
release, in upload order.

The dialer closes the old link after it activates the replacement on a
positive decision. The acceptor keeps using the exact old writer until that
pipe closes or the candidate supplies its first ordinary frame after the
decision; it switches before applying that frame. Neither close is the node's
departure. The close drops the replaced link's remaining output and unread
input. A link change alone does not settle the session's upload capacity; a
delivered release returns its unused capacity, and the session end settles
what remains. At master exit, the peer server finishes pending releases after
the clients close and before the event loop is retired, including at the drain
ceiling. Received worker debt stays charged until settlement.

**A cut link.**

- When both peers agree to resume, the new link carries the unacknowledged
  suffix. The receiver accepts new numbered positions in sequence and drops
  duplicates. Accepted holds survive the link change and still dispatch by RT
  readiness and shared keys. A seed dial with a null claim offers a fresh
  session; the acceptor keeps it only when the duplicate-link rule below allows
  the candidate. A seed that authenticates a peer with a live session claims
  that session instead.
- A cut takes the link off the node's route, and the side that dialed it dials
  again at once. The node is judged by its session, below: it stays online, and
  its RT copies and collection interest stay as they were.
- A resume keeps the session's membership copy and its place among recipients.
  The handshake itself publishes a change to the peer's own entry only when its
  content differs. Replay leaves already accepted versions alone and applies
  missing versions to the same copy in order. Those changes can update the
  registry independently of the entry supplied by the handshake.
  The browser connections, source interest and placement topic copies also
  stay with the session, along with its queued RT snapshots and their
  answers. Each node re-reads its database copies once per session, after
  its initial interest picture is admitted and the current writer completes
  the other hand-overs. A replacement can
  finish an interrupted hand-over on the same session. A session that ends
  before then re-reads nothing.
- An addressed send uses the active link. If the route was cut or replaced,
  numbered control can still enter the original live node session. Between
  connections, the session assigns positions behind its outstanding suffix.
  A guarded RT source build still requires its original transport slot.
- An unnumbered control frame requires a working link. An upload portion
  waits in its session stream for a writer, and that stream replays it after
  a writer change.

For numbered control, the addressed port reports acceptance when the session
assigns a position. On overflow, the first payload over the waiting limit
owns the last position in the remainder. A send beyond that position, a
missing session or a packing failure returns false.

A subscription, command, parked HTTP request or restart that owns the last
position on overflow returns true, including when the send itself ends the
session. The master answers for that position when it consumes the suffix.
A caller receiving false still owns the immediate refusal.

A numbered broadcast captures the generations live at the call. Each visit
checks the generation and applies the filter to its latest certified identity.
The first match encodes the frame once for all recipients. A matching session
uses its current writer or queues the frame across a cut. Resuming the same
generation preserves its place in the walk, and a fresh generation joins only
later broadcasts. An unnumbered broadcast visits its original physical links.

A DB sync fact without a collection key reaches every captured session still
live at its visit. A keyed fact also requires current interest in the collection.
Ordinary departure clears that interest, so keyed facts skip the peer until
it announces the collection again.

**The end of a session.** Each peer can end its session for the causes below.
A fresh session offered by the other peer records an end that happened there.

| Cause | Status |
|---|---|
| silence on the current writer or after its connection is cut | both deadlines run from the latest input on any link of the node with the session's start number |
| the node came back with a new start number | ends the old session immediately |
| a control payload exceeds the resend limit, or the waiting queue exceeds its own limit | `PeerSession` ends with `ResendBufferFull` |
| a browser connections publication is refused while the recipient session still lives | `TopicAdmissionRefused`: the next handshake starts a fresh session with the current picture |
| the receiving control hold exceeded a bound | `AfterHoldFull` (`after_hold_full` in the session row) ends only that exact session |
| the RT sender reads `gap` for an awaited part or skip of its stream | `RtStreamGap` (`rt_stream_gap` in the session row) ends the exact node session. The next handshake starts a fresh session and hands over full snapshots. |
| the node left by itself | `Left`: the close of its writer ends the session at once, and a silence that runs out first ends it too |

- When the session's current writer closes on its own silence timeout
  (`CLUSTER_LINK_TIMEOUT_MS`, 5 s by default), the session ends with
  `Silence` before close observers can start another handshake, but only
  if no other link of the node with the session's start number has heard
  it within that timeout either: neither a link still bound to the session
  nor the candidate. Otherwise the close is a cut, below, and the deadline
  runs from the latest input on those links. Redial after a `Silence` end
  starts a fresh session. A timeout on a candidate or a replaced link
  leaves the current session running.
- When the writer closes on an ordinary cut, the disconnected session has
  until the latest input on any link of the node with the session's start
  number — the closed writer, the links still bound to the session, the
  candidate — plus `CLUSTER_LINK_TIMEOUT_MS` to resume. A link of another
  start number belongs to another run of the node and extends nothing, and a
  replaced link still bound to the session counts only with what it heard
  before it was replaced: it reads nothing more. The side that dialed the
  fallen writer dials again at once, within that window, unless another dial
  of its own to that node is in flight: it then goes as soon as that dial's
  outcome wakes it. A failed attempt and a close before welcome wait 5 s
  before the next. The master logs
  `Peer link to <node> cut; session waits until it resumes or <s>s pass`.
  When the deadline comes it is taken again over the links of that start
  still open: a link whose last input came no later than the deadline
  moves it further, and a link heard after the deadline keeps nothing
  alive. Otherwise the session ends with `Silence`, even if neither node
  redials. A successful resume cancels the timer. Rebinding the event loop
  preserves its absolute deadline, and a later cut measures its deadline
  afresh. Once the old bindings are cleared, a fresh generation can start
  while the old frame outcomes are still being reported.
- A node that announces its own leave goes offline on its membership `leaving` change, and the
  membership observers hear of it then. Its session lives on, marked, and the
  frames that follow the leave are still read. The close of its writer ends the
  session at once with `Left`, with no window to resume, and a silence that
  runs out first ends it with `Left` too. A writer that takes the session
  again brings the node back and clears the mark. The node's browser routes
  and RT claims leave the local indexes while it is offline. On return the
  master restores routes from the fresh connections copy and queues the
  fresh claims in source order using the current term and session. It also
  restores an eligible addressed refusal picture from the same session and
  reapplies its fresh hosted copy after the membership return. That copy
  supplies current routing evidence without establishing a new Stop boundary.
  Leaving withdraws the orders held at its announcement. Once the source
  session ends, withdrawal is silent and the sender settles its outstanding
  requests through the usual session-end classification. An ordinary writer
  cut preserves the held orders until the session resumes or ends.
- A master preparing to stop waits for no session: its own closes arm no
  deadline and end no session, `Left` included, and the sessions its terminal
  cleanup disposes of depart nobody. A session ended for another cause while
  the master prepares to stop departs its node as usual.
- The resend and waiting byte limits are inclusive. The first end freezes
  the receipt, highest writer handoff and last position. The owner receives
  one remainder with an immediate count. Bounded reads return the original
  payloads in position order and indicate which reached a writer. On overflow
  the final position holds the first payload over the waiting limit. The
  session reserves that cause before offering the admitted prefix and reports
  the actual handoffs even if the writer ends the session or throws during
  the offer.
- The master unpublishes the ended session and detaches its writer before
  close observers run. Its readers stop dispatching, including unnumbered
  frames. The server releases old bindings, socket queues and acknowledged or
  abandoned payload blocks from one shared physical allowance. A binding close
  hands its FIFO to that same owner. A close and a ready cleanup ticket in
  the same master turn share one portion, independent of the window size.
  Reusing payload capacity pays for the bytes of the retired leaf and leaves
  the remaining credit available for subsequent sends. After a failed step the first error
  reaches the caller and independent work keeps a live ticket. A cut releases
  the old writer's socket queue. The session keeps its RT operations, admitted
  control and receiving hold across a change of writer. A session end
  immediately revokes the old hold's callbacks and releases its entries in
  portions. A fresh generation cannot dispatch them. Terminal shutdown releases
  disconnected sessions and finishes surrendered work, including a running
  continuation. Outgoing upload receipts settle after the physical writer has
  removed the staged wire bytes and the last raw reference has gone.
  During graceful shutdown a current writer drains a prepared RT answer even
  if its last control frame has left the socket and the next RT pass is still
  queued. An outgoing operation waiting for peer credit or a final answer
  lets shutdown proceed when the local output has drained.
- A fresh agreement with the same start ends the prior session with
  `PeerEnded`. This records the other side's end of the shared session. The
  node departs with that end, then joins again.
- The end of a session is the departure of its node, once whatever the cause.
  The master logs `Peer left: <node> (<cause>)`, marks the node's RT copies
  stale, marks it offline, tells the membership observers and takes the fast
  path of the election. The observers of a node that announced its own leave
  are not told twice; the rest still follows.
- Source interest and its reader filter are withdrawn for the ended session.
  The receiver freezes that generation's replicas before clearing its
  outstanding confirmations and repair coordinates.
- A cut link by itself is none of that: the node stays online and its agents
  stay where they are until the session ends. A follower that lost its link to
  the leader still polls the voters on its ordinary election timer, and a voter
  that hears the leader refuses it. Only the fast path waits for the end of the
  leader's session.

Do not hang a consequence of losing a node on a link closing; hang it on the
end of the node's session.

**A duplicate link.** Two nodes that dial each other at once, or a node that
dials again while its old link still stands, end up with two links of one
session. The accepting node judges the hello and sends its offer or refusal
in the required boolean `keepNew` on `peer_welcome`
(`PeerServer::shouldKeepCandidate()`). A kept resume offer then requires a
confirmation and a decision on that link before the writers can switch.

- The session must still apply. Then the link dialed by the smaller node id
  wins. A link dialed by the larger id is kept only while the node has no
  working link, no candidate and no dial of its own to the peer dialed by the
  smaller id (`PeerServer::candidateGivesWay()`). A dial of its own is a
  dial in progress whose node id is known, a dialed link waiting for its
  welcome, or a registered outgoing candidate waiting for activation. Its
  target is named by the node id or by the name its certificate carries
  (`PeerServer::hasDialInProgressTo()`).
- The link comparison measures direction against links of the same start. A
  candidate from a different start can take the slot from a candidate of the
  held session before the old candidate's EOF. Other slot contests follow the
  direction rule after the check for a retired start.
- A new link of the same dialer replaces the working link or the candidate
  only when it resumes their session.
- A node holds one handshake of its own to a peer at a time. It dials the same
  peer from a seed and from the node itself, and a lost link wakes both; their
  hellos would carry the same claim, and each end would keep the link it read
  last. So a dial whose peer is known waits while another dial of the node to
  that peer connects or its link waits for the welcome, and that dial's
  outcome — a failed connect, a close, a welcome taken — wakes it
  (`PeerServer::driveDial()`). Seeds whose targets are unknown at TCP time can
  reach TLS together. Once TLS identifies a seed's peer, its hello waits to
  claim a held session while another outgoing link to that peer awaits its
  welcome or finishes activation (`PeerServer::shouldWaitToClaimSession()`).
  The welcome, activation or close wakes the waiting link. A certified
  welcome that changes the dial's stored target also wakes the former
  target's dials. When the held session ends, its waiting links wake even if
  it already had no writer. A waiting link keeps its own silence deadline and
  takes the live session id and receive position when it can queue hello, or
  sends a null claim if the session has ended. Two first-contact hellos can
  still carry null claims. The acceptor refuses a fresh candidate when the
  current link holds, and the current session continues. The refusal lasts
  while that link stands. Once it closes, including on its silence deadline,
  the next dial is judged afresh.
- `keepNew: false` remains a refusal: the acceptor writes the welcome and
  closes the link once it is written, and the dialer still learns which seed
  it reached. No resume confirmation follows. With `keepNew: true`, the dialer
  applies the same duplicate-link rule to its own state. If it gives way
  (`PeerLink::giveWay()`), it activates nothing, reads nothing more and leaves
  the close to the other side or to its own silence deadline. A welcome for a
  fresh session activates through the original two-frame handshake. If the
  welcome offers the held live session, the dialer confirms that session on
  this link and waits for its one decision before switching writers.
- A kept welcome that offers a fresh session against the dialing node's own
  working link is taken: the accepting node would have refused the link had it
  still held that one, so that link is lost there, and the new session ends
  the old one — one departure on each side, for the session that ended.
- A `peer_welcome` without `keepNew`, or with a value that is not a boolean, is
  refused with `PeerTransportException`. `peer_ready`, `peer_ready_ack` and
  `peer_drain` are gone from the protocol: a frame of one of those types is an
  unknown type, and the link is dropped.

The dialing node applies the accepting node's rule to its own state and
serializes its claims to a held session. A seed claim starts only after TLS has
identified the peer. The hello of a dial that timed out can still be readable
after a successor takes over, so the acceptor finishes the bounded transport
read before admitting it. Native TLS gets a readiness turn to observe a close
behind decrypted bytes on a hello that carries a session claim. EOF or a read
failure observed there leaves the current writer in place. The original
monotonic read time of a timely, eligible hello anchors the deadline through
the entire confirmation exchange; later frames do not restart it.

**What becomes of the old link.** The dialer installs the new writer only
when it reads a positive decision for its expected resume attempt. It installs
that writer before processing later frames in the same read, marks the old
writer replaced, and closes that old link. On the acceptor, the decision is
queued before replay and application output. While the exact old writer is
still usable, it remains active until that pipe closes or the candidate carries
its first ordinary frame after the decision. The acceptor switches before
applying that frame, under the new writer. If no old writer remains, the
acceptor may activate the candidate as soon as the decision is in its FIFO. A
replaced link parses and writes nothing more, and no ping goes on it.

If the candidate closes before the dialer reads the decision, the old common
pipe remains the writer while it is still usable. A refusal, stop before
confirmation, or late frame from a displaced attempt leaves that writer in
place. Losing the common pipe after the handover is an ordinary link cut and
opens the normal resume window. Closing or replacing a link is not a node
departure: neither close ends the live session, and the old link's silence
counts for nothing past what it heard before replacement. A given-way or
refused link never joined the session and counts for nothing at all.

- What the old link was to carry is sent again by the session. At attach, each
  peer uses the other peer's handshake cursor as the confirmed prefix and
  replays numbered positions after it. Positions not read from the old pipe
  keep their sequence; positions queued between links follow the saved suffix.
  The acceptor's decision precedes this replay in its FIFO. RT parts retain
  their marks among the replayed control positions, and the upload stream
  replays its own unacknowledged positions. A frame addressed through the
  replaced link goes to the session's writer, or waits in the session's queue
  while it has none, when it is numbered, and is refused when it is not.
- Unnumbered votes, heartbeats, clock frames and frozen-node reports are
  `unguaranteed`. The old link's unsent frames are lost. An unanswered poll is
  repeated on the next election timeout. A campaign without a majority goes back
  to a poll, and the next campaign opens a higher term. The durable vote stays
  with its term.
- On an open session, numbered active voting facts precede unnumbered
  election traffic on the outgoing writer. The receiving writer waits behind
  accepted active voting facts and still has to be current at dispatch.
  An unopened positive leadership claim is checked against the current term
  and authority at numbering. If authority has ended, it takes its original
  membership version with the claim withdrawn. Already numbered positions
  keep their original payloads and replay order.
- For voting, reconcile the accepted writer's handshake and the continuous
  membership copy of that exact session generation as separate observations.
  On resume the handshake can already carry a newer record than the topic's
  replay suffix. A known membership gap makes both observations unusable
  until covered by a snapshot. Reconcile on accepted link handover and on
  membership input before counting the pair or using the new facts for
  authority. When the writer is lost or the peer announces departure, it
  contributes no live vote even while the node session survives.
- An upload that ran over the replaced link continues in the session's upload
  stream. Its browser is told only when the session ends or the upload's owner
  changes.
- Source interest and addressed repair work can take snapshots and queue
  their answers for the exact session while it has no writer. A replacement
  resumes that work and keeps the accepted picture. A new session starts
  again from the whole picture and serves the RT areas it names. A walk whose
  session ends drops the rest.
- An announced leave withdraws both live reader filters. A new ownership offer
  needs live RT interest when the snapshot takes its place. An accepted version
  or repair uses the exact session's retained interest and finishes preparing its
  snapshots and answer in the same source FIFO turn. The same session's return
  restores the live filters without repeating this work.
- A fresh session — the peer's new start, or an agreement that ends the old
  session — still waits for the old link's close observers before its link
  works (`PeerLink::holdActivation()`); the verdict on the hello, and on the
  dialing node the welcome, is what starts that wait.

What the choice depends on cannot be seen by reading the code: both ends
dialing at the same moment. `PeerDuplicateLinkTest` scripts that case on
`ScriptedPeerNetwork` — a second link opened at a chosen moment, in both orders
of arrival — and gets the same result on every run.

## Lanes And The After-Write Mark

One physical writer serves the node session at a time. It stages unguaranteed
traffic ahead of ordinary control when eligible and pulls data when its output
buffer is empty. Control numbering, the RT stream and the upload stream all
belong to the exact session and continue across writer replacement.

- The numbered control stream uses `seq` and `ack`. The outstanding suffix
  replays after the receive position agreed at attach.
- The RT stream gives writes and snapshots their own positions in each
  direction. It continues an open write or snapshot across a replacement.
  The saved RT part's control position still places that part within replay.
- The upload family, including the portion of `peer_signal` with
  `uploadReservation`, uses its own `uploadSeq` and `uploadAck`. Its windows
  and replay also survive a writer change. The writer alternates eligible RT
  and upload work, with a separate upload budget.
- For one agent address, a writer keeps a confirmed C1, an unconfirmed U2 and
  a confirmed C3 in their accepted order. U2 can take a place in the control
  queue behind pending numbered frames or keep a later numbered frame behind
  it. A cut drops U2 if it did not arrive. Confirmed frames can replay, and a
  U2 already admitted at the receiver keeps its place in the same session.
  Other addresses, heartbeats, receipts, and RT data and their answers can
  progress while a group waits.

**Wire shape.** A frame whose effective `frameDelivery()` is Control with
`afterWrites` carries a required top-level JSON integer `after` ≥ 0
(`PeerSessionWire::FIELD_AFTER`). Zero means the sending direction has taken
no RT operation. `PeerPackedFrame::pack()` captures the last position taken
by that session's outgoing RT stream for the selected destination, before
byte accounting and numbering. A fan-out captures it per recipient at
admission. Resending uses the same value.

- An unconfirmed ordinary `peer_signal` carries `after` without `seq`,
  `ack`, replay or a delivery outcome. Its origin is checked at admission,
  and each admitted instance can execute once.
- A `peer_request_outcome` inherits the effective after-write declaration
  and groups of its typed control reply. If it needs a mark, only the outer
  envelope carries it. An outcome without a reply has no mark.
- Frames outside the declaration omit the key. These include RT data and
  its answers, the upload stream, handshakes and separate control receipts.
  Lane, order groups and their keys are local to the transport. No separate
  agent identifier is added by the envelope.
- The reader validates the mark before changing session state. A missing
  required key, an extra key, or a value that is null, a string, a fraction,
  a boolean or negative is a protocol error. A future integer position is
  valid. The handshake checks the exact protocol version.

**Terminal RT prefix.** The receiving master releases control with
`after: N` only once every position through N has an `applied`, `refused`
or `skipped` terminal outcome. A transport receipt can arrive while that
prefix is still open. The prefix starts at zero. Closing N+1 while N is still
open leaves the prefix below N. Seeing the last part, passing a
position, receiving a repeat, answering `next` or `gap`, acknowledging
transport receipt and switching writers leave the prefix unchanged. A
dropped outgoing operation can send an explicit skip for its position.
`RtSyncStreamChannel::answerClosing()` advances a cursor in the receiving
direction to the position before the first open one, or before the next
expected position when none are open. The cursor survives eviction of
individual answers from the replay cache. Advancing it wakes the hold for
bounded dispatch even when the reverse writer is unavailable.
The receiving master's FIFO finishes the preceding RT operation before
`peer_place_agent` can dispatch the first worker start. For an applied write,
the master has published its rows before handing off that start. A
`peer_rt_replica_offer` is marked Control on its holder's exact session and
reaches the offer handler after that session's preceding RT prefix closes.

**Receiving order.** A numbered frame gets its receipt after admission to
the hold or handoff for processing. Replayed positions get no second effect.
The session retains the admitted frame and its original reply across
physical links. Dispatch checks that same generation, including when no
writer is connected.

- A frame must be eligible at its mark and first among pending frames on
  every shared key. An agent key names one addressed agent, and a frame
  naming several agents, such as an RT claim refusal picture, waits on each
  of them. A placement key names the sender in that session. Each topic
  also has its own version order. Freeze orders intent, applied facts and
  window input together in the `protected_mode` group on the exact session.
  Window input carries code, admission and circle contributions. The
  publisher checks authorization at admission to the selected session.
- The next membership version on a live exact master session can pass its
  held placement orders when `leads=false` withdraws the preceding accepted
  leading claim. The publication can carry that term or a higher one. The
  receiver closes the withdrawn claim's term to new orders. A match with the
  actual placing master and term allows the withdrawal even after membership
  observes a higher term. For a claimant that has yet to take over, eligibility
  still follows observed membership. The host fences work only while the
  releasing authority still holds it. The withdrawal follows its own topic's
  version order. A released command still goes through placement's authority
  checks, including `ClusterPlacement::acceptsLeaderCommand()` for Stop.
  A numbered Stop carries its own mark and follows its placement group.
- The hold counts each original line once. Its byte limit is set per node by
  `CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES` (default 64 MiB,
  `PeerAfterHold::LIMIT_BYTES`) and is inclusive. Its entry count, group
  reference count, and key storage limits remain constants on `PeerAfterHold`.
  The shared peer work budget portions release and cleanup. The request
  deadline owner also processes expiry in bounded portions. A line leaves
  the accounting on dispatch, expiry or cleanup. On the first overflow the
  exact session ends with `after_hold_full`. Its request outcomes follow the
  usual session-end rules.

See the declarations in [Delivery Class Of Every Message](#delivery-class-of-every-message)
and the deadline in [The Outcome A Sender Is Owed](#the-outcome-a-sender-is-owed).

**Stop before relocation.** The old instance's stop facts — the `stopped`
reply and its removal from `hosted_agents`, as a change or as a full picture
without it — leave its node only after every live node session has answered
the RT writes handed to it before that stop (HIL-2108). `ClusterPlacement`
wraps them in one wait, and `afterRtWritesAnswered()` releases it. A cut or writer replacement preserves
the wait. A `gap` leaves the receiving terminal RT prefix unchanged. When
the sender matches it to an awaited position and part in that stream, it
ends the exact session and leaves the wait for departure cleanup. Answers
without a matching wait leave the session live. The master's next cleanup
pass settles the departed session's part of the barrier and reports any
callback failure on the peer server's connection card.
The master–worker channel keeps its own ordering rules below.

## The Outcome A Sender Is Owed

A sender of a request gets one of five outcomes, exactly once, and each of them
lets it conclude something different:

| Outcome | What the sender may conclude | Status |
|---|---|---|
| `done` | the recipient's handler returned without throwing | peer requests and protected-mode IPC |
| `refused` | the recipient's side said no and named a reason from the closed list below | peer requests and protected-mode IPC |
| `not_delivered` | the recipient certainly never saw the message | peer requests and protected-mode IPC |
| `unknown` | the recipient may have carried out the request | peer requests and protected-mode IPC |
| `expired` | the deadline passed before the recipient could begin handling it | peer requests and protected-mode IPC |

On the peer channel, the request carries `requestId` and `deadlineAtMs`.
The recipient sends `peer_request_outcome` with the same `requestId`. The
`peer_place_agent`, `peer_stop_agent`, `peer_agent_restart`,
`peer_placement_mode`, `peer_visit_claim`, `peer_node_drain`,
`peer_leader_command` and `peer_voter_record` frames are numbered requests with
a deadline. Cordon,
uncordon, join and the vote commands use this same `peer_leader_command`
envelope. A
`peer_place_agent` `done` carries the initial `started` or `failed` status for
that exact order. The order that returns the agent of a failed planned move to
its source names in `restores` the order that node stopped; any other order
omits the key. A
`peer_stop_agent` `done` carries `stopped` after the worker and its RT writes
have finished. A stop marked `planned: true` can instead return `refused` with
`busy` and `until`, and then the agent keeps running there. Any other stop
omits the planned mark. Only a drain's planned stop of the source carries
`drain`. If that condition fails before admission, the source replies
`refused/drain_mismatch` without `until` or `reply`. Both placement and stop
statuses use `peer_agent_status` only as the typed
`reply` of `peer_request_outcome`. Later hosting facts travel in
`hosted_agents`. A restart's `done` means the handler accepted the handoff.
It leaves after the `hosted_agents` facts the host has published for that agent
by then, so the facts of an in-place restart are on the wire before it.
Its command result returns separately in `peer_command_reply`. A
`peer_placement_request` returns its typed
`peer_placement_verdict` in `reply`. A leader's `peer_placement_mode` carries
`mode`, a `revision` of 1 or above and `authorityTerm`, and its `done` returns
`peer_placement_mode_status` in `reply`, the `mode` and `revision` the node is
at. That answer shares the `placement` group with the node's membership, so
the leader applies the node's announcement of a new mode before it. What the
node does with the order is in
[Placement block](daemon-lifecycle.md#r4-operations). A protected-mode enable
returns `peer_protected_mode_ready` with the closed generation in `reply`. A disable's
`done` confirms publication of the release. Each node applies the decision
through the freeze topic. A confirmed agent signal can return all
five outcomes. Its refusal carries `reason` and, for `busy`, the worker's
`until` in UTC epoch milliseconds. Other signal outcomes carry only the
request ID and outcome.

A leader sends `peer_voter_record` with the voter `record` it wrote in its own
term: to have it confirmed, or to learn the state of a master that is to get a
vote. The request is withdrawn before it is sent once its sender no longer leads
with that record. The recipient saves the record if it is newer and no later
term is known there, and answers `done` with `peer_voter_record_status` in
`reply`:

- `fileId` of the recipient's own voter file;
- `term`, the latest term the recipient knows;
- `recordTerm` and `recordNumber` of its saved record, both 0 while it has none;
- `linkedMasters`, the other masters it has a live pair with, voters or not, in
  ascending order.

`done` is not yet a "saved". The leader judges the reply by
[R3](voter-set-change.md#r3-when-a-change-is-accepted), and beside its own save
it counts only these replies toward the majority.

The leader with a majority addresses `peer_node_drain` to the process holding
a confirmed placement block. The live direct session supplies the source node
id. The request names its process and block with `start` and positive
`revision`. Those three facts form the record key. The separate
`authorityTerm` must match the authority the source recognizes. The sender
checks its authority and the source facts before admission and when matching
the reply. The source checks the session, authority and block before applying
the operation, and checks them and the record version again before admitting
a successful reply.
A remote read deferred during collection keeps its original session and
deadline. On release the source checks that deadline before reading a page
and answers `expired` if it is due. Ending the session removes the wait.
A local request applies the same operation after checking local leadership
and the block.

The `action` is `read`, `begin`, `put` or `finish`. Only `put` carries
a non-null `entry`. A block alone leaves the record absent. A `begin` at
`version` zero creates the record or confirms the existing one. Both `put`
and `finish` require the current positive version and advance it on success.
The `cursor` is zero outside a read continuation. To accept `finish`, the
source needs local proof of completed collection and settled orders at that
version. Pending and moving entries must be resolved before `finish` can
settle the pass.

The reply `peer_node_drain_status` appears only in `reply` of a `done`
`peer_request_outcome` for the original request on its session. It carries the
same `start` and `revision`, the resulting `version` and a `status` of `none`,
`in_progress`, `partial` or `complete`. Version zero means `none`. The first
read sends zero for both `version` and `cursor`. A continuation sends the
first page's version and the preceding page's `nextCursor`. A null
`nextCursor` ends the list. Mutation replies carry empty `entries` and a
null cursor. A `begin` acknowledgement establishes the intent and record
version. A read page carries the recorded entries. A `partial` page
contains only entries with settled outcomes, including reasons for the
remaining addresses. A `complete` page can carry moved and withdrawn entries.

A read page carries up to 64 entries. The source checks a 2 ms budget before
adding entries after the first. It budgets for the entire numbered outcome,
including the request ID, session prefix and cursor. The page has a byte
limit of 64 KiB or the source's resend window, whichever is smaller. If the
first entry of a page cannot fit, the read returns `too_large`. The source
retains the entry and requires it to fit before confirming completion.
Read through the last page of one version before acting on the list. On a
version conflict, refusal or uncertain read, discard the incomplete list and
allow one read attempt from the start under the same key. An uncertain
`begin`, `put` or `finish` is resolved by reading the same source record
before deciding whether any further action is warranted.

The `peer_leader_command` payload carries `command` (`cluster:cordon`,
`cluster:uncordon`, `cluster:join`, `cluster:vote:grant`, `cluster:vote:revoke`
or `cluster:vote:status`), a nonempty `nodeId` and a nonnegative integer
`authorityTerm`. Uncordon also requires boolean `cancelDrain`, even when false.
The vote commands also require `voterSetNumber` and a nonempty `changeId`. The
number is an integer of at least 1, or `null` in a `cluster:vote:status` that
has chosen none. A command omits the fields that belong to another one.
Its typed reply, `peer_leader_command_result`, belongs only in the `reply` of a
`done` outcome. The session and `requestId` identify the pending request.
The reply must echo the command, case-sensitive node id, term and the command's
own fields exactly: `cancelDrain` for uncordon, `voterSetNumber` and `changeId`
for a vote command.
Each variant requires all its fields, including those whose value is `null`.

For **cordon**, `result` is `applied`, `refused` or `unknown`. A `refused`
result carries one of `not_leader`, `no_quorum`, `unknown_node`,
`mode_unconfirmed`, `busy` or `node_refused` in `refusal`. Other results carry
`null` there. The placement view is `mode`
(`open`, `blocked` or `null`), `revision` (a nonnegative integer or `null`) and
the boolean `confirmed`. Confirmation requires both mode and revision.

For **uncordon**, `result`, `refusal`, `mode`, `revision` and `confirmed`
follow the placement shape above. It adds `drain_active` for an unfinished
drain with `cancelDrain: false` and `drain_unconfirmed` for an unread record
with `cancelDrain: false`. Three additional fields are required.

- `drain` is the status before the order (`none`, `in_progress`, `partial`,
  `complete` or `null` when unread). An already open node gives `none`.
  An applied result with an unread drain requires `cancelDrain: true`.
- `workReadiness` is `ready`, `waiting_placement_mode`, `placement_blocked`
  or `no_declared_capacity` for an applied result and `null` otherwise.
- `browserEntrance` is the leader's view for an applied result (`starting`,
  `open`, `leaving`, `closed` or `null`), and `null` for other results.

For **join**, the reply includes the leader's boolean `hasVote` for every
result. The node's `name` and `role` (`master` or `slave`) travel together.
Both are `null` when the answer has no node record.

- An `admitted`, `already_admitted` or `rejoined` result requires the name,
  role, nonempty `acceptedStart` and a `workReadiness` of `ready`,
  `waiting_placement_mode`, `placement_blocked` or `no_declared_capacity`.
- For `pending` and `refused`, `acceptedStart` and `workReadiness` are `null`.
  Only `refused` carries a non-null `refusal`, one of `not_leader`, `no_quorum`,
  `unknown_node`, `node_offline` or `handshake_refused`. A `handshake_refused`
  answer requires the leader's reason in `refusalDetail`. In every other
  case `refusalDetail` is `null`.

For the **vote commands**, `result` is `accepted`, `in_flight`, `refused` or
`unknown`, and a `cluster:vote:status` can also get `not_started`.
[R8](voter-set-change.md#r8-recognizing-a-repeated-command) says what each of
them tells of a change, and
[R7](voter-set-change.md#r7-when-a-change-is-refused) says when a change is
refused. Each reason belongs to the commands it can answer, and a reply that
gives it to another command is invalid:

- `last_vote`, `acting_leader` and `not_voter` answer only a removal;
- `already_voter`, `voter_unavailable`, `voter_file_replaced`,
  `candidate_not_ready` and `candidate_not_linked` answer only a grant;
- `no_majority` answers either of the two;
- `not_leader`, `leader_unconfirmed`, `change_in_flight` and `stale_number`
  answer any vote command.

Two fields are required besides `refusal`.

- `voterSet` is the record the answering leader lives by, and it can be one that
  is not accepted yet. It is `null` only for `unknown` and for the refusal
  `not_leader`. An `accepted` result requires the requested `changeId` in it.
- `unlinked` lists the masters the candidate is not linked to. It is nonempty
  for the refusal `candidate_not_linked` and empty in every other reply.

The entry node binds the command to the selected leader, term and exact
node session. The leader checks the wire deadline and its authority in that
term before entering the decision. It answers on the original session.
Cordon and uncordon can wait for a placement mode order without occupying the
placement order group. Uncordon can first wait for the drain record. Join calls
`NodeAdmissionControl::admit()` once and answers
inline, including when the handshake is still pending. It sends no order to
the target. A grant of a vote that the leader takes up waits for the state of its
candidate and then for the saves of a majority. A removal waits for the saves
alone. Either ends as `unknown` when the leader loses its leadership after it has
written the record. A repeat of a change that the leader still has on its way is
answered `in_flight` inline. A reading of a change is answered inline. A
replacement writer in the same session carries the same request.

A refusal before an order, an admission or a change of the voter set remains
evidence during the sender's transport allowance. A confirmation requires the
original session and authority, time remaining on the wire deadline and a
matching typed reply.
A handler failure or loss of confirmation gives the caller `unknown`.
For join this is a delivery outcome. The admission decision itself has no
`unknown` value.

On receipt of an acceptance, the entry node compares `acceptedStart` with
its own start if it is the target, or with the target's current start from
its own handshake while it has a working route to that target. A mismatch
gives `unknown`. Without a direct observation the leader's answer stands.
Neither a neighbor's report nor a previous start establishes a mismatch.

Protected-mode enable and disable expose those same five outcomes to the
originating worker. A successful enable confirms readiness of the exact
generation in a cluster. Standalone enable confirms local readiness. Disable
confirms the leader's release publication or the standalone inactive
transition. A disable with `releaseMode=attempt` names the live attempt and,
in a cluster, its observed generation. Each receiving owner checks the
condition again before acting. Manual maintenance and restore operators
include their observed generation and attempt when available. The maintenance
command reports opening once its own disable succeeds and its worker has applied the release.
Application on other nodes follows the topic independently.

A known Stop `done` settles the original live obligation by its host, term,
stop ID and placement ID even if a rejoin has already numbered a retry. A
refused per-node instance without a placement ID also belongs to the recipient
process that published its claim. A new process's decision has its own Stop ID.
Negative outcomes apply to their own position. The request owner records the
accepted answer before queuing the application callback. Placement Stop
progress follows the rules in the
[Addressed Placement And Stop](#addressed-placement-and-stop) section.

A Stop offer reserves one basis and consumes it on acceptance. An offer that
never took a position leaves its live basis for the next eligible turn. An
accepted Stop keeps its original request and position if writer notification
fails. A new RT refusal can supply a basis for its own decision while the
addressed picture is still being prepared. During comparison of a replacement
picture, a temporarily unavailable refusal remains a candidate for the next
offer. Numbering still needs the live verdict and the accepted picture in the
exact session and leave epoch. A cleanup Stop whose exact request expired can
issue again while its original basis still describes the stray copy. An open
request keeps its original position across a writer change within the same
session. A later usable `hosted_agents` fact about the same copy can wake a
cleanup Stop that never took a position, as described in
[Addressed Placement And Stop](#addressed-placement-and-stop). A new session or
leave epoch can supply its own authority for a returning attempt.

A master that relays a held signal to its new placement opens a request to
that node and returns its outcome to the original session, preserving the
refusal reason and the `until` of a busy worker. Each hop owns its terminal
outcome. For a relay A → B → C, B forwards each newer work declaration with
the same `until` (T) received from C, using the original A ↔ B session and
the original `requestId` even if B's own wait limit is already later. Ending
the A ↔ B session leaves B's onward request and any work accepted by C in
place.

The sending master keeps the open callback and any relay return path in its
own process, under the exact `PeerNodeSession` and `requestId` until settlement.
Missing session or refused admission means `not_delivered`. If the session ends
before the answer and the sender's wait is still open, handoff to a writer
distinguishes `unknown` from `not_delivered` as shown below. The sender's
separate wait limit has its own outcome.

Only a control-lane reply may be nested. The outcome travels as reliable
control and inherits the reply's after-write declaration and order groups.
An agent signal outcome has no nested reply and can leave ahead of queued RT
writes on the return hop.
A held peer request uses its existing absolute deadline. The receiver arms
the nearest deadline even while RT is stalled and checks `now >= deadlineAtMs`
again before handoff. Expiry removes the request from all of its groups,
wakes eligible successors and sends one `peer_request_outcome` with the same
`requestId` and `outcome=expired`. A writer change carries the original reply
forward, and replay cannot run an admitted or expired request again.
The handler prepares its answer while running. Successful return publishes
that answer, including one prepared with a deferred handle before return.
An exception from the peer handler is logged and publishes one `refused`
with `handler_failed`.
Actions already carried out stand. A handle still deferred at return can
answer once while its original session lives.

`unknown` is the honest outcome, not a failure of the transport: after it only
the sender knows whether its operation may run twice, and so only the sender
decides whether to send again.

**The deadline.**

- Every peer request that owes an outcome has a recipient deadline and a
  later sender wait limit. The sender calculates its local deadline from its
  UTC clock plus the request type's deadline duration. The wire `deadlineAtMs`
  is the earlier of that local deadline and the absolute limit supplied by
  its caller, when supplied. If the recipient's UTC clock has reached
  `deadlineAtMs` when it is ready to handle the request, it answers `expired`.
  This includes time the frame spent waiting for a write or its ordering mark.
- For a confirmed `peer_signal`, the receiving master keeps one timer for the
  earliest pending peer deadline. If the deadline arrives during dispatch, in
  a hold, or in unwritten worker IPC including recovery, it withdraws that
  exact signal and answers `expired`. Removing a reparked hold also releases
  its payload from the previous release and from suspended discovery. The
  next dispatch portion can then continue with the other holds. The first
  accepted byte on the exact local IPC ends this guard and the worker delivery
  supplies the outcome. Acceptance of an onward relay also ends the guard and
  the next hop supplies the outcome for the original peer session.
- The initial sender wait limit, in UTC epoch milliseconds, is
  `deadlineAtMs + 1000 × (MasterHeartbeat::STALE_SECONDS + MasterHeartbeat::STOP_GRACE_SECONDS) + CLUSTER_CLOCK_SKEW_THRESHOLD_MS + CLUSTER_LINK_TIMEOUT_MS`.
  The factor converts the heartbeat and stop grace from seconds to milliseconds.
  Both environment values are milliseconds from the sender's configuration.
  The wait starts before the request can take its first numbered position or be
  handed to a writer.
- The sending master arms one timer for the nearest open wait limit across its
  sessions. A terminal outcome or the end of the exact node session closes the
  wait early and cancels its deadline. A writer change within that session
  preserves it. At the limit the sender removes the wait before invoking its
  consumer, returns `unknown` and logs the peer, `requestId` and limit at
  `ERROR`. Returning `not_delivered` requires proof that future delivery was
  atomically excluded. A late outcome received on the wire is logged with
  the peer, `requestId` and outcome. The original consumer is called only
  once. A new request requires an application decision.
- For an open confirmed agent signal, `peer_request_working` carries the
  request's `requestId` and the declared end time `until` (T) in UTC epoch
  milliseconds. Both fields are positive integers. The notification is
  numbered reliable control with `afterWrites` disabled and empty
  `orderGroups`. The ordinary session ACK covers only its transport position.
  The first T and each T newer than the last accepted one update the limit to
  `max(current limit, T + 65_000 ms)`. The original recipient deadline and the
  terminal obligation still apply. Repeated or earlier values, closed
  requests, other request kinds and notices from other sessions leave the
  wait unchanged.
- The two-deadline rule applies wherever a sender awaits a terminal transport
  outcome, including a future sender-side wait limit for a local worker.
  Today a started local delivery of a confirmed agent signal settles on the
  report from that IPC or the loss of that exact connection.

**When a session ends.** What the session did with a message decides its
transport outcome. An open `releasePage` order follows the
[exact page release rules](#the-node-session) across sessions.

| What happened to the message | Outcome | Status |
|---|---|---|
| it was never handed to any link | `not_delivered` | reported for each such position in the suffix |
| it was handed to a link at least once and remains unacknowledged | `unknown` | reported for each such position in the suffix |
| it was acknowledged and the request still lacks an answer | `unknown` | reported when its session ends |
| the recipient accepted it and held it for its mark | `unknown` | reported if the session ends before the answer |
| the recipient carried it out and the answer was lost with the session | `unknown`, though the fact is `done` | reported when its session ends |

The sign in the first row is sticky. It is "never handed to a link", not "was
waiting when the session ended": a frame that went out once and was queued
again is in the second row.

- The request mechanism turns the end of a session into the outcome of every
  request still open in it. The request id is matched in the inventory for
  that exact session; a later session cannot settle an earlier request.
- A confirmed signal to an agent on another node ends in one outcome at its
  sender by the same table, including when a relay loses its onward session.
- The outcomes of a past session are not reconciled in the next one, even when
  the start number is the same.

`PeerSession` records whether each payload was ever handed to the link writer.
That mark stays set across replay. The master publishes the frozen suffix in
sequence order, with at most one block of positions per turn across all ended
sessions. Each callback carries the old node and session IDs, the end reason,
the assigned sequence, the packed type and the outcome. A new session can serve
the same node while the old suffix is being reported. The final log groups its
original count by outcome and type, including a summary for an empty suffix.

A `not_delivered` position answers its original waiter once through the
existing application channel. A still-current subscribe gets
`node_unreachable` (503). A tracked update receives its internal completion.
The master checks the exact attempt again at delivery, including whether it
already entered recovery. A granted handoff can refuse only its subscription.
A refused handoff, probe or unsubscribe has no waiting reply. Commands receive
their correlated error and parked HTTP requests receive 503. An ordinary
browser action receives a correlated `action_error` if its peer position
never reached a writer. An `unknown` position leaves those application waits
open. Restart requests send any negative peer outcome to the original command
node as a correlated error.

**Refusal reasons.** The list is the framework's and it is closed:

| Reason | When | Status |
|---|---|---|
| `no_agent` | there is no agent to hand the message to: no route leads to it, or it was not placed | returned through local and peer delivery |
| `agent_stopped` | the agent has stopped | returned through local and peer delivery |
| `start_refused` | the agent had to be started for the message, and its start was refused, failed or was lost with its worker | returned through local and peer delivery |
| `hold_full` | the master already holds `AGENT_SIGNAL_HOLD_MAX_PER_AGENT` (default 1,000) frames for this address before their first worker byte | returned through local and peer delivery |
| `busy`, with `until` | the addressed worker's current declaration gives an `until` at or after the unwritten signal's deadline; or a planned `peer_stop_agent` finds any declaration open on its agent's worker, whatever the `until` | returned through local and peer delivery; the stop's, by its host |
| `drain_mismatch` | a new drain Stop no longer matches the source's live process, block, active record version, moving address or exact running order | returned by the source before stopping any work |
| `not_leader` | a placement request reaches a node that is not leader for its term or is unavailable; a place/stop host is shutting down, rejects the command's authority/term, or has lost authority for accepted work; an in-place restart sender differs from the host's known leader (restart carries no term); a `peer_voter_record` recipient is shutting down, is not a master, has a failed or conflicting voter file, or does not find the sender's live pair in the record | today |
| `handler_failed` | the handler threw, or the worker received an agent signal without its required wrapper | returned through local and peer delivery |
| `page_connection_closed` | closing a page connection removed the signal from its source wait before its handler could run | returned through local and peer delivery |
| `too_large` | the signal to an agent exceeds the allowed size | supported by the peer outcome frame |
| `freeze_conflict` | the requested entry conflicts with the current operation or phase | protected-mode enable |
| `freeze_mismatch` | the release condition fails to identify the currently owned freeze | protected-mode disable |
| `freeze_unavailable` | the receiving leader has no coordinator or runtime state for the request | protected-mode requests |
| `freeze_canceled_by_disable` | a release superseded an enable awaiting readiness | protected-mode enable |
| `freeze_canceled_by_verify` | verification superseded an enable awaiting readiness | protected-mode enable |
| `freeze_canceled_by_refreeze` | a refreeze superseded an enable awaiting readiness | protected-mode enable |
| `freeze_initiator_moved` | the initiating agent moved away from the requester before readiness | protected-mode enable |
| `freeze_request_replaced` | a later enable took over the unpositioned reply slot | protected-mode enable |

The placement, restart and voter record cases in `not_leader` do not change the
closed refusal set for a confirmed `peer_signal`.

- When a handler throws, the outcome is `refused` with `handler_failed`, and
  what the handler wrote before the exception stays written.
- When a worker receives an agent signal without the required wrapper, it
  logs the format error and reports `refused` with `handler_failed` before
  any handler runs.

A project's own reason to say no is not on this list and does not belong
there: the recipient answers with a signal of its own. A leaf that introduces a
reason of the framework adds its row here in the same commit.

## What An Agent's Code Sees

`AbstractAgent::sendToAgent()` and `AbstractPage::sendToAgent()` return an
integer allocated from one counter in the sending worker process by its
`SignalRouter`. This worker-local `sendId` identifies the send; it is not a
delivery outcome. Master sends and browser sends do not return this number.

- Agent signals are confirmed by default. A payload that implements
  `UnconfirmedSignalData` declares unconfirmed delivery; use it only when the
  next signal replaces any lost one.
- A confirmed send returns one of `done`, `refused`, `expired`,
  `not_delivered` or `unknown`. A `refused` outcome has a reason; only `busy`
  carries `until`.
- The master assigns a separate `deliveryId` when it tracks a confirmed
  delivery. The worker-local `sendId` and master-local `deliveryId` serve
  different correlations; neither is carried on the peer wire.
- The sending agent receives its outcome on its worker in the agent execution
  context. The framework removes a listener's pending send number before
  calling `onSentSignalDone()`, so the hook can send again safely.
- An agent receives successful outcomes only when it implements
  `SentSignalDoneListener`. The framework sets its first tracked send number at
  registration; success does not accumulate for an ordinary agent without the
  listener. Failed confirmed outcomes call the protected
  `onSentSignalFailed()` hook, whose default implementation logs a warning.
- A signal to a browser, whether addressed to a user or group, gives the agent
  no outcome.
- An unconfirmed send still has a worker-local `sendId`, but the master keeps
  only its per-address queue position before the first IPC byte. That position
  is not a `deliveryId`: it preserves ordering with confirmed sends until the
  first byte, then is released. Thus C1 → U2 → C3 stays in address order until
  U2's first byte; if its IPC is lost before that byte, U2 is not replayed and
  C3 follows C1 on the replacement. Known master-side drops of unconfirmed
  signals are logged at `DEBUG`.
- Every demo runs on `confirmed` signals. No demo type is a stream whose next
  message replaces a lost one, so none is declared `unconfirmed`. The periodic
  framework types that run in every demo — the node log-index report, the
  progress of a node's analytics journal and the two viewer leases
  (`NodeLogIndexSignalData`, `AnalyticsJournalProgressSignalData`,
  `DaemonPictureWatchSignalData`, `LogsIndexWatchSignalData`) — are
  `unconfirmed`.

An unconfirmed peer agent signal uses `unguaranteed` delivery while retaining
the `Control` lane, `afterWrites` mark and `Agent` order group. Upload portions
keep their separate `Reliable` / `Data` declaration. Confirmed browser frames
can wait in the peer session; unconfirmed browser frames use only the active
connection. Browser frames return no delivery outcome to the sending agent.

An ordinary browser action receives a correlated `action_error` for an empty
route or as soon as delivery to its only possible executor is proved to have
ended before handoff. The socket's node decides that permission from the
original route before attempting delivery. A partial failure on a route with
multiple destinations leaves the request awaiting its usual result.

When a WebSocket `ACTION` is sent while an ordinary `page_subscribe` or
`page_update_subscription` is still in flight for that page, the first
`peer_signal` may carry the optional `actionPageDeliveryId` naming that exact
attempt's `deliveryId`. The server writes this nonempty value; a null value omits
the key, and older frames without it remain valid. It applies only to WebSocket
actions and cannot accompany `pageAdmissionId`, an upload reservation, or a
placement-recovery relay. It is correlation only: it neither grants a refusal
right nor proves a return, and it is not guessed from an accept key, action name,
or agent address. It is separate from the existing `pageSubscriptionDeliveryId`
check. This additive field does not change delivery class, lane, order, or
`afterWrites`, and needs no peer-protocol version change. Only the outer
`peer_signal` envelope gains the key; `SignalDTO`, `WebSocketActionSignalDTO`,
`peer_client_signal`, browser `ACTION`, and page subscribe/update frames keep
their existing shapes.

`peer_signal` carries that permission in the optional boolean
`actionRefusalAllowed`, written only when true. A receiving node also needs
the original browser's confirmed peer session to return a proven refusal.
The return rides the existing addressed browser channel (`WS_USER` in
`peer_client_signal`) for the original connection and request. Without the
permission, the browser keeps its usual wait.

The old owner can stop a page action proved to follow the returned `POLICY`
attempt in its FIFO before the action's first admission. The socket node
can also stop an action tied to that attempt. A modern FIFO return proves
the cause with the original `pageAdmissionId` and the existing
`pageRecoveryDeliveryId` for the pending attempt. The one-admission form
used by older peers and by an ordinary worker stop still authenticates the
addressed browser recovery. It can share the opening's control with a
placement return from another session until the browser writer takes the
first byte or retains the frame in TLS. The exact FIFO proof can first arrive
after that boundary and still stop fresh actions of the same opening while
its admission is live, including when a published POLICY start already
settled the UPDATE. The writer finishes its one browser control.
An admitted local residual relay can support the same unwritten control while
its registration and socket identity remain current. The socket checks that
browser authority independently of the proof used to refuse a correlated action.
A restart on the same node keeps the action's ordinary route. The socket node
can establish a placement return itself while the exact attempt is still in
flight and a replacement worker on another node has confirmed its newer order.
The socket node can then return the page before admitting the action. A proven
return for an older update can still stop actions already bound to that update.
An ordinary stop alone leaves new actions on their ordinary route.
A route candidate or a placement observed after the attempt already
ended provides no proof. With the existing refusal
permission and proven pre-admission non-delivery, each action may receive
at most one `action_error` for its original `requestId`. The shape is
`action_error {data:{action,reason,requestId},outcome:"fail",requestId}`.
The literal `reason` value is `This action is not available right now; try again later`.
Missing correlation or permission leaves the browser's usual wait while
execution is stopped. A possible handoff with an unknown outcome keeps the ordinary wait; agent actions,
other tabs, and new page openings keep their existing paths. Actions are never
retried. Writer replacement preserves the order and authority of the same
logical session. If that session ends before the refusal is first offered, the
return obligation ends with it. Once the authenticated refusal reaches the original
socket queue, it survives cancellation of an incomplete subscription packet
and the queue releases it once. Upload initialization and cancellation keep
their separate delivery handling.

Closing a worker IPC settles the actions still waiting for its RT turn. The
link keeps a place in the shared address capacity up to the byte writer, and
keeps the original reply only when the route permits it. The link retires its
position before scheduling the refusal.
When a receiving node relays a held action to a new placement, the outgoing
peer session carries the original permission. If the session ends before the
numbered position's first offer to a writer, it can prove non-delivery. The
receiving session releases the action once its terminal RT prefix reaches the frame's `after`
position. Graceful shutdown allows a proven refusal to drain within its usual
deadline, through cleanup and until the return is first offered to the
original session's available writer. Losing the return path during shutdown
releases that obligation.

After possible handoff, a lost session or missing result leaves the browser's
ordinary wait in place. The tab reports a timeout after 30 seconds if the result
never arrives, and the SDK keeps the request ID for a late reply.

## The Master-Worker Channel

Both channels share delivery classes, outcomes and a refusal vocabulary.
The master-worker connection lasts for the worker's life. Each replacement
opens a fresh connection.

**Order.** `WorkerClient::sendInTurn()` writes a frame in its turn behind the RT
writes streamed to the worker before it, and holds a later frame that names the
same agent behind it. That stays as it is: the mark `after` is not brought to
this channel.

**Protected-mode requests.** Enable and disable carry a positive, connection-local
`requestId`, an absolute `deadlineAtMs`, and the operation payload. The ordinary
budget is 30 seconds, bounded by any earlier caller deadline. A hold at the
recipient keeps the original response and deadline. If the deadline passes
before the first effect, the recipient returns `expired`. An admitted
request settles at readiness or completion even if the caller's own wait has
ended. A release held by the backup agent while it awaits restored logins
carries its original deadline through the hold.

`protected_mode_request_outcome` names the original `agentId` and `requestId`.
The worker retains the originating instance before sending and consumes the
wait before its callback. A newly placed instance with the same agent ID
inherits no callback. A definite result read before EOF, including a successful
disable, takes precedence over loss classification. A pending enable success
still needs local RT application and a live path for the photograph. Loss
before that step settles it as `unknown`. Without an answer, the first IPC byte
distinguishes `unknown` from `not_delivered`.

A successful outcome joins the master's signal queue behind its RT publications,
then waits for its turn in the originating link's RT stream. At that turn the
master admits ready only while its authority and the installed freeze still
support it. A revoked ready becomes `unknown` under the same request number.
The worker checks the locally applied phase, owner, and generation before
handing the outcome to the initiator. It photographs a matching attempt before
calling the initiator. The legacy full-freeze call binds its repeat to the
generation it observed with `expectedFreezeId` before queuing the signal.
Both hops carry that condition. When the repeat succeeds, the worker checks
that generation again and queues its first photograph if still missing
before calling the hook. A typed enable requires its own attempt to become
ready.

The protected-mode singleton carries its freshness through the existing
`rt_staleness` freeze and thaw notices and the marks on initial and repair
snapshots. A clustered master freezes the mark when it loses authority and
thaws it once the decision of the current authority is installed locally,
including confirmation of unchanged values. A local RT write alone does
not restore that authority. Thaws follow the relevant RT work in the stream,
and a revocation cancels a thaw still queued for the earlier confirmation.
A worker's own held row remains stale until its repair snapshot applies.

**Lifecycle orders.** The master assigns a positive `startSequence` when it
dispatches `agent_start` to the selected worker. A request still waiting or
refused before dispatch consumes no number. The count spans this master's
worker links. Different links can deliver in a different order. A new master
starts its own count.

A managed start also carries its `placementId`. The leader named there issued
the order and can be on another node. Either field can be absent on input.
The worker keeps the frame through source waits and gives its metadata to
[a new PlacementAware instance](worker-lifecycle.md#agent-management-in-worker).

Only the unindexed `hilos_analytics_visits` start can carry `masterStart`
and `visitRestore`. The former is the host's 16-digit lowercase hex launch
label, registered by its peer server or drawn once by its standalone master.
The latter names a 32-digit lowercase hex `freezeAttemptId` and a `freezeId`
that is null on a standalone start. The master also sends this pair after
loading a [saved visit check](protected-mode.md#the-freeze-survives-a-restart-and-a-leader-change).
It identifies the import attempt even if closing the window has since
changed the barrier generation. Both keys are optional. A start without
a launch label cannot request [visit admission](analytics.md#visit-writer-handover).

A repeat start reports `agent_started` once the instance has completed
startup, including its RT registration. A repeat that
arrives during startup awaits the original start's report. A refused first
start reports `agent_start_failed`. If startup fails after claims and
placement binding, the worker exits through ordinary cleanup and the master
settles the wait on link loss. An exception in `onStart()` itself is logged
and startup continues (HIL-1040). A repeat start report settles the wait
only on the connection that hosts the started instance.

An ordinary stop for an absent agent answers `agent_stopped` in RT stream
order. A stop still owing an RT cleanup sends its existing report when that
debt is settled. Later start reports for the same agent stay behind a stop
report waiting for its RT turn. A requested stop carries an IPC-local `stopId`,
echoed by its report. If a failed start settles the order, the master keeps
only the expectation of the old report on that IPC, until it arrives or the
link closes. That report and any repeat leave the replacement's roster and
waits intact. A spontaneous stop has no `stopId`.
The order to discard retained restart mirrors has no stop report.

**Database reread.** Backup adds `rehydrateId` to its local signal and
the worker's `db_rehydrate` announcement with `round=0`. It encodes 16
random bytes as 32 lowercase hex digits. The master keeps it with the
round's return address and echoes it in `db_rehydrate_complete` on success,
failure, expiry or supersession. An unmarked exchange omits the key in
both directions. The workers receive the positive round number without
this id. Worker acknowledgements and both peer frames also omit it.

**Visit admission.** After `agent_started`, `worker_visit_claim` names the
dispatch by `agentId`, `masterStart`, `startSequence` and, in a cluster,
`placementId`. It carries a fresh `claimId`, `requireNewPlace`, a positive
IPC `requestId` and an absolute UTC `deadlineAtMs` five seconds out. The
master checks the linked, started execution and the freeze gate. Standalone
requires cluster mode off and no order.

In a cluster the host checks its confirmed local worker order. A remote
leader receives `peer_visit_claim` with the same dispatch, claim and
placement requirement, the current `authorityTerm`, a peer request number
and a deadline capped by the IPC deadline. The session identifies the host
and its launch. The worker keeps the [observed head and any Backup reply](analytics.md#visit-writer-handover)
locally. Both claim frames carry the resulting `requireNewPlace` flag.
The leader checks quorum, term and the confirmed worker
order on that host. A local leader makes the same decision directly.
A fresh Place requires evidence of issuance and acceptance for this launch
and order. Adoption and a repeat dispatch cannot supply it. Missing evidence
can trigger another placement. The leader rechecks the grant at numbering
and the host rechecks the session, authority and order when accepting `done`
and before writing it to the worker. A peer success carries no typed reply.

`visit_claim_outcome` echoes `agentId`, `requestId` and `claimId` with one
of the five delivery outcomes. Only a timely `done` can start installation.
Its first IPC byte starts a separate five-second settlement wait.
`worker_visit_settled` names `agentId`, `claimId` and `installed`. The first
matching report settles that wait. Installation counts as successful only
when the report carries `installed=true` and arrives before the deadline.
Expiry counts as failure even if a success arrives before the timer runs.

If placement confirmation lapses, the host keeps that result on the original
IPC for the same instance, `masterStart`, `startSequence`, `placementId`,
`claimId` and freeze epoch. A placement change wakes the link to recheck
the order. A successor can confirm the original order. Success then settles
the restore check and failure calls for one ordinary restart with a new
dispatch. A stop, replacement, new freeze or IPC loss retires the result.
A disconnected worker goes through ordinary POLICY recovery.

**The pulse and the allowance.** After 10 seconds without a frame the master
asks the worker for a pong. It keeps one question outstanding. Any complete
incoming frame proves life on its first read, including a frame held for RT.

- The channel has a pulse both ways, and a worker silent for 60 seconds is sent
  SIGTERM, then SIGKILL 5 seconds later if it is still running, and is replaced.
  A master that observes its timer more than 5 seconds late restarts the silence
  count. Once it has sent SIGTERM the escalation deadline stands. Outside a node
  stop, a worker that outlives its closed link gets the same SIGTERM, and
  SIGKILL 5 seconds later if it is still running.
- An agent that is about to be silent longer declares the long operation and
  the moment it ends; inside that time its silence is not counted, and after
  the declared moment the same 60 seconds run.
- The declaration is explicit, in one place in the code, and open to a
  monopolistic agent and an ordinary one alike; nothing extends it, because any
  fresh frame from the worker clears the declaration. Until that frame or the
  close, the master offers the worker no new agent. When a connected worker loop
  iteration finishes without exiting while a `longOperation()` declaration is
  still open, with no outgoing bytes written or buffered since the declaration
  (`WorkerDaemonClient::queuedWriteOffset()` unchanged) and no pending writes or
  deferred write turns (`WorkerDaemonClient::hasPendingWrite()` false),
  `WorkerManager` emits and writes `worker_pong` itself so an idle worker does
  not stay `busy` on the master; the rules for calling `longOperation()` and for
  how the master clears `busy` do not change.

The numbers are the ones the container watchdog already holds the master to:
`MasterHeartbeat::STALE_SECONDS` and `MasterHeartbeat::STOP_GRACE_SECONDS`.

At first receipt of a declaration on a registered worker connection, the
master calculates T from its receipt time plus the declared duration and
captures the set of confirmed peer-origin signals still awaiting a report
whose first byte has already been accepted on that IPC. The declaration
covers every address on the connection, including agents sharing it with
the declaring agent. The master offers `peer_request_working` with that T
in bounded portions. Each visit rechecks ownership of the exact connection
and whether the delivery still owes a terminal outcome. A report removes
its delivery from the set, and loss of that IPC cancels its notice work.
The master logs a failure raised by an individual notice offer and preserves
the terminal reply. It continues serving that IPC and its remaining notices
as usual.

**A busy worker.**

A long operation holds the entire worker connection, including delivery to
agents that share it with the declaring agent. Before the first byte of a
confirmed agent signal, the master compares the current declaration's
`until` with the original signal deadline. At or after that deadline, the
declared `until` is returned with `refused/busy` in UTC epoch milliseconds.
An earlier `until` leaves the signal unwritten in its address FIFO, with
its original position, capacity slot and deadline.

The wait ends when a fresh frame clears the declaration. A fresh declaration
wakes the same waiting heads to check again. Passing the declared time alone
leaves the wait in place. The master rechecks before writing, including
after an RT wait or a socket write that accepted zero bytes. Loss of the
worker lets the unwritten signal follow the replacement through the same
FIFO. If the original deadline passes while the signal is unwritten, it
ends as `not_delivered`.

A stop of an agent does not wait on the master: the worker reads it after the
operation. The host checks only a planned one, once, before accepting it. A
repeat of a stop it has accepted joins that stop even if the worker has
declared an operation since.

**A dead worker.**

The master assigns a delivery ID and a 30-second UTC deadline when a local
`AGENT_SIGNAL` reaches a registered worker for an agent that has reported its
start. Both travel on the envelope, including when the signal arrived from a
peer. The worker checks the deadline after its RT and source waits, immediately
before invoking the handler. Closing a page connection also settles each
confirmed signal removed from its source wait. At or past the deadline the
worker reports `expired` in either case.

| Worker observation | Outcome | Reason |
|---|---|---|
| Deadline reached before handling | `expired` | — |
| Agent or page handler returned | `done` | — |
| Handler threw, including a page validation error answered by the page | `refused` | `handler_failed` |
| Agent signal arrived without its required wrapper | `refused` | `handler_failed` |
| The worker no longer hosts the agent | `refused` | `agent_stopped` |
| Page connection closed during the source wait, within the deadline | `refused` | `page_connection_closed` |

The worker queues its report behind its preceding RT writes. The master
consumes a complete report once on the same connection, including the last
frame before EOF. The master retains the sender's agent ID for a locally
originated agent signal as delivery metadata outside the worker frame. Once
the transport accepts the first byte, loss of that connection without a
report ends the delivery as `unknown`. An outstanding handler can finish
after its deadline and report its actual outcome.

With zero bytes accepted, including a frame still behind RT, the master
retains the original envelope, address, ID and deadline. It hands recoverable
signals to the replacement in admission order for that address, ahead of any
new signal admitted during the loss walk. Recovery waits for the old worker's
RT writes and the replacement's reported start. If a started replacement is
departing, the next start waits for its loss and its preceding RT writes too.
The original deadline and recovery permission apply through the first byte on
the replacement, including an RT wait or a socket write that accepted zero bytes.
An unwritten direct admission also expires at its original deadline, even when
its RT turn or another socket write is still pending.
For a cluster POLICY address, a new signal and the recovering FIFO wait for
the old IPC, the local RT barrier and placement's peer stop acknowledgements.
The original delivery deadline continues to run throughout that wait. Once
the stop facts have left the node, demand goes to the placement authority.
A hosted order waits for its worker report. The master checks the exact IPC,
started roster and current worker-confirmed order at admission, at the RT
turn and before the first byte. The worker's confirmation can precede the
published placement view. After a local assignment, a remote move takes effect
when the remote worker confirms a strictly later order. A positive placement
reply supplies the host while the FIFO waits for its worker. Adoption of the
same local order by a new leader wakes the FIFO with its original deadlines.

A direct send to a started worker takes its place behind the holds that were
live at the call. Logical cancellation releases that place before physical
cleanup. Dispatch resolves a mixed prefix in portions. If every predecessor
was already canceled, the send keeps its original IPC position and deadline
across a worker loss during that walk. A predecessor canceled after the call
still counts for the original startup hold.

The recovery FIFO supplies its last local order when it asks for placement.
The open request survives expiry of the last IPC head and waits for its outcome
or the end of its peer session.
An exact `Unplaced` reply can settle unwritten admissions and the agent
signals held at that point while the view still names a strictly older
confirmed remote worker. Placement checks the request, its leader and term,
and the addressed order at receipt and at each guarded refusal. Republishing
the older worker or changing another agent preserves the request. A later
request preserves an accepted refusal for its original admissions. A current
local order, a superseding assignment or a change of authority retires that
decision. If an ordinary request was already open, the FIFO revisits its head
after the answer and can ask with its own local order.

A master checks accepted refusals in order, one receipt per dispatch step.
Before a placement retry or a refusal takes effect, the original hold must
still be live. If the authority, effective host (including a start hint),
worker order, local placement or applicable receipts change between steps,
the master checks that hold again. A later hold above the accepted cutoff
can make its own request.

A current request that closes without a verdict starts a five-second pause.
A later placement fact lifts it even for a FIFO with no startup holds. A change
of authority wakes those FIFOs in dispatch portions.

The first accepted byte releases the address and cues guarded dispatch. Dispatch
packs the next head and advances loss walks in bounded portions. A head timer
or placement notification cues the same work. A routed signal to a healthy
address can reach its worker while other channels still have outcomes to report.
EOF, RT release, placement and worker lifecycle callbacks on the live master
queue their signal work for the same guarded portion. A temporary gap in
worker confirmation withdraws the unwritten slot. Its FIFO head keeps its
identity and deadline until placement can admit it again or a terminal fact
ends recovery. Each RT and write callback belongs to one physical attempt.
A packing failure before IPC admission ends the assigned delivery once as
`not_delivered`.

Expiry, a failed or lost start, and withdrawal of local recovery permission
each end the unwritten delivery as `not_delivered`. During graceful shutdown
the master finishes outstanding local outcomes in dispatch portions up to the
shutdown deadline. Browser release still follows the final browser dispatch prefix.

A stop or final-browser prefix captures the accepted physical tail of each
FIFO once. A drained intake releases its reader claim. Its live children,
held destinations, executing releases and accepted refusal effects remain
discoverable until their own terminal transitions. Discovery visits these
members in bounded dispatch steps alongside ready input. A refusal effect
inherits a hold once it accepts responsibility for answering it. A hold
kept for placement recovery continues under its existing owner. A failing
release or refusal frees its owned slot and reports the first failure.

An agent-command socket is identified by its master-issued attempt through
dispatch, worker IPC, explicit agent delegation and peer return. A parked
HTTP socket is identified by its server-issued request id. Either reply can
arrive after a different master reader takes the FIFO.

- The master answers a local refusal with its reason. A missing route or
  placement, a failed or lost start, and a worker refusal reach a local
  sending agent's log. The freeze returns `start_refused` to an agent
  sender and answers a correlated command. It keeps page subscriptions
  and HTTP requests quiet at that gate.
- The master holds up to `AGENT_SIGNAL_HOLD_MAX_PER_AGENT` (default 1,000) frames per agent address across placement and
  start waits, the recovery FIFO, and confirmed IPC admissions before their
  first byte. A frame keeps its place through transfers and shared indexes.
  The first worker byte or terminal settlement frees its place. A new frame
  that finds the address full ends with `hold_full` and raises no placement ask.
  A connection close held for protected-mode resume (HIL-1208) uses the
  ordinary release and delivery order without occupying a place, from its
  original hold through the first worker byte.

A start wait ends when the agent reports its start or the start fails (HIL-1040).
The death of the worker running the start counts as a failure. The master
answers the original frames as a host that went down, since retrying a start
that killed one worker could kill the next (HIL-1040).

## RT Snapshot Confirmation

The master registers each snapshot attempt against the exact peer session
and collection before admitting the interest frame or addressed repair.
Its 30 monotonic seconds include time spent without a writer. One event-loop
timer advances due attempts in portions, and answer handling checks the same
deadline when the answer reaches the source FIFO.

Expiry closes the attempt once. While the live session still owes confirmation,
the copy stays incomplete. Its rows and still-current worker requests stay
in place. The master withholds new worker snapshots, excludes the collection
from holder queries and passes over offers for it. The consumer's five-second
wait is independent. The master sends no separate IPC result on expiry.

An exact late success can clear the missing confirmation after preceding
snapshots are processed. Readiness follows when all remaining obligations
are resolved. The original attempt keeps its timed-out outcome. An expired
repair leaves its slot open for the next regular repair event. Its `repairId`
can still resolve the copy until the slot takes a new repair. An older id
cannot settle the new attempt. The exact session records its end on the same
monotonic clock before departure observers run. A deadline reached before or
at that moment records expiry. An earlier end records session end even when
the timer runs before the cleanup reaches the attempt.

The master freezes the ended generation's replicas before settling its copy
obligations and recovering its pending pages. Receipt loss starts the freeze.
The master captures the original worker slots. An outgoing admission or
credit captures the worker link's finite loss tail, stream revision and
queued thaw positions before taking further work. The link's ordinary RT
share visits the captured losses and checks the current encoder's guards.
Preparation visits original slots and cuts in portions. Identical bounded
notices share their encoding across links. The master adds the effective marks to the unstarted
cuts before attempting each notice. Those cuts keep their rows, announcements
and positions.
An independent incoming write and the outgoing FIFO can advance through a
failed notice. A cut already started on the wire waits for its owed notice
before sending more parts. A worker preserves notices that crossed the cut
after its first part when publishing the snapshot.

A confirming write crosses the worker stream before its thaw. A new loss
mark follows that thaw for the affected rows. Published handover rows reserve
their thaw before handing the confirming writes to the worker streams. The
thaw admission reserves each original link's loss turn after the confirming
write and thaw. The source FIFO places one loss visit per step. A later write
can take its position while that turn is being prepared. A cut before the
thaw keeps the marks for its own episode. At publication, the
earliest mark in that episode wins. A delayed notice after a newer episode
has already superseded it omits those rows.

When a master streams a connection snapshot as changes, the final sweep
carries the previous row in its delete. The publisher and the original workers
retire the pending admissions through that row's generation. The empty delete
of a replacement keeps the admission waiting for the replacement and its
readiness. In a direct worker snapshot, absence only retires a previously
witnessed connection generation within the guarded scope on the original IPC.
A row still on its way leaves the attempt waiting for the first create.

The departure completes only when its original worker visits have finished
on their transports or those transports have left service. If the immediate
retry fails, a timer cues the
remaining visits in portions. A native arm refusal cues one finite fallback
pass on that same source FIFO. If the timer still cannot arm, a later wake
from an affected RT stream or the departure of its exact worker transport can
cue another pass. The affected copies stay unavailable for a first
remote-backed snapshot even when they were already confirmed. Completion
settles only the departed generation's obligations and initial addressing on
the source FIFO. A first-copy request checks its collection against a finite
loss tail on that FIFO. A matching loss keeps it waiting until that exact debt
closes. The freeze uses the ended session's node id even when the membership
registry is unavailable.

Loss-driven page effects wait for the freeze on the original selected address.
Membership recovery, node binding changes, leader recovery, placement replay,
and the refusal of an unwritten peer position check that address before acting.
An attempt held by two departures stays with its original ledger until both
freezes finish. A fresh address selection after a boundary can proceed. A
replacement request, ordinary reply, or independent deadline can still retire
its original attempt. The physical socket or peer admission rechecks that
address after lookup. A live registration can still be owed one whole
recovery after its original attempts finish. Its original source watermark
bounds which attempts the effect can settle. A compatible update supplies
current registered parameters at each enqueue attempt. A local rebind carries
its original connection identity through any enqueue retry and freeze wait.
A tracked refusal's error and completion keep the same logical socket-master
session across a writer change or a gap in its location. Ending the session
retires either phase still owed. Completion uses the ordinary peer frame.

A partial RT publication that carries forward a fresh identity row leaves
its return admission in force. Admission reads check the installed identity.
Preparation observes the still-live identity before a later publication can
restore a value. A withdrawal of confirmation ends the original admission
even if a later thaw restores the row. Current RT lookups visit live insertions
while staged reads retain removed positions. Each saved loss interval releases
its checkpoint in portions when no active loss can read it. The shared backing
also retires individual value intervals and removed positions when their last
cut leaves.

An enqueue refusal is visible to the session's waits as soon as the local
result is known. Disposing of the affected waits stays portioned. A wait whose
deadline preceded that result records expiry. A fresh physical attempt to send
a previously refused initial picture starts a new wait even at the same topic
version. Replay of a position the session already took keeps its original wait.
The collection visit registers the same deadline under a full local claim.
The local copy is available throughout the claim, and release exposes the
original outstanding wait to readiness checks, including an expired first
picture after repeated claims and releases.

The first addressed holder query follows the new session's interest picture.
The first-confirmation broadcast shares the addressed question's admission
record and may ask even when the local copy has rows. An ordinary broadcast
from a change of interest needs a locally empty collection. Each broadcast
keeps its original cohort. A blocked slot retains the original reason. One
ready pass takes it and rechecks the reading, rows, ownership, and exact
session before sending. A new barrier returns the same cue to the slot.
Admission wakes the portioned source FIFO. Withdrawing interest or ending the
exact session retires its postponed cues.

A full local claim makes the copy available to waiting readers. When that claim
ends during a publication that added the collection, the original cohort still
owes that version, including recipients whose answer carries an empty area.
Already visited recipients keep the same wait and deadline. Independent repairs
use the current claims picture and register their waits before the first send.
The release keeps its first-copy barrier until the send cursor finishes under
the accepted ownership. A superseded continuation withdraws its unsent repairs
by their exact coordinate.
A repair postponed until the recipient has admitted the collection rechecks its
original claim against the exact session's current picture. Repairs from a row
hold or an import cancellation also check that the current reading still
requires a remote area.

A first-copy worker request belongs to its local reading and worker
subscription. Retiring a reader picture leaves requests for the next picture
in place. A staged snapshot selects rows under one uninterrupted local claim
basis for its collection. If that basis moves, the importer uses its normal
cancellation and repair path.

A known version gap ends postponed queries and repairs on that generation.
Any missing confirmation still holds the copy. A new session starts with its
own picture and obligations.

An incoming query uses the exact session's reader interest at the query's
position in the source FIFO. Its remaining origin groups can still be queued
through leave and writer replacement while that session lives. Independent
offers use the live reader filter. An offer is applied after preceding RT
stream work and is still subject to the receiver's current copy and claims.

## A Node And Its Leader

A master does not block —
[heavy work in the master](../antipatterns/heavy-work-in-master.md) is that
rule — and no allowance for silence exists for it: its pulse is strict. What
follows is what a leader may conclude about a node.

A node goes offline when its session ends or its own live membership
`leaving` change is applied. A membership snapshot may describe an earlier
departure without triggering it again. A missing or stale placement copy
leaves uncertainty about its addresses while the session lives. Both placement
topics subscribe on session activation and retire the subscription and its
copy at logical session end.

### Hosted Agents

Each node's master publishes its own `hosted_agents` facts even when nobody
is subscribed or no leader is known. Every node with an exact live session
can read that master's copy. The topic uses `state` delivery in `control`,
with `afterWrites` and the `agent` order group.

- The snapshot is `{agents, failures, recoverySnapshot}`. Each hosted entry
  carries `agentType` and nullable `agentIndex`. A managed entry can also
  carry `placementId`, `state` (`placing` or `started`), and
  `workerStarted: true` when the worker confirmed its start. An empty
  `agents` list is a fact about this node. `failures` is required and is empty
  when there are no open errors.
- Each change carries one of `upsert`, `remove`, `failed`, `clearFailure`
  or `recoverySnapshot`. `upsert` carries the current entry, including
  later worker confirmation. `remove` compares `agentType`, `agentIndex`
  and `placementId` to the current entry, with nullable index and placement
  ID where the entry allows them. An ordinary self-stop uses `remove`.
- A failure carries `agentType`, nullable `agentIndex`, the required
  `placementId` (`{leaderNodeId, term, sequence}`), the worker's original
  `reason`, the recognized `authorityTerm` at failure, and `workerStarted`
  for that instance. `authorityTerm` can differ from the term that issued
  the placement ID. In one version, `failed` records the failure separately
  and removes only the matching instance from `agents`. A newer instance
  can coexist with the older failure. `clearFailure` takes the exact key
  `{agentType, agentIndex, placementId}`.
- A full picture replaces entries and failures together. Both full pictures
  and deltas follow the relevant RT writes. The removal of a stopped instance
  also waits for every live node session to answer those writes, and an instance
  lost together with its worker, its start confirmed or not, is removed the same
  way; the facts of a start reported failed or given up before it ran wait for
  the local writes alone. A full picture waits until no such local fact is
  still held. On send, its `agent` order
  keys cover the snapshot's entries and failures, the entries and failures
  in the picture already numbered for that recipient, and the address
  changes covered by this publication. At admission, the receiver combines
  the snapshot's own addresses, the last applied copy's entries and failures,
  and the addresses named by `hosted_agents` publications already admitted
  and still held in that exact session. The snapshot waits for its own `after`
  mark and its turn in those groups. A later signal, order, or nested
  placement verdict sharing an `agent` key waits behind the removal or the
  snapshot that covers it. Independent addresses can progress.
- The master holds failures across session changes and without subscribers.
  It clears each failure once a fresh authoritative `placement_view` (the
  published original on the leader) records `Failed` for the same host,
  placement ID and reason, or records a newer `Started` placement with
  worker confirmation that rules out rollback. A pending replacement,
  absence, receipt, timer or superseded leader leaves the failure open.
  The master publishes one `clearFailure` per confirmed removal. Clearing
  the publication leaves the recorded diagnosis and retry intact.

The same hosted entry in a snapshot and an upsert carries the same optional
`pageMirrorGeneration`. A publisher that supports it supplies this opaque
128-bit value as 32 lowercase hex characters for a confirmed `POLICY` start,
after the worker's writes. The field requires `placementId`, `state: "started"`
and `workerStarted: true`. The reader rejects an invalid value or combination,
including an explicit null. Legacy entries omit the key. A replacement
execution gets a new value and `KEEP` on the original IPC preserves it.
If the write barrier opens during temporary self-fence, the follower holds
the exact ready entry for the return of its placing authority. The snapshot
and delta advance together after it verifies that the launch still owns the
local slot.

The socket master reconciles that fact with its placement registry or accepted
`placement_view` before using it. Page registrations and windows live with their socket, browser and serving
worker. A legacy publisher still proves replacement by a confirmed host change
or a strictly later confirmed order. An omitted key leaves the socket master's
last known comparison basis available.

The addressed `peer_client_signal` wrapper can also carry
`pageMirrorGeneration` for `hilos_delivery_complete` of a successful ordinary
POLICY FULL. The serving master takes the value from the launch whose IPC wrote
the request and returned both the successful response and its completion. The
return uses the original socket-master session. The receiving master checks the
peer session, sender and serving address against the still-pending FULL on the
target socket, including its page and delivery token. The key may be omitted.
An explicit null, an invalid value or a different signal shape fails parsing.
The browser and worker IPC keep their existing payloads.

On the leader, a snapshot applies its relevant failures before reconciling
absent addresses. Placement visits the accepted snapshot in bounded address
portions. An unread address stays uncertain until its proofs are applied.
The leader retains the last applied entry for an unchecked address across
snapshot replacement and repair on the same live session. It tests that
entry against the latest usable picture and the exact assignment. A change
that only clears a different assignment's failure leaves that absence
evidence intact.
Snapshot recipients waiting on local stops are released in bounded turns
after the barrier clears. The full frame keeps its RT mark and address order.
A `failed` delta and a failure in a snapshot use the same
host, authority term, exact placement ID and rollback checks. If a replacement expires, separately
proven worker startup of the former instance lets its retained failure
restore the original reason and normal Retry. Without that proof the
replacement's expiry keeps its existing outcome. A requester still waiting
for its own failed operation receives the original reason in its exact
outcome. Duplicate pictures leave completed requests, released capacity,
scheduled Retry and canceled or replaced assignments settled.

`recoverySnapshot` carries a confirmed historical registry
`{leaderNodeId, term, revision, records}` or `null` before one is known.
Before a new session's first snapshot and on authority changes, the master
captures its best saved confirmed basis before an incoming original can
displace it. A better basis changes the published version for every reader.
Ordinary revisions from the current leader travel on `placement_view`.
A donor's recovered registry supplies history rather than live hosting proof.

### Placement View

The current leader publishes the initial authoritative `placement_view`
and subsequent registry revisions. Every peer can receive them on its exact
session with the leader. A snapshot or change replaces the whole
`{view}`. The view is `null` until the publisher has an authoritative
picture. A non-null view has `{leaderNodeId, agents, placementSnapshot}`.
`agents` maps node IDs, including numeric names, to addressable entries.
`placementSnapshot` carries the complete registry history, including waiting
and terminal records. This topic uses `state` in `control` with neither
`afterWrites` nor an order group.
The leader combines view changes across the portions of the hosted snapshot
passes active when the view becomes due. Addressed work continues during
those passes. Replacement or withdrawal ends the old pass for this
publication, so a later picture or an outstanding repair cannot extend the
wait.

The reader requires the exact publishing session and both leader IDs to
name the recognized leader. It checks the nested snapshot's term against
consensus on a master or current membership claims on a slave. It rechecks
an early candidate when it learns the authority. Within one leader and term
the revision must advance for a changed view.
A new session can restore a matching confirmed view. An older revision, a
foreign term or a late `null` from the former leader cannot replace the
accepted view. A gap withdraws the live projection from that session while
retaining the last confirmed history. A confirmed empty registry is a
non-null view with empty records.

### Repair On A Live Session

Only these two topics use the numbered reliable `peer_topic_resync {topic}`
control frame, with neither `afterWrites` nor an order group. The request
and correcting snapshot belong to the exact live peer session. The request
has no application outcome. A missing initial snapshot or a version gap
makes the copy stale. The reader keeps the highest observed version and at
most one outstanding resync for that session and topic. A snapshot covering
that version restores the copy and ordered changes, including when a
sufficient snapshot was already queued. An older snapshot leaves repair
pending and an equal duplicate repeats no effects. Updates during repair
are covered by the snapshot version or follow it in order.

Admission can fail for the first snapshot, a delta, the request or the
correcting snapshot. The exact session
keeps one repair obligation per direction and topic. The publisher owes
a current snapshot if its publication could not take a position, even
when the lost delta was the last removal. The asking side retains an
unadmitted resync request. Capacity or writer progress wakes the obligation
without a retry loop, including capacity freed through the old connection.
Repeated refusals retain the obligation and limit warnings. Session
liveness is judged separately. A frame retained on overflow stays with
the session's queue, and a numbered frame uses normal replay across a
writer change. Logical session end discards its repair state. A new
session establishes its own version floor. Old callbacks cannot alter it.

### Addressed Placement And Stop

A planned move whose accepted order is proven failed — its `failed` status, its
lost worker, a fresh picture without it, or the answered stop of an order whose
handler failed — orders the agent back to its source once. So does a move left
without a node after the stop: nobody accepted it, or none fits. The gate waives only
the placement mode for that order, and the source does so only if the last stop
it accepted for the agent in this term was planned and ended the order in `restores`.

On election the leader starts with its local facts, fresh exact-session
hosted copies and the best confirmed registry already available. A late
better donor repairs unresolved history, including waiting, refused and
canceled work, while preserving newer orders and live facts. The leader
holds an address while a possible former host with a live session lacks a
fresh picture, or the address still awaits departure grace or a local stop.
A fresh empty copy excludes only its author. Free capacity and silence
supply no hosting evidence. A retained address may hold a place while its
host is uncertain. Only fresh hosting evidence establishes live worker
state. Work whose possible old hosts are ruled out can proceed immediately.
Before sending it the leader rechecks demand, authority and the exact
order. It publishes only a confirmed original.

Place and Stop are separate requests. An `unknown` outcome keeps the exact
order pending. A fresh causal picture can settle it, and session loss
follows the ordinary failover rules. The reader takes orders only from the
recognized leader in its `authorityTerm`. Membership on slaves and
authenticated consensus heartbeats on masters establish the current
authority.

Drain requests and replies use the Control lane and the Placement ordering
group. The request's after-write mark orders its handling behind preceding
writes. Proof of the drained worker's stop and final writes comes from the
Stop path below. The drain's remote Stop names the placement order and the
authority term and carries `drain: {start, revision, version}`. The start
is a nonempty string, and the revision and version are positive integers.
The leader uses the version returned when the source confirmed the moving
write. That field requires a planned mark and a placement ID. Planned moves
outside drain, failed destination cleanup and ordinary Stops omit it.
The source checks the condition against its own active record and exact live
worker before admitting a new Stop or answering that the work is absent.
A current refusal with no earlier uncertain admission releases the target
reservation. The same leader rereads the same process and block and confirms
the moving order again before choosing a destination and issuing a new Stop.
While a previous admission is uncertain the address and the source's queue
wait for evidence. Once an exact Stop completes, the ordinary
placement continuation uses the issuing authority and the address's
placement facts, even if the source has since opened. The leader checks the
destination worker's confirmation of its replacement order before asking
the source to record the move result. The next address waits for the
numbered reply confirming that write, including while the leader still
has a majority. If cleanup of a failed destination has an uncertain outcome,
the same holder's later removal can account for the exact failed order.

A winning heartbeat can arrive before that master's numbered non-leading
campaign announcement. A follower master keeps the authority established by
the heartbeat when this announcement has the same term and withdraws no
accepted leading claim. A withdrawal of the exact session's leading claim
still fences placement in Membership version order.

For Stop, the leader keeps an address-specific debt for the exact host,
`stopId` and `placementId`. On a fresh session it replays only the still
owned, unsettled debt as a `peer_stop_agent` request with a new request ID
and deadline and the same stop and placement IDs and drain condition, when
present. After the ordinary session, deadline and authority checks, a repeat
of an accepted exact Stop joins its wait or gets the completed result even
after a version change or opening. Reusing the identifier with different
conditions is refused before execution or acknowledgement.
For a drain Stop whose admission is still uncertain, replay binds to a
fresh session of the same source process. The leader checks the named
destination's confirmed mode, advertisement and reservations at numbering.
An unrelated membership change leaves that addressed evidence usable.
A change to the destination's facts feeds the guarded, portioned drain
check before replay can make a new Stop possible. An unavailable destination
leaves the original debt pending for a causal result or renewed fit. A
confirmed later mode revision on the same source precludes first admission
under the old block. In that case the replay can ask for the old result.
Once the refusal for an address has a numbered position, its dependent Stop
follows that frame and waits for its own terminal RT prefix. The host can reuse the existing
local stop. It returns `done(stopped)` and withdraws the hosted fact behind one
wait: the worker is gone, its RT writes are handed on and every live node
session answered them. The outcome and the hosted fact may arrive in either order. The first
applicable proof settles that exact debt once.

A removal delta proves an absence when it matches the previously seen
instance and leaves its address absent. A full picture can prove the absence
of an older order when the new session
captured its issuance boundary before new work and the host snapshot waited
for the older local stops and RT writes. An earlier picture, a picture
from an old session, or a later version due only to unrelated changes
cannot settle a newer order. Ambiguity keeps the debt pending. A late result
cannot clear a newer assignment or another session's debt.

Cleanup of a stray copy carries its own exact Stop. A new session's usable
hosted fact can repeat that command once while the copy still needs cleanup.
The request uses a new ID and deadline and keeps the original stop and
placement IDs. Only a position in the session spends that session's attempt.
When an unnumbered request is refused, a later usable fact for the same copy
can wake the debt. A writer replacement on the same session preserves an
assigned position. The exact stopped reply settles the cleanup without
changing the leader's assignment.

## Timer Ladder

The timers are read as one ladder: their order, not any single value, is the
guarantee that the old copy of an agent has stopped before a new one starts.

| Timer | Value | Where it is set | Status |
|---|---|---|---|
| link keepalive | 1 s | `CLUSTER_LINK_KEEPALIVE_INTERVAL_MS` | today |
| silence that closes a link | 5 s | `CLUSTER_LINK_TIMEOUT_MS` | today |
| end of a session: nothing heard on any link | 5 s | `CLUSTER_LINK_TIMEOUT_MS` | today |
| slave self-fence: end of the leader's session plus the grace | 11 s | `CLUSTER_SLAVE_WORK_GRACE_MS` | today |
| failover grace | 8 s | `CLUSTER_FAILOVER_GRACE_MS` | today |
| agents moved: end of the session plus the failover grace | 13 s | — | today |
| election timeout | 1.5–3 s | `CLUSTER_ELECTION_TIMEOUT_MIN_MS`, `CLUSTER_ELECTION_TIMEOUT_MAX_MS` | today |
| leader heartbeat | 0.5 s | `CLUSTER_HEARTBEAT_INTERVAL_MS` | today |
| default peer request deadline | 30 s | `PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS`, overridable by `requestDeadlineMs` | today |
| peer request sender's initial wait limit | `deadlineAtMs + 1000 × (STALE_SECONDS + STOP_GRACE_SECONDS) + CLUSTER_CLOCK_SKEW_THRESHOLD_MS + CLUSTER_LINK_TIMEOUT_MS` in UTC epoch ms | wire deadline, `MasterHeartbeat` constants in seconds and the sender's environment allowances in ms | today |
| peer request sender's declared-work limit | `max(current limit, T + 65_000 ms)` in UTC epoch ms | `peer_request_working.until` for T, plus `MasterHeartbeat::STALE_SECONDS` and `MasterHeartbeat::STOP_GRACE_SECONDS` converted to ms | today |
| master's RT interest or repair attempt, from registering the obligation | 30 s, monotonic | `PeerNodeSession::RT_SNAPSHOT_ANSWER_TIMEOUT_SECONDS` | today |
| confirmed master-to-worker signal deadline | 30 s | `WorkerServer::AGENT_DELIVERY_TIMEOUT_MS` | today |
| worker silence allowance, then SIGTERM to SIGKILL | 60 s, then 5 s | `MasterHeartbeat::STALE_SECONDS`, `MasterHeartbeat::STOP_GRACE_SECONDS` | today |

For rows configured through environment variables, `framework/backend/Environment/EnvCatalogStub.php`
sets the defaults and `framework/backend/Constants/EnvConstants.php` documents the variable names.

- The order the ladder keeps, counted from the last input between the two
  nodes: a session ends at 5 s, a slave fences itself at 11 s, the leader moves
  the node's agents at 13 s.

A timer added to the transport takes its row in this table, and a value that
changes is checked against its neighbors.

The shared agent hold capacity per address is set per node by
`AGENT_SIGNAL_HOLD_MAX_PER_AGENT` (default 1,000,
`AgentSignalHolds::MAX_HELD_PER_AGENT`). It includes recovery and confirmed
IPC admissions before their first byte. The capacity adds no waiting timer.

## What The Transport Does Not Promise

Do not build on any of the following; no leaf of the two epics builds it.

- **No exactly-once from end to end.** A recipient that died after it took a
  message leaves `unknown`, and a sender that sends again after `unknown` may
  run the work twice.
- **Nothing survives the sender's restart.** A session lives in the memory of
  a process. An obligation that must outlive a restart of its sender is stored
  in the database by its owner.
- **Order holds only inside one session and one lane.** Two frames in
  different lanes, or on the two sides of a session's end, arrive in no
  promised order.
- **A browser action carried out with its answer lost** still shows "timed
  out" in the tab.
- **The order of writes to one database row from two nodes** is outside both
  epics.
- **A worker limits each outgoing agent signal to `SocketConstants::MAX_AGENT_SIGNAL_BYTES` (4 MiB).** The limit covers the complete encoded IPC line, including its envelope and terminating LF; exactly 4 MiB is allowed. A larger line is logged as `too_large` and refused before it enters the RT queue or routing, regardless of where its recipient is placed. A signal sent directly by the master is outside this worker check. Other frame-size boundaries are separate; see [Gaps No Leaf Closes Yet](#gaps-no-leaf-closes-yet).

## Delivery Class Of Every Message

Two tables give every message type its class: one for the channel between
nodes, one for the channel between a master and its workers. A new type gets
its row in the same commit that adds it.

The table of the channel between nodes has a row per frame type, and
`peer_signal` has two — the ordinary signal and the portion of an upload. Its
columns:

- **Type** — the name on the wire, the type's `MESSAGE_TYPE`.
- **Class** — its delivery class.
- **Lane** — `control` or `data`.
- **`after`** — whether the frame carries the mark.
- **Order group** — `agent`, `placement`, `protected_mode` or none. Topic
  rows also show their local version order.
- **Built by** — the leaf that gives the type its class in the code.

How a row is read:

- A row whose **Built by** says *today* names a class the code already keeps
  for the type. A row with a marker states what the named leaf builds, and a
  row with two markers has two builders.
- `PeerDTO::delivery()` declares each type's default class, lane, after-write
  mark and order groups. Signal-only frames select their effective class in
  `frameDelivery()` from the signal declaration. The upload portion has its own
  declaration in `PeerSignalDTO::uploadPortionDelivery()`.
- The writer selects the declared lane when staging each frame.
- A frame carrying an order group can wait behind a held frame of its group
  even when it carries no mark of its own.
- `peer_signal`, `peer_client_signal` and `peer_client_fanout` select their
  class from the signal they carry through `frameDelivery()`.
- Group subscription requests and their addressed browser replies can carry
  server-created `SignalDTO.meta` on `peer_signal` and `peer_client_signal`.
  See [Group Operations On Worker IPC](#group-operations-on-worker-ipc) for
  the metadata carried across both transports.
- The handshake, the link-local resume confirmation and decision, and the
  keepalive stay below the session. The session numbers none of these frames
  and carries none of them over to another link.

The receiving session holds marked control until its terminal RT prefix
and all of the frame's shared keys are ready. `agentIdsOf()` derives the keys
for ordinary signals, hosted facts, Place, Stop, Restart, placement requests and
placement replies. It also names each affected agent in an RT claim refusal
snapshot or change. The refusal follows the preceding RT prefix, and applying
it still requires fresh membership for its term. The outcome of a Restart
carries no key on the wire: only its sender orders it behind the agent's hosted
facts, and a receiver can handle it while such a fact still waits for its RT
prefix. The order and original
reply survive writer replacement. Placement records a rejoin Stop as sent
when it acquires a session position, leaving an unsent order eligible for
the existing replay.

Peer protocol v49 introduced numbered protected-mode enable and disable requests, with ready
nested in the enable outcome (HIL-2381). Enable can condition a legacy repeat on the closed
generation observed by the caller. Version 50 introduced multipart freeze publications carrying
window facts, including the accepted window (HIL-2380). Version 51 publishes window reassessments
in `browser_connections`.
Every freeze snapshot or change uses `peer_freeze_part`. The target descriptor also carries the
enable attempt that created the generation. The final part of the closed target takes its position
on the exact requesting session before the leader numbers the ready outcome. The sender checks
the session, the current term and that position at admission. A revoked ready on the surviving
session settles the original request as `unknown`. The receiver accepts the complete version before
handling the outcome, then waits for the required local barrier before forwarding readiness.
The ordinary session ACK covers the numbered position.

Election input is bound to the current direct master writer and its claimed
sender. Consensus then checks the exact live pairs: for `peer_request_vote`
both pairs under the candidate's record, for `peer_vote_reply` and
`peer_heartbeat` the sender's pair under the local saved record.
`peer_request_vote` carries its `stage`: `poll`, `election` or `handover`, the
last for the successor a leaving leader named. In `peer_vote_reply` and in
`peer_voter_record_status` the `term` is the latest one the sender knows. It can
be ahead of the saved term only until the sender's first vote or first record
with a positive author term.

The membership voting publication is a state fact. Numbering and replay
cover the topic version. Whether a record is accepted is decided apart from it,
by the replies to `peer_voter_record`, as in
[R6](voter-set-change.md#r6-delivery-and-catch-up).

| Type | Today | Class | Lane | `after` | Order group | Built by |
|---|---|---|---|---|---|---|
| **Link** | | | | | | |
| `peer_hello` | the handshake stalls, 5 s of silence closes the link, and it is dialed again | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_welcome` | as `peer_hello`. It carries the accepting node's verdict on the link in `keepNew` | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_resume_confirm` | one confirmation for the offered live session on this link; a new attempt starts with a new hello | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_resume_decision` | one acceptor decision for that confirmation; it is not replayed on another link | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_session_ack` | the next acknowledgment covers it | `unguaranteed`, standalone session receipt | `control` | no | — | today |
| `peer_ping` | another ping follows a second later; 5 s of silence closes the link | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_pong` | as `peer_ping`: any byte from the peer counts as heard | `unguaranteed`, below the session | `control` | no | — | today |
| **Election** | | | | | | |
| `peer_request_vote` | a poll is sent before anything is saved and repeated on the next election timeout. The other stages follow the saved term and self-vote of the candidate, and without a majority it polls again | `unguaranteed` | `control` | no | — | today |
| `peer_vote_reply` | repeats the stage, term and record version it answers. Consent to a poll commits nobody. A grant follows the saved vote for that exact candidate pair and term | `unguaranteed` | `control` | no | — | today |
| `peer_heartbeat` | one-way claim on the existing heartbeat interval, admitted under current authority | `unguaranteed` | `control` | no | — | today |
| `peer_voter_record` | numbered request with a deadline to save the record its leader wrote. Until a majority has saved it, a heartbeat repeats the request to each linked recipient that has neither confirmed the record nor an open request | `request` | `control` | no | — | today |
| `peer_voter_record_status` | typed reply to `peer_voter_record` inside a `done` outcome | `request` reply, carried by reliable `peer_request_outcome` | `control` | no | — | today |
| **Clock** | | | | | | |
| `peer_clock_probe` | the series of exchanges stands until the next thing that starts one | `unguaranteed` | `control` | no | — | today |
| `peer_clock_reply` | as `peer_clock_probe` | `unguaranteed` | `control` | no | — | today |
| **Topics** | | | | | | |
| `peer_topic_snapshot` | opens a fresh session with the owner's current version and whole picture. For `hosted_agents` and `placement_view` also repairs the live session | `state` | `control` | yes for RT claims, RT claim refusals and hosted agents. For `browser_connections`, yes when `orders` contains a `reassessConnection` or `reassessUser` order | by topic, `placement` for membership, `agent` for RT claim refusals and hosted agents, `protected_mode` for freeze | topic publishers |
| `peer_topic_change` | each recipient session receives consecutive subsequent versions, including across a writer change. A missed placement topic version is covered by a correcting snapshot | `state` | `control` | yes for RT claims, RT claim refusals and hosted agents. For `browser_connections`, yes when `putOrders` contains a `reassessConnection` or `reassessUser` order | by topic, as for the snapshot | topic publishers |
| `peer_topic_resync` | requests the current snapshot for `hosted_agents` or `placement_view` on the exact live session | `reliable` | `control` | no | — | placement topic reader |
| **Placement** | | | | | | |
| `peer_place_agent` | a numbered request with a deadline. `done` carries the first `started` or `failed` status for its exact order. `restores` names the stopped order a planned move returns | `request` | `control` | yes | `agent`, `placement` | today |
| `peer_stop_agent` | a numbered request with a deadline. `done` carries `stopped` after worker and RT writes finish. A `planned` one can be `refused/busy` with `until`. A drain source Stop carries `drain` and can be `refused/drain_mismatch` before admission. A fresh session replays only outstanding exact Stops | `request` | `control` | yes | `agent`, `placement` | today |
| `peer_agent_restart` | a numbered request with a deadline. `done` means handoff and leaves after the agent's published hosted facts, and the command result follows in `peer_command_reply` | `request` | `control` | no | `agent`, `placement` | today |
| `peer_agent_status` | only the typed reply to Place or Stop inside `peer_request_outcome` | `request` reply, carried by reliable `peer_request_outcome` | `control` | yes | `agent` | Place and Stop handlers |
| `peer_visit_claim` | confirms the host's worker order under the named term. `done` has no reply body | `request` | `control` | no | `agent` | today |
| `peer_placement_request` | after an outcome without a valid placement reply, the address pauses for 5 s; a placement fact wakes it sooner | `request`, through the peer request mechanism | `control` | no | `agent` | today |
| `peer_request_outcome` | one outcome for one request; `done` may carry a typed control-lane reply | `reliable` | `control` | from the reply | from the reply | today |
| `peer_request_working` | carries the live signal request's `requestId` and the declared `until` while the terminal outcome is still owed | `reliable` | `control` | no | — | today |
| `peer_placement_verdict` | returned as the typed reply to `peer_placement_request` | `request` reply, carried by reliable `peer_request_outcome` | `control` | no | `agent` | today |
| `peer_placement_mode` | a numbered request with a deadline: the leader's order of a node's placement mode. Without an answer the leader reports the result as unknown and does not repeat the order | `request` | `control` | yes | `placement` | today |
| `peer_placement_mode_status` | only the typed reply to `peer_placement_mode` inside `peer_request_outcome` | `request` reply, carried by reliable `peer_request_outcome` | `control` | no | `placement` | today |
| `peer_node_drain` | numbered request with a deadline to read, begin, update or finish the receiving process's drain at a specific block revision | `request` | `control` | yes | `placement` | today |
| `peer_node_drain_status` | typed reply to `peer_node_drain` inside a `done` outcome | `request` reply, carried by reliable `peer_request_outcome` | `control` | no | `placement` | today |
| `peer_leader_command` | numbered cordon, uncordon, join or vote request addressed to the leader for a specific term | `request` | `control` | no | `placement` | today |
| `peer_leader_command_result` | placement result (with drain and readiness for uncordon), admission result or state of a voter set change inside a `done` outcome for `peer_leader_command` | `request` reply, carried by reliable `peer_request_outcome` | `control` | no | `placement` | today |
| **Signals, replies, connections and uploads** | | | | | | |
| `peer_signal` | a confirmed agent signal returns its delivery outcome; an unconfirmed signal has no outcome. An unwritten position can refuse a waiting subscription, command or HTTP request. `actionPageDeliveryId` optionally correlates an action with its exact in-flight ordinary page attempt. A returned related attempt stops the action before admission; proven non-delivery can return `action_error` only with `actionRefusalAllowed: true` and the original browser session. Possible delivery without a result leaves the usual browser wait | of the signal: `request` when `confirmed`, `unguaranteed` when `unconfirmed` | `control` | yes | `agent` | today |
| `peer_signal`, the portion of an upload | unacknowledged portions replay on a replacement link within the same session | `reliable`, inside the upload's stream | `data` | no | — | today |
| `peer_client_signal` | confirmed frames can wait in the peer session; an unconfirmed frame uses only the active connection and may be lost. A missed browser action response can time out even when the action ran | of the signal: `reliable` when `confirmed`, with no outcome to the agent; `unguaranteed` when `unconfirmed` | `control` | no | — | today |
| `peer_client_fanout` | confirmed frames can wait in the peer session; an unconfirmed frame uses only the active connection and may be lost. A group publication expands locally at each recipient without forwarding again. Neither class reports browser delivery to the agent | of the signal: `reliable` when `confirmed`, with no outcome to the agent; `unguaranteed` when `unconfirmed` | `control` | no | — | today |
| `peer_http_reply` | the HTTP client waits out its own timeout, and the agent's work may have been done | `reliable` | `control` | no | — | today |
| `peer_command_reply` | the command's caller gives up after 15 s, and the operation may have run | `reliable` | `control` | yes | — | today |
| close order in `browser_connections` | the exact process start closes the physical socket or verifies its absence. A different start completes the order as `Absent` | `state` | `control` | no | exact recipient start and topic version | today |
| `leaveGroups` order in `browser_connections` | the exact socket master removes memberships and prepared operations through the stated generation, or verifies absence, and returns an ordinary applied record | `state` | `control` | no | exact recipient start and topic version | today |
| `joinGroup`, `updateGroup`, `leaveGroupFamily`, `compareGroupFamily` orders in `browser_connections` | one socket master applies or compares against the exact live socket after its RT generation is confirmed. A terminal applied record carries the kind's typed result | `state` | `control` | no | exact recipient start and topic version | today |
| `revokeGroupJoin` order in `browser_connections` | the socket master retires the exact unfinished browser attempt, even while RT remains held. A terminal record pays the revocation debt | `state` | `control` | no | exact recipient start and topic version | today |
| `cancelGroupAdmission` order in `browser_connections` | the original agent master confirms cancellation of the held peer subscribe directly. If it already handed off the subscribe, it sends cancellation on the original IPC. The typed receipt settles the order | `state` | `control` | no | exact recipient start and topic version | today |
| `releasePage` order in `browser_connections` | the applied record follows final cancellation before IPC transfer, verified absence, or a full retirement frame with delimiter on the original IPC | `state` | `control` | no mark of its own. A mixed publication keeps its reassessment mark | exact recipient start and topic version | today |
| reassessment orders in `browser_connections` | local readers wait for the restored RT copy. Complete writes to the original workers precede the applied record | `state` | `control` | yes when a snapshot contains one or a change adds one | exact recipient and topic version | today |
| `peer_upload_reserve` | `request`, correlated by the upload itself | `data` | no | — | today |
| `peer_upload_granted` | `reliable`, inside the upload's stream | `data` | no | — | today |
| `peer_upload_accepted` | `reliable`, inside the upload's stream | `data` | no | — | today |
| `peer_upload_release` | `reliable`, inside the upload's stream | `data` | no | — | today |
| **RT** | | | | | | |
| `peer_rt_sync_stream` | lost only with its session: a cut or a replacement of the link loses nothing, as the stream sends again what went out unanswered; an operation the session ended on marks the origin's rows stale, and the next session hands snapshots over. A cut leaves the session and its accepted interest in place | `reliable`, by the stream's own positions and answers | `data` | no | — | today |
| `peer_rt_snapshot_query` | `nodeId` and `collectionKeys` ask for rows after the asker's interest picture is applied on the exact session | `state` — what a node reads | `control` | no | — | today |
| `peer_rt_snapshot_request` | `nodeId`, `collectionKey` and `repairId` address the repair on the exact session. A refusal leaves the row marks in place | `state` — what a node reads | `control` | no | — | today |
| `peer_rt_replica_offer` | `originNodeId`, `collectionKey` and `rows` carry the holder's offer, which dispatches after the marked terminal prefix of its exact session | `state` — what a node reads | `control` | yes | — | today |
| **Source interest** | | | | | | |
| `peer_topic_snapshot` and `peer_topic_change` for `source_interest` | a new session starts with the whole picture. Consecutive versions replace `rtCollections` and `dbCollections` together. A gap makes the copy stale and withdraws its filter | `state` — what a node reads | `control` | no | topic order | today |
| `peer_source_interest_answered` | `nodeId` with `version` and `refusedCollections`, or `nodeId` with `repairId` and `refused`, reports the exact session's disposition after its snapshots | `state` — what a node reads | `control` | yes | — | today |
| **DB** | | | | | | |
| `peer_db_sync` | session delivery. Copies are re-read after the first handshake that completes the session's hand-overs. A matching live session retains the fact across a cut. A keyed fact skips a peer whose interest was cleared | `reliable` | `control` | yes | — | today |
| `peer_db_rehydrate` | the barrier is incomplete after its 30 s, the node stays fully frozen, and a person decides | `request`, with a deadline of its own | `control` | no | — | today |
| `peer_db_rehydrated` | as `peer_db_rehydrate` | `request`, with a deadline of its own | `control` | no | — | today |
| **Freeze** | | | | | | |
| `peer_protected_mode_enable` | asks the leader to publish a freeze and report closure for its generation | `request` | `control` | no | `protected_mode` | today |
| `peer_protected_mode_disable` | asks the leader to publish permission to release the named freeze, with flat release mode and expected IDs | `request` | `control` | no | `protected_mode` | today |
| `peer_protected_mode_ready` | identifies the closed generation in a successful enable outcome | `request` reply, carried by reliable `peer_request_outcome` | `control` | no | `protected_mode` | today |
| `peer_freeze_part` | a part of one snapshot or change; only a complete, validated version replaces the copy | `state` | `control` | no | `protected_mode` | freeze copies on either peer role |
| `peer_protected_mode_node_report` | the next report follows within 5 s | `unguaranteed` | `control` | no | — | today |

### Freeze Part Publications

`peer_freeze_part` carries freeze snapshots and changes. It takes a numbered control position in
`protected_mode` and carries no `after`. Its shape is `{type:"peer_freeze_part", version:int>=1,
kind:"snapshot"|"change", part:int>=0, last:bool, data:string}`. `data` is standard
RFC 4648 base64, padded as needed, for the next 1–4096 raw bytes of UTF-8 JSON from the
existing picture or change, with no outer payload envelope. A boundary may split a JSON
string or UTF-8 character. Decode each part's base64 separately, then feed its raw
bytes to the version cursor. Part numbering starts at zero; the last part contains data and has `last=true`. A one-part version has
`part=0` and `last=true`. A snapshot contains `intent`, `applied` and `windowInput`, with
all their fields. A change contains only the existing `kind` and `value`. This includes
a large replacement of one fact.

The sender pins an immutable logical version and encodes it with a cursor. Each part
gets its ordinary number on the peer session. If the exact session lacks capacity, the
same cursor waits for capacity and resumes after space is released, before reserving the
next part. A slow recipient does not stop other recipients, and the sender does not
queue the unbounded remainder of a version. The final part of a version that a ready
depends on must take its position on that exact recipient session first. Closing the
session before the series is complete is not delivery. The ordinary session ACK means
the position was received; there is no application-level ACK for a freeze version.
Dependent handling waits for complete acceptance, and ready also waits for the required
local barrier.

The receiver keys an assembly by the authenticated logical owner session, version and
kind. A new session starts with a snapshot; each later change is the last accepted
version plus one. Parts of one version arrive in order from zero. Replay of a numbered
position is consumed by the existing session without another effect. A successful resume
of the same logical session continues at its ordinary positions after writer handover.
When that session ends, its partial assembly is discarded; a new session starts its own
snapshot. A part gap, application-version gap, mixed kind or invalid shape excludes the
incomplete version from application and requires recovery by a full snapshot on a fresh
session. An old writer cannot add to the assembly. A copy becomes fresh only after the
last part and full structural and invariant checks. A partial delta neither replaces the
previous accepted picture nor grants a new right. Build the partial structure outside
the visible state and publish it with one switch, preserving `null` separately from a
ready empty circle.

### Freeze Dispatch Budget

At each master's dispatch, all active freeze cursors share a limit of 32 elementary
steps and 32 KiB of useful payload bytes, stopping at whichever limit comes first. The
shared budget covers preparation, peer and IPC sending and intake, part checks and
assembly, reduction, local application, admission-index construction and lookup, and
release or retirement. Charge actual elements and useful bytes across the cursors;
these are not per-list allowances. Pass already prepared data to the next stage. Do not
concatenate a full payload, decode it again, repeat `toArray()` or whole-set validation,
or copy a complete collection in one step. Long values and lists advance through
cursors. The budget bounds work per dispatch; the separate 4096-byte raw-data cap bounds
each part. Neither limit bounds the number of codes or sessions in a window.
Installed data remains in RT; temporary assemblies belong to the receiving session,
and reduction cursors and indexes belong to the coordinator.

Why a row stands as it does, where the row itself does not say:

- **The mark follows terminal RT outcomes at the receiver.** A signal can act
  on rows from writes already applied. The receiver also releases the signal
  after a refusal or a skip closes the preceding RT position. Told that an agent
  stopped, or that a node hosts less, the leader places the agent anew — so
  hosted facts and status replies follow that node's marked RT prefix. `peer_place_agent` starts an instance that reads and writes
  the rows its predecessor wrote on the sending node. The leader drops a claim
  a node no longer reports, so the `rt_claims` topic is read behind the node's
  writes. The caller receives `peer_command_reply` after the answering
  session's marked RT prefix has settled. The `reassessUser` and
  `reassessConnection` orders in `browser_connections` make workers re-decide
  against their restored RT copy, where who is behind a connection is a row. A
  node takes `peer_source_interest_answered`
  as the disposition of an exact interest version or repair after its
  snapshots. An offer follows the terminal RT prefix of the holder's exact
  session. Its `originNodeId` identifies the writer of the rows.
- **Group membership orders rely on confirmed RT at the socket master.** The
  group fields in a connections snapshot or change add no after-write mark.
  An operation that reads or changes membership can leave its debt open
  until the exact socket's generation is confirmed. Generation cutoffs and
  join revocations apply directly to the local registry.
- **Membership uses its placement order without a mark.** A valid withdrawal
  takes effect in membership version order even while placement waits for RT.
  A placement view keeps its own topic version order and carries no mark.
- **A Stop carries the mark and a Restart follows its groups.** Both name
  the agent and placement groups. The placement key orders commands of one
  sender. An RT claims publication also follows its topic's versions.
- **`peer_command_reply` names no group**: it answers a console's caller, not
  an agent.
- **`peer_rt_sync_stream` and the upload family are reliable without the
  control stream's `seq` and `ack`**: each is an ordered stream with its own
  positions. The RT stream's position is the revision an operation was taken
  under; the upload family carries `uploadSeq` and `uploadAck`.
- **`peer_db_sync` is `reliable`, not a topic, and carries `after`**: the base
  of a cached row is the database, and a node that may have missed a change
  reads the row again; the mark keeps a DB change behind the preceding RT
  writes so a reader reacting to the DB row does not observe stale RT state.
- **`peer_db_rehydrate` with `peer_db_rehydrated`** is the remaining exchange
  with its own request mechanism;
  [Gaps No Leaf Closes Yet](#gaps-no-leaf-closes-yet) lists it.

The table of the master-worker channel has a row per message type of the
factory in `framework/backend/Socket/Worker/WorkerDTO.php`, grouped by what the
messages are for. Its columns are **Type**, **Today**, **Class** and
**Built by**: the channel has one lane, and its order is
`WorkerClient::sendInTurn()`.

How a row is read:

- A row whose **Built by** says *today* names a class the code already keeps
  for the type, as in the table of the channel between nodes.
- Each message type declares its class through `WorkerDTO::delivery()`.
  `WorkerMessageDeliveryDeclarationTest` visits every concrete worker message
  type in the DTO directory and checks that it returns a `DeliveryClass`.

On the master-worker channel `reliable` means: in order, for as long as the
worker lives. There is no session to resume, and the death of the worker ends
in the outcomes of [The Master-Worker Channel](#the-master-worker-channel).

A message of this channel is lost in two ways only: together with the worker's
connection, or dropped by its receiver. **Today** says what follows.

| Type | Today | Class | Built by |
|---|---|---|---|
| **Registration** | | | |
| `worker_register` | a worker that has not registered within 10 s is closed and replaced. A registration from another launch of that slot is refused and its connection closed | `unguaranteed` — the connection's own first exchange | today |
| `worker_registered` | lost only with the connection; the worker keeps no deadline for it | `unguaranteed` — the connection's own first exchange | today |
| **Worker liveness** | | | |
| `worker_ping` | asks a quiet worker for a reply | `unguaranteed` | |
| `worker_pong` | answers `worker_ping` on the same link, and clears `busy` at iteration end after a silent `longOperation()` | `unguaranteed` | |
| `worker_long_operation` | declares an agent's silence allowance before its work starts | `reliable` | |
| **Lifecycle orders, master to worker** | | | |
| `agent_start` | the worker reports a completed start, including for an already started instance, or reports a refused first start. The order has no separate deadline. Worker loss ends the wait | `request` — its outcome is `agent_started` or `agent_start_failed` | today |
| `agent_stop` | the worker reports the agent stopped, including when it is already absent, behind any RT debt and writes. The order has no separate deadline. Worker loss ends the wait | `request` — its outcome is `agent_stopped` | today |
| **Lifecycle outcomes, worker to master** | | | |
| `agent_started` | lost with the worker: the agent is forgotten, and the frames held for it are refused | `request` — the outcome of `agent_start` | today |
| `agent_start_failed` | as `agent_started` | `request` — the outcome of `agent_start` | today |
| `agent_stopped` | lost with the worker: the master records the agent as died with its worker, not as stopped | `request` — the outcome of `agent_stop` | today |
| `rt_source_registered` | lost with the worker: the master releases the worker's RT sources by itself | `reliable` | today |
| `rt_source_released` | as `rt_source_registered` | `reliable` | today |
| **Visit admission, both directions** | | | |
| `worker_visit_claim` | asks for admission on the exact IPC after startup | `request` | today |
| `visit_claim_outcome` | the master answers the worker on the original connection | `reliable` | today |
| `worker_visit_settled` | reports installation on the original connection | `reliable` | today |
| **Signals to agents, master to worker** | | | |
| `daemon_agent_message` | for a confirmed delivery, first byte accepted and no report before close gives `unknown`; an unwritten confirmed signal goes through local recovery. An unconfirmed signal keeps its address position until the first byte, has no `deliveryId` or outcome, and is not replayed to a replacement worker connection | `request` for a confirmed agent signal | today |
| `daemon_agent_signal_outcome` | lost with the sender's worker connection | `reliable` | carries the original `sendId`, `agentId`, `signalName` and one of `done`, `refused`, `expired`, `not_delivered` or `unknown`. Only `refused` has a reason and only `busy` has `until`. The master omits `addressee` only for an unrouted `refused/no_agent` or a `not_delivered` before address resolution |
| `protected_mode_window_outcome` | settles one `requestId` on its originating IPC. The master logs the outcome if that connection leaves before the answer is written | `reliable` | today |
| `protected_mode_request_outcome` | confirms an enable or disable on its originating IPC and exact live agent instance | `reliable` | carries `agentId`, `requestId` and terminal outcome, with refusal details or the ready cluster generation where applicable |
| `group_operation_result` | settles one live attempt on its original IPC. A successful join carries the exact accepted membership id | `reliable` | payload `{requestId, groupResult, groupOperationId?}` |
| `group_admission_canceled` | ends a browser admission before it has a request id, on the original IPC | `reliable` | payload `{acceptKey, membershipGeneration, groupJoinAttemptId}` |
| **Signal outcome, worker to master** | | | |
| `worker_agent_signal_outcome` | a complete report settles its delivery on this connection before EOF | `reliable` | today |
| **Signals from agents, worker to master** | | | |
| `agent_message` | lost with the worker process, and nobody is told: what its agents queued and the worker had not written is gone | `reliable` | today: carries the worker-local `sendId`; confirmed outcomes return in `daemon_agent_signal_outcome`, unconfirmed sends have none |
| `group_join` | requests one join on the socket master. Its result returns to the originating IPC | `reliable` | payload `{acceptKey, group, params, membershipGeneration, requestId, family?, groupJoinAttemptId?}` |
| `group_operation` | requests an update, family leave or family comparison on the socket master. Its result returns to the originating IPC | `reliable` | payload `{requestId, kind, acceptKey, membershipGeneration, ...}` |
| `group_leave_all` | issues one generation cutoff to the socket master per accept key | `reliable` | payload `{acceptKeys, throughMembershipGeneration}` |
| `page_access_reassess_user` | lost with the worker process; the master also sends it on to every worker | `reliable` | today |
| `page_access_reassess_connections` | as `page_access_reassess_user` | `reliable` | today |
| `worker_agent_restart_request` | lost with the worker process | `reliable` | today |
| `worker_protected_mode_enable` | asks for readiness, with `requestId`, `deadlineAtMs` and payload | `request` | today |
| `worker_protected_mode_disable` | asks to release the freeze, with the same envelope and a payload carrying the release mode and expected IDs | `request` | today |
| `worker_protected_mode_verify` | asks to open verification for the captured `freezeId` | `request` — confirmed on this IPC | today |
| `worker_protected_mode_progress` | contributes progress with the captured `freezeId` and `progressEpoch` | `request` — confirmed on this IPC | today |
| `worker_protected_mode_pass` | contributes a code hash for the captured `freezeId` | `request` — confirmed on this IPC | today |
| `worker_protected_mode_circle` | contributes one multipart verifier photograph for the captured `freezeId`, settled once on its original IPC | `request` — confirmed on this IPC | today |
| `worker_protected_mode_refreeze` | asks to close a full verification window for the captured `freezeId` | `request` — confirmed on this IPC | today |
| **Fan-outs, master to every worker** | | | |
| `daemon_worker_signal` | a worker that is not there does not get it | `reliable` | today |
| `db_re_read` | a worker that is not there does not get it, and one that starts later reads the database afresh | `reliable` | today |
| **RT stream** | | | |
| `rt_sync_stream` | an operation refused on the worker is repaired by a snapshot; one refused on the master leaves the row held there until the worker is replaced | `reliable`, by the stream's own positions and answers | today |
| `rt_staleness` | lost only with the worker; its replacement starts from whole snapshots | `reliable` | today |
| `rt_snapshot_request` | lost only with the worker; one request per collection is outstanding at a time | `reliable` | today |
| **DB sync** | | | |
| `db_sync_created` | lost only with the worker; its replacement reads the database afresh | `reliable` | today |
| `db_sync_updated` | as `db_sync_created` | `reliable` | today |
| `db_sync_deleted` | as `db_sync_created` | `reliable` | today |
| `db_sync_cleared` | as `db_sync_created` | `reliable` | today |
| **Re-hydrate barrier** | | | |
| `db_rehydrate` | a worker that left is dropped from the barrier, which closes after 30 s | `request`, with a deadline of its own | today |
| `db_rehydrated` | as `db_rehydrate` | `request`, with a deadline of its own | today |
| `db_rehydrate_complete` | a lost verdict leaves a line in the log, and the restore never finishes for that agent | `request`, with a deadline of its own | today |
| **Source interest** | | | |
| `source_interest` | lost only with the worker; the whole interest is sent again on every change and by every new worker | `request`, by a mechanism of its own | today |
| `db_interest_ready` | what waits for it gives up after the worker's 5 s: an agent's start fails, or a page is judged without the state | `request`, by a mechanism of its own | today |
| **Settings and receipts, worker to master** | | | |
| `worker_log_write_level` | sent again at the next registration or change | `reliable` | today |
| `worker_protected_mode_settings` | as `worker_log_write_level` | `reliable` | today |
| `worker_delivery_settings` | as `worker_log_write_level` | `reliable` | today |
| `worker_upload_settings` | as `worker_log_write_level` | `reliable` | today |
| `worker_upload_consumed` | lost with the worker: the master releases the reservations once the process has exited | `reliable` | today |
| **Test probes, outside production** | | | |
| `test_orm_forget` | a worker that is gone has its waiters refused by the test's door | `request`, in tests only | today |
| `test_orm_forgotten` | as `test_orm_forget` | `request`, in tests only | today |
| `test_cron_fire` | as `test_orm_forget` | `request`, in tests only | today |
| `test_cron_fired` | as `test_orm_forget` | `request`, in tests only | today |
| `test_cron_schedule` | as `test_orm_forget` | `request`, in tests only | today |
| `test_cron_schedule_result` | as `test_orm_forget` | `request`, in tests only | today |
| `test_account_operation_probe` | as `test_orm_forget` | `request`, in tests only | today |
| `test_account_operation_probed` | as `test_orm_forget` | `request`, in tests only | today |

### Group Operations On Worker IPC

These messages use the `{type, payload}` worker envelope. `group_operation`
carries the fields of `updateGroup`, `leaveGroupFamily`, or
`compareGroupFamily` from
[the group order table](#group-operations-on-the-socket-master).
The ordinary `group_operation` reader rejects `revokeGroupJoin` and
`cancelGroupAdmission`.
`group_join` and `group_operation` carry a nonempty `requestId` unique to the
attempt. The master assigns the independent numbered order for S. For a
browser join, S issues `groupJoinAttemptId` after confirming its connection
row and before handing admission to the group owner. S consumes it against
the original socket, name and generation when the order arrives.
The id travels in the subscription signal's trusted metadata, in `group_join`
and in the peer `joinGroup` order. A standalone server join omits it. The
result uses the original request id on the original worker connection and
reaches only the originating live owner instance. The original IPC and agent
execution both bound an unfinished browser admission. A confirmed stop report
retires the work of the execution that stopped. Its master A issues
`revokeGroupJoin` with `group`, `membershipGeneration` and `groupJoinAttemptId`
when that execution or its IPC ends. A uses the original published `to` and
`toStart` and removes any still-open join in the same version as the revocation.
The revocation includes admissions that reached the IPC before issuing a join.
When S is local, A consumes the prepared admission directly without a topic
publication. A remote S applies the revocation when its copy receives it.
Already accepted membership keeps its own id and lifetime on S.

S removes the exact pending IDs on unsubscribe and sends
`cancelGroupAdmission` to the process start that took the original handoff.
The peer order carries `acceptKey`, `membershipGeneration` and
`groupJoinAttemptId` alongside its ordinary topic coordinates. The result is
`applied` when it retires an unfinished admission, `stale` when that admission
has already ended, or `absent` when the addressed start has gone. This order
runs while RT is held. It can withdraw the subscribe directly in A's receive
hold. If A has handed the subscribe to an IPC, it writes
`group_admission_canceled` there with the same three admission fields. The
worker can withdraw the subscribe in its own receive hold. Both holds keep
their ordinary RT release order. The same IPC frame carries confirmed physical
closure to an affected browser admission before it has a request id. Once a
join carries a request id, its outcome uses `group_operation_result` on the
original IPC. Removal of a pending ID at S or confirmed closure of its socket
can settle that browser join as `stale`. A standalone server join closed before
application gets `absent` on its original request id. The existing unsubscribe
handler still receives its requested and resolved names.

A physical close on S, a valid closed delta, or the absence of a previously
witnessed key in a fresh complete picture of S can end an admission while RT
is held. Route withdrawal alone leaves it pending. On authenticating a new
start of A, S consumes only the pending IDs found in open joins observed from
the earlier A and addressed to this S start.

The IPC `groupResult` uses the peer result values, with `failed` for a final
local failure before admission. A positive join result carries
`groupOperationId`, derived from the accepted order's coordinates. The other
results omit it. The exact entry on S retains that id through retirement of
the order and receipt. After receiving `applied`, the group owner can build
the response. For a server join, use the result continuation for work that
needs the membership. A handshake with a family change puts its own reply
and any matching session rotation and action reply behind the exact IPC
result. The original generation guards those replies when they reenter the
worker FIFO. Independent replies have their own authority and can proceed
during the wait. The worker queues a generation cutoff behind the preceding
RT writes and before later group requests.

`SignalDTO::toArray()` and `fromArray()` carry the server's
`groupJoinAttemptId`, `groupOperationId`, `groupMembershipGeneration` and
`resolvedGroup` in `meta`.
The addressed peer signal envelopes preserve these fields. The subscription
request reaches the worker in `DaemonAgentMessageDTO`, and the worker returns
answers in `WorkerAgentMessageDTO`. For update and unsubscribe, S gives the
operation its id and generation, and supplies
`resolvedGroup` only when it resolved a held name. The original requested name
also travels for the handler and any refusal. A join response or a content
refusal after acceptance carries the admitted membership's id and full name.
S checks the exact entry and generation through the first physical byte.
The browser response and publication keep their existing wire shapes.

### Protected-Mode Window Requests

The five window requests carry a positive, increasing `requestId` on the original
worker connection and a `deadlineAtMs` in UTC epoch milliseconds. The worker captures
the payload and deadline before queueing. The deadline is at most 30 seconds from
capture and may be earlier at the caller's request. The master checks it at handler
entry and after any RT hold; expiry before application returns `expired`. The four
single-payload requests — `worker_protected_mode_verify`,
`worker_protected_mode_progress`, `worker_protected_mode_pass` and
`worker_protected_mode_refreeze` — keep their existing payload and outcome contracts.
On a cluster, `done` confirms that the local master accepted and retained the
contribution. The leader's accepted target and each node's local effects determine
when it applies across the cluster. On a single node the master answers for its own
handler.

`worker_protected_mode_circle` sends the existing logical body
`{initiatorAgentType, initiatorAgentIndex, namedCount, sessionTokenHashes, freezeId}`
as one captured snapshot split into parts. Its frame shape is
`{type:"worker_protected_mode_circle", requestId:int>0, deadlineAtMs:int,
part:int>=0, last:bool, data:string}`. Each part uses the same `requestId` and
original `deadlineAtMs` on that exact IPC, plus `part`, `last` and base64 `data`.
They use the same zero-based, data-bearing 1–4096 raw-byte chunks and standard base64
format above. A one-part request uses `part=0` and `last=true`. The master holds
validated parts or the completed assembly across an RT delay, with the original
deadline. If it expires while waiting for another part or while held by RT, the master
returns `expired`, releases the partial assembly and contributes nothing; late parts
cannot revive it. The master checks the deadline again immediately before application
and applies one complete photograph after checking its shape, generation and
initiator. An empty photograph is a full, valid body with `namedCount=0` and an empty
`sessionTokenHashes` list. The ready relay's original
`freezeId` remains the generation for the photograph. The worker captures the DB
snapshot, and long photographs advance with backpressure instead of being queued as a
full series.

The master does not confirm the photograph before receiving the complete request.
Shutdown, refusal, a repeated request number or IPC closure settles the exact request
once; no partial or late application, revived request or second outcome is allowed,
and no remaining parts move to a replacement IPC. Before the first byte of any part
is written, loss of the IPC settles the worker request as `not_delivered`; after its
first written byte, a missing complete answer is `unknown`. A complete answer retains
the existing `protected_mode_window_outcome` contract.

`protected_mode_window_outcome` carries the original `requestId` and `outcome`.
Only `refused` carries `reason`, and `busy` carries `until` in UTC epoch
milliseconds. The window handler uses `refused/handler_failed` when it
declines the contribution. A failure before dispatch at the master can return
`not_delivered`. If the IPC closes without a complete answer, the first-byte boundary above
applies. Each side settles its request once. The master logs a request retired before handling
or an answer it could not finish writing to
the departed worker. A replacement connection starts with its own requests.

## Gaps No Leaf Closes Yet

Known, and addressed to no leaf. A leaf that takes one of these moves it out of
this section and marks it.

- **Counting bytes actually written.** A link might prove that a frame handed
  to its writer sent no bytes before the cut. Using that evidence to widen
  `not_delivered` would need measurements on real traffic once sender outcomes
  exist. The current mark records only the handoff.
- **`peer_clock_probe` has no deadline.** A series of clock exchanges whose
  reply was lost stands until the next thing that starts one — a leader's
  election, a node joining, the daily run. It is a diagnostic, so nothing
  breaks; the reading is simply missing until then.
- **Large control payloads occupy the lane and the session window.** The
  per-node session resend window — together with its matching waiting queue and
  upload file-order queue (`PeerUploadFileOrder`) — is set by
  `CLUSTER_SESSION_RESEND_WINDOW_BYTES` (default 64 MiB,
  `PeerSession::RESEND_LIMIT_BYTES`), and each peer link's outbound write buffer
  cap is set by `CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES` (default 8 MiB). A single
  numbered payload that fits within the session window but exceeds the link's
  write buffer cap is staged and sent in portions by `PeerLink::stageRange()`
  and `fillOutboundBuffer()`. A single numbered payload larger than the session
  window ends the session with `ResendBufferFull`, even when the window is
  empty. `PeerServer::onSessionEnded()` removes the active link, and
  `PeerServer::departNode()` marks the node offline. Separately, each socket's
  inbound unread JSON-frame guard in `JsonFrameCursor::complete()` is fed by
  `AbstractSocket` from `SOCKET_JSON_FRAME_MAX_BYTES` (default 1 GiB). The local
  `NodeMemoryCeilingsStartupGuard` checks this node's own values at startup
  ([daemon-lifecycle.md](daemon-lifecycle.md#startup-sequence)); the peer
  handshake checks both directions before registration. For each direction,
  `sessionResendWindowBytes` plus `linkWriteBufferMaxBytes` from the sender must
  fit within the receiver's `jsonFrameMaxBytes`; equality is allowed. A
  rejected hello receives a negative welcome with the acceptor's limits and a
  temporary session offer, then the link closes after the welcome is written.
  The dialing node checks the welcome before `keepNew` or seed binding. A
  refusal log names the direction, keys, values and sufficient receiver limit.
  The behavior of heavy HTTP replies, client fan-out, connection snapshots, and
  DB sync remains open here.
- **One exchange keeps its own request mechanism**, with its own deadline:
  `peer_db_rehydrate` with `peer_db_rehydrated`. It is a candidate for the
  simplification pass of HIL-2371, which proposes and does not promise.

## Related

- [daemon-lifecycle.md](daemon-lifecycle.md) — the cluster as the master runs
  it: trust on the peer channel, the consensus coordinator, node health and
  failover, the self-fence.
- [event-loop.md](event-loop.md) — the loop that reads and writes every link,
  its read budget and what blocks it.
- [worker-lifecycle.md](worker-lifecycle.md) — the worker's side of the
  master-worker channel and the messages it takes from the daemon.
- [agent-lifecycle.md](agent-lifecycle.md) — how an agent sends a signal and
  where its handlers are declared.
- [truth-source.md](truth-source.md) — who owns a fact; a state topic carries
  the owner's copy and nobody else's.
- [rule-authoring.md](../rule-authoring.md) — the marker this page ends its
  unbuilt sentences with, and who clears it.

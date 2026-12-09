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
  - a node that sends a request to another node
    by the recipient's outcome or the end of the captured session;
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
  - the resends a subsystem makes after a replaced link are gone
    (not in the code yet — HIL-2370);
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
- **Mark `after`** — a field of a control frame: the number of the last
  operation the RT stream took before the frame
  (not in the code yet — HIL-2383).
- **Order group** — `agent` or `placement` (`PeerOrderGroup`). A peer frame type
  declares its group memberships alongside its after-write mark. A held frame
  keeps later frames of the same group and key behind it
  (not in the code yet — HIL-2383).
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
owner's whole list. A fresh session takes its snapshot after membership and
behind already queued RT writes. The session keeps the snapshot and consecutive
changes through a writer replacement, including the time without a writer.
A refused admission ends the exact session, including when a turn is refused
after waiting behind RT writes. A version gap or session end withdraws that
copy's contribution to arbitration.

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
The master's source FIFO gives each picture and dependent order its place at
receipt. A continuation can apply only its original picture and release only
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

The freeze topic has independent intent and applied facts in each owner's
picture. A leader publishes its current term, target, barrier roster and release
evidence in one intent. Each node publishes its applied fact after the local
effect. Publication immediately updates the owner's current version and
snapshot. A native ready owner sends the waiting versions in order. Each
original session slot visited and each delivery completed, even after its
recipient set empties, spends one of 32 steps per dispatch. The same allowance
pays for the topic's retirement of historical rosters, window rights, release
evidence and broadcast photographs after their last reader leaves. A temporary
loop detach keeps those retirement cursors with the live topic. Rebinding
queues the next portion in the new loop's FIFO. A terminal topic releases
its retirement registrations. The same owner puts pass, admission and circle
broadcasts after the freeze publications that precede them. A fresh session
starts at the current snapshot and receives subsequent deliveries. Applied facts stay fresh
across a writer change on the exact session and become stale when that session
ends. The leader retains evidence that a generation took a position for a
peer even after that session ends. Ready and circle still require the current
closed publication to have a position on their exact recipient session. A follower checks the current leader
and term again before a target can change local state. A successor can publish
previously accepted release evidence in the new term. An earlier open full
roster can omit a later addition, even when the successor has every applied
fact that roster names. See [Protected Mode](protected-mode.md#the-freeze-topic-and-the-barrier)
for the barrier and local effects.

Protected-mode enable replies share the numbered session order. A replacement
writer can replay a refusal from an earlier term on the same logical session.
Since the refusal carries only its reason, the follower keeps that reply's
place reserved until it is read or the exact session ends. Loss of authority
or a local wait deadline can end the wait while the reply is still in flight.
While it holds authority, the leader can cancel an enable whose reply has
yet to take a position. It sends a refusal to the original session. If the
ready already has a position, the session delivers its numbered tail.

During graceful drain an enable on the exact live session receives the
existing no-leader refusal. Numbered output and session acknowledgements
continue through their ordinary transport. A freeze applied fact can still
update the topic copy during drain.

**An obligation that must outlive a session is part of a topic, not an event.**
An event that was sent once is lost for a node that had no session at that
moment, and nothing sends it again. Today three such obligations are sent once
over the links that are up: closing the tabs of a browser session that was
replaced goes to every linked master (`PeerServer::broadcastConnectionDrop()`),
and taking a connection out of its groups and re-deciding its access to pages go
to every linked node. A node out of reach at that moment never learns of them.

- The `browser_connections` topic publishes a node's announced accept keys and
  their openings and closings. Its fresh snapshot follows membership and
  includes the empty set. A resumed session replays its changes. A version
  gap or the end of that session withdraws the node's browser routes.
- Those three obligations travel as part of that topic, and a node carries all
  three out when it gets the picture on its next session
  (not in the code yet — HIL-2385).

When you add an obligation of that kind, put it into the state its owner hands
over; do not send it as a `reliable` frame and hope the session holds.

## The Node Session

Two masters keep one node session across ordinary link cuts. The link discards
its pending bytes on close. The session retains guaranteed control payloads
until the peer acknowledges them and upload-family frames until the peer's
`uploadAck` covers them. Losing the working link is no departure of the node:
the node goes offline, and failover of its agents follows, only with the end of
its session.

**Protocol version.** Both `peer_hello` and `peer_welcome` carry
`protocolVersion`. The receiver requires exact equality with
`PeerProtocol::VERSION` before activating the link. Version 47 replaces
version 46's placement-specific publications with the two placement topics
and their repair frame.

**The start number.**

- Both `peer_hello` and `peer_welcome` carry the required `start` field. The
  master generates one value per process start and sends the same value on
  all its links. Peers compare these values for equality.
- When a candidate becomes active with a different start from the node's
  session, that session ends with `NewStart` and the node departs with the end,
  whether or not its working link had already closed. The peer closes every
  authenticated link of that node and start. A link replaced earlier closes as
  every replaced link does: on the peer's close or on its own silence deadline.
  The old session's pending frames and answer waits end there. The project
  receives the first contained cleanup failure on the peer server's connection
  card even if scheduling the log summary fails. The new process joins through
  a full handshake and can send and receive immediately.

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
- A receipt records acceptance into the session and frees the acknowledged
  prefix of the sender's resend buffer. The sender's delivery outcome is separate.
- Numbered control frames begin with two integer fields, `seq` ≥ 1 and
  `ack` ≥ 0, followed by the original frame fields. A reply can carry the
  receipt. At the end of the read pass, any receipt still due goes alone as
  `{"type":"peer_session_ack","ack":M}`, with integer `M` ≥ 1.
- Both handshake frames carry `session`. A dialer sends its claim or null.
  The acceptor's welcome always names a session. Both use the same object,
  `{"id":"<16 hex>","receivedThrough":N}`, with integer `N` ≥ 0. The acceptor
  mints the id for a fresh session. Matching id and remote start continue
  a live session, and each peer replays only the outstanding suffix.

**Resend capacity and waiting control frames.** Size the resend buffer for the
control payload a node can send during the silence interval before its session
ends. The 64 MiB limit covers about 100 Mbit/s of control traffic for five
seconds. It counts the original payload bytes, before numbering and framing.

When the next payload from the active link's send path cannot fit, the same
session keeps it in send order. The waiting queue has its own 64 MiB limit.
This allows one more window of traffic, including control frames generated by
membership and RT callbacks during redial. Together the two queues retain at
most 128 MiB of payload per session.
A valid receipt or an agreed receive cursor at attach frees the acknowledged
prefix. The session admits as many consecutive waiting payloads as fit behind
the retained suffix. A smaller payload behind the first one still waiting
keeps its place. An ordinary cut or a writer replacement preserves both queues.

The current writer reserves the wire span of the admitted control range in its
FIFO, after the queued handshake prefix. Bootstrap, released RT callbacks and
other control frames keep their session order there. RT and upload data remain
in their own session streams; the writer pulls from them only when its output
buffer is empty. The session owns each control payload until its receipt. A
position counts as handed to a writer when that writer takes the frame from
the range.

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
skipped ranges, and can fill up to 8 MiB of native output. One larger frame keeps
its payload and byte offset between writes. A blocked socket resumes on write readiness. A receipt on either
reader frees session capacity. Bytes already handed to the FIFO keep their
place until transport removal, including across partial writes. Ordinary
output keeps its 8 MiB backpressure cap. Within a turn, each oversized
numbered frame is paced individually and its ordinary neighbors retain their
full wire charge. On another replacement, the replaced writer writes nothing
more: what it still held, including a partly written frame, is dropped
(`PeerLink::markReplaced()`). The session's sole writer replays every numbered
control position after the one the peer's handshake says it received. The
upload stream separately replays its unacknowledged frames, including a
release, in upload order.

The side that dialed the replacing link closes the replaced one as soon as it
activates the replacement; the other side switched first, stops reading the
replaced link and waits for that close or for its own silence deadline. Neither
close is the node's departure. The close drops the replaced link's remaining
output and unread input. A link change alone does not settle the session's
upload capacity; a delivered release returns its unused capacity, and the
session end settles what remains. At master exit, the peer server finishes
pending releases after the clients close and before the event loop is retired,
including at the drain ceiling. Received worker debt stays charged until
settlement.

**A cut link.**

- When both peers agree to resume, the new link carries the unacknowledged
  suffix. The receiver skips positions it already accepted and dispatches the
  remaining frames once, in order. An unknown seed dial with a null claim
  starts a fresh session.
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
  numbered control can still enter the original live node session. A replacement
  writer puts the frame through its usual RT ordering. Between connections,
  the session assigns positions behind its outstanding suffix. A guarded RT
  source build still requires its original transport slot.
- An unnumbered frame requires a working link. An upload portion waits in its
  session stream for a writer and is replayed if that writer changes.

The addressed port reports acceptance when the main frame gets a session
position or enters its writer's RT queue. The latter can return before
numbering. On overflow, the first payload over the waiting limit owns the
last position in the remainder. A request beyond that position is refused
immediately. A missing session or a packing failure also returns false.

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
| the hold of frames waiting for their mark overflowed | (not in the code yet — HIL-2383) |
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
- Both byte limits are inclusive. The first end freezes the receipt, highest
  writer handoff and last position. The owner receives one remainder with
  an immediate count. Bounded reads return the original payloads in position
  order and indicate which reached a writer. On overflow the final position
  holds the first payload over the waiting limit. The session reserves that cause before
  offering the admitted prefix and reports the actual handoffs even if the
  writer ends the session or throws during the offer.
- The master unpublishes the ended session and detaches its writer before
  close observers run. Its readers stop dispatching, including unnumbered
  frames. The server releases old bindings, socket queues and acknowledged or
  abandoned payload blocks from one shared physical allowance. A binding close
  hands its FIFO to that same owner. A close and a ready cleanup ticket in
  the same master turn share one portion, independent of the window size.
  Reusing payload capacity pays for the bytes of the retired leaf and leaves
  the remaining credit available for subsequent sends. After a failed step the first error
  reaches the caller and independent work keeps a live ticket. A cut releases
  the old writer's socket queue. The session keeps its RT operations and the
  turns waiting behind them across a change of writer.
  Ending the session surrenders those unsent turns. Terminal shutdown releases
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
  the leader still starts an election on its ordinary election timer; only the
  fast path waits for the end of the leader's session.

Do not hang a consequence of losing a node on a link closing; hang it on the
end of the node's session.

**A duplicate link.** Two nodes that dial each other at once, or a node that
dials again while its old link still stands, end up with two links of one
session. No exchange of its own settles which one works: the accepting node
decides on the hello, and its `peer_welcome` carries the verdict in the
required boolean `keepNew` (`PeerServer::shouldKeepCandidate()`).

- The session must still apply. Then the link dialed by the smaller node id
  wins. A link dialed by the larger id is kept only while the node has no
  working link, no candidate and no dial of its own to the peer dialed by the
  smaller id (`PeerServer::candidateGivesWay()`). A dial of its own is a
  dial in progress whose node id is known, or a dialed link still waiting for
  its welcome; its target is named by the node id or by the name its
  certificate carries (`PeerServer::hasDialInProgressTo()`).
- A working link or a candidate to an earlier start of the peer counts for
  nothing: that process is gone, and the new start ends its session.
- A new link of the same dialer replaces the working link or the candidate
  only when it resumes their session.
- A node holds one handshake of its own to a peer at a time. It dials the same
  peer from a seed and from the node itself, and a lost link wakes both; their
  hellos would carry the same claim, and each end would keep the link it read
  last. So a dial whose peer is known waits while another dial of the node to
  that peer connects or its link waits for the welcome, and that dial's
  outcome — a failed connect, a close, a welcome taken — wakes it
  (`PeerServer::driveDial()`). Two links of the same dialer still meet when a
  seed does not know its peer yet, or when a dial starts while the previous
  link's activation waits: the second link then offers a fresh session; it is
  refused, and the session the first link works for goes on. The refusal
  lasts only while that link stands: once it closes, or its silence deadline
  closes it, the next dial is judged afresh.
- The dialing node always takes a refusal. With `keepNew` false the accepting
  node writes the welcome and closes the link once it is written, and the
  dialer still learns which seed it reached. With `keepNew` true the accepting
  node activates the link at once, the welcome ahead of every frame the
  activation queues; the dialing node checks the same rule against its own
  state and activates the link, or gives way when the rule does not hold there
  (`PeerLink::giveWay()`): it activates nothing, reads nothing more and leaves
  the close to the other side or to its own silence deadline. A kept welcome
  that offers a fresh session against the dialing node's own working link is
  taken: the accepting node would have refused the link had it still held
  that one, so that link is lost there, and the new session ends the old one —
  one departure on each side, for the session that ended.
- A `peer_welcome` without `keepNew`, or with a value that is not a boolean, is
  refused with `PeerTransportException`. `peer_ready`, `peer_ready_ack` and
  `peer_drain` are gone from the protocol: a frame of one of those types is an
  unknown type, and the link is dropped.

The dialing node applies the accepting node's rule to its own state, and two
links of the same dialer that both resume one session never meet, so one
session keeps one working link and both ends pick the same one without a third
round of frames.

**What becomes of the old link.** It is marked replaced
(`PeerLink::markReplaced()`): it parses and writes nothing more, and no ping
goes on it. The side that switched last — the one that dialed the winner —
closes it at once; the other side stops reading it and waits for that close or
for its own silence deadline. Neither close is read as the node leaving, on
either side, and neither ends the node's session: that link is no longer its
writer, and its silence counts for nothing past what it heard before it was
replaced. A given-way or refused link never joined the session and counts for
nothing at all.

- What the old link was to carry is sent again by the session: the numbered
  frames from the `receivedThrough` of the handshake (HIL-2354, HIL-2355), and
  the RT stream by sending again its parts not answered yet (HIL-2356). A frame
  addressed through the replaced link goes to the session's writer, or waits in
  the session's queue while it has none, when it is numbered, and is refused
  when it is not.
- Unnumbered frames of the old link — votes, the leader's heartbeat, the clock,
  a frozen node's report — are lost: they are `unguaranteed`, and the next one
  replaces the lost one.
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

There is one physical link between a pair of nodes. Its writer fills one
output buffer from three queues: unguaranteed, control and data. Frame types
declare their lane through `PeerDTO::delivery()->lane`; the lane is not a wire
field. Control positions belong to the node session, not to the physical link.

**Two lanes.** The RT stream — operations and snapshots — already has positions
of its own and answers every operation `applied`, `refused` or `gap`, and the
skip in the place of an operation dropped before its first part `skipped`
(`RtSyncStreamChannel`). It belongs to the node session (`PeerNodeSession`):
one pair of directions per session, opened at the session's first use of it,
with an id minted per session — a new session is a new stream.

- The peer link reads each type's declaration and puts control frames in the
  session's numbered `PeerSession` stream. The control envelope carries
  `seq` and `ack`, but not the lane.
- A control frame that waits behind an RT write remains held at the sender.
  `RtSyncStreamChannel::writeBehind()` releases its callback through
  `PeerLink::queueInTurn()` after the final part or skip is staged. The frame
  then enters the session's control stream. A writer change preserves this
  order; unanswered numbered frames replay after the position the handshake
  says the peer received (`PeerSession::attach()`).
- The stream belongs to the session and goes on from the same place when the
  link changes: a write or a snapshot already begun is not begun again, and no
  snapshot is sent or asked for in its stead.
- The upload family — `peer_upload_reserve`, `peer_upload_granted`,
  `peer_upload_accepted`, `peer_upload_release` and the portion of
  `peer_signal` that carries `uploadReservation` — is one ordered stream in the
  data lane per node session. Each frame carries integer `uploadSeq` and
  `uploadAck` at the top level; `PeerUploadStream` sets them when it stages the
  frame. The sender retains unacknowledged frames, replays them in order on a
  replacement writer and the receiver drops positions it has already accepted.
  Upload windows and acknowledgments survive a writer change within the same
  session.
- The writer sends all unguaranteed frames first, then control frames until its
  output buffer is full. It pulls one data frame only while that buffer is
  empty, alternating between the RT and upload streams. A ready control
  callback follows the final RT part or skip. The upload budget is separate
  from the ordinary output buffer's 8 MiB cap.

**What a type declares.**

Together with its class, each peer frame type declares its lane, whether it
must follow preceding RT writes, and its order groups. The writer reads the
declared lane; the envelope carries no lane field.
`PeerFrameDeliveryDeclarationTest` visits every concrete peer frame type and
the upload portion of `peer_signal`, checking that each returns a declaration
with a list of distinct order groups.

**The mark.** Some control frames are read against the receiver's copy of RT:
a signal an agent sent right after its write must not be handled before that
write is applied. Today the sender keeps these frames behind the write until
its final part or skip is staged; `PeerLink::readsBehindRtWrites()` identifies
frames that must follow writes, including the holder's RT replica offer. The receiver-side `after`
field and hold are not in place yet.

- A frame that must be read after a write carries `after`: the number of the
  last operation the RT stream *took* before the frame, and the transport sets
  it, not the caller
  (not in the code yet — HIL-2383).
- The receiver hands the frame to its handler once operation N is applied,
  refused or skipped
  (not in the code yet — HIL-2383).
- The stream carries the number an operation was taken under: its position is
  the revision it was taken under, one count for writes and snapshots, spent
  only once the operation is built.
- The stream says an explicit "skipped" on the wire for an operation dropped
  before its first part: a skip
  `{"kind":"skip","streamId":"<32 hex>","sequence":N}` takes its position and
  is answered `skipped` at part zero.
- An operation the stream skipped lifts the mark like one applied or refused
  (not in the code yet — HIL-2383).
- A held frame holds the later frames of its order group and nothing else:
  `agent` is the frames that name the same agent, `placement` is the placement
  frames of the same sender. A membership release waits behind a held place
  or stop of the same leader
  (not in the code yet — HIL-2383).
- The hold is bounded, and its overflow ends the session; a held request whose
  deadline passed is declared `expired` by the receiver
  (not in the code yet — HIL-2383).
- The hand-written list and the per-agent counters of waiting frames are gone
  (not in the code yet — HIL-2383).

The after-write declarations cover `peer_signal` outside the upload stream,
`peer_command_reply`, `peer_page_access_reassess`,
`peer_source_interest_answered`, `peer_place_agent`, and the `rt_claims`,
`rt_claim_refusals` and `hosted_agents` topics. A `peer_request_outcome`
inherits the after-write declaration and agent keys of its typed reply.
A `peer_placement_verdict` reply names the `agent` group without an
after-write mark.

Topic frames use their topic's declaration. `hosted_agents` holds the
affected addresses behind preceding RT writes. `placement_view` and
`peer_topic_resync` have neither an after-write mark nor an order group.
The receiver-side wire mark and generalized group hold are tracked in
HIL-2383.

The `source_interest` topic declares state delivery in control, with neither
`afterWrites` nor an order group. A `peer_rt_snapshot_query` takes its place
in the accepting session's source FIFO after the interest picture. The
current control path puts `peer_rt_replica_offer` behind preceding RT
operations of the holder's session. The receiver applies the offer in its
FIFO after those operations and checks that the holder's session still lives.

The mark and the group of every type are in the table of
[Delivery Class Of Every Message](#delivery-class-of-every-message).

**What the mark does not do.** Two things stand next to it and are not it.

An agent that moves between nodes is not kept in order by the mark. The fact
that the old instance stopped leaves its node only after every live node
session answered the RT writes handed to it before (HIL-2108): `ClusterPlacement`
wraps the stop's fact, and `afterRtWritesAnswered()` releases it. A cut or a
replacement of a session's link does not end that wait; the end of the session
does. Whoever ended the session — a send that overflowed the resend buffer, a
sender or the timer that found the disconnect window run out, the restart of
the node, the close of a silent link — the fact leaves on the master's next
pass, not inside that call, and what it raises is reported on the peer server's
connection card. That stays as it is.

One known defect is cured only in part, and the norm says so. Today the word by
which a leader releases a node enters control immediately instead of waiting
behind an RT write, so a slave cut off from its leader can act on the release
without waiting for a large write (recorded as P-1298). The receiver rejects
later Place or Stop commands that carry the released term.

- It may still stand behind a held place or stop of the same leader, because
  all three belong to the group `placement`
  (not in the code yet — HIL-2383).

**Two decisions left to the building leaf.** Each has a default and a line it
must hold.

- The start of a placed agent begins after operation N is read on the receiver
  (not in the code yet — HIL-2383).
- It must keep this: the handler of a marked frame, and what follows from it at
  the worker, never runs ahead of the reading of operation N in the receiving
  master's queue
  (not in the code yet — HIL-2383).

Whether an agent's start reaches the worker later than the write is read — a
synchronous handler against the master's queue — is not settled by reading the
code.

- `peer_rt_replica_offer` takes either the mark or a place in the data lane
  (not in the code yet — HIL-2383).
- It must keep this: an offer of rows is not judged at the receiver before the
  snapshots handed over before it
  (not in the code yet — HIL-2383).

Whether an offer that overtakes the stream breaks the stream's logic is not
checked.

## The Outcome A Sender Is Owed

A sender of a request gets one of five outcomes, exactly once, and each of them
lets it conclude something different:

| Outcome | What the sender may conclude | Status |
|---|---|---|
| `done` | the recipient's handler returned without throwing | today on the peer channel |
| `refused` | the recipient's side said no and named a reason from the closed list below | today on the peer channel |
| `not_delivered` | the recipient certainly never saw the message | today on the peer channel |
| `unknown` | the recipient may have carried out the request | today on the peer channel |
| `expired` | the recipient did not carry it out before its deadline and will not | today on the peer channel |

On the peer channel, the request carries `requestId` and `deadlineAtMs`.
The recipient sends `peer_request_outcome` with the same `requestId`. The
`peer_place_agent`, `peer_stop_agent`, and `peer_agent_restart` frames are
numbered requests with a deadline. A `peer_place_agent` `done` carries the
initial `started` or `failed` status for that exact order. A
`peer_stop_agent` `done` carries `stopped` after the worker and its RT writes
have finished. Both statuses use `peer_agent_status` only as the typed
`reply` of `peer_request_outcome`. Later hosting facts travel in
`hosted_agents`. A restart's `done` means the handler accepted the handoff.
Its command result returns separately in `peer_command_reply`. A
`peer_placement_request` returns its typed
`peer_placement_verdict` in `reply`. A confirmed agent signal can return all
five outcomes. Its refusal carries `reason` and, for `busy`, the worker's
`until` in UTC epoch milliseconds. Other signal outcomes carry only the
request ID and outcome.

A master that relays a held signal to its new placement opens a request to
that node and returns its outcome to the original session, preserving the
refusal reason and the `until` of a busy worker. Delivery continues if the
original session ends.
The sender matches each outcome to its request in the exact `PeerNodeSession`.
Missing session or refused admission means `not_delivered`. If the session ends
before the answer, handoff to a writer distinguishes `unknown` from
`not_delivered` as shown below.

Only a control-lane reply may be nested. The outcome travels as reliable
control and inherits the reply's after-write declaration and order groups.
An agent signal outcome has no nested reply and can leave ahead of queued RT
writes on the return hop.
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

- The recipient checks `deadlineAtMs` when it is ready to handle the request.
  The sender sets this absolute UTC moment from its clock. If the recipient's
  UTC clock has reached it, the recipient answers `expired`. This includes
  time the frame spent waiting for a write or for its ordering mark.
- For a confirmed `peer_signal`, the receiving master keeps one timer for the
  earliest pending peer deadline. If the deadline arrives during dispatch, in
  a hold, or in unwritten worker IPC including recovery, it withdraws that
  exact signal and answers `expired`. Removing a reparked hold also releases
  its payload from the previous release and from suspended discovery. The
  next dispatch portion can then continue with the other holds. The first
  accepted byte of local IPC ends this wait and the worker delivery supplies
  the outcome. An accepted
  relay also ends the wait and passes the next node's outcome back to the
  original peer session.
- In the current implementation the sender has no request-expiry timer.
  P-1642 covers the sender's timer and deadline extension.
- On the peer channel, an unanswered request ends when its captured session
  ends. A dead recipient therefore ends the wait through the session's
  five-second silence limit; a live recipient answers through the request
  outcome.
- The master-worker channel follows the same rule: a worker that started the
  handler before its deadline reports its actual outcome when it returns, and
  no master timer replaces that report.

The choice depends on how far the clocks of two nodes stand apart on a stand;
`framework/backend/Cluster/Clock/ClusterClock.php` is what measures it today.

**When a session ends.** What the session did with a message decides the
outcome:

| What happened to the message | Outcome | Status |
|---|---|---|
| it was never handed to any link | `not_delivered` | reported for each such position in the suffix |
| it was handed to a link at least once and remains unacknowledged | `unknown` | reported for each such position in the suffix |
| it was acknowledged and the request still lacks an answer | `unknown` | reported when its session ends |
| the recipient accepted it and held it for its mark | `unknown` | (not in the code yet — HIL-2383) |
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
| `hold_full` | the master already holds 1,000 frames for this address before their first worker byte | returned through local and peer delivery |
| `busy`, with `until` | the addressed worker's current declaration gives an `until` at or after the unwritten signal's deadline | returned through local and peer delivery |
| `not_leader` | a placement request reaches a node that is not leader for its term or is unavailable; a place/stop host is shutting down, rejects the command's authority/term, or has lost authority for accepted work; an in-place restart sender differs from the host's known leader (restart carries no term) | today |
| `handler_failed` | the handler threw, or the worker received an agent signal without its required wrapper | returned through local and peer delivery |
| `page_connection_closed` | closing a page connection removed the signal from its source wait before its handler could run | returned through local and peer delivery |
| `too_large` | the signal to an agent exceeds the allowed size | supported by the peer outcome frame |

The placement and restart cases in `not_leader` do not change the closed
refusal set for a confirmed `peer_signal`.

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
  framework types that run in every demo — the node log-index report and the
  two viewer leases (`NodeLogIndexSignalData`, `DaemonPictureWatchSignalData`,
  `LogsIndexWatchSignalData`) — are `unconfirmed`.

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

`peer_signal` carries that permission in the optional boolean
`actionRefusalAllowed`, written only when true. A receiving node also needs
the original browser's confirmed peer session to return a proven refusal.
The return rides the existing addressed browser channel (`WS_USER` in
`peer_client_signal`) for the original connection and request. Without the
permission, the browser keeps its usual wait.
Upload initialization and cancellation keep their separate delivery handling.

Closing a worker IPC settles the actions still waiting for its RT turn. The
link keeps a place in the shared address capacity up to the byte writer, and
keeps the original reply only when the route permits it. The link retires its
position before scheduling the refusal.
When a receiving node relays a held action to a new placement, the outgoing
peer session carries the original permission and owns the refusal while its
RT turn or numbered position has yet to reach a writer. Graceful shutdown
allows a proven refusal to drain within its usual deadline, through cleanup
and until the return is first offered to the original session's available
writer. Losing the return path during shutdown releases that obligation.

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

**Lifecycle orders.** A repeat start reports `agent_started` once the
instance has completed startup, including its RT registration. A repeat that
arrives during startup awaits the original start's report. A refused first
start reports `agent_start_failed`. If startup fails after the instance
takes its claims, the worker exits through ordinary cleanup and the master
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

**The pulse and the allowance.** After 10 seconds without a frame the master
asks the worker for a pong. It keeps one question outstanding. Any complete
incoming frame proves life on its first read, including a frame held for RT.

- The channel has a pulse both ways, and a worker silent for 60 seconds is sent
  SIGTERM, then SIGKILL 5 seconds later if it is still running, and is replaced.
  A master that observes its timer more than 5 seconds late restarts the silence
  count. Once it has sent SIGTERM the escalation deadline stands.
- An agent that is about to be silent longer declares the long operation and
  the moment it ends; inside that time its silence is not counted, and after
  the declared moment the same 60 seconds run.
- The declaration is explicit, in one place in the code, and open to a
  monopolistic agent and an ordinary one alike; nothing extends it, because any
  fresh frame from the worker clears the declaration. Until that frame or the
  close, the master offers the worker no new agent.

The numbers are the ones the container watchdog already holds the master to:
`MasterHeartbeat::STALE_SECONDS` and `MasterHeartbeat::STOP_GRACE_SECONDS`.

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
- The master holds up to 1,000 frames per agent address across placement and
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
  `agents` list is a fact about this node. `failures` is required and is
  empty when there are no open errors.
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
  and deltas follow the relevant RT writes. A full picture waits for the
  older local stops and their writes to finish. Its address order includes
  current entries and failures as well as addresses dropped since the
  recipient's previous copy. A later signal or order for such an address
  waits behind the removal or the snapshot that covers it.
- The master holds failures across session changes and without subscribers.
  It clears each failure once a fresh authoritative `placement_view` (the
  published original on the leader) records `Failed` for the same host,
  placement ID and reason, or records a newer `Started` placement with
  worker confirmation that rules out rollback. A pending replacement,
  absence, receipt, timer or superseded leader leaves the failure open.
  The master publishes one `clearFailure` per confirmed removal. Clearing
  the publication leaves the recorded diagnosis and retry intact.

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
correcting snapshot, including after a deferred RT turn. The exact session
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

For Stop, the leader keeps an address-specific debt for the exact host,
`stopId` and `placementId`. On a fresh session it replays only the still
owned, unsettled debt as an ordinary `peer_stop_agent` request with a new
request ID and deadline and the same stop and placement IDs. A dependent
Stop follows the refusal that orders it. The host can reuse the existing
local stop and returns `done(stopped)` after the worker and RT writes finish.
The outcome and the hosted fact may arrive in either order. The first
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

The shared agent hold has a capacity of 1,000 frames per address, set by
`AgentSignalHolds::MAX_HELD_PER_AGENT`. It includes recovery and confirmed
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
- **Order group** — `agent`, `placement` or none.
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
- The **`after`** and **Order group** columns hold once the mark replaces
  today's list; a type that names a group and carries no mark is never held by
  itself, it waits behind a held frame of its group
  (not in the code yet — HIL-2383).
- `peer_signal`, `peer_client_signal` and `peer_client_fanout` select their
  class from the signal they carry through `frameDelivery()`.
- The handshake and the keepalive of a link stay below the session, which
  numbers none of their frames and carries none of them over to another link.

The session's RT stream holds the marked frames, including
`peer_rt_replica_offer`, until their preceding writes reach a final part or skip.
Topic frames use their topic's after-write declaration. Membership takes
a control position immediately. The freeze topic keeps its ordered turn
so protected-mode messages can follow the version that enables them.
A verdict follows a waiting frame that names the same agent.
`agentIdsOf()` names the agent in ordinary signals, Place, Stop, Restart,
placement requests and placement replies, including a nested status.
An outcome with a typed reply inherits that reply's after-write order and
agent keys. A hosted snapshot or change holds affected addresses, including
addresses it removes. An RT refusal snapshot or change holds the order of
every agent in its list. Both refusal frames
follow preceding RT writes and the membership for their term. The order
holds while the session has no writer. If a refusal misses its position
when its turn comes, the exact session ends and discards its dependent
turns. Placement counts a dependent Stop as sent once the Stop acquires
its session position, so an unsent order remains eligible for replay.
A Stop follows pending topic turns that hold its address. Pass, admission
and circle follow the ordered topic turns. A freeze window broadcast waits
in the publisher even while the preceding verifying version is still owed
a visit on its exact recipient session.

A closed freeze intent takes its position in the initiator's session before
the leader assigns ready. Admission into the RT FIFO can precede numbering.
Window broadcasts check the exact session, term, generation and phase both on
the publisher's visit and at numbering, including between writers. Rights
updates within the same window preserve that authority. A full window's circle
can follow its generation from closed active into verifying. Numbered frames
remain in the session's replay tail. The sender checks the positioned intent and
its current authority before assigning ready. The recipient retains ready until
it has applied the closed target for its live request. A recovered barrier
provides closure for a live request in the new
term. A request lost with the previous authority receives no ready from
recovery.

| Type | Today | Class | Lane | `after` | Order group | Built by |
|---|---|---|---|---|---|---|
| **Link** | | | | | | |
| `peer_hello` | the handshake stalls, 5 s of silence closes the link, and it is dialed again | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_welcome` | as `peer_hello`. It carries the accepting node's verdict on the link in `keepNew` | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_session_ack` | the next acknowledgment covers it | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_ping` | another ping follows a second later; 5 s of silence closes the link | `unguaranteed`, below the session | `control` | no | — | today |
| `peer_pong` | as `peer_ping`: any byte from the peer counts as heard | `unguaranteed`, below the session | `control` | no | — | today |
| **Election** | | | | | | |
| `peer_request_vote` | the candidate campaigns again after its timeout of 1.5–3 s | `unguaranteed` | `control` | no | — | today |
| `peer_vote_reply` | as `peer_request_vote` | `unguaranteed` | `control` | no | — | today |
| `peer_heartbeat` | the next heartbeat follows 0.5 s later | `unguaranteed` | `control` | no | — | today |
| **Clock** | | | | | | |
| `peer_clock_probe` | the series of exchanges stands until the next thing that starts one | `unguaranteed` | `control` | no | — | today |
| `peer_clock_reply` | as `peer_clock_probe` | `unguaranteed` | `control` | no | — | today |
| **Topics** | | | | | | |
| `peer_topic_snapshot` | opens a fresh session with the owner's current version and whole picture. For `hosted_agents` and `placement_view` also repairs the live session | `state` | `control` | by topic, yes for RT claims, RT claim refusals and hosted agents | by topic, `placement` for membership, `agent` for RT claim refusals and hosted agents, `protected_mode` for freeze | topic publishers |
| `peer_topic_change` | each recipient session receives consecutive subsequent versions, including across a writer change. A missed placement topic version is covered by a correcting snapshot | `state` | `control` | by topic, as for the snapshot | by topic, as for the snapshot | topic publishers |
| `peer_topic_resync` | requests the current snapshot for `hosted_agents` or `placement_view` on the exact live session | `reliable` | `control` | no | — | placement topic reader |
| **Placement** | | | | | | |
| `peer_place_agent` | a numbered request with a deadline. `done` carries the first `started` or `failed` status for its exact order | `request` | `control` | yes | `agent`, `placement` | today |
| `peer_stop_agent` | a numbered request with a deadline. `done` carries `stopped` after worker and RT writes finish. A fresh session replays only outstanding exact Stops | `request` | `control` | no | `agent`, `placement` | today |
| `peer_agent_restart` | a numbered request with a deadline. `done` means handoff, and the command result follows in `peer_command_reply` | `request` | `control` | no | `agent`, `placement` | today |
| `peer_agent_status` | only the typed reply to Place or Stop inside `peer_request_outcome` | `request` reply, carried by reliable `peer_request_outcome` | `control` | yes | `agent` | Place and Stop handlers |
| `peer_placement_request` | after an outcome without a valid placement reply, the address pauses for 5 s; a placement fact wakes it sooner | `request`, through the peer request mechanism | `control` | no | `agent` | today |
| `peer_request_outcome` | one outcome for one request; `done` may carry a typed control-lane reply | `reliable` | `control` | from the reply | from the reply | today |
| `peer_placement_verdict` | returned as the typed reply to `peer_placement_request` | `request` reply, carried by reliable `peer_request_outcome` | `control` | no | `agent` | today |
| **Signals, replies, connections and uploads** | | | | | | |
| `peer_signal` | a confirmed agent signal returns its delivery outcome; an unconfirmed signal has no outcome. An unwritten position can refuse a waiting subscription, command or HTTP request. Proven non-delivery of a single-destination browser action can return `action_error`; the receiver needs `actionRefusalAllowed: true` and the original browser session. Possible delivery without a result leaves the usual browser wait | of the signal: `request` when `confirmed`, `unguaranteed` when `unconfirmed` | `control` | yes | `agent` | today |
| `peer_signal`, the portion of an upload | unacknowledged portions replay on a replacement link within the same session | `reliable`, inside the upload's stream | `data` | no | — | today |
| `peer_client_signal` | confirmed frames can wait in the peer session; an unconfirmed frame uses only the active connection and may be lost. A missed browser action response can time out even when the action ran | of the signal: `reliable` when `confirmed`, with no outcome to the agent; `unguaranteed` when `unconfirmed` | `control` | no | — | today |
| `peer_client_fanout` | confirmed frames can wait in the peer session; an unconfirmed frame uses only the active connection and may be lost. Neither class reports browser delivery to the agent | of the signal: `reliable` when `confirmed`, with no outcome to the agent; `unguaranteed` when `unconfirmed` | `control` | no | — | today |
| `peer_http_reply` | the HTTP client waits out its own timeout, and the agent's work may have been done | `reliable` | `control` | no | — | today |
| `peer_command_reply` | the command's caller gives up after 15 s, and the operation may have run | `reliable` | `control` | yes | — | today |
| `peer_connection_drop` | the tab of a replaced browser session stays open on that node until its socket closes | `state` — part of browser connections | `control` | no | — | (not in the code yet — HIL-2385) |
| `peer_group_leave_all` | that node keeps the connection in the previous person's groups and keeps sending it their fan-outs | `state` — part of browser connections | `control` | no | — | (not in the code yet — HIL-2385) |
| `peer_page_access_reassess` | pages on that node keep showing what the person may no longer see until something else re-decides them | `state` — part of browser connections | `control` | yes | — | (not in the code yet — HIL-2385) |
| `peer_upload_reserve` | `request`, correlated by the upload itself | `data` | no | — | today |
| `peer_upload_granted` | `reliable`, inside the upload's stream | `data` | no | — | today |
| `peer_upload_accepted` | `reliable`, inside the upload's stream | `data` | no | — | today |
| `peer_upload_release` | `reliable`, inside the upload's stream | `data` | no | — | today |
| **RT** | | | | | | |
| `peer_rt_sync_stream` | lost only with its session: a cut or a replacement of the link loses nothing, as the stream sends again what went out unanswered; an operation the session ended on marks the origin's rows stale, and the next session hands snapshots over. A cut leaves the session and its accepted interest in place | `reliable`, by the stream's own positions and answers | `data` | no | — | today |
| `peer_rt_snapshot_query` | `nodeId` and `collectionKeys` ask for rows after the asker's interest picture is applied on the exact session | `state` — what a node reads | `control` | no | — | today |
| `peer_rt_snapshot_request` | `nodeId`, `collectionKey` and `repairId` address the repair on the exact session. A refusal leaves the row marks in place | `state` — what a node reads | `control` | no | — | today |
| `peer_rt_replica_offer` | `originNodeId`, `collectionKey` and `rows` carry the holder's offer behind the RT operations of its exact session | `state` — what a node reads | `control` today, or `data` | yes in `control` | — | today; the choice of mark or data lane (not in the code yet — HIL-2383) |
| **Source interest** | | | | | | |
| `peer_topic_snapshot` and `peer_topic_change` for `source_interest` | a new session starts with the whole picture. Consecutive versions replace `rtCollections` and `dbCollections` together. A gap makes the copy stale and withdraws its filter | `state` — what a node reads | `control` | no | — | today |
| `peer_source_interest_answered` | `nodeId` with `version` and `refusedCollections`, or `nodeId` with `repairId` and `refused`, reports the exact session's disposition after its snapshots | `state` — what a node reads | `control` | yes | — | today |
| **DB** | | | | | | |
| `peer_db_sync` | session delivery. Copies are re-read after the first handshake that completes the session's hand-overs. A matching live session retains the fact across a cut. A keyed fact skips a peer whose interest was cleared | `reliable` | `control` | no | — | today |
| `peer_db_rehydrate` | the barrier is incomplete after its 30 s, the node stays fully frozen, and a person decides | `request`, with a deadline of its own | `control` | no | — | today |
| `peer_db_rehydrated` | as `peer_db_rehydrate` | `request`, with a deadline of its own | `control` | no | — | today |
| **Freeze** | | | | | | |
| `peer_protected_mode_enable` | no freeze starts, and the initiator gives up at its own deadline | `request` | `control` | no | — | (not in the code yet — HIL-2381) |
| `peer_protected_mode_disable` | the freeze stays until the watchdog's alert, 600 s later, brings a person | `request` | `control` | no | — | (not in the code yet — HIL-2381) |
| `peer_protected_mode_ready` | the operation never starts, and the initiator waits out its own deadline | `request` — the answer to enable | `control` | no | — | (not in the code yet — HIL-2381) |
| `peer_protected_mode_refused` | the initiator waits out its own deadline | `request` — the answer to enable | `control` | no | — | (not in the code yet — HIL-2381) |
| `peer_protected_mode_verify` | a lost request leaves the leader on its current phase | `state` — the window, part of the freeze | `control` | no | — | (not in the code yet — HIL-2380) |
| `peer_protected_mode_progress` | the next mark of progress replaces it | `state` — the window, part of the freeze | `control` | no | — | (not in the code yet — HIL-2380) |
| `peer_protected_mode_pass` | a verifier on that node is refused until a new code is issued | `state` — the window, part of the freeze | `control` | no | — | (not in the code yet — HIL-2380) |
| `peer_protected_mode_admit` | the verifier is not admitted on that node | `state` — the window, part of the freeze | `control` | no | — | (not in the code yet — HIL-2380) |
| `peer_protected_mode_circle` | that node does not know the circle of verifiers | `state` — the window, part of the freeze | `control` | no | — | (not in the code yet — HIL-2380) |
| `peer_protected_mode_refreeze` | the window never closes, and the operator's command times out | `state` — the window, part of the freeze | `control` | no | — | (not in the code yet — HIL-2380) |
| `peer_protected_mode_node_report` | the next report follows within 5 s | `unguaranteed` | `control` | no | — | today |

Why a row stands as it does, where the row itself does not say:

- **The mark follows a read of RT at the receiver.** A signal is handled by an
  agent that reads what the sender wrote before it. Told that an agent
  stopped, or that a node hosts less, the leader places the agent anew.
  The typed status reply and the `hosted_agents` facts follow that node's
  writes. `peer_place_agent` starts an instance that reads and writes the
  rows its predecessor wrote on the sending node. The leader drops a claim
  a node no longer reports, so the `rt_claims` topic is read behind the node's
  writes. The caller of a command acts on `peer_command_reply`, so what the
  answering agent wrote before it is applied first. Workers
  re-decide `peer_page_access_reassess` against their RT copy, where who is
  behind a connection is a row. A node takes `peer_source_interest_answered`
  as the disposition of an exact interest version or repair after its
  snapshots. An offer also follows the holder's RT operations in the current
  queue. Its `originNodeId` identifies the writer of the rows, while the
  holder's session owns the offer and its place in the queue.
- **Membership uses the placement group.** A release takes its place among
  the same leader's orders so an earlier order cannot restore the authority
  it ended. A nested `peer_placement_verdict` keeps its place among frames
  naming the same agent, since it updates routing hints or refuses held
  signals.
- **A stop and a restart carry no mark and name both groups.** Neither is read
  against a write, and neither may overtake a frame that names the same agent
  or an earlier order of the same leader.
- **`rt_claims` and `placement_view` name no group.** A node's claims
  describe its local ownership. The leader's view replaces a projection
  and does not settle a particular Place or Stop request.
- **`peer_command_reply` names no group**: it answers a console's caller, not
  an agent.
- **`peer_rt_sync_stream` and the upload family are reliable without the
  control stream's `seq` and `ack`**: each is an ordered stream with its own
  positions. The RT stream's position is the revision an operation was taken
  under; the upload family carries `uploadSeq` and `uploadAck`.
- **`peer_db_sync` is `reliable`, not a topic**: the base of a cached row is
  the database, and a node that may have missed a change reads the row again.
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
| `worker_pong` | answers the master on the same link | `unguaranteed` | |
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
| **Signals to agents, master to worker** | | | |
| `daemon_agent_message` | for a confirmed delivery, first byte accepted and no report before close gives `unknown`; an unwritten confirmed signal goes through local recovery. An unconfirmed signal keeps its address position until the first byte, has no `deliveryId` or outcome, and is not replayed to a replacement worker connection | `request` for a confirmed agent signal | today |
| `daemon_agent_signal_outcome` | lost with the sender's worker connection | `reliable` | carries the original `sendId`, `agentId`, `signalName` and one of `done`, `refused`, `expired`, `not_delivered` or `unknown`. Only `refused` has a reason and only `busy` has `until`. The master omits `addressee` only for an unrouted `refused/no_agent` or a `not_delivered` before address resolution |
| `protected_mode_ready` | the agent that asked for the freeze waits out its own deadline | `request` — the outcome of the freeze request | (not in the code yet — HIL-2381) |
| `protected_mode_refused` | as `protected_mode_ready` | `request` — the outcome of the freeze request | (not in the code yet — HIL-2381) |
| **Signal outcome, worker to master** | | | |
| `worker_agent_signal_outcome` | a complete report settles its delivery on this connection before EOF | `reliable` | today |
| **Signals from agents, worker to master** | | | |
| `agent_message` | lost with the worker process, and nobody is told: what its agents queued and the worker had not written is gone | `reliable` | today: carries the worker-local `sendId`; confirmed outcomes return in `daemon_agent_signal_outcome`, unconfirmed sends have none |
| `group_join` | lost with the worker process | `reliable` | today |
| `group_leave_all` | lost with the worker process; the master also sends it on to its other workers | `reliable` | today |
| `page_access_reassess_user` | lost with the worker process; the master also sends it on to every worker | `reliable` | today |
| `page_access_reassess_connections` | as `page_access_reassess_user` | `reliable` | today |
| `worker_agent_restart_request` | lost with the worker process | `reliable` | today |
| `worker_protected_mode_enable` | lost with the worker process; a master with no freeze switch ignores it | `request` | (not in the code yet — HIL-2381) |
| `worker_protected_mode_disable` | as `worker_protected_mode_enable` | `request` | (not in the code yet — HIL-2381) |
| `worker_protected_mode_verify` | as `worker_protected_mode_enable` | `request` | (not in the code yet — HIL-2380) |
| `worker_protected_mode_progress` | as `worker_protected_mode_enable` | `request` | (not in the code yet — HIL-2380) |
| `worker_protected_mode_pass` | as `worker_protected_mode_enable` | `request` | (not in the code yet — HIL-2380) |
| `worker_protected_mode_circle` | as `worker_protected_mode_enable` | `request` | (not in the code yet — HIL-2380) |
| `worker_protected_mode_refreeze` | as `worker_protected_mode_enable` | `request` | (not in the code yet — HIL-2380) |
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
- **Large control payloads occupy the lane and the session window.** A single
  numbered payload that fits within the 64 MiB session window but exceeds the
  8 MiB write buffer (`PeerLink::MAX_WRITE_BUFFER_BYTES`) is staged and sent in
  portions by `PeerLink::stageRange()` and `fillOutboundBuffer()`. A single
  numbered payload larger than the 64 MiB window ends the session with
  `ResendBufferFull`, even when the window is empty. `PeerServer::onSessionEnded()`
  removes the active link, and `PeerServer::departNode()` marks the node offline.
  Separately, the peer's inbound unread-buffer guard is 1 GiB in
  `JsonFrameCursor::complete()`. The behavior of heavy HTTP replies, client
  fan-out, connection snapshots, and DB sync remains open here.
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

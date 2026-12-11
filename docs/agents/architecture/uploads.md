# Uploads: Receiving A File Over frame_binary

Read this before accepting a file from a browser in a project, declaring an
upload target, adding a check to one, reading a received upload as its
consumer, or changing what travels on the wire while a file is sent. The
machinery is `framework/backend/Files/Upload/`; the rows are the runtime
collection `hilosUploads`.

## Core Rule

A project receives files by declaring `HilosFeature::UPLOADS`, registering the
uploads agent pair, and naming its upload targets in `Hilos::UPLOAD_TARGETS`.
Nothing else writes an upload: `UploadsAgent` (`hilos_uploads`) is the one
truth source of `hilosUploads`, every other process reads its replica, and a
consumer takes a complete upload's file from there.

An upload lives on the **connection**, not on a page. The two upload actions
are the agent's own (`AGENT_ACTIONS`), and every `frame_binary` frame of a
project that declares the feature goes to the agent whatever page is open, so a
navigation inside the application does not cut an upload.

Do not add a page that routes `frame_binary` in a project that declares
`UPLOADS`: the frame is routed by type, and the activation validator refuses
the pair by the page's name. A project keeps one kind of upload — the chat
gave up its page upload for this feature (HIL-144) and is its first consumer,
with the one target `chat_attachment`
(`demo/chat/backend/Files/ChatAttachmentUploadTarget.php`).

## Activation

```php
protected const array FEATURES = [HilosFeature::UPLOADS /* , ... */];

public const array UPLOAD_TARGETS = [
    'gallery' => GalleryUploadTarget::class,
];

public const array AGENTS = [
    UploadsAgent::AGENT_TYPE => [
        AgentRegistryKey::WORKER => UploadsAgent::class,
        AgentRegistryKey::DAEMON => UploadsAgentDaemon::class,
        AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
    ],
];
```

There is nothing to subclass: a project's only say is its targets. The start
refuses the feature without the agent pair (and the pair without the feature),
without a target, with a target that does not extend `AbstractUploadTarget`,
with targets but no feature, beside a page routing `frame_binary`, and when the
FS context configures no tmp directory — chunks are kept there. Tmp is the
cluster's, so the library and a project's check read a complete upload from any
node ([filesystem.md](filesystem.md)).

Activation also requires the `UploadsSettingsCatalog` fragment in the project's
settings catalog, the shared `hilos_settings_library` agent pair, and the
project's presence source (`UploadsFeature::requirements()`). The catalog
declares `uploads.memory_pool_bytes`: a positive integer, default
2,147,483,648 bytes (2 GiB). It applies separately to each node's daemon and
all of its workers, shared across connections and people. It limits raw bytes
in flight, independently of a target's `maxBytes()` or the disk storage limit.

## Targets And Checks

A target (`AbstractUploadTarget`) is the policy of one kind of file:
`maxBytes()`, `accessLevel()` (a `PageAccessLevel`: `PUBLIC`, `AUTHENTICATED`
or `ADMIN`) and `visibility()` — no defaults: an action says out loud who may
perform it — and optionally `acceptedMimeTypes()` (exact types or `image/*`
masks; empty accepts any), `sniffsContent()` and `extraChecks()`.
`visibility()` declares who may read a published file of this type, such as
`FileVisibility::OWNER` for a private gallery. Publication cannot choose a
different audience for the same target. A project target name beginning with
`hilos_` is refused at startup; that prefix belongs to framework targets.
`Hilos::uploadTargets()` combines project and enabled framework targets.

The uploads agent judges a target's level the way the page gate judges a page
(`PageAccessGate::verdict()`), without the freeze, which the dispatcher has
already judged: `PUBLIC` asks nothing, `AUTHENTICATED` wants a signed-in
connection, and `ADMIN` is judged as an admin page. A declaration is judged by
every level; a cancel only by `ADMIN`, since after a sign-out the browser
cancels uploads the server already takes for a guest's. With the admin view mode on
([admin-view-mode.md](admin-view-mode.md)), a viewer — a guest too — is refused
403 `view_mode` with the server's sentence (`ActionViewModeException`); with it
off, a guest is refused 401 (`ActionUnauthorizedException`) and a person who
does not act as an administrator 403 `forbidden` (`ActionForbiddenException`).
The viewer question is `BrowserContext::isAdminViewModeViewer()`, the one the
page gate asks; the agent does not read the mode itself.

`assertBrowserMutationAllowed(string $acceptKey, string $clientUploadId): void`
lets a target refuse browser init or cancel with `ValidationException`. Init
asks the declared target and, when replacing an upload of another target, its
**existing** target too; cancel asks the existing target. Each target's hook is
asked after its access level, where one is judged, has let the connection in:
"only an administrator" is declared by the `ADMIN` level, not by this hook. All guards run before
deleting an existing row or file. Init is guarded even when no upload remains,
so internal cleanup cannot allow a held id to be reintroduced. The default
permits mutation. A consumer's policy reads its runtime View collection; the
connections collection is already held process-wide. Internal handover, expiry,
connection cleanup and agent start/stop do not call this browser-only guard.

Every check implements `UploadCheckInterface`: `checkDeclared()` judges the
declaration before any byte is accepted, `checkReceived()` the whole file
before the upload completes; a check with nothing to say at one moment answers
null there. The agent runs them in this order and the first refusal wins:

1. `SizeLimitCheck` — empty file, or above `maxBytes()`, asked of the target
   on every declaration: a limit read from a setting follows an
   administrator's change at once (the chat's `chat_attachment_max_file_bytes`);
2. `DeclaredMimeCheck` — a type that is not `type/subtype` after
   `UploadMime::normalize()`, or one outside a non-empty list;
3. `StorageLimitCheck` — only where the project declares `FILES`: the
   registry's files, every upload holding a file on any connection, and the
   declared size together exceed the setting `files.max_total_bytes`
   (`storage_limit`, `Storage limit would be exceeded`). Zero or less — the
   default — is no limit, and the setting is read on every declaration. Judged
   on the declaration alone: from then on the place is reserved. Two limits of
   it are known and left as they are:
   - *the files in flight.* On publication the uploads agent drops the upload's
     row before the files library writes the registry row, and for that moment
     nobody counts the file; a declaration in that window may take the storage
     past `files.max_total_bytes` by the files in flight. Come back when the
     limit becomes a quota somebody pays for — and decide then who holds the
     running sum as well: who holds the reservation and who holds the sum is
     one question;
   - *the price.* With the limit on, every declaration runs `SELECT SUM(size)`
     over `hilos_file` and `hilos_file_variant` and walks every upload, in the
     one process of the uploads agent. Come back with the first project that
     keeps a large registry. With the limit at zero there is no query at all;
4. `AllowedContentCheck` — only for a sniffing target with a list: the type
   read from the content is outside it;
5. the target's `extraChecks()`, in their order.

The framework ships one check for `extraChecks()`, off until a target adds it:

```php
public function extraChecks(): array
{
    return [new DuplicateContentCheck()];
}
```

`DuplicateContentCheck` fails a received file whose fingerprint the same person
already keeps — in a bound file of the registry
([files-registry.md](files-registry.md)) or in another complete upload of
theirs on any connection — with `duplicate_content`, `This file is already
uploaded`. Only the same person: a refusal over somebody else's file would tell
a stranger that such a file is kept. Only bound files: a row published but not
bound — the sending fell through, and the row waits for the sweeper
(`files.unbound_ttl_hours`, 24 by default) — is a file the person sees nowhere,
and a refusal over it is worse than a missed duplicate.

A guest's upload is not judged on arrival: a guest owns nothing to compare
with. Its draft is judged when it is published after the guest signed in — the
uploads agent asks the check again, for the person signed in now, and a match
refuses the whole request ([files-registry.md](files-registry.md),
*Publishing*). Two guest drafts of the same content in one request both pass:
neither is that person's yet when the other is judged.

The check reads the registry, so a project without `FILES` cannot create it,
and the uploads agent, which creates its checks when it starts, does not start.

A declared type that differs from the detected one is not a refusal by itself:
browsers declare `application/octet-stream` for everything they do not know.

## Consumer Holds

A consumer that needs the original bytes unchanged across several checks captures
`hilosUploads->snapshotForConnection($acceptKey, $clientUploadIds)`. The immutable
`UploadSnapshotCollection` carries ordered `(clientUploadId, tmpIndex, contentHash)`
identities, without paths or bytes. Admit the intended target and person before
opening a moderation check with that snapshot. The check's first request id becomes
its `uploadHoldId`; later stages keep the full group, token and original deadline.

The check itself requests the hold. The uploads owner reads checks only when
`MODERATION` is enabled, validates the entire group against its own complete,
fresh rows and their person, then writes each upload's `uploadHoldId` and fixed
`uploadHoldDeadlineAt`. A mismatch grants no marks and never refreshes the
expected incarnation. A bounded recovery walk retries existing requests. The
owner refuses browser init, cancel and cross-target replacement of an active hold
before any destructive change, independently of a target's replica-based policy.
Complete uploads still accept no chunks. Internal cleanup keeps its ordinary path.

Removing a check does not release the group: it is also the boundary between
stages. The consumer settles the final outcome with the internal agent signal
`HILOS_UPLOAD_HOLD_SETTLE`, carrying `UploadHoldSettleSignalData`:
`{acceptKey, uploadHoldId, outcome}`. Every field is required; `outcome` is
`UploadHoldOutcome::APPROVED` or `RELEASED`, serialized as `approved` or `released`.
Approval marks only matching active holds as `uploadHoldApproved`. Release and
expiry clear the deadline and approval, retaining the token as a tombstone.
Repeating that token cannot revive it; a fresh attempt may hold the bytes again.
A late release for a different token changes nothing.

`AbstractUploadTarget::requiresUploadHoldForPublication()` defaults to false.
An opted-in target requires every requested upload to remain complete, held by
one nonempty token, before its deadline, and finally approved. The authoritative
gate is in the uploads owner's handover handler, before descriptors or row
deletion. The consumer queues approval before the publication request on its
ordinary FIFO channel. Missing, delayed or lost approval refuses handover.
The optional hold token follows the publication request, files-library request
and reply. Consumers that have no hold omit it. Restart still drops
all uploads and their files; holds promise no recovery of those bytes or of a
publication response lost after handover.

## Declaring, Refusing, Sending

`hilos_upload_init {target, clientUploadId, filename, mimeType, size}` requires
a non-empty string `requestId` in the browser action envelope. A missing,
empty or non-string id gets an `action_error` on the same connection without
correlation, before the action is routed or any row, file or upload slot is
created. Success accepts the declaration. A nonempty file then needs upload
credit before any chunks are sent. The owner refuses a routed declaration,
with no new row left behind, in this order: a malformed payload (the reader: an id outside
1–64 of `[A-Za-z0-9_-]`, an empty or over-255-character name once its path is
cut, a negative size); a look-only state (a view-only takeover, a freeze) — the
action does not only read; an unknown target; the target's access level: a viewer
of the admin view mode on an `ADMIN` target (403 `view_mode`), an anonymous
connection on an `AUTHENTICATED` or `ADMIN` target (401), a non-admin on an
`ADMIN` target (403 `forbidden`); the same id still ready or uploading; an active
owner hold; the declared target's browser mutation guard, and when an upload of
another target is replaced, that target's access level and then its guard (a failed
or complete upload is replaced with its file only after all of them permit it); sixteen
uploads holding a file on the connection; a target check; a tmp file that cannot be created.

`hilos_upload_cancel` of an upload the connection still has is judged by the
access level only when that upload's target is `ADMIN`: the same three refusals
as above (403 `view_mode`, 401, 403 `forbidden`). The connection cancels an
upload of an `AUTHENTICATED` or `PUBLIC` target on its own, whoever it is now:
on a sign-out the browser cancels every upload it declared, and the server
already takes that connection for a guest. Then, for every level, the owner
hold and the target's guard judge it. A cancel of an upload that is gone has
nothing to judge and succeeds.

Every chunk is a signed `frame_binary` frame (`UploadFrame`):

```
[1 byte L = 1..64][L bytes clientUploadId][file bytes]
```

A frame without a readable signature, or naming no ready/uploading upload of
its connection, is dropped with a debug line and creates nothing. More bytes
than declared fail the upload `size_overflow`; an append that fails,
`write_error`. Exactly the declared size first strips supported picture
metadata (below), then writes onto the row, in one write, the fingerprint of
the bytes that remain (`contentHash`, sha256 counted while the chunks arrived
if no bytes changed) and, for a sniffing target, the type read from the head
of the file with libmagic; then the received checks run, and the upload
completes or fails with the refusing check's code (`content_mismatch`,
`duplicate_content`, `storage_error` when the file cannot be read back, or a
project check's own).

Phases: `ready → uploading → complete | failed` (`UploadPhase`). A failed upload
keeps its row to say why and has no file; a complete one keeps its file in the
tmp directory until it is published into the files registry or goes.

## The Raw-Byte Pool

`DaemonManager` owns one `UploadMemoryMaster` and its `UploadMemoryPool`.
The ledger is private to that master process and its live channels: workers
and peers report facts, never read or mutate the object. Its metadata dies
with the daemon and the queues it accounts for. This is process-private
transport state under [framework-first.md](../framework-first.md), not a
second shared upload store. `Hilos::$rt->hilosUploads` remains the uploads
agent's replicated FSM and throttled progress; it cannot be an exact
pre-queue byte counter. See [What The Browser Sees](#what-the-browser-sees).

`UploadMemorySettingsReporter` reads the ordinary settings accessor on worker
passes, on registration and after relevant source changes, and reports only a
changed value on that channel (`worker_upload_settings`). It waits until the
accessor and settings source are ready. The master starts with no capacity and does no
DB work to obtain the setting: new grants wait for that report while other
traffic continues. An increase wakes capacity waiters. A decrease does not
revoke an issued window or discard bytes; `usedBytes` may temporarily exceed
the new limit, with no new grants until capacity becomes available.

The socket's master keeps each tracked init by request id, including a repeat
for the same file. Each request occupies one of the connection's open-upload
slots until its result or disconnection. If two successful openings still
need ordering, the original request slot also holds the file check. A full
connection refuses the next request. The outbound peer session charges the
request's bytes until its action result or session end. A late result from the uploads agent can still
reach the socket through a placement relay or a replacement session.

On success the uploads agent echoes the request id and carries the new file's
`uploadTmpIndex` in the internal signal metadata. The browser receives its
ordinary action result. For a known successor the socket master retires the
previous window and admits its READY before its success. A refusal frees its
own request and preserves the previous window.

An older request can execute last after a placement wait. When the socket
master cannot order two successes, it delivers the addressed success once,
with the original request id, and holds the READY and one early credit demand.
After both that success and the end of the competing opening, the master
sends `hilos_upload_owner_check` to the confirmed uploads worker. The request
names the socket, original request, client file and exact temporary file.
The worker reads its own receiving row and returns
`hilos_upload_owner_check_result` with the attempt id and its verdict.

The socket master captures the continuous placement and the exact peer
session. The serving master binds the read on its worker IPC to its roster
entry, worker connection and placement. It checks all three and the actual
replying IPC before returning the original attempt id to the socket master.
Both directions use a confirmed peer signal. The socket master joins the
worker's verdict with completion of the original request on its session.
An accepting result releases READY and the first credit from offset zero
under their socket-write guards. Confirmed absence finishes the waiting file
as `failed` with `interrupted`. An expired read or a lost session or
assignment supplies no verdict. A normal replica repair can supply a file
row for the credit ledger. It cannot answer this read.

The master identifies the declaration from its committed Create with the
original socket and request id, or from a fresh receiving row whose temporary
file matches the owner's success. The row can arrive first in a snapshot.
The credit request waits through the previous row and its deletion, even
when both files have the same size. Its first window starts at byte zero.
A snapshot followed by a Delete can identify the ended file even if its
success arrives later. Live file labels stay with the socket until demand,
replacement or completion. Cycling the history of finished ids leaves
those labels available.

A READY shared by several possible requests waits for an identifying fact.
An original Create ordered after the competing file's removal on the same
owner stream can identify its READY before the associated success. Progress
and completion on a reused id follow the fresh phase and byte count of the
identified file. A late state from the former owner cannot close the new
window.

The browser requests its full declared file size once, after init succeeds.
The master validates the demand against the live upload and its placement.
Waiting holds metadata, not an unreserved file payload. Local demands take
FIFO turns: a turn reserves whatever fits, even one byte, up to the whole
remaining file, and an unfinished upload rejoins the tail after publication.
A file larger than the pool advances through successive windows. Publication
turns the reservation into cumulative browser permission; it does not allocate
another copy of the reserved bytes. The exact JSON and offset rules are in
[wire-protocol.md](../frontend/wire-protocol.md#upload-credit).

The ledger's `usedBytes` is the sum of unpublished holds, unused issued
permission and accepted bytes pending processing or discard. On admission,
unused permission becomes an accepted portion with a distinct receipt; this
transition does not change `usedBytes`. Once the WebSocket parser knows a
signed upload's id and physical-frame length, it conservatively admits the
**full declared raw portion of that physical frame before waiting for its
tail**. Re-reading incomplete input does not charge twice. Fragmented input
accumulates these obligations and coalesces them into one logical-message
receipt without adding a second charge. Cancellation cannot release admitted
incomplete input while its parser still retains it. Admission precedes routing
or serialization into a worker/peer queue.

For a local worker, the master binds the receipt to the actual worker-channel
incarnation and sends its id as `DaemonAgentMessageDTO::uploadReceiptId`.
Reading IPC, entering the message queue, parking for source readiness, and a
partial socket write do not consume the portion. `WorkerManager` collects the
receipt in `finally` after `handleAgentMessage(FRAME_BINARY)`, including a
handler failure or missing-agent drop; finally deleted parked frames also
collect their receipts. A batch `worker_upload_consumed` carries ids only.
The master takes byte counts from its ledger and settles only receipts of
that exact registered channel. Duplicate, foreign or old receipts cannot
release the same bytes again. Worker death releases its remaining obligations
only after its queues are discarded and that process has exited; a disconnect
notification alone is insufficient.

Cancel, failed/gone state and connection closure stop new grants and return
unused permission. Accepted portions remain charged until processing or
actual deletion, including removal of retained raw references. Closing the
browser deletes its parser input before releasing that input, while queued
and worker-bound portions keep their receipts. Completion leaves no reserve
waiting for later publication of the temporary file: processed bytes no
longer occupy the pool.

A browser grant captures the declaration's `tmpIndex` and the continuous
assignment of the uploads agent. A signature identifies the issuing permission
even when all its raw bytes arrive in a continuation. A queued credit checks
that permission again at the socket write. A policy placement needs a
worker-confirmed order. Placement facts wake waiting credit after dispatch,
and a move away and back ends the previous assignment even between two drains.

A terminal from the issuing worker or peer session can precede its RT change.
READY identifies the issuer for an unambiguous opening. When several inits
for one id await replies, their addressed results identify them. When a file id
has been reused, the master waits for the RT verdict before settling an
ambiguous status. It observes the creation of the replacement while the row
is present, including when its deletion follows in the same drain. Each socket remembers recent openings up to
its existing open-upload bound. After history is evicted, an unfamiliar id
also needs RT confirmation. A newer demand withdraws any queued terminal for
the previous opening.

### Across Two Nodes

When the uploads agent is remote, the browser window needs reservations on
both source and receiver nodes. `UploadMemoryRemoteUpload` acquires them in
lexicographic `nodeId` order, the same for both directions: it never holds the
higher node's capacity while waiting for the lower node. The initial
`peer_upload_reserve` / `peer_upload_granted` exchange contains metadata only.
If the second reservation is smaller, the excess of the first is returned
before the browser sees the window.

Each budgeted `PeerSignalDTO` carries `uploadReservation` with the receiver's
already granted `reservationId`, a distinct source `receiptId` and raw `bytes`.
The receiver checks the session, reservation and remaining capacity, accepts
the portion into its own ledger, then sends `peer_upload_accepted`. The source
settles only after that acceptance **and** actual removal of its staged/native
transport bytes and retained raw objects. The receiver keeps its obligation
until its own worker receipt or final drop; source acceptance is not worker
consumption.

Every frame in the upload family — reserve, grant, accepted, release and the
budgeted portion of `peer_signal` — carries integer `uploadSeq` and `uploadAck`
at the top level. `uploadSeq` starts at 1 in each direction of a node session;
`uploadAck` is the latest position from the other direction that this end has
taken, or 0 if it has taken none. `PeerUploadStream` sets both fields when it
stages a frame, not the caller. The sender retains a frame until the reverse
`uploadAck` covers it, then replays unacknowledged frames in order when the
same session gets a new writer. The receiver drops an already accepted
position. `uploadAck` confirms taking the frame into the session stream;
`peer_upload_accepted` separately confirms that raw bytes entered the receiver's
pool, and neither means the worker consumed them.

Completed peer metadata is retired in the session's upload stream. After
enqueueing a window's last portion, the sender queues its existing `release(0)`
behind that portion and forgets the outgoing grant and that file's window. The
receiver forgets a released window but retains each received envelope until
its own pool receipt is consumed or finally discarded. Source transfers
independently retain the acceptance, physical-writer removal and raw-reference
obligations above.

Two constant-size sequence frontiers replace completed-ID tombstones. Window
IDs already end in `:window:<sequence>`: `request()` increments and queues them
synchronously, and the session upload stream delivers every reserve in that
order.
An older still-live window is looked up before the frontier; a retired reserve
is ignored, including a changed repeat. New reserves must follow the same
boot/session/recipient prefix and the next sequence. Receipt IDs already carry
the source pool's boot prefix and sequence. `sendPeerSignal()` always calls
`splitPending()` immediately before enqueueing portions in the session upload
stream, even for an older parked or coalesced input. Only these new portion IDs
advance the receipt frontier. Pool allocations for other work may leave gaps
in receipt IDs; the upload stream does not wait for those IDs, and no claim is
made about admission-ID delivery order.

An exact duplicate whose envelope is still retained receives the old accepted
ack without another delivery; a changed live envelope is refused. After that
receipt's retirement, an unknown old portion is refused **without an ack**,
including an unseen ID in a gap. It cannot spend a live window or acknowledge
an unknown obligation. The first acceptance queues `peer_upload_accepted` in
the session upload stream; its own position makes it replayable after a writer
change without delivering the portion twice. Late grants, accepted facts and
absolute releases for absent IDs do nothing. Cancellation orders its release
after its reserve. None of these frames can resurrect retired work.
The frontiers and remaining peer metadata belong to the node session, not a
physical link; received pool debt survives a writer change.

`peer_upload_release` sets `remainingBytes` to an absolute unused upper bound,
not a subtraction. A delivered release returns that unused capacity immediately.
Repeated or older larger bounds cannot free bytes twice, and release never
frees an accepted portion. Because `uploadAck` travels on the next frame in the
opposite direction, a release with no reply can remain as an unacknowledged
service tail until that frame arrives or the session ends. A physical link
change does not cancel grants or waits; the session end does. Already accepted
receiver bytes survive peer EOF until processed or discarded. Source-side
deletion after session end still waits for all retained references to go. An
end of the node session or a placement change of the upload's owner interrupts
it through the existing gone/interrupted path: old windows are not transferred
to a new owner, and their portions are not replayed there.

At grant time the receiver knows only the reservation id and size. It pins the
committed version of the upload collection in constant time. The first signed
portion supplies the file key, so the receiver can read the original temporary
file identity and release the version. The pending receipt keeps that identity
and the worker assignment through IPC admission. An obsolete portion still
earns peer acceptance, and the receiving ledger releases its raw debt after
the last payload reference goes.

Each direction permits 64 open outgoing windows and 64 unacknowledged
reserve positions per session. The first limit includes acknowledged reserves
that still await a grant. Their eventual cancellation needs one release each.
A fresh acquisition waits before taking local capacity when its next slot is
occupied. A reverse receipt reopens the slot even on a duplicate position.
If the last such reserve is canceled before its grant, the local hold is
returned immediately. Its remote request stays pending until a slot reopens
or the receiver grants it, then the sender returns the window. Thus capacity
becoming available produces a real grant even on an otherwise quiet stream.

An issued window can still send portions, trim its unused grant and release
the rest. A grant answers an admitted reserve. Each accepted frame answers a
portion backed by at least one byte of pool capacity at both ends. New
reserves are bounded separately so these replies and releases always fit.
A receipt advances the replay cursor immediately. The master's shared
cleanup queue disposes of a long prefix in portions, including on close.

For the uploads agent, ordinary cancel and declaration actions follow earlier
chunks of the same connection and upload id. The source waits for the real
peer acceptance of every earlier portion, including the handoff of a browser
frame parked before packing. The receiver waits for those portions to be
processed by its worker or finally discarded. A quiet release or accepted
tail is independent of these waits. The two queues belong to the exact node
session. Other actions take their ordinary path through the control writer.
A waiting action keeps its original request id across writer changes. The
browser receives one `action_error` with that id when the waiting actions
exceed their byte allowance or the source knows delivery was refused. The
user may then submit a new action. At session end, actions still behind an
RT write and numbered positions never handed to a writer receive this
refusal. A live receiver whose file queue is full addresses its error to the
source socket on the session that brought the action. That session can replay
the answer on a replacement writer. A new session starts with its own queue.
After a possible handoff, the receiver's ordinary reply settles the
action if it reaches the browser node. Without a known result the outcome
is unknown. The browser keeps waiting and the next session starts without
replaying the action. The gone notification reports the upload's state.
A portion of an ended session still parked before worker handoff is
discarded with its raw debt once its last reference goes. A portion already
handed to a worker keeps its worker receipt.

Budgeted peer output spans remain covered by the raw pool while staged or
partially written. Ordinary peer output retains its existing 8 MiB cap.
Pool exhaustion stops upload grants, not reads of worker, peer or control
sockets: those channels must deliver the facts that release reservations.

### Raw Bytes And Process Memory

The pool counts raw file bytes once per node obligation, not encoded message
length or RSS. Signed-frame headers, base64/JSON, PHP string copies, native
buffers and other process allocations add overhead. A raw-byte limit is
therefore not a byte-for-byte RSS ceiling or a limit on outgoing page payloads.
The socket read budget and parser CPU optimizations are separate mechanisms;
see [event-loop.md](event-loop.md#read-budget-and-upload-memory).

## Picture Metadata

On the last byte, before type sniffing and the target's checks, the uploads agent
recognizes JPEG, PNG, and WebP by their content header. For these three formats
it writes a cleaned temporary file in bounded chunks and hashes those written
bytes. JPEG keeps image markers, JFIF, Adobe, each ICC profile part, and a
minimal EXIF Orientation tag when rotation is 2–8. It drops other APP markers,
comments, and everything after EOI, including a second frame or live-photo
video. PNG keeps critical chunks and listed rendering and animation chunks;
it replaces eXIf with only Orientation when needed and drops text, time,
private ancillary chunks, and bytes after IEND. Extended WebP keeps its image,
alpha, animation, and ICC chunks; it replaces EXIF with Orientation, drops XMP
and other chunks, and updates VP8X flags and RIFF size. Simple WebP passes
through. GIF, HEIC, AVIF, TIFF, PDF, and other formats pass through.

If the file was already clean, its original temporary file and running digest
stay. A malformed picture container also stays byte for byte, with an agent
warning naming the upload and reason; there is no new browser refusal. A disk
read, write, or replace failure yields `storage_error` and the existing
"Cannot finish upload" message. The temporary index and the browser's
declared size and progress do not change.

The content hash is the sha256 of the bytes that will be stored. This happens
at reception so the files library does not redo the work and a downloaded,
cleaned original uploaded again has the same fingerprint for duplicate checks.
Cleaned files are deterministic and a second pass changes nothing. The agent
is one cluster singleton: a large picture holds its turn for tens of
milliseconds per 10 MB. A project cannot opt out today; the owner-approved
TODO at `UploadsAgent::finish()` calls for a way to keep camera metadata for a
target such as a photo gallery, with stripping as the default (HIL-1171).

## What The Browser Sees

`hilos_upload_state` goes to the one connection on every change, always the
whole row: `{clientUploadId, phase, receivedBytes, declaredSize, errorCode,
errorMessage}`. A frame with `phase: null` and every other field null means
the upload is gone. A refused declaration never travels here — it is the
action's own error.

While chunks arrive the row and the frame are written at most once per
`PROGRESS_MIN_INTERVAL_SECONDS` (0.3 s); a change of phase is written and sent
at once. The row is not written per chunk because the collection is held in
every process and every write is a sync to all of them; the exact count between
writes lives in the agent's memory.

## The Browser Client

The framework-agnostic client lives in `@hilos/core`, under `uploads/`.
`bootHilos` binds its one application-wide instance to the connection, the
application's one tracked `ActionLifecycle`, and the current session user. There
is no feature flag on the client: a project that does not declare `UPLOADS`
receives no upload-state frames, and an attempted declaration is refused by the
server.

A project uses three exports:

- `uploadFile(target, file)` adds a browser `File` to the queue and returns its
  client-minted upload id;
- `cancelUpload(clientUploadId)` removes an unannounced queued file immediately,
  or sends the tracked cancel action once the server knows the upload;
- `hilosUploads` is the readonly signal of uploads, in selection order. Each
  record carries `clientUploadId`, `target`, `filename`, `declaredSize`,
  `receivedBytes`, `phase`, `errorCode`, `errorMessage`, and `canceling`.

Files run one at a time. The client does not declare the next file until its
turn, and does not stream until the declaration succeeds. It regards the first
`page_response` or `subscription_page_error` after a connection opens as the
readiness cue: actions route through that page subscription, so an open socket
alone is not enough. After init, a nonempty file requests credit and waits for
the master's permission before reading or sending bytes. Each chunk contains
at most 64 KiB of file bytes and fits the remaining credit. The socket's
`bufferedAmount` high-water mark of 1 MiB is an additional browser backlog
check, not the server's upload budget. Waiting for credit is event-driven;
cancel, failure, gone or connection-generation change clears the old
permission and wakes its waiters to stop. Credit is private to the existing
browser entries map. See [Upload credit](../frontend/wire-protocol.md#upload-credit).

The server remains authoritative for every phase and received-byte count. The
client owns only `queued`, before a declaration; it replaces each public record
and the containing array when a state frame arrives. A server `failed` frame
stops the stream. A gone frame removes a complete, failed, or canceling upload;
for a ready or uploading one it leaves a failed record with `interrupted` and
`Upload interrupted`.

A connection drop stops the stream and returns ready, uploading, and complete
records to `queued` with zero received bytes. Once the replacement connection's
page answers, they are declared from the beginning under the same id; failed
records stay failed. A guest who signs in keeps the list and every declared
upload: on publication they become the files of the person signed in. When the
session user signs out, or one signed-in user is replaced by another, the client
sends cancellation for every upload known to the current connection and clears
the list, so a file chosen by one person is never replayed under another
identity. Navigation inside the SPA does neither: the client and its queue live
above pages.

The browser client does not apply target policy, publish a complete upload, or
draw progress, failures, pickers, or drop zones. Target checks and publication
belong to the server/project. Presentation is the SDK's upload field: the page
creates `createHilosUploadField({ target })` from `@hilos/core`, which reads this
client's records back for its one target, and draws it with `HilosUploadDrop`,
`HilosUploadFiles`, and `HilosUploadPicker`
([sdk-packaging.md](../frontend/sdk-packaging.md)). The client itself still
draws nothing.

## Cleanup

An upload goes **without** its file when it is handed over to the files
registry ([files-registry.md](files-registry.md), *Publishing*) — frame `gone`;
the temporary file is the files library's from then on, and nothing of the
upload's own touches it again.

An upload goes with its file when:

- the browser cancels it (`hilos_upload_cancel {clientUploadId}`, in any phase;
  canceling one that is already gone succeeds), unless the access level of an
  `ADMIN` target, a live owner hold or its target's browser mutation guard
  refuses — frame `gone` on success;
- the same id is declared again after it failed or completed, unless the
  owner hold or the existing target's access level or browser mutation guard refuses;
- its connection is no longer among the live ones — silently, on the agent's
  bounded sweep (a new pass begins at most once a second); a project with no
  connections collection skips this comparison;
- it has not changed for `UPLOAD_TTL_SECONDS` (an hour) — frame `gone`;
- the agent starts (a predecessor's uploads cannot continue) or stops — either
  way, every connection still here gets `gone`.

## Not Here

- Publishing a received file into the registry — see
  [files-registry.md](files-registry.md).
- Streaming a file without writing it to disk — HIL-142.
- Tmp files orphaned by a killed process are not swept.
- Metadata in GIF, HEIC, AVIF, TIFF, PDF, and other formats is not stripped.
  Letting a project keep picture metadata by choice is the TODO in
  `UploadsAgent::finish()`.

## Validation

`composer run test:framework:unit` (frame, MIME, checks, DTOs, activation,
the frame route, the tmp refusal, picture container stripping and orientation)
and `composer run test:framework:integration`
(`UploadsAgentIntegrationTest`: every refusal, an `ADMIN` target with the
admin view mode on and off, chunks, sniffing, the
fingerprint, clean and malformed pictures, cancel, sweep, start and stop;
`FilePublishIntegrationTest`: clean stored bytes, their measured size and
fingerprint, the storage limit and duplicate check, beside publication itself).

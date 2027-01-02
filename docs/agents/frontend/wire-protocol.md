# Wire Protocol

The contract between the browser and the Hilos daemon: how a connection is
authorized, how messages are framed and parsed, and the three kinds of message
that flow over the socket. The runtime behavior that consumes this protocol
(state machines, authoritative-backend, loading UX) is in
[core-and-connection.md](core-and-connection.md); this document is the protocol itself.

All communication rides one WebSocket connection. There are three kinds of
message:

- **signals** — backend → frontend (state pushes, action replies, errors);
- **actions** — frontend → backend (user actions);
- **subscribe** — frontend → backend (page and group subscription control).

## Moments on the wire

An absolute moment is a number of **milliseconds since the Unix epoch** or an
**ISO-8601 UTC string ending in `Z`**. Epoch seconds, a local string without a
zone and a string with a nonzero offset are not wire forms. Do not add a zone
offset to an epoch number; the reader's zone changes presentation, not the
moment.

This is the norm for new payloads, not a claim that all existing payloads have
been migrated. The canonical [time-zone rule](../architecture/time-zones.md)
defines the boundaries and lists the remaining migrations and their owners.

## The handshake is the authorization step

A connection is authorized at the WebSocket handshake — before any signal or
action flows. The handshake carries the request's cookies, headers, client IP,
and query parameters; the framework authenticates from them and binds the
resulting identity to the connection.

### Credential: an auth-only cookie

The session credential is an `httpOnly + Secure + SameSite=Strict` cookie set by
the server. Because it is `httpOnly`, application code physically cannot read it
— and must never try. It rides the handshake automatically.

- A cookie carries **only** the auth credential. Any non-auth use of a cookie is
  a gross violation (see [rules-and-violations.md](rules-and-violations.md)).
- Non-secret UI state (layout, drafts, a guest's theme) goes in **localStorage**.
  A signed-in person's theme lives in `hilos_user.theme_pick` (HIL-1427), and
  the browser keeps a copy only so the page
  wears it on its first frame; each valid non-null `currentUser.themePick` in
  the handshake refreshes that copy (HIL-1429). See
  [theme.md](../architecture/theme.md). Secrets
  never go in localStorage — it is a JS-readable API and cannot be made
  `httpOnly`.
- A token in a query parameter is forbidden (it leaks to logs and history).

This split closes the token-leak structurally: there is no code path that can
read or exfiltrate the credential.

### Server-side session store (not PHP session)

The source of truth is a server-side session held in Hilos's own store — **not**
PHP `$_SESSION` / `session_start()`, which is a poor fit for a long-running,
multi-worker WS daemon. The cookie carries an **opaque session id** (a random
token, not a JWT — no data inside) that the server looks up.

- Durable session rows live in `Hilos::$db` (survive a daemon restart).
- Live presence (which connections a session currently has) lives in
  `Hilos::$rt`. One session maps to N tabs / connections.
- At the handshake the framework reads the cookie, looks up `Hilos::$db`, and
  hydrates `Hilos::$rt`.

Stateful-opaque (not stateless JWT) is chosen so revocation is instant — a
revoked session is dead on its next lookup, and live connections can be kicked.

#### Session row shape

Sessions are keyed by a **hash of the opaque token**, never the raw token, so a
read-only DB leak cannot be replayed as a live session. The token is 256-bit
random, base64url-encoded; the hash is `HMAC-SHA256(token, app_key)` using a
global application-side pepper (`app_key`) that is **not** stored in the database
— a single indexed lookup plus defense-in-depth if only the DB leaks. No per-row
salt (it would break the indexed lookup and adds nothing against a 256-bit
token).

Columns: `token_hash` (unique, the lookup key) · `user_id` · `created_at` ·
`expires_at` · `last_seen_at` · `revoked_at` (nullable) · `ip` · `user_agent`.

#### Expiry, revocation, GC

- **Expiry** is a sliding `last_seen_at` with an absolute cap of **2 years** —
  that cap is the only bound (no separate idle-timeout).
- **Revocation** sets `revoked_at` and finds the session's live connections in
  `Hilos::$rt` to kick them (they transition to `auth-failed`).
- **GC** of expired and revoked rows is a light maintenance agent or cron.

`SameSite=Strict` plus an **Origin check** on the handshake defends against
cross-site WebSocket hijacking.

### Connection identity (connId)

Each connection has a server-assigned `connId`, minted server-side at accept
time and held in a `connId ↔ socket` map. The client never sends a connection
id; an incoming frame's connection is determined by the socket it arrived on,
and outgoing signals route by the server's own `connId → socket` map. The
WebSocket `Sec-WebSocket-Accept` value is a transport handshake artifact only —
browser JS cannot read it — and is never used as an app-level routing or
identity token. In the forked daemon/worker model the `connId` is minted by
whoever accepts the socket and shared across processes via IPC.

### Reconnect and auth-failed

Every new socket — including a reconnect — performs a fresh handshake and
re-authenticates. The cookie rides automatically, so re-auth is invisible unless
the credential is missing, expired, or revoked, in which case the connection
goes to `auth-failed` (a global login / "session expired" screen; see
[core-and-connection.md](core-and-connection.md)). No trust is remembered across sockets.

### The auth seam

The framework owns the auth machinery: cookie mechanics, the session store,
revocation, GC, the handshake protocol, and a default username/password login
flow. The project plugs in a credential verifier —
`HilosAuthProvider::verify(handshakeContext): SessionId | null` — and may
override the login flow. The framework calls the verifier at the handshake; on
success it establishes the session and binds it to the connection, on failure it
goes to `auth-failed`.

### Current state: guest auth in the demos

The session store and login flow above are the **target**. The chat, tasks and
polls demos currently run a simplified **guest** model: the daemon
mints an `httpOnly` cookie on the 101 upgrade when a connection has none and
find-or-registers the user by it — no login, no password, and no separate
hashed-token session store yet. The project `user` row, keyed by its session
token, is the identity. Full username/password login and the hashed-token session
store described above are for other demos, later. Authentication (who you are)
stays a separate concern from authorization (what you may do).

## Message envelopes and parsing

Every message is a tagged envelope. Signals are discriminated by a `type` /
`dataType` tag; actions carry an `action` name and a `data` payload. The action
envelope does **not** carry a connection id — the connection is the socket it
arrives on.

### Signal envelope (BE→FE) and the handshake welcome

Every server→client signal is the envelope
`{type, data, outcome?, requestId?, time?}`: `type` discriminates the signal,
`data` carries its payload, `outcome` (`success` | `fail`) marks action
acknowledgements, `requestId` correlates a reply with its request, and `time` is
a reserved server clock tick in milliseconds. These fields stay on the envelope,
not in the signal payload.

### Signal batches and delivery coalescing

A physical WebSocket text message carries one unchanged bare envelope when it
contains one signal. When it carries multiple signals, the transport wrapper is
`{"type":"signal_batch","data":{"frames":[...]}}`; `frames` is a nonempty
array of the existing signal envelopes. Optional `outcome`, `requestId` and
`time` stay on each inner envelope. The wrapper is not nested, and a one-signal
message keeps the legacy bare shape. A batch changes neither a domain signal's
name nor its payload. In particular, a page subscription still has exactly one
logical `page_response`; other ordered signals may share its physical message.

The server coalesces safe state updates before it packages the surviving
envelopes. Within a segment, known full-state `subscription_page_*` signals
(except `subscription_page_error`), absolute table counts, and progress for the
same run keep the latest value. Compatible `page_response` and row-update
fragments for the same entity within one carrier merge fields: the latest value
wins per field, a missing field keeps its earlier value, and explicit `null`
clears it. Nested field values are replaced as a whole. Rows with the same
row/item key can merge only when their slot maps have the same keys; each plain
slot takes its last value, while an entity slot merges fields only for the same
typed entity id. `row.slots` and `item.slots` are complete maps, never unions.

A changed slot-key set, a plain/entity or null/non-null slot transition, an
entity-id change in the same carrier, stale-source or own-state transitions,
row clears/deletes/recreates/moves, cross-carrier write collisions, array values
with entity effects, or any unsupported shape creates a coalescing boundary.
String and integer ids remain distinct; if the client's string normalization
could alias writes across carriers, the merger leaves those frames in order. A
boundary keeps each whole frame in the same delivery window; it does not cause
an early socket write. Standalone events, acknowledgements with request metadata
and unsupported project frames remain independently observable. Surviving
updates keep the order of their last occurrences. Coalescing reduces repeated
state descriptions; it does not merge business writes into a transaction.

### Parsing a physical delivery

The core parses each physical text message once with `unpackSignalFrames`,
validates the outer envelope, then validates each inner value through
`parseSignalValue`. A malformed outer message, empty or invalid batch, or
non-text frame produces one parse failure. An invalid inner signal produces its
own failure and does not prevent later valid inner signals from being applied;
a batch wrapper inside `frames` is invalid. Inner signals dispatch
synchronously and in order. Session rotation waits until the physical delivery
finishes, while disposal or a connection-generation change stops delivery from
the old socket. This preserves transport order, not business transaction
rollback or reactive atomicity for every listener.

End-to-end observers use the shared `watchSocketFrames` decoder in
`framework/frontend/e2e/socket.ts` (and its delivery observer) so they retain
each inner signal's physical socket, message number and original raw packet. Do
not parse an incoming batch into synthetic inner JSON for raw wire evidence.

The first frame the server sends on every connection — directly behind the 101
upgrade response, before anything else — is the framework welcome:

```json
{"type": "handshake", "data": {"build": "<HILOS_BUILD_TIMESTAMP>", "projectTimeZone": "<HILOS_PROJECT_TIME_ZONE>", "analyticsEnabled": true}}
```

An upgrade whose `Host`, or whose `Origin` when it sends one, is not an address
of `HILOS_ORIGINS` gets HTTP `421 Misdirected Request` instead of the 101, and no
frame at all; how to find the address in the daemon log is in
[Installation addresses](../../new-project/installation-addresses.md#finding-a-forgotten-address-in-the-daemon-log).

`build` is the daemon's `HILOS_BUILD_TIMESTAMP` environment value (`dev` when
unset); it feeds the build-version check below. `build` stays required.

`projectTimeZone` is the project zone from the env key
`HILOS_PROJECT_TIME_ZONE`, the string
`Hilos::$env[EnvConstants::HILOS_PROJECT_TIME_ZONE]->string()` returns. A
current server sends a non-empty string. An older welcome that omits the
field, an empty string, and a non-string value are all accepted: the welcome
is kept, and `HilosConnection.projectTimeZone` stays `undefined`. The getter
stores the last welcome's zone and clears it when a later welcome omits the
field.

Current welcomes also carry the required boolean `analyticsEnabled`, which is
true when the server has an analytics collector. Older welcomes may omit it;
the client enables the capability only for the strict value `true`. The value
belongs to the current socket: opening or closing a socket clears it, and that
socket's welcome sets it. This capability does not override the server's live
protected-mode admission check or the collector's separate freeze check.

When changing what the client can send after a welcome, check the
[order of updates and notifications](core-and-connection.md#the-one-exception-a-node-frozen-for-a-destructive-operation)
starting with the first `buildMismatch` listener.

### Browser analytics entry (FE→BE)

`analytics_entry` is a browser-to-server text frame with these seven fields in
addition to `type`:

- `entryKey` encodes 16 random bytes as exactly 32 lowercase hexadecimal
  characters for each independent arrival. Redelivery of that arrival uses
  the same key after reconnect, including to a different node. A later arrival
  through the same link gets a new key. Within the common inbound limits, the
  server skips a message whose key is missing or malformed without closing the
  socket.
- `referrerDomain` accepts a standalone ASCII DNS name, including punycode,
  with labels of 1–63 letters, digits or interior hyphens. The canonical
  form removes the final dot, uses lowercase and has at most 253 characters.
  The server retains it only when the current socket's Upgrade has a known
  HTTP(S) Origin and the complete canonical hosts differ, ignoring the Origin
  port. A missing or unusable Origin makes the referrer unknown. IP literals,
  ports, paths, query parameters and full URLs are invalid as referrer domains.
- `utmSource`, `utmMedium`, `utmCampaign`, `utmTerm` and `utmContent` each
  accept one text value of 1–255 Unicode characters after trimming leading
  and trailing spaces, with case preserved. A URL, path, query or fragment,
  joined parameter pairs, percent-encoded URL delimiters, control characters
  or line and paragraph separators invalidate the whole value.

The frame carries no WebSocket connection key, session token, identity, client
timestamp or full URL. The server uses the receiving socket as the connection,
keeps that socket's Upgrade Origin host for the referrer comparison, and sets
the journal timestamp when it accepts the frame. Missing, empty or invalid
source values become `null` independently, without truncation. An entry with
all six source fields `null` is valid. Extra frame fields do not enter the
journal.

`HilosConnection.sendAnalyticsEntry()` is the sender. It sends only when
the current socket's welcome enabled analytics and the common socket send path
accepts the frame. A return value of `true` means the frame was handed to the
socket. Delivery and journal recording are unconfirmed. There is no send
queue for the entry.

`bootHilos` calls the sender for the arrival the document was loaded by. The
source is read and the key generated once, on the first welcome, and only when
that welcome enables analytics and protected mode is not active. Each later
socket whose welcome enables analytics is given the same key and fields once.
A repeated welcome on one socket adds nothing. Which loads are arrivals and how
long one is kept:
[Following a link from an email](../architecture/analytics.md#1-following-a-link-from-an-email).

### Discriminated-union parsing (layered)

Discriminated-union parsing is the **only** allowed way to interpret a message.
There is one canonical parse boundary with runtime validation (**zod**, whose
`discriminatedUnion` matches this model) and compile-time exhaustiveness
(`assertNever`). Identifying a message by ad-hoc shape-sniffing (`typeof`,
`'x' in msg`) anywhere else is a gross violation.

Narrowing is **layered**, tightening at each step:

1. raw `unknown` off the socket;
2. an abstract `Signal` envelope;
3. narrowed by tag to a **category** (action reply, page update, handshake, …);
4. narrowed to a fully-typed **concrete** signal.

The framework owns the upper layers (envelope and category); the project types
the leaf concrete signals via declaration-merging (the `HilosActionMap`
pattern). Validation tightens until the payload is fully typed.

## Actions (FE→BE) and the action lifecycle

An action is a user action sent to the backend. Its lifecycle has three
outcomes:

1. **deferred loading** — the UI enters loading after ~0.3s, so fast operations
   never flash a spinner;
2. **personal reply** — the action's own `::success` / `::fail` releases loading
   and drives the reaction;
3. **timeout** — a ~30s (configurable) timeout is the third outcome.

Replies are correlated by a **client-minted `requestId`** that the backend
echoes on the reply: the connection addressee is always correct, but without a
`requestId` the client cannot always tell which action a reply answers — most of
all after a timeout. A timeout is an "inadmissible situation" that is still
handled gracefully: release the UI, but keep the orphaned action recorded so a
late reply can reconcile — never silently dropped. A late reply that finally
arrives surfaces as a toast (recommended; ultimately the project's discretion).
An action toasts its outcome only when the result is not visible on screen,
and a refusal of the user's own action is answered in the modal it came from as
well as in the corner — the surface rule is [toasts.md](toasts.md).

A state-changing action is **always tracked**: the initiator dispatches it
through this lifecycle and shows loading until it settles — it is **not**
fire-and-forget (a bare send with no correlated reply). When the action changes
shared or session state that other connections observe (a logout downgrading the
session, a rename fanning out), the personal `::success` only releases the
initiator's own loading; the **effect is broadcast as a signal** to every
affected connection, and each frontend reacts to that signal. Do not have one
connection mutate and assume the others discover it — send them the signal.

### A failure reason is a domain sentence, never an engine message

**The backend writes the words of a server refusal; the frontend displays them.**
Use the received `reason`, `title` or `message` as ready-to-show text. Machine
codes and HTTP statuses select behavior — which step to open, whether to invite
sign-in, what can be retried — never a frontend dictionary of refusal sentences.
This applies to action and page errors, auth and OAuth outcomes, identifier
detection, code-send progress, and legal consent replies. Preserve the words
through catches, replay and session/handshake delivery; a code must not replace
an explicit server message with a generic local sentence.

What travels on a `::fail` is a sentence about the thing the caller asked for:
"That name is already taken", "Backups are disabled". What must never travel is
the machinery underneath — driver text, SQL statements, index and column names,
file paths, class names, stack traces. A message like

    Duplicate entry 'chat_moderation_provider' for key 'uk_key'
    Query: INSERT INTO `hilos_setting` (`key`, `type`, `value`) VALUES (?, ?, ?)

names a table, a column set and an index to anyone holding a socket, and tells
the user nothing they can act on. It is a leak whether or not the frontend
renders it.

**An action exception declares safe text with `PersonFacingFailure`.** The marker
means its `getMessage()` is written for the person and safe to publish; it is
independent of the exception family. `ValidationException` carries it for its
children, including `TableActionException`. `ActionRateLimitedException`,
`ActionViewModeException` and `ActionImpersonationException` declare it while
remaining page exceptions, with their existing statuses, codes and `retryAfter`.
Keep a failure in its proper family; do not reparent it just to publish words,
and never mark diagnostic text as person-facing.

`ActionFailureReason::forClient()` applies that declaration to the tracked failure
ack, the untracked `ActionReply::sendException()` and an agent's action answer.
An unmarked failure gets `SignalConstants::ACTION_FAILED_REASON`; its diagnostic
class, message, file, line and trace stay in the server log. A reason a handler
writes directly for `sendActionFail()` is already person-facing text and owes the
same safety rule; this is not a way to pass `getMessage()` around the check.

**Page refusal words come from the server's status catalog.** Build
`subscription_page_error` through `PageSubscriptionErrorSignalData::forStatus()`:
`PageErrorMessages` supplies a `PageErrorText` with the required `title` and
`message`. It keeps the existing pairs for 400, 401, 403, 404, 500, 502, 503 and
504, and "Error" / "An error occurred." for any other status. Router, browser
and daemon producers use that same catalog. The frontend renders those fields;
`httpCode` and `errorCode` still govern behavior. A `PageSubscriptionException`
message remains a journal diagnostic, even if it names keys, ids or collections;
the page catalog does not publish it through the action marker.

The same frame may carry an optional `transitionMessage`: a non-empty phrase
the server has already written. `PageSubscriptionErrorSignalData::toArray()`
writes the key only when the value is not null, so an ordinary refusal has no
key. A fresh subscribe and F5 are that ordinary refusal and omit it. The
client displays the phrase it received and does not assemble one from
`httpCode` or `errorCode`.

For auth replies, the server's `AuthMessages` supplies a default only when no
explicit message was given. Preserve a received message through the selected
step and its replay. Where a reply or pending auth step declares a required
nullable `message`, the key is always present and `null` means a quiet outcome.
A missing or mistyped field is malformed, not an invitation to reconstruct
words from its code. The safe `message` on code-send progress is composed for
delivery/replay from the runtime view; provider detail remains a separate field,
not a substitute for that message. Legal consent likewise supplies its
unpublished/revised words, and a failed action's message survives a legal catch.

**Only three temporary local exceptions remain:**

- transport/timeout failures, including genuinely local malformed or browser
  outcomes for which no server refusal was received;
- the immediate admin 403 drawn while the server's access answer is in flight;
- the unbuilt-page 404 drawn without sending a subscription.

Keep the existing words in these cases. Put a `TODO` beside each local phrase
that requires removing it when server delivery supplies those words. A local
fallback never licenses discarding the words of a valid server refusal. This
rule changes the source of refusal copy, not its English wording or behavior;
it introduces no i18n mechanism and does not move ordinary UI/progress labels.

**Admin surfaces are the exception, and only for an actor who proved an admin.**
When the owner of the action is an `AbstractPage` whose `ACCESS_LEVEL` is
`PageAccessLevel::ADMIN`, and the connection the answer goes to proves an admin
on it at the moment of the answer (`PageAccessGate::provesAdmin()`) — not anyone
standing on an `ADMIN` page — the `action_error` frame carries two more optional
fields beside the generic reason: `errorType`, the failure's class name without
its namespace, and `errorDetail`, its original message. A viewer of the admin
view mode never gets them: its refusal is `errorCode` `view_mode` with the
server's safe reason, which the frontend displays
([../architecture/admin-view-mode.md](../architecture/admin-view-mode.md)). A
non-admin whose action the gate refused receives no diagnostic details either.
The SDK's `HilosActionError` draws the class name as text beside the icon of the
row's details button, and the original message in the details panel under the
caption "Exception", with Copy, so an operator can carry the real text into a
ticket. Three limits are part of the rule:

- they ride **only** on that admin frame to that actor; for any other caller the
  frame is byte for byte what it was before they existed;
- they are **absent for a `PersonFacingFailure`**, whose message is already shown
  in full: there is no withheld text to reveal, and the admin permission rule
  has not been relaxed;
- an action owned by an **agent** never carries them: the access-level guard
  judges a subscription to a page, and an agent has no page to be asked about.

### When the work outlives the reply

Some actions start work that cannot possibly finish inside the reply window: a
database dump, an import, a long report. Do not hold the action open for it — the
timeout is ~30s and the client would give up on work that is progressing fine.
Split the two:

- the tracked reply answers **acceptance** ("started", or "queued behind a running
  one") and releases loading at once;
- the **outcome** arrives later as its own addressed message to the connection that
  asked, carrying the reason on failure. The requester's accept key travels with the
  work — the agent keeps it alongside the run — and the agent addresses the notice
  back to that one connection when the run ends.

Unattended work — a schedule, a CLI run — has no requester and tells nobody. Its
outcome belongs in the feature's own durable record (a history row, a status field),
which is also where a human who arrives later reads it. Do not broadcast an
unattended failure to whoever happens to be connected.

### Inbound message limits

The master accepts a complete WebSocket message from a tab up to
[`WebSocketClient::MAX_INBOUND_MESSAGE_BYTES`](../../../framework/backend/Socket/Client/WebSocketClient.php),
1.5 MiB (1,572,864 bytes) by default. The protected constant can be overridden
by a project's `WebSocketClient` subclass. The limit counts the full message,
including continuation frames; text is measured in its original UTF-8 bytes.
Ordinary binary messages use this common limit.

A project can override the protected
`WebSocketClient::INBOUND_ACTION_MESSAGE_BYTES` map to set byte limits by action
name; it is empty by default. The socket read ceiling is the greater of the
common limit and the largest configured action limit. After reading, each action
is checked against its named limit, or the common limit when no entry exists.
The `analytics_entry` frame always uses the common text limit and common JSON
depth limit; a larger action-specific limit does not raise either limit for it.
An action over its limit receives a correlated `action_error` with
`errorCode: 'message_too_large'`, `outcome: 'fail'`, and the reason
"The action is too large to accept." The rejection leaves the connection open.
Signed uploads that pass current admission use their own accounting path; see
[File upload via frame_binary](#file-upload-via-frame_binary).

Inbound JSON accepts at most 98 structural levels, including the root. The
framer allows 100 through
[`SocketConstants::MAX_JSON_DEPTH`](../../../framework/backend/Constants/SocketConstants.php);
`SignalDTO` and the outer worker or peer envelope use two of those levels, so a
project cannot raise the browser-message limit independently. A known action
that exceeds the limit receives a correlated `action_error` with
`errorCode: 'data_too_deep'`, `outcome: 'fail'`, and the reason
"The action data is nested too deeply." A too-deep message of another type is
rejected as an invalid frame. For both addressed action refusals, if present,
the original `requestId` is echoed in the error data and envelope, and the
action is not admitted to the queue or analytics.

An inbound frame or accumulated message that exceeds its byte limit closes the
socket with code 1009. The tab reconnects, but pending actions settle as
`disconnected` and are not sent again automatically.

## Signals (BE→FE)

Signals are backend-pushed messages: action replies (`::success` / `::fail`),
page and group data, and errors. A signal targets a connection, a group, or a
broadcast, resolved server-side via the `connId` map and group membership. Every
**page** signal carries its page key (see Subscriptions).

## Subscriptions (FE→BE)

Subscriptions come in two distinct kinds, kept separate because their
cardinality and lifetime differ.

### Page subscriptions (0..1)

A connection has **at most one** page subscription.

- **Open / navigate:** a single `page_subscribe` for the new page **atomically
  replaces** the current one (overwrite-on-resubscribe). Navigating is not a
  separate unsubscribe plus subscribe — that would send a redundant signal and
  open a subscribed-to-nothing gap.
- **Change params on the current page:** `page_update_subscription`. Tearing the
  subscription down and re-subscribing to change params is a violation.
- **Leave to no page:** `page_unsubscribe`.

The URL is the source of truth for the page subscription on cold load.

**Where analytics runs, a page subscribe names the page view it stands for.**
When the current socket's `handshake` carried `analyticsEnabled: true`, the
browser adds two fields to `page_subscribe`, both or neither:

```json
{"type":"page_subscribe","page":"product","params":{"slug":"summer-meadow"},"pageOpeningKey":"0123456789abcdef0123456789abcdef","pageViewKind":"change"}
```

`pageOpeningKey` names one opening of a page: 16 random bytes as 32 lowercase hex
characters, minted by the tab and kept in its memory alone, not in the URL, a
cookie or storage. `pageViewKind` says why the page is asked for:

| Kind | The frame asks for the page because | Key |
|---|---|---|
| `open` | it is visited: the first subscribe of a tab, a navigation from another page, a return to a page left before, or a visit to the page on screen under the params last sent | a new one |
| `change` | the page on screen gets other params, by a visit or by a `page_moved` to the same page | the opening's |
| `repeat` | the page on screen is asked for again under the params last sent, and nobody visited it: on a new socket, the one after a sign-in included, by `page_resubscribe`, or for new agreement texts | the opening's |

The params compared are the ones the two frames carry; the order of map keys does
not matter and the order of a list does. *Last sent* is the last frame that went
out with the pair. A frame the connection refused spends nothing: an opening held
by protected mode goes out later as `open`, with a key of its own. A socket that
drops or collects no analytics does not end the opening; leaving the page does.

The pair is read by analytics alone. The subscription the server queues, the
page's answer and its access verdict are the same with the pair and without it.
The browser leaves it out when the welcome did not enable analytics and when the
platform gives no random bytes for a new key; a request for new agreement texts
leaves it out also while the opening on screen has sent no pair yet. The server
takes a frame without a usable pair, a tab of an older build included, as an
ordinary opening. `page_update_subscription` and `page_unsubscribe` carry no pair,
and rewriting the address without a subscribe sends nothing.

**A changed LEADER owner asks the existing tab to subscribe again.** The
framework control signal is
`{"type":"page_resubscribe","data":{"page":"<pageKey>","params":{}}}`.
`page` is a nonempty string and `params` is a required map, possibly empty.
It travels through the existing addressed `WS_USER`/`targetAcceptKey` delivery.
The built-in parser validates it before `HilosConnection` emits the typed
`pageResubscribe` event; a project schema cannot replace that control signal.

`PageSubscription` accepts it only for the current page and equal params
(map key order does not matter). It sends the ordinary `page_subscribe` with
the controllers' **current** `tableWindows`: filter, sort, limit,
anchor/direction or pageIndex, and rendered rows. The page scope, document,
socket and session stay in place. A stale request after navigation is ignored;
the existing session and protected-mode holds defer delivery until released.
The new owner applies the ordinary subscribe guards and answers with the same
one complete `page_response` below. No action or requestId is replayed.

A confirmed cold start of the `POLICY` worker can ask an already open tab to
subscribe again, including when a replacement process starts on the same node
under the same order. An ordinary pending `POLICY` request returned by placement
uses the same control. The socket master supplies the opening's full address
after its local update verdict. It uses the worker generation on the peer topic
internally. The browser matches only `page` and `params`.
See [the subscription lifetime](../signals/subscriptions.md#update-subscription).

The backend answers a subscription with a `page_response` signal carrying the
page key and the page scope payload:

```json
{"type": "page_response", "data": {"page": "<pageKey>", "payload": {"entities": {}, "data": {}, "lists": {}}}}
```

`page` lets the client drop a late response for a page it has left (see
[Page-signal routing by page key](#page-signal-routing-by-page-key)); `payload`
is a scope payload the normalizer ingests into the page scope, and optional
`pageSubscriptionProof` accompanies a snapshot
(`data = {page, payload?, pageSubscriptionProof?}`). The sections of `payload`
are each optional and omitted when empty:

- `entities` — entity fragments by slot;
- `data` — the scope's plain scalars and blobs, including framework shell keys
  such as `pageLabel`, `pageCopyright` and optional `pageTranslations`;
- `lists` — ordered list collections by list key. Each is
  `{"items": [{"itemKey": <key>, "slots": {…}}], "deleted": [<key>, …]}`, both
  arrays optional: a snapshot omits `deleted`, a delete-only delta omits
  `items`. A slot is an entity fragment (told apart by its `id`) or a plain
  value; the normalizer references the former and keeps the latter inline;
- `tables` — table row collections by table key, the same shape with `rows` in
  place of `items`. A row is
  `{"rowKey": <key>, "slots": {…}, "staleSources": [<sourceKey>, …]}`, where
  `staleSources` names the slots whose values have stopped being kept up to date
  and is **absent** on a row that is entirely current — which is nearly every
  row, so the ordinary case pays nothing for it. The same row envelope, with the
  same optional key, is what `table_window`, `table_viewport_delta`,
  `table_viewport_append` and `table_viewport_own_create` carry: a row reaches
  the client in one shape whichever frame brings it
  ([table-subscription.md](table-subscription.md)).

**A viewer of the admin view mode receives hidden values in these same shapes**
([../architecture/admin-view-mode.md](../architecture/admin-view-mode.md)). In
place of the value of a slot, of a field inside a slot or an entity fragment, or
of a key of `data`, the server writes the object `{"_hidden": true}`; a row's key
is never hidden, nor, in a typed table's row, its key field where it holds that
key. The frame of a page with a subscriber set of
its own keeps its signal name and its shape, with the same object in place of a
hidden value. A viewer's window may be served without the order or the search it
asked for — neither runs over a field hidden from them — and the window section
of the answer names the order that was served. A frame that core validates with
a schema accepts the mark wherever a field may be hidden (`hideable()`). The core
recognizes the object with `isHiddenValue` and hands the one `HIDDEN_VALUE` out
for a field a viewer's screen draws as hidden (`readHideableString`,
`readHideableBoolean`, `EntityCollection.hidden`).

**Every accepted page subscription is answered exactly once**, by one complete
`page_response` carrying everything the page renders: the page's own part, its
identity and its browser part with the first window of each viewport table
(HIL-1236). A page that contributes no payload sends `page_response` with an
empty one. The counts beside a window's filters follow the answer as a frame of
their own, because the client has a window to put them on only once the answer
opened it. A page re-sent after a failed delivery is answered the same way, by
the same one complete frame. That complete frame is the acknowledgement the
client waits on before it shows the page (`router.pageLoading`), so a page is
never shown and then taken away by a denial still in flight. A subscription
that is refused answers with `subscription_page_error` instead, and the client
waits on that the same way. A subscription at an address the page has since
left answers with `page_moved`, the third answer, below. A page that answered
none of the three would leave the client with nothing to wait for.
All three outcomes can carry the [translation revision and opening number](#page-signal-routing-by-page-key).

**A page with declared interface strings or words carries `payload.data.pageTranslations` in that complete `page_response`.**
`AbstractPage::withPageIdentity()` adds the optional `pageTranslations` key
inside `data.payload.data` alongside `pageLabel` and `pageCopyright`, after
`hideForViewer()` masks the page's own sections — with no second request,
command, signal, separate `payload` section or separate subscription, and with
the `page_response` envelope, direction, recipient and `page_subscribe`
unchanged
([language-and-region.md](../architecture/language-and-region.md#from-users-to-profile)).
Its value is `{"strings": TranslatedString[], "nouns": TranslatedNoun[]}` or
`null`, built by
[`PageTranslations`](../../../framework/backend/I18n/DTO/PageTranslations.php)
from only the strings and words declared directly on that page, in catalog
order. When `pageTranslations` is an object, both `strings` and `nouns` lists
are required, including `[]` on an empty side:

```json
{
  "type": "page_response",
  "data": {
    "page": "hilos_about",
    "payload": {
      "data": {
        "pageCopyright": null,
        "pageTranslations": {
          "strings": [
            {
              "key": "hint",
              "tag": "ru",
              "params": ["name"],
              "number": null,
              "text": "О проекте [[:name]]"
            },
            {
              "key": "missing_count",
              "tag": null,
              "params": ["count"],
              "number": "count",
              "text": null
            }
          ],
          "nouns": [
            {
              "key": "session",
              "tag": "ru",
              "title": "Сессии",
              "forms": {
                "one": "сессия",
                "few": "сессии",
                "many": "сессий"
              }
            }
          ]
        }
      }
    }
  }
}
```

- `strings[]` — [`TranslatedString`](../../../framework/backend/I18n/DTO/TranslatedString.php)
  (`HilosTranslatedString` in
  [`translatedText.ts`](../../../framework/frontend/core/src/language/translatedText.ts)):
  `{key: string, tag: string | null, params: string[], number: string | null, text: string | Record<string, string> | null}`,
  all five fields required. `params` lists only placeholder names, and `number`
  names the numeric parameter that picks the plural form or is `null` for a
  simple string. When `number` is `null`, a translated `text` is a single
  string; when `number` names a parameter, `text` is a map of whole phrases by
  the plural forms the winning `tag` requires.
- `nouns[]` — [`TranslatedNoun`](../../../framework/backend/I18n/DTO/TranslatedNoun.php)
  (`HilosTranslatedNoun` in `translatedText.ts`):
  `{key: string, tag: string | null, title: string | null, forms: Record<string, string> | null}`,
  all four fields required, carrying the heading and plural forms for the
  winning `tag`.
- **Missing individual translation:** when the page has a translation context,
  every declared key stays in `strings` or `nouns` even without a complete
  translation in the active or default language. A string then has `tag: null`
  and `text: null` while preserving `params` and `number` (as `missing_count`
  above); a word has `tag: null`, `title: null` and `forms: null`. Rendering
  falls back to `key`. Neither list carries the winning catalog source, skipped
  lookup candidates, language IDs or substituted parameter values.
- **Whole-set `null`:** when `HilosFeature::I18N` is enabled and the page
  declares at least one string or word in the translation catalog, but the
  connection's translation context is unavailable as a whole
  (`TabTranslations::forConnection()` returns `null`), the complete
  `page_response` carries `"pageTranslations": null`; on a repeated complete
  delivery this clears any previous set in the page scope.
- **Key omitted:** `pageTranslations` is omitted when `HilosFeature::I18N` is
  off, when the page has no entry in the translation catalog, or when its entry
  declares no strings and no words of its own (including a navigation-only
  entry), and on partial data-only `page_response` updates.

**A page that lives at another address answers `page_moved`.** The frame is
`{"type":"page_moved","data":{"page":"<pageKey>","params":{},"targetPage":"<pageKey>","targetParams":{}}}`.
`page` and `params` are the page and the params that were judged: the params
the subscription held, or, on a change of params, those params merged with the
change. `targetPage` and `targetParams` are the page and EVERY
param of the address to go to. Both maps are always objects on the wire, so an
empty map is `{}`, never `[]`. The server sends it in two places and in no
other:

- **On opening.** The page throws `PageMovedException` from its own check of
  the address (`resolvePageResource()`, `onSubscribeBeforeResponse()` or a typed
  subscribe hook) with the key of the target page and all the params of its
  address. The same answer comes from a change of params and from the
  re-judgment of an open page. A silent re-send of a debt never sends it. The
  access verdict comes first, as always, so only a subscriber who would have been
  let in at the old address is redirected. The page releases what it held for
  the connection, the registration of the subscription stays until the client's
  next `page_subscribe`, and the frame takes the place of `page_response`. A
  tracked delivery ends with the same `hilos_delivery_complete`.
- **Live.** The page was open, its row was updated, and the update changed the
  column the page's address is read from
  (`PageResource::addressedBy()`). The window gets the frame in the browser
  fan-out, before grouping
  ([A renamed address, before grouping](../architecture/browser-source-fanout.md#a-renamed-address-before-grouping)).

A target that is the page itself at the very address it was judged at is a
broken declaration of the page, not a move: it is logged as an error and
answered with `subscription_page_error` 500 `internal_error`, not with a loop of
subscriptions.

The client accepts the frame only for the current page with the params the
subscription holds now, as it does for `page_resubscribe`; a late one is
dropped. It builds the address with the navigator (`HilosRouter.resolvePath`)
and writes it over the current one with `HilosRouter.replacePath`, so no history
entry is added. When the target is the same page, the subscription repeats **in
place** under the new params: the page scope, `pageLoading`, the error and the
windows of the page's tables stay, as on `page_resubscribe`. The repeat goes as
`page_subscribe`, not as `page_update_subscription`, although only the params
change: on a per-instance page the new address names another instance, and only
a fresh subscription reaches the agent that serves it (*Rename* in
[Per-instance page subscriptions](../signals/routing.md#per-instance-page-subscriptions)).
For analytics it is a `change` within the same opening, not a new one.
When it is another page, the client leaves and subscribes in the ordinary way. When the navigator
cannot build the address, the client draws the "no such page" screen
(`not_served`, the same refusal as an unbuilt page) and the address bar stays.
The frame sets no page debt and carries no text for a person.

Example: the product "Morning meadow" is renamed "Summer meadow". A tab open at
`/product/morning-meadow` receives `page_moved` whose `targetParams` are
`{"slug":"summer-meadow"}`, replaces its address with `/product/summer-meadow`
and subscribes again to the same page. A visitor who opens
`/product/morning-meadow` after the rename gets the same frame in place of the
page, and the address bar shows `/product/summer-meadow`.

`page_moved` is a signal of its own, not a `subscription_page_error` with code
301, for two reasons. It has no text for a person and no debt, so it is not a
refusal. And a name outside the `subscription_page_` prefix is not held for a
late listener (the paragraph on held frames, below) and is not coalesced by
delivery.

A live page-data publisher may also send `page_response` with only changed
`payload.data`. `BrowserContext::publishPageData()` sends this data-only update
through the existing page subscription and viewer-hiding path; its payload
contains no `entities`, `lists`, `tables`, `windows` or `refusedWindows`
sections. It updates the current page scope but is not a subscription
acknowledgement and does not replace the complete first answer. The normalizer
writes only the keys a `page_response` carries. A missing key — such as
`data.pageTranslations` omitted on a partial `payload.data` update — keeps its
value in the scope. A complete answer clears a value by sending that key with
`null`, as a page that declares `SUPPLIES_DATES` does with
`data.pageCopyright` ([page-head.md](../architecture/page-head.md#copyright-mark))
and a page with declared interface strings or words does with
`data.pageTranslations` when the translation context is unavailable
([language-and-region.md](../architecture/language-and-region.md#from-users-to-profile)).
Only a complete page answer pays a page owed whole
([browser-source-fanout.md](../architecture/browser-source-fanout.md#what-a-debt-is-paid-with)).
See [`BrowserContext`](../../../framework/backend/Core/Browser/Context/BrowserContext.php).

When that refusal is a row deleted while the page was open, the same
`subscription_page_error` may carry `transitionMessage`, a non-empty server
phrase. `PageSubscriptionErrorSignalData::toArray()` omits the key when the
phrase is null. An ordinary refusal, a fresh subscribe and F5 omit the key.
The client does not assemble the phrase from the status or the error code.

**A frame a page sends under its own name before `page_response` is held for the
view that was not there yet.** The view is mounted only after the answer
releases the page, so a frame sent ahead of it has no listener at the moment it
lands. The client keeps the last frame of every `subscription_page_*` type and
replays it to a `projectSignal` listener that registers later, which is why such
a frame must carry the page's **whole** state and never a delta: a replayed
delta would double what was already delivered. `subscription_page_error` is the
one name under the prefix that is not held — a refusal is not a description of
the page, and replayed it would draw a ban the server has since lifted.

A page contributes the payload from the framework's `onSubscribe` via the
`buildPagePayload` hook, so a page never hand-rolls the signal. The `tables`
section rides the same envelope but the frontend consumes it last (the heavy
windowed primitive); see [data-model.md](data-model.md).

### Table window request correlation

A client `table_viewport` frame may carry a top-level, non-empty `requestId`.
The server echoes that optional string in `table_window.data.requestId` or
`table_window_refused.data.requestId` when the frame answers that tracked
request. Older untracked callers omit the field; a present empty string is
invalid, and `null` is not sent. The key is part of the frame payload, not the
server signal envelope: envelope `outcome`, routing and metadata are unchanged.
It is distinct from action acknowledgements and the delivery marker used to
order `signal_batch` subscription frames.

The PHP WebSocket DTO preserves the scalar request id through worker IPC and
parked delivery, and the window/refusal DTOs echo it on reply. It is not stored
on the long-lived `TableViewportSubscription`: held-window descriptors in
`page_subscribe` and reconnects omit it. Initial `page_response` windows and
`refusedWindows`, including those in a complete recovery answer, have no id;
neither do source-only or recovery catch-up `table_window` frames. Such a no-id
snapshot remains authoritative for the displayed window, but it cannot
acknowledge a tracked viewport request; only that request's own window or
refusal does. These fields do not change the existing page-subscription
delivery hold or inner-signal ordering. The active wire
contracts are [`WebSocketTableViewportSignalDTO`](../../../framework/backend/Socket/WebSocket/DTO/WebSocketTableViewportSignalDTO.php),
[`TableWindowSignalData`](../../../framework/backend/Core/Table/DTO/TableWindowSignalData.php),
and [`TableWindowRefusedSignalData`](../../../framework/backend/Core/Table/DTO/TableWindowRefusedSignalData.php).

### Group subscriptions (0..N)

A connection holds **any number** of group subscriptions concurrently; each is
unsubscribed individually or all at once, and they **survive page navigation**.
Groups are how a subset of clients shares editable data — the canonical case is
a language-picker present on every page: an admin edits the languages and every
subscribed client updates. Page-subs and group-subs are never merged into one
abstraction.

### Page-signal routing by page key

Every page signal carries its page key. The normalizer (see [data-model.md](data-model.md))
applies a signal only to the matching current page subscription and **drops** any
signal for a different page. Internal delivery tokens stay on the server.

On a full `page_response`, `subscription_page_error` or `page_moved` with
`data.translationRevision`, the optional `data.translationOpening` identifies
the exact opening on that socket. Opening A again after visiting B takes a
new number even when the language decision is unchanged. See
[Translation Decisions On The Wire](../architecture/language-and-region.md#translation-decisions-on-the-wire).
In the browser the connection judges the opening and the translation switch
judges the decision. The connection counts the `page_subscribe` frames it has
sent on the socket, as the server does, and drops an outcome that names an
earlier opening; a number above its count becomes the count. Every sender of that
frame in the SDK goes through `sendPageSubscribe()` of
[`HilosConnection.ts`](../../../framework/frontend/core/src/connection/HilosConnection.ts),
which keeps the count. What waits for the rest of its decision, and the order it
is applied in, are in
[Another language reaches the screen whole](core-and-connection.md#another-language-reaches-the-screen-whole).

## Mandatory declared authorization

Every action and every page-subscribe carries a **declared** authorizer. The
dispatch and subscribe layer refuses anything with no authorizer attached, and
"public" is an explicit declared authorizer — never a silent default. This makes
"forgot to check server-side" impossible by construction; client-side hiding
stays pure UX (see [rules-and-violations.md](rules-and-violations.md)).

## File upload via frame_binary

Files are uploaded only over the WebSocket `frame_binary` channel. Uploading
through any other channel (HTTP multipart, etc.) is a gross violation.

With `HilosFeature::UPLOADS` the channel has a protocol of its own: the
tracked actions `hilos_upload_init` (declare a file) and `hilos_upload_cancel`,
every chunk signed `[1 byte L][L bytes clientUploadId][file bytes]`, and the
`hilos_upload_state` frame carrying the whole state of one upload (`phase: null`
= gone). Nonempty uploads also use the two credit control frames below.
The browser's `hilos_upload_init` requires a top-level, non-empty string
`requestId`. A missing, empty or non-string id gets an `action_error` on the
same connection without a `requestId`, before routing the action.
The signed binary payload, init/cancel action payloads and upload-state frame
keep their existing shapes. Projects without `UPLOADS` keep their ordinary
`frame_binary` behavior. See [architecture/uploads.md](../architecture/uploads.md).
In the browser this protocol is spoken by `hilosUploads` from `@hilos/core`;
project code hands it a `File` and does not assemble action or binary frames.
See [The Browser Client](../architecture/uploads.md#the-browser-client).

### Upload credit

After the tracked init succeeds, the browser sends one text control request
for the **full declared raw file size**, not the next chunk size. Browser →
master, for a 200,000-byte file:

```json
{"type":"hilos_upload_credit_request","clientUploadId":"upload_1","bytes":200000}
```

These fields are top-level, with no `data` wrapper. This is not an action:
there is no `action`, `requestId` or action acknowledgement. The master stamps
`UploadCreditRequestSignalData` with the real WebSocket's internal `acceptKey`;
the browser neither supplies nor chooses it. A repeated demand must keep the
same full size, and the master checks the live upload's declared size,
receiving phase and owner before granting it.

Master → that browser connection, in the standard signal envelope:

```json
{"type":"hilos_upload_credit","data":{"clientUploadId":"upload_1","sendUpToBytes":65536}}
```

`sendUpToBytes` is an exclusive cumulative **raw file byte offset** from the
start of this upload on this connection. It excludes the upload-id signature
and WebSocket headers. The example permits offsets `[0, 65536)`. If 65,536
bytes have already been sent, a later boundary of 131,072 permits another
65,536; it does not grant an additional 131,072. The SDK keeps
`max(previousBoundary, receivedBoundary)`, so duplicate or older smaller
credits add no capacity. The signal has no page key or request correlation.

The client must not send binary bytes beyond that boundary. Before each
`File.slice()` it chooses
`min(65536, file.size - sentBytes, sendUpToBytes - sentBytes)` raw bytes.
With no remaining credit it waits for a credit event, without reading the
next slice. It also observes the existing socket `bufferedAmount` check.
A window may cover many chunks or the whole remaining file; this is not a
browser roundtrip per binary frame. An empty file needs no credit request,
reservation or credit wait: its ordinary init outcome is unchanged (the
current built-in `SizeLimitCheck` refuses it as `empty_file`).

Cancel, failure/gone, disconnect and a new connection/stream generation reset
the SDK's old permission and wake its waiters so the old stream stops. A
replacement socket declares eligible queued files again and requests fresh
credit. A gone/interrupted upload after owner loss does not carry its old
window to another owner.

The server validates signed raw input against current permission before
unbudgeted routing or worker/peer serialization, including admission of a
physical frame before waiting for its tail. Exhaustion withholds new upload
grants while worker, peer and control sockets continue to be read. Reservation,
processing receipts, shrink behavior and two-node ownership are defined once
in [The Raw-Byte Pool](../architecture/uploads.md#the-raw-byte-pool).

## Build-version check and forced refresh

A build timestamp lives in `.env` (`HILOS_BUILD_TIMESTAMP`, `dev` when unset),
is bumped at build time, and is carried in the `handshake` welcome frame — the
first frame the server sends on every connection. The SPA compares it on
every connect and reconnect. On mismatch, `createHilosConnection` defaults to
a full-page reload. One build version covers all message types so a long-lived
tab can detect a backend redeploy.

A single welcome can report both a build mismatch and the end of protected
mode after a disconnect. If a custom `onBuildMismatch` replaces the socket,
preserve the
[lift notification](core-and-connection.md#the-one-exception-a-node-frozen-for-a-destructive-operation)
when the new socket's welcome confirms the lift.

With a modal open and an unsaved draft, the refresh is not yanked out from under
the edit. The user keeps editing; a yellow warning by Save signals that a new
version is pending. The preferred path is a **"Refresh & keep my draft"** button
that serializes the open-modal descriptor and draft to localStorage, forces the
refresh, then rehydrates the modal and draft on load. The fallback is that a
successful save or closing the modal triggers the refresh. A restored draft is
re-judged by the backend under backend-only validation; credential-like fields
are never persisted (see [conflict-resolution.md](conflict-resolution.md)).

## Session-token rotation (HIL-582)

A login and any loss of the session's person rotate its token (HIL-1126), so its
previous value stops naming the session at either boundary. The new token can only
reach the browser through `Set-Cookie`, and the only frame that carries one is
the 101 — so it is traded for, not pushed:

1. the seam sends the initiating connection alone a framework
   `hilos_session_rotate` signal carrying a one-time `ticket`;
2. the client writes the ticket into an auxiliary cookie — the session cookie's
   name plus `_rotate`, `Path=/`, `SameSite=Strict`, 30 s, no `HttpOnly` (the
   session cookie itself is `HttpOnly`, which is why JS cannot write it) — and
   reconnects without the backoff pause;
3. the master reads that cookie on the next handshake, answers with the rotated
   token in the session `Set-Cookie`, erases the auxiliary cookie with a second
   one, burns the ticket, and drops the other connections of the old session,
   which come back into it carrying the new cookie. On a cluster it closes the
   sockets it holds and records close orders for the remaining keys in
   `browser_connections`.

On sign-out, the requesting tab receives the ticket, or the first live tab when
the session was ended remotely. Its siblings learn they are anonymous before
that ticket leaves, and are dropped after the cookie exchange. With no live tab,
the session changes token without issuing a ticket. At handshake, expiry or block
gives the ticket to the arriving connection. A presented cookie naming no session
is replaced there too, except when a ticket cookie accompanied it: a lost ticket
must not create an endless replacement-ticket/reconnect loop.

**The tab with the ticket tells the other tabs of its browser.** On receiving
`hilos_session_rotate` the client posts an empty message on the browser's
`BroadcastChannel` named `hilos.session-turn` (`HILOS_SESSION_TURN_CHANNEL`,
`framework/frontend/core/src/routing/pageTurn.ts`). The other tabs of the same
browser, which share the session through its cookie, count it as a page change
by a new session ([rules-and-violations.md](rules-and-violations.md), section E,
"A page change closes any open window") — unless the last answer they heard
already named another person, and no message came between that answer and the
one before it: a sign-out tells them so before its ticket leaves, and they count
that exit once, as the tab with the ticket does. A sign-in reaches them only on
their reconnect, after the message, so a window its answer raises there stays;
that answer is the same exchange as the message, and the next message — a
guest's lapsed session replaced by another guest's — counts again. The same
holds for an exit a tab hears only on its reconnect, after the message, when its
socket was down as the ticket left. The message carries nothing — the ticket
never leaves the tab that received it — nothing is written to browser storage,
and the wire gains no frame and no field.

**The reconnect waits for the replies the socket is still owed.** The rotation
signal is emitted from inside the action handler that logged in, so the action's
own `::success` is behind it on the wire; reconnecting on arrival would throw
away the answer to the click that caused the rotation. The client holds the
rotation until every outstanding `requestId` has been answered (or a 10 s grace
elapses), which is a guarantee rather than the hope that both frames land in one
batch.

**Continue waits for the current socket's page subscription.** After the socket
changes, Continue (`hilos_dismiss_session_ack`) waits until the existing
`PageSubscription` has actually sent the current page's subscription on that
socket. A `connected` state or `page_ready` remembered from the old socket does
not prove that. `runWhenSubscribed()` starts the action synchronously when the
subscription is sent, without an await between readiness and dispatch; it does
not wait for `page_response`.

One click enters the ordinary pending state and sends the action once when
ready. Leaving the page, closing or resetting the auth flow, or changing its
identity or scenario cancels a Continue that has not been sent. Established
connection unavailability ends pending with the existing error and permits a
retry. Canceling after dispatch does not undo the server mutation. This wait
belongs only to Continue; other auth actions and `ActionLifecycle` do not gain
a buffer. It adds no frames or fields to the wire.

A ticket that is unknown, expired, malformed or already spent is not an error:
the handshake is served by the ordinary cookie rule, and the auxiliary cookie is
erased all the same, so it is never presented twice. The session cookie name
rides the `handshake` welcome frame (`sessionCookieName`) because it is
deployment configuration, and without it the client cannot name the cookie it
has to write. The welcome frame also always carries `sessionCookieDomain`
(`string | null`, `null` when the session cookie is host-only): the server
reports the `Domain` attribute it applied to `Set-Cookie` on this handshake so
the tab writes the auxiliary rotation-ticket cookie with the same `Domain` when
the socket lives on another host of the same site, and so `/privacy` erases that
cookie with the same `Domain` in addition to its host-only erasure.

**A live access-loss reason travels with the frame that removes the identity.**
The existing `hilos_session_state.accessLossReason` is reflected in
`handshake_response.data.accessLossReason`: `null`, `account_blocked`,
`ended_by_administrator`, `ended_from_another_browser`, `password_changed`, or
`password_recovered`. Each outgoing handshake writes the field, including
`null`, and only an anonymous identity may carry a reason. The key is required.
The PHP DTO parsers reject a missing key or a value of the wrong type as a
format error, and reject an unknown string as an unknown reason, as before.
The SDK rejects a missing key for the whole `handshake_response` at the parse
boundary, and that frame's identity is not published. A present unknown string
or a value of the wrong type reads as `null`, and there is no shared phrase.
This is context for one live delivery, not session history. Neither the reason
payload nor its warning copy names either person. `ended_by_administrator`
accompanies one or all sessions an administrator ends for a person
(`hilos_user_session_end` and `hilos_user_sessions_end_all`).
`ended_from_another_browser` accompanies one session or the other sessions
ended from the person's profile
(`hilos_session_end` and `hilos_sessions_end_others`). `password_changed`
accompanies other sessions ended after a password change; `password_recovered`
accompanies other sessions ended by each of the three password-recovery
branches. `account_blocked` keeps its existing meaning for live enforcement of
ordinary sessions. Ending an outgoing `P→C` impersonating session completely
signs it out with the operation's reason; ending an incoming `A→P` takeover
returns to `A` without an access-loss reason. Stopping impersonation, voluntary
sign-out, expiry, merge or erasure, a cold handshake, and a blocked sign-in
refused before a live identity carry no reason. The holder, sibling tabs and the
in-place sign-out fallback use the same existing delivery path; cluster delivery
is unchanged.

**Core latches a warning for an explained live identity loss.** It normalizes the
reason in each handshake before publishing the current identity, then latches a
recognized reason only when a previously signed-in identity becomes anonymous.
The four ended-session reasons share one document-local latch. A cold guest, a
first refusal of blocked sign-in, or a missing, unknown or null reason does not
create a warning; a later anonymous handshake with `null` does not clear one
already latched. A new signed-in identity clears the latch. Explicit navigation clears any of the
four ended-session reasons and shows the destination as an ordinary guest page;
a new document starts without the latch. Anonymous reconnects after cookie
rotation preserve the warning without reopening a modal. `account_blocked`
remains on its separate card and keeps its existing clearing rules: dismissing
that card or unblocking clears it. Moving between surfaces does not transfer one
reason to the other. It has no timer or separate close control. The warning is
unconditional: there is no dirty-state check or discard confirmation, draft
persistence or restoration, or shared dirty registry.

**The SDK views remove inaccessible content and show the shared notice.** On
any of the four ended-session reasons, `HilosView` replaces the current view
with the in-place sign-in surface when configured, except on the public status
page (`HilosPages.PUBLIC_STATUS`). The persistent notice uses the shared copy
for each reason: “Your session was ended by an administrator. Any unsaved
changes were lost.” for `ended_by_administrator`,
“Your session was ended from another browser. Any unsaved changes were lost.”
for `ended_from_another_browser`,
“Your session has ended because the password was changed. Any unsaved changes
were lost.” for `password_changed`, and “Your session has ended because the
password was reset. Any unsaved changes were lost.” for `password_recovered`.
On `account_blocked`, the existing layout replaces its content with the “Access
closed” card, where “Any unsaved changes were lost.” appears beside the reason.
If no auth surface is configured, the inaccessible view is still removed and its
warning remains. The header and footer keep their existing contract. Old views,
dialogs and departure copies are removed. Core waits for the existing page
answer while forgetting the old page scope and held frames; a late guest
`page_response` cannot restore the old view over the warning. It changes no
route; the existing subscription remains, and no new subscription or page data
is sent. The three SDKs read one document-local controller and shared copy,
expose a persistent polite Bootstrap status, and return focus through the
existing `focusInitial` path. No second auth modal opens, and the existing auth
gate and 401 resume/action replay are not extended by this notice. There are no
new frames, timers or requests, and the warning does not inspect or preserve
unsaved state.

## Moving a tab to another master

`connection_move` is a master's request to a browser connection of its own:
reconnect through the shared entrance, which picks the master. The frame names
no destination. Its payload is `{waitMs}`, the longest wait for outstanding
action replies in milliseconds, a non-negative integer. The client reports a
frame without a readable `waitMs` as a parse failure and keeps the socket.

When a drain closes its browser entrance, a master not yet on its way out sends
it to each of its tabs past the handshake, with `waitMs` 10000. Fifteen seconds
later it closes whoever is still connected, unless the drain was lifted or the
node began to stop before that: see *Draining a master* in
[R4 operations](../architecture/daemon-lifecycle.md#r4-operations).

The core makes the move (`HilosConnection`); a view package or a project writes
nothing for it:

1. It draws a random delay the way the first retry of a dropped socket does, up
   to one second by default, because every tab of that master hears the request
   at once. Until the delay ends the tab works as usual.
2. It waits until every action sent with a `requestId` has been answered, one
   sent since the request included, but no longer than `waitMs` counted from the
   end of the delay. A `table_viewport` request is not waited for.
3. It replaces the socket without a retry pause. An action still unanswered
   settles as it does on any dropped connection.

**One socket is replaced once.** The wait is the one a
[session rotation](#session-token-rotation-hil-582) uses. While either is
pending, another `connection_move` adds nothing: the reconnect already coming is
the move. A rotation that arrives during a move writes its ticket cookie and
takes the reconnect over with its own 10 s grace. A dropped socket, `close()`
and any other reconnect cancel the pending move.

**The next socket is an ordinary reconnect.** The cookie names the session on
its 101, the open page is subscribed again and its
[access](../architecture/page-access-control.md) is checked afresh. An upload in
progress starts again from its first byte.

## Backend contract surface (the gate)

This protocol implies backend changes to the FE↔BE contract. Each passes the
Contract approval gate in [agents.md](../../../agents.md) before implementation,
listing the exact fields, signals, DTOs, and routes that change:

- the `httpOnly + Secure + SameSite` session cookie set at login/handshake, read
  from the handshake cookies; token-in-query retired;
- the server-side session store (`Hilos::$db` rows + `Hilos::$rt` presence),
  opaque-id keyed;
- the server-minted, socket-derived `connId`; the client-supplied acceptKey
  stops crossing to the client;
- the client-minted `requestId` echoed on `::success` / `::fail`, and since
  HIL-792 living on to the echo of the record the action writes;
- the addressed `table_viewport_own_create` signal: the author's own new row with
  the index it takes in that author's window, the new counts, the current boundary
  anchors, and the `requestId`
  of the press behind it;
- the page key carried on every page signal;
- the build timestamp carried in the `handshake` welcome frame;
- a mandatory declared authorizer on every action and page-subscribe.

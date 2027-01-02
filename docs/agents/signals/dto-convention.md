# Signal DTO Convention

Every signal carries a payload object implementing `SignalDataInterface`.

Internal entity references and action targets follow
[entity references](../orm/entity-references.md). Resolve external codes at the
entry boundary, then serialize the captured primary ID and check its coordinates
before writing.

## Base types

| Class | Use |
|---|---|
| `WebSocketSignalData` | Wraps WS-bound data with `targetAcceptKey` or `targetGroup` |
| `AgentSignalData` | Wraps agent-to-agent data with inner `$data` and the receipt number of the action that sent it (`receipt`) |
| `TranslatedGroupSignalData` | Carries one publication to a group whose content depends on the reader's language: `editions`, each a distinct content with the language pairs that read it. It is the inner data of a `WebSocketSignalData` with `targetGroup`; the browser receives [the content of its own edition](../architecture/browser-source-fanout.md#updates-written-for-each-reader), never this form |

## Creating a signal DTO

```php
// SignalDataInterface requires toArray() and static fromArray(); BaseDTO adds toJson()/fromJson()
final class ModerationBotRequestSignalData extends BaseDTO implements SignalDataInterface {
    public function __construct(
        public readonly string $message,
        public readonly int $botId,
    ) {}

    public function toArray(): array {
        return ['message' => $this->message, 'botId' => $this->botId];
    }
}
```

## Naming convention

- `*SignalData` — signal payload DTO (not persisted, not DB-related)
- `*SignalDTO` — framework-internal signal envelope (rarely created by app code)
- `*ActionDTO` — action payload from client → server (parsed in `onAction`)

## Topology-driven inbound signal DTOs

Declare inner payload DTO classes in page `ACTIONS`, page `SIGNALS`, or agent
`AGENT_SIGNALS`. `TopologyValidator` checks class existence,
`SignalDataInterface` implementation, and duplicate ownership at startup.
Dispatch layers parse raw or loosely typed payloads before handlers run:

| Inbound path | Topology constant | Computed registry | Parser |
|---|---|---|---|
| Client action | `Page::ACTIONS` | `Hilos::getActionDtoRoutes()` | `HilosPageFactory::createActionPayloadDTO()` |
| Page-routed agent signal | `Page::SIGNALS[AGENT_SIGNAL]` | `Hilos::getPageSignalDtoRoutes()` | `HilosPageFactory::createPageSignalPayloadDTO()` |
| Agent-owned signal | `Agent::AGENT_SIGNALS` | `Hilos::getAgentSignalDtoRoutes()` | `SignalRouter::createAgentSignalPayloadDTO()` |
| Agent-owned CLI command | `Agent::AGENT_COMMANDS` | `Hilos::getCommandDtoRoutes()` | `SignalRouter::createCommandPayloadDTO()` |

The three `SignalDataInterface` parsers — page signal, agent signal, and CLI
command — keep their own public signatures and their own contextual exceptions,
but hydrate through one shared call, `SignalPayloadHydrator::hydrate()`. Add a
new inbound path there rather than repeating the class-string check and the
`fromArray()` call. The client-action row is a different contract
(`ActionPayloadDTO`, with `UnknownActionPayloadDTO` as its passthrough) and does
not go through the hydrator.

An action DTO reads the fields its action is defined by with
`BaseDTO::requireString()` (see the section below), which throws
`InvalidFormatException` when the key is absent or holds a non-string; an empty
string passes through, because a field the user left blank is real input and the
handler validates it itself.
`PageSignalRouter::dispatchAction()` builds the DTO inside its action try, so the
refusal becomes the tracked action's fail-ack. The one place it cannot reach is
`onActionException()` — that hook is handed the DTO that could not be built — so
an untracked action's refused payload leaves only the log line.

The parsers take the payload's data with `SignalDataInterface::toArray()`, which
the interface guarantees. Do not gate that call behind `instanceof BaseDTO`:
`BaseDTO` only adds `toJson()`/`fromJson()`, so the check silently replaced the
payload of any non-`BaseDTO` implementation with an empty array.

Routing-only entries — list-style signal name strings, type-wide page routes such
as `FRAME_BINARY => []`, or agent signals that intentionally passthrough — keep
generic inner payloads. Every known agent-signal case that consumes a concrete
inner DTO follows the
[inner payload narrowing rule](../code-style/signal-handlers.md#inner-payload-narrowing).
Dispatch-time parsing does not replace that check, including when topology
already declares the DTO.

Topology mismatch after declaration is a contract error:
`InvalidAgentSignalPayloadException` for agent and page-routed agent signals,
`InvalidCommandPayloadException` for CLI commands, `InvalidActionPayloadException`
for actions.

### Reading the payload in `fromArray()`

A `fromArray()` refuses a payload it cannot be built from; it does not fill the
gap. The full rule, with the reasoning and the machine check that enforces it,
is in [code-style/method-contracts.md](../code-style/method-contracts.md); what
a signal DTO needs from it is three sentences:

- A field the signal has no meaning without is **required**: absent, or of
  another type, and the reader throws `InvalidFormatException`.
- A field the sender may legitimately leave out is **nullable**, and its absence
  arrives as `null` — not as `''`, `0` or an empty section standing in for one.
- Agreement *between* fields stays in the constructor, where the whole object is
  visible; `MailSendSignalData` is the sample. `fromArray()` answers presence and
  type, and nothing else.

`BaseDTO` carries the readers — `requireString()`, `requireInt()`,
`requireArray()`, `requireBool()`, `requireFloat()`, `requireIntOrString()` and
an `optional*()` twin of each — so a DTO neither writes the check nor picks the
exception. The set grows on demand.

A boolean field is the one that reads as harmless and is not: `?? false` answers
an absent flag and a flag the sender lowered on purpose with the same value, so
the receiver acts on a decision nobody made. `requireBool()` separates them.

The two readers that admit more than one type do so because the wire, not the
field, is loose: `requireFloat()` widens an integer, since `json_encode(0.0)`
writes `0` and a whole float comes back as one; `requireIntOrString()` carries a
row key, which is whatever the table's own key column holds.

The internal peer and daemon-to-worker envelopes opt in to
`JSON_PRESERVE_ZERO_FRACTION` when they carry a WebSocket action. This preserves
the decoded numeric type until the action's DTO validates the payload.

Associative JSON decoding (`BaseDTO::decodePayload()`, `json_decode(..., true)`)
and `(array)$stdClass` collapse `{}` into `[]` and turn integer-string object
keys (`"0"`, `"1"`, ...) into integer list keys (`array_is_list()` becomes
`true`), while a shallow `(array)` cast leaves nested objects as `stdClass`:

- When a field carried over worker IPC or peer JSON must keep a JSON object
  (`{}` or `{"0": ...}`) distinct from a list, recover its `stdClass` shape from
  the raw JSON frame on **every** JSON entry point that can hydrate the DTO —
  `fromJson()` on the DTO and its envelope base (`WorkerDTO::fromJson()`,
  `HttpRequestDTO::fromJson()`) alongside the dispatch factories
  (`WorkerDTO::factoryWorkerDTO()`, `PeerDTO::fromWireData()`; see
  `BrowserSignalJsonShape::restore()` and
  `HttpRequestDTO::restoreSignalJsonHeaders()`). Restoring only in a factory
  breaks callers and tests that hydrate a concrete DTO through `fromJson()`.
- At a JSON protocol or admission boundary where `{}` versus `[]` or nested
  object versus list is part of the contract, decode without `associative: true`
  and keep `stdClass` until every container-shape check has run. Agree on one
  representation per seam — `stdClass` trees before admission, recursively
  normalized PHP arrays after validation (`McpAdmittedCall`), never a shallow
  `(array)` cast. When an outer envelope (such as a runner's `params`) only
  requires a JSON object before target lookup, access or level checks, check
  `instanceof stdClass` on the envelope and defer PHP-map key checks
  (`$value === [] || !array_is_list($value)`) to the target's own argument
  check so a numeric key like `"0"` does not pre-empt `not_found` or
  `wrong_level`.

The refusal is invisible from outside the DTO, and deliberately so. On the
hydrated paths `SignalPayloadHydrator` wraps it as
`InvalidAgentSignalPayloadException` or `InvalidCommandPayloadException` (the
table below), and on the envelope path `SignalDataEnvelope::decode()` catches it,
logs a warning naming the class and the cause, and degrades to an untyped
`SignalData` — the same handling a frame of an unknown type gets. A payload that
would have become a DTO full of zeros now becomes a logged refusal instead.

### Broken declaration vs rejected payload

Hydration failures split by the *moment* they happen, not by the exception type
that surfaces:

| Failure | Meaning | Exception |
|---|---|---|
| Declared class-string does not exist, or does not implement `SignalDataInterface` | Hydration never starts — the topology registry is wrong | `BrokenSignalPayloadDtoException` |
| `fromArray()` threw | The declared class exists and rejected this payload | `InvalidAgentSignalPayloadException` / `InvalidCommandPayloadException` |

Both are `AgentException` children, so `WorkerManager` still logs them once
under the owning agent and the worker survives. Do not split them by `\Error`
against `\Exception` instead: a typical `fromArray()` fails with a `TypeError`
from its own typed constructor, which would read as a broken class every time.

`TopologyValidator` rejects an unusable class-string at startup, so a broken
declaration should never reach dispatch. `BrokenSignalPayloadDtoException` is
the second line: registries are computed from `AGENTS` and `PAGES` at runtime,
and before it existed a broken entry fell through as a silent passthrough that
delivered an unparsed payload to a handler typed for the declared DTO.

## Secret fields of an action payload

Analytics records the payload of every client action — as the master reads the
frame, as the agent receives it, and under the HTTP request that caused it. A
password or a code written there would sit in a table and in every full backup
of it, so the action says which of its fields must never be written as they
came.

**Every concrete action DTO declares `public const array SECRET_FIELDS`**: the
payload keys that hold a secret, `[]` when there are none. There is no default.
`ActionPayloadDTO` names the constant (`META_SECRET_FIELDS`) and declares none,
and neither does an abstract intermediate class such as `TableBulkActionDTO`:
the check asks `defined()`, and a constant up the chain would answer for every
action below it, the one that forgot included. `UnknownActionPayloadDTO` is the
one exception — it is in no registry, and its payload is unknown by definition.

A secret is a value that, presented, lets its bearer act for a person or for the
system: a password, a confirmation code, a one-time link token, the key of an
OAuth trip, an OAuth code, a client secret, the signature of a passkey
assertion, the secret of a push subscription. Not a secret: an identifier, a
flag saying which way of confirming was used (`backupCode`, `proofBackup`,
`trustDevice`), a state the server signed itself, the public parts of a passkey.
A nested object that carries a secret is declared by its key, whole — the step-up
action declares `passkey`, not the signature inside it.

Declare through the DTO's own key constants where it has them:

```php
final class ProfileChangePasswordActionDTO extends ActionPayloadDTO
{
    public const string CODE = 'code';
    public const string NEW_PASSWORD = 'newPassword';
    public const string SIGN_OUT_OTHERS = 'signOutOthers';

    public const array SECRET_FIELDS = [self::CODE, self::NEW_PASSWORD];
}
```

**The start refuses an action that says nothing.** `TopologyValidator` checks
every DTO in both action registries — page `ACTIONS` and agent `AGENT_ACTIONS` —
and a missing constant, or one that is not a list of non-empty keys, is an
`InvalidTopologyException` naming the action and the class. It runs at every
start of every process and in each demo's topology test, so a new action cannot
ship silent: the question is asked of whoever adds it, which is the only person
who knows the answer. A check by similar-looking key names was weighed and
refused — it misses the next field called `pin`, `otp` or `invite`, which is
exactly how the payloads came to hold passwords.

**What analytics does with the declaration.** The DTO still declares
`SECRET_FIELDS`, and topology validation still refuses an action that declares
nothing. This declaration does not authorize analytics to retain any of the
action's body. `AnalyticsCollector` writes the action name and correlation key
with `payload: null` for browser actions and agent reactions, including names
the topology knows. System, cron, worker and API-agent signals also omit their
bodies; an HTTP request omits arbitrary body parameters. The discard happens
before the node journal, because its file is storage too
([../architecture/analytics.md](../architecture/analytics.md)).
`SignalRouter::actionSecretFields()` and `SecretPayloadMask` remain available
for other explicit masking needs and historical data, not as a reason to put
action contents in a new analytics record.

## Outbound server→client WebSocket signals (decision)

**Decision: defer.** Do not add a backend topology registry for outbound WS
signals in the current framework cycle.

Inbound topology solves a different problem: untrusted wire JSON must be parsed
and validated before handlers run, and duplicate ownership must fail at startup.
Outbound signals are constructed in trusted server code
(`sendToUser()`, `sendToGroup()`, `sendToAllUsers()`) with typed
`*SignalData` objects and serialized through `toArray()` in
`DaemonManager::sendSignalToWebSocketClient()`. There is no raw inbound payload
to parse at send time.

| Possible benefit | Current coverage | Registry value |
|---|---|---|
| Contract documentation | PHP `*SignalData` classes; frontend `SignalDefinition` parsers | Low — adds a third registry to maintain |
| Allowlist validation | PHP types on `$data`; tests and code review | Low — mismatched `signalName`/DTO is a dev bug, not user input |
| Frontend codegen | Manual `SignalDefinition` modules per project | Medium only with a separate codegen tooling spike |

Keep outbound contracts on:

- backend `*SignalData` classes (authoritative payload shape),
- frontend `SignalDefinition` modules (runtime parse/narrow on receive),
- existing out-of-scope notes in `app-topology.md` and `routing.md`.

If backend/frontend drift becomes painful, prefer a **separate** dev-time spike
for one of:

- static analysis or unit tests that pair wire `type` with PHP DTO class at
  send sites,
- codegen from PHP `*SignalData` into TypeScript `SignalDefinition` factories.

Do not mirror inbound `Page::ACTIONS` / `Page::SIGNALS` topology for outbound
WS delivery — it would expand the contract gate without solving untrusted-input
validation.

## Receiving agent-to-agent signal

Agent and page `onSignalAgent()` handlers follow
[Signal Handlers](../code-style/signal-handlers.md), which owns the `switch`
shape, the inner payload guard and the complete example. The same rule applies
to DTOs declared in topology.

For page-routed agent signals, declare the inner DTO in `Page::SIGNALS` and
type private handlers with that DTO. `PageSignalRouter::dispatchAgentSignal()`
parses through `HilosPageFactory::createPageSignalPayloadDTO()` before
`onSignalAgent()`.

A signal name declared in a page's `SIGNALS[AGENT_SIGNAL]` is that page's
own reply. `WorkerManager` asks `PageSignalRouter::ownsAgentSignal()` and
delivers it only to the page router; the serving agent's `onSignalAgent()` is
not called. Do not add a `case` for a page reply to the serving agent. Its
`default` still throws `AgentUnknownSignalException` for a name declared by
neither the agent nor the page, and `WorkerManager` still logs that failure
at `ERROR` in the agent's log.

`WorkerManager` catches `AgentException` around agent and page signal dispatch
and logs the failure once under the owning agent.

When a page-routed agent signal is an async continuation of a user action and
its business validation failure should reuse the page action error contract,
make the inner payload implement `ActionErrorSignalDataInterface`. Then a
`ValidationException` from the page `onSignalAgent()` handler is converted by
`PageSignalRouter` into that page's `onActionException()` hook with the
payload-provided accept key, action name, and action DTO data. Keep contract or
stale-signal failures under `AgentException`; those are logged, not sent to the
client.

A worker limits every outgoing agent signal to
`SocketConstants::MAX_AGENT_SIGNAL_BYTES` (4 MiB), counting the complete IPC
line including its envelope and terminating LF. This applies to signals sent
from a worker by an agent or page, regardless of where the recipient is placed;
exactly 4 MiB is allowed, and a larger line is refused before queueing or
routing. A signal sent directly by the master is outside this worker check.

When a signal carries a set that can grow, send a stable transfer reference
instead of the rows, then have the receiving agent read the rows in bounded
portions. For example,
[`GuestCartTransferOfferSignalData`](../../../demo/ecommerce-shop/backend/Core/Router/DTO/GuestCartTransferOfferSignalData.php#L22)
carries the transfer and user IDs, while
[`GuestCartsLibraryAgent::RECEIVED_ROWS_PER_ATTEMPT`](../../../demo/ecommerce-shop/backend/Agents/GuestCartsLibraryAgent.php#L155)
sets the number of rows read per attempt.

## Declaring a signal type's delivery

Signal payloads are confirmed by default. To declare an agent or browser signal
unconfirmed, make its payload implement `UnconfirmedSignalData`. Use this only
when the next signal of that type replaces one that was lost; for example, a
complete fresh snapshot can supersede an earlier snapshot.

The router carries the declaration in the signal envelope's `delivery` meta
field. Peer frames select `Unguaranteed` for an unconfirmed signal; the peer
wire does not carry the worker-local `sendId` or a delivery outcome for it.
Confirmed peer agent signals keep their `Request` class, `Control` lane,
`afterWrites` mark and `Agent` order group. Upload portions retain their own
`Reliable` / `Data` declaration. Browser frames are `Reliable` by default and
`Unguaranteed` when marked, and neither class gives an outcome to the sending
agent.

`FrameworkSignalDeliveryTest::UNCONFIRMED` is the framework guard: every
framework payload implementing this marker must have a snapshot entry that
states why a later signal replaces a lost one. The snapshot names five
payloads.
`DaemonMasterMeasurementsSignalData`: the next measurement is a fresh,
complete snapshot.
`NodeLogIndexSignalData`: the next report carries the node's whole log index.
`DaemonPictureWatchSignalData`: the watch is renewed on a timer, and its lease
ends a lost cancel.
`LogsIndexWatchSignalData`: the viewer count is renewed on a timer within its
lease.
`AnalyticsJournalProgressSignalData`: the next report of a node's analytics
journal covers everything up to its own, later moment.

## Indexed agent signal DTOs

When a signal DTO is used as the inner payload for an indexed agent signal,
declare both `AgentSignalConfigKey::INDEX_FIELD` and
`AgentSignalConfigKey::DTO` in `Agent::AGENT_SIGNALS`. Its `toArray()` must
include the field named in `INDEX_FIELD`. The framework extracts the agent
index from `toArray()` at dispatch time — a missing or zero/empty-string field
produces no destination.

```php
// INDEX_FIELD => 'botId'  →  toArray() must expose 'botId'
final class BotAgentSignalData extends BaseDTO implements SignalDataInterface
{
    public function __construct(public readonly int $botId) {}

    public function toArray(): array
    {
        return ['botId' => $this->botId];
    }
}
```

## declare(strict_types=1) required

All DTO files must have `declare(strict_types=1)` at the top.

# Exceptions

Read this when choosing exception classes, changing `@throws`, or reviewing
error handling in Hilos PHP code.

## Exception taxonomy

| Exception family | Use for... |
|---|---|
| `ValidationException` and children | User input, DTO payloads, domain validation, missing entity for update/delete |
| `TableActionException` | Table/page action validation that should be returned as table action error |
| `DatabaseException` | SQL, DB connection, query execution, schema/migration/DB infrastructure failures |
| `RtBaseException` | Runtime state (`Hilos::$rt`) collections, RT actions, RT sync, RT truth-source failures |
| `PageSubscriptionException` and children | Page subscription failures that should become subscription page errors |
| `AgentException` and children | Agent lifecycle, agent lookup, daemon/worker agent registration failures |
| `LogicException` | Framework or application invariant violations, not user-correctable input |
| `HilosException` | Broad public contract when the caller only needs "Hilos failure" |

### The `PersonFacingFailure` declaration

`Hilos\Core\Exception\PersonFacingFailure` declares that an exception's
`getMessage()` is safe text written for the person who asked. It is independent
of the exception family and of the `MalformedInput` and `WiringRefusal` markers
below. `ValidationException` carries it for all its children, including
`TableActionException`. `ActionRateLimitedException`, `ActionViewModeException`
and `ActionImpersonationException` implement it without leaving `PageException`
or changing their HTTP statuses, error codes or retry hints.

Keep the existing family for catching and `@throws`; do not reparent an
exception to make its message public. Never apply the marker to diagnostic
text. `ActionFailureReason::forClient()` publishes marked action messages and
uses the generic reason for unmarked failures. The source of refusal words,
page status catalog and admin-detail limits are canonical in
[wire-protocol.md](../frontend/wire-protocol.md#a-failure-reason-is-a-domain-sentence-never-an-engine-message).

### The `MalformedInput` marker

`Hilos\Core\Exception\MalformedInput` is an empty interface an exception implements
to say what the failure **is**: the input that arrived could not be parsed. A line
that does not decode, a payload that decodes into the wrong shape, a frame whose
opcode no reader knows, an HTTP request where a handshake was expected.

The criterion is shape, not meaning. An input that parsed and was then refused by a
domain rule — empty, too long, already taken, no such item — is a `ValidationException`
without the marker. `InvalidFormatException` is the one child of that family which
does carry it, because a value whose syntax is wrong never parsed in the first place.
The marker also says nothing about blame: the format exceptions are reached both from
the wire and from a payload assembled inside the master process, so "malformed" is not
the same claim as "the client is at fault".

Read paths ask for the marker instead of matching the class against a list they keep.
`ClientReadFailureLog` is the one that decides the journal level with it: a refused
input is the daily work of an open port and goes in as a warning, so the error level
stays with failures that mean the node itself is broken.

Most classes get the marker by inheritance — `InvalidFormatException`,
`WebSocketException`, `MessageTooLongException` and `PeerTransportException` carry it
for their children. Write `implements MalformedInput` only where no base already does.

A new exception in a directory the node reads the wire in — `Core/Exception`,
`Core/Agent/Exception`, `Core/Http/Exception`, `Socket/Exception`,
`Socket/Exception/Base`, `Socket/WebSocket/Exception`, `Socket/Worker/Exception`,
`Cluster/Exception` — must therefore do one of three things: carry the marker, extend
a base that carries it, or be named with a reason in the exempt list of the
`MALFORMED-INPUT-MARKER` rule. The rule also fails when one of the four bases above
loses `implements MalformedInput` from its own declaration, which would unmark a whole
branch at once.

### The `WiringRefusal` marker

`Hilos\WiringRefusal` is another empty interface, and it says the
opposite sort of thing: the failure is not about the data at all, it is the wiring
refusing. `DbCollectionNotReadableException` and `RtCollectionNotReadableException`
carry it — a collection this process never declared it reads, in two exception
families that share no base below `HilosException`.

It exists because such a refusal is the one failure that must not be answered with
a fallback. A permission check reading `false` out of it denies a user who has the
right; a lookup reading an empty list out of it renders a page that is not empty.
Both happened before the marker existed.

A broad `catch` around a read of `Hilos::$db` or `Hilos::$rt` is therefore a
machine-checked violation — `WIRING-REFUSAL-SWALLOWED`, with three ways out. The
whole of it is in [wiring-refusals.md](wiring-refusals.md).

### PHP warnings log before `catch`

Every `BaseManager` process — `DaemonManager`, `WorkerManager`,
`CliMonitorManager` and `DockerManager` — installs `BaseManager::errorHandler()`.
On an unmasked PHP warning, notice or deprecation, that handler writes up to
`ErrorConstants::ERROR_MESSAGE_MAX_LENGTH` bytes of the engine message to the
process log and calls `onError()` (requesting manager stop) **before** it throws
`ErrorException`.

A `try` / `catch` around code that touches untrusted client input or secrets
therefore comes too late to scrub a PHP warning: PHP often quotes the offending
value in the warning itself (such as a missing array key), and the line is
already in the journal before `catch` runs. At dispatch, `WorkerManager` masks
PHP warnings only around `POST` `onSignalHttpRequest()`
([agent-http-routes.md](../architecture/agent-http-routes.md#when-nobody-answers))
and `McpOperationDelivery::deliver()` — not around `GET` routes, general
`AGENT_SIGNAL` handlers, `onTick()`, `onSentSignalFailed()` or other callbacks.

Validate input shapes and keys explicitly instead of relying on `catch` to hide
engine warnings. Around an executor, formatter or callback boundary that
receives client values and must keep raw text out of logs even if project code
raises a PHP error, wrap the call in a temporary `set_error_handler` restored in
`finally` that forwards a fixed diagnostic without client values to the previous
handler — `McpOperationErrorMask::run()` in
`framework/backend/Mcp/McpOperationErrorMask.php` is the reference shape.

### Page subscription exception vocabulary

`PageSubscriptionException` has a deliberately complete set of HTTP-status
children: `PageBadRequestException` (400), `PageUnauthorizedException` (401),
`PageForbiddenException` (403), `PageResourceNotFoundException` (404),
`PageConflictException` (409), `PageGoneException` (410), and
`PageInternalErrorException` (500), plus the route-param pair
`MissingPageRouteParamException` / `InvalidPageRouteParamException` (both 400).

This is intentional public API for projects to throw from
`onSubscribeBeforeResponse()` / `onUpdateSubscription()` domain checks. Some classes are not thrown anywhere in
framework or demo code yet — that is expected. Do not delete them as "dead code":
they exist so a project always has the right status class without re-inventing
one, and `PageSignalRouter` maps each to a `subscription_page_error` signal,
except `PageMovedException`.

`PageMovedException` (301, error code `moved`) is the one child that is not a
refusal. A page throws it from its own check of the address —
`resolvePageResource()`, `onSubscribeBeforeResponse()` or a typed subscribe
hook — with the key of the page and ALL the params of the address it lives at
now, as strings. `PageSignalRouter` answers it with a `page_moved` frame, not
with a `subscription_page_error`: a move has no words for a person and no page
debt ([wire-protocol.md](../frontend/wire-protocol.md#page-subscriptions-01)).
A target that is the page itself at the same address is a broken declaration
and is answered as `PageInternalErrorException`.

The message of these exceptions is written for the journal, not for the client:
it may name keys, ids and collections. `PageSubscriptionErrorSignalData::forStatus()`
supplies the frame's required `title` and `message` from `PageErrorMessages`,
alongside the status and error code. The action marker does not publish a page
subscription exception's diagnostic text; see the wire-protocol rule above.

`PageInternalErrorException` is the one with a framework-side thrower of its own:
`BrowserContext` raises it when a page's `BROWSER` declaration is malformed, which
is a mistake in the topology rather than anything the subscriber did. See
`docs/agents/architecture/page-access-control.md`.

## Validation rules

Use `ValidationException` or a child for business-level validation, even when
the validation lives inside DB-backed actions.

Common choices:

- `EmptyValueException`: required value is empty after normalization.
- `ValueTooShortException`: value is shorter than the domain minimum.
- `ValueTooLongException`: value exceeds the domain maximum.
- `InvalidFormatException`: value shape or syntax is invalid.
- `DuplicateValueException`: unique domain value already exists.
- `ItemNotFoundForUpdateException`: item cannot be updated because it is missing
  or not persisted.
- `ItemNotFoundForDeleteException`: item cannot be deleted because it is missing
  or not persisted.

Do not use `RtBaseException` for DB action validation. `RtBaseException` is for
`Hilos::$rt` runtime state failures, not durable `Hilos::$db` business data.

Do not use `DatabaseException` for business validation. `DatabaseException`
means DB infrastructure or SQL execution failed.

## Page and table actions

For `Page::onAction()` handlers, throw validation exceptions from private
handlers and let the framework action dispatcher call
`AbstractPage::onActionException()`. Override `onActionException()` only when
the page has a specific user-facing fail/error contract; otherwise the default
`action_error` signal is sent to the initiator.

If `onAction()` receives a DTO that does not match the routed action name,
throw `InvalidActionPayloadException`. Do not log and return: a mismatched DTO
is a broken internal routing/parser contract, and the page action dispatcher is
responsible for converting the exception into the page's fail/error contract.

Use `TableActionException` for table-specific action validation where the
frontend expects `TABLE_ACTION_ERROR`.

Use concrete validation exceptions for non-table action flows when there is a
clear existing class. Example: profile rename should throw `EmptyValueException`
for an empty name.

## Agent signals

For `onSignalAgent()` in agents or pages, route by signal name with a `switch`.
See [Signal Handlers](signal-handlers.md) for the general rule that also
applies to `onSignalCron()` and other named signal handlers. For known names
that consume a concrete inner DTO, follow its
[inner payload narrowing rule](signal-handlers.md#inner-payload-narrowing).
A DTO declared in `Agent::AGENT_SIGNALS` or `Page::SIGNALS` is no exception:
its handler still checks the inner type before consuming it.

- Throw `InvalidAgentSignalPayloadException` when the payload object does not
  match the signal contract.
- For exhaustive named-signal handlers, throw `AgentUnknownSignalException` in
  the `default` branch.
- For shared broadcast handlers that intentionally own only some names, omit an
  empty `default` branch and document the ignore contract in PHPDoc.
- Do not call `logAgentError()` for these contract failures. `WorkerManager`
  catches `AgentException` around agent/page signal dispatch and logs it once.
- Page-routed agent signals may throw `ValidationException` for user-facing
  business failures only when their inner payload implements
  `ActionErrorSignalDataInterface`; `PageSignalRouter` converts those failures
  through the page's `onActionException()` hook.

## PHPDoc

Document the caller-facing contract:

```php
/**
 * Renames a user and broadcasts the update.
 *
 * @throws ValidationException When rename payload violates user validation rules
 * @throws HilosException On database error or broadcast failure
 */
private function handleRename(...): void
{
}
```

When the caller can act on specific failures, document the concrete children:

```php
/**
 * @throws EmptyValueException When name is empty
 * @throws ValueTooLongException When name exceeds maximum length
 */
public function rename(string $newName): void
{
}
```

Use a short reason for every `@throws` entry.

## Review checklist

- Does the exception family match the subsystem (`db`, `rt`, page, table, agent)?
- Is user/business validation under `ValidationException`?
- Are table action validation failures under `TableActionException`?
- Are DB infrastructure failures under `DatabaseException`?
- Does PHPDoc describe the caller-facing category instead of every incidental
  internal throw?

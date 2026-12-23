# Auth Throttle (Anti-Abuse Layer)

Read this before guarding a new action against brute force, before answering
"what does Hilos do about password guessing", and before proposing a captcha,
a challenge step, or any other punishment past the end of the ladder. The
machinery is `framework/backend/Auth/Throttle/`; the seam that asks it is
`Hilos\Core\Page\PageSignalRouter`.

## Core Rule

An expensive anonymous action is judged inside the action dispatch, before its
handler runs. The framework supplies three things and no more: window counters
per key, a ladder of escalating blocks, and a refusal the client already knows
how to render. Which actions are guarded is declared by the host that owns
them — a page or an agent — never by this layer.

Do not make a worker wait out a refusal. A worker is single-threaded, so a sleep
would stall every connection it serves; a guarded action is refused at once,
parked until the verdict lands, or let straight through.

## The Key: Scope, Identity, Action

A throttle key is the triple `(scope, identity, action)`. The ordinary scopes in
`ThrottleScope` are `ip`, keyed on the client address and shared by everyone
behind one NAT, and `session`, keyed on one browser. A third scope, `email`, is
opt-in for an action payload implementing `ThrottleEmailIdentityInterface`;
today `StatusSubscribeActionDTO` is the only such payload. Which address counts
as the client's is a configured decision behind a proxy — see *Which Address
The IP Scope Counts*.

An action is keyed against every available identity, and each identity is
counted: passing one limit does not excuse another, and a refusal by any key
refuses the action. Ordinary auth actions use the IP and any available session
key. An opted-in email action adds an email key as well. An IP is allowed more
attempts than a session on purpose — the IP limit is a ceiling on a crowd, the session
limit a ceiling on one browser. The email key reuses the session limit across
browsers. A successful authentication clears only the `session` scope, never
the shared `ip` or `email` budgets.

The session identity is the SHA-256 digest of the session token, never the
token (`ThrottleIdentity::forSession`, the one place that recipe exists). The
email identity is the SHA-256 digest of `email:` plus the action DTO's validated,
normalized address (`ThrottleIdentity::forEmail`). The domain tag prevents the
same string from sharing a key between email and session scopes. A payload's
`SECRET_FIELDS` declaration masks its address before the action reaches the
analytics journal ([dto-convention.md](../signals/dto-convention.md), "Secret
fields of an action payload"). The throttle stores only the digest as an
identity; Status keeps its subscription address in its own DB row. The session
identity rides in the signal envelope rather than in a DTO field, so no
declaration covers it: a raw token there would become a replayable credential
sitting in a table. Neither digest can be presented as the original credential.

A scope with nothing to key on is dropped rather than keyed on a placeholder: one
shared empty identity would let strangers spend each other's budget.

## The Ladder And Its Forgiveness

`ThrottlePolicy` holds the numbers and no state. Attempts on a key are counted in
a fixed window; a count past that scope's limit raises the key one ladder step,
and the step says how long the key is blocked. The default ladder is 30s, 2m,
10m, 1h (`ThrottlePolicy::FALLBACK_STEPS`, overridable — see *Configuration*).

**The ladder does not run off its own end.** A key that breaches again while it
is already at the last step stays there, refused for the longest configured
duration. There is no step beyond the last one — see *No Captcha, By Decision*.

A blocked key that keeps knocking is answered *before* anything is counted, so an
abuser can neither push its window count up nor escalate the block further by
hammering a door that is already shut.

Forgiveness is a day of quiet: a level cools back to zero after
`ThrottlePolicy::LEVEL_COOLDOWN_SECONDS`, and that number is **deliberately not
configurable**. The cooldown is what makes the ladder a memory of abuse rather
than a permanent record, and a deployment that shortened it to minutes would hand
a patient client its ladder back for free.

## Where The Layer Answers

In the action dispatch, at `PageSignalRouter::deferForThrottleVerdict()`. It gives
one of three answers, and the cheapest question is asked first:

1. **Not covered** — the layer is off, the action is not on the host's list, or
   there is no scope that can be keyed. The action goes straight through, and
   nothing is counted.
2. **Already blocked** — this worker's replica of the counters shows a block in
   force on one of the action's keys, so it raises `ActionRateLimitedException` at
   once and the agent is never asked. The block was written to the runtime
   collection when it was decided, so a blocked client costs no signal, no wait
   and no database read.
3. **Keyed, not blocked** — the action is parked as a `DeferredAction` and one
   check per key goes to the throttle agent. The first refusal settles it; the
   action runs only once **every** key has allowed it.

Two orderings are load-bearing:

- **Parking happens before the access-level and action-auth guards.** Brute force
  must not be able to learn from those guards which accounts exist, and a refusal
  it never waits for is a refusal it can repeat.
- **The identity wait is the outer of the two waits.** A throttle key is minted
  per session, so an action from a connection this worker has not been told about
  yet is held first; keying it earlier would count a signed-in person's attempts
  against the anonymous bucket.

A verdict that misses its deadline releases the action
(`releaseExpiredDeferredActions()`), and what happens to it depends on how long the
agent has been silent. A missing verdict is this server's failure — a dropped
signal, a stopped agent, an agent moving to another node — and not evidence against
the client, so **within the grace the action runs**. **Past the grace it is
refused** with the very refusal a block gives — `rate_limited`, `retryAfter` equal
to the grace and never under one second — and every guarded door keeps refusing
until the agent answers again: an absent guard is not a guard that said yes
(HIL-1280). The grace is the `auth.throttle.outage_grace_seconds` setting (see
*Configuration*).

The silence is measured by the process that holds the parked actions, on its own:
it starts at the moment the first question that went unanswered was asked — not
when the sweep notices — and **any** verdict ends it, even one that came too late
for its action, since a slow but living agent is not a missing one. It is never
measured from the last answer: after a quiet night the first sign-in of the
morning would fall straight into a refusal. The log gets one line per turn — the
silence passing the grace, the agent answering again — and none per refused
action; an action run within the grace keeps its own line.

Blocks in force do not leak through either door, since answer 2 refuses them
without parking. A parked action resumes into the identical steps it was stopped
before.

## Who Owns What

`Hilos\Auth\Throttle\Agent\AuthThrottleAgent` is the truth source of the
`hilosAuthAttempts` runtime collection and its only writer, and there is **one for
the whole cluster** (HIL-1280): the collection is one per cluster (HIL-586), so its
owner is too. The registry places it with `AgentRegistryKey::PLACEMENT =>
AgentPlacement::POLICY`, the way the entity libraries are placed — the placement
policy picks its node, and it is deliberately **not** pinned to the leader, which
would buy the guard nothing. A worker on any node reads its own replica and asks the
agent wherever it runs; the check crosses nodes over ordinary peer delivery, and
the answer returns over the parking agent's declared verdict signal (see
*Each Parking Agent Owns Its Verdict Signal*). All the arithmetic and the durable
write live in the agent. The worker reads the grace through the same settings accessor
from its full local ORM copy, only on a pass that found a verdict gone missing;
there is no separate fresh SQL query for that check.

When the agent moves — its node died, left or was rebuilt — the move carries no code
of its own: the new owner starts from **empty windows** and replays the blocks out of
`hilos_auth_block` on `onStart()`, exactly as on a restart. An abuser has no hand in
when the cluster moves its agents, so the windows lost on the way are not worth
carrying. While the agent is between nodes the guarded doors are under the grace
above: a move shorter than the grace is not noticed, and a longer one refuses them
until the new owner answers.

The state has two halves and they survive differently:

- **Runtime counters** hold the windows and the block in force. They die with the
  process, and windows are deliberately not persisted — losing an in-flight window
  costs an abuser a few attempts, not a block.
- **Durable blocks** live in `hilos_auth_block`
  (`Hilos\Database\Entity\Item\AuthBlock`), one row per blocked triple under a
  unique index. `onStart()` replays every block still in force into the counters;
  without that replay, restarting the daemon would be a way to have a block
  forgotten.

The existing `scope` column and RT `scope` field accept `ip`, `session` and
`email`; the email value extends the enum without adding a DB column or RT item
field. The migration catalog adds `email` to the existing `hilos_auth_block`
enum and removes email-scope rows before a down migration narrows it again.

An escalation writes the runtime row first and the database second, so a database
that is slow or down delays the *record* of the block rather than the block itself.
A sweep on `onTick()` retires quiet counters and deletes rows whose block was
served and cooled, so the table cannot grow by one row per key ever blocked.

A project activates the layer by declaring `HilosFeature::AUTH_THROTTLE`, and owes
exactly two things: the throttle agent pair and the block table. The counters are
mounted by the framework itself (`AuthThrottleFeature::mount()`) because they are
read in every worker and written in one: a project mounting them by hand would
declare the feature twice, and a key mistyped in the second place produces a guard
that reads an empty collection and lets everything through. The layer has no page
and no admin surface.

## Declaring The Guarded Doors

`THROTTLED_ACTIONS` is a constant on the action host — `AbstractPage` and
`AbstractAgent` both default it to `[]`, so an empty list opts the host out.
**The list belongs to whoever declares the action, not to this layer.** The
framework's own sign-in doors are listed on
`Hilos\Auth\Library\AbstractUsersLibraryAgent`; a project page lists its own.

The criterion: guard the doors that **guess a secret**, and the doors that make the
server **spend something on a stranger's say-so** — an email, an SMS, a password
hash, a registration reservation. Reads stay off the list, with the exception that
proves the rule: an action answering whether an account exists is what an enumerator
wants, and the list is the whole of what keeps that answer expensive. Actions
requiring a signed-in session are absent on purpose — nothing there to brute force.

**The list obliges the agent whose worker parks the action, not the one who wrote
the list.** An agent listing its own actions parks them itself; a page listing its
actions parks them in the agent named by its `SUBSCRIPTION_AGENT_TYPE`. Each
action has one parking agent, but different pages or actions may be parked by
different agents. Every parking agent must be able to receive the verdict for
the actions it holds; see the workflow below.

### Each Parking Agent Owns Its Verdict Signal

The parking agent declares its answer name in
`AbstractAgent::THROTTLE_VERDICT_SIGNAL` and owns that name in
`AGENT_SIGNALS` with the exact `ThrottleVerdictSignalData` DTO. The default is
`hilos_auth_throttle_verdict`; `AbstractUsersLibraryAgent` keeps that route for
the ordinary auth doors. `StatusAgent` overrides the name with
`status_throttle_verdict` and declares that name for its throttle verdict. Do
not register the auth verdict signal on Status.

`AuthThrottleAgent` reads the parking `agentType` from the unchanged
`ThrottleCheckSignalData`, resolves that agent's declared name through the
stateless `ThrottleVerdictRoute`, and sends the unchanged verdict DTO. Each
signal name still routes to exactly one agent. `TopologyValidator` checks that
the parking agent itself owns its declared signal with the exact DTO and, for
an `INDEXED` parking agent, `AgentSignalConfigKey::INDEX_FIELD => 'agentIndex'`.
It retains the one-signal-to-one-agent rule.

`PageSignalRouter` accepts its host's verdict name as its final optional
constructor argument, defaulting to the auth signal. Each demo's worker factory
passes the registered agent class's `THROTTLE_VERDICT_SIGNAL`, so a page action
returns to its own subscription agent. An unknown type or invalid declaration
is diagnosed without routing to the users library or inventing an allowed
verdict. If no answer arrives, the existing deadline and outage-grace behavior
above remains in force. The resolver is not a generic dynamic signal router.

## What The Client Sees

A refusal is `ActionRateLimitedException`: error code `rate_limited`, HTTP 429
semantics, and `retryAfter` in seconds. The dispatcher carries both onto the wire
in `PageActionErrorSignalData`, which the frontend parses as the `action_error`
payload (`actionErrorSignalDataSchema` in
`framework/frontend/core/src/protocol/envelope.ts`).

The refusal has **no screen of its own**: it travels the ordinary action-error path
every failed action uses. `ActionRateLimitedException` declares `PersonFacingFailure`
while remaining a page exception: its safe server reason travels beside the code
and `retryAfter`. The core preserves that reason through the auth outcome, and
the sign-in surface displays it; the code selects behavior, not local wording.
See [the refusal-copy rule](../frontend/wire-protocol.md#a-failure-reason-is-a-domain-sentence-never-an-engine-message).
A denial that arrived without a number still denies — dropping a decision because a
hint went missing would let a blocked key through — and the client is told the
shortest wait the ladder can impose instead.

## Configuration

Every number but one is an env value with a default. The source of truth is
`Hilos\Constants\EnvConstants`; this table is a map to it, not a second copy.

| Key | What it sets | Default |
|---|---|---|
| `HILOS_AUTH_THROTTLE_ENABLED` | whether the layer refuses anything at all | on |
| `HILOS_AUTH_THROTTLE_WINDOW` | window length in seconds | 60 |
| `HILOS_AUTH_THROTTLE_MAX_SESSION` | attempts one session, or one opted-in email identity, may make on one action per window | 10 |
| `HILOS_AUTH_THROTTLE_MAX_IP` | attempts one IP may make on one action per window | 30 |
| `HILOS_AUTH_THROTTLE_STEPS` | ladder, comma-separated seconds | `30,120,600,3600` |
| `HILOS_AUTH_THROTTLE_VERDICT_TIMEOUT_MS` | how long a parked action waits for its verdict | 1000 |

Each number is clamped where it is read, never trusted: a window of zero would make
every attempt the first of a fresh window, and a limit of zero would refuse
everybody's first attempt. `ThrottlePolicy::fromEnv()` falls back to *off* when there
is no environment at all, which is the no-configuration case and not the deployment
default. The test environment turns the layer **off** deliberately
(`demo/chat/tests/.env`; the polls, tasks and online-testing test stacks pin
it off on their daemon in `docker/docker-compose.test.yml`) — suites request codes
far faster than a human would, and counters carried across a run would make every
test depend on the ones before it. binance-btc-tracker and ecommerce-shop run their
test stands with it on, because their specs prove it.

**One number is a setting, not an env value:** `auth.throttle.outage_grace_seconds`,
how many seconds of the agent's silence the guarded doors still run through
(HIL-1280). It is an integer of zero or more and defaults to 5; zero refuses the very
first verdict that misses its deadline. Each pass that found a missed verdict reads
the current local settings copy (`Hilos\Auth\Throttle\AuthThrottleSettings`).
The writer sees its write, and a peer applies it after DB sync delivery or a
reread, without a restart. During isolation its old value may remain until
communication recovers; see
[Settings and catalogs](../framework-development.md#settings-and-catalogs).
A read that fails falls back to the default and says so in the log. The key
comes as a catalog fragment,
`Hilos\Auth\Throttle\AuthThrottleSettingsCatalog`, which a project declaring the
feature folds into its own `SETTINGS_CATALOG` — `AuthThrottleFeature` requires it, and
the start of a project that did not is refused. Once folded in, it is a row on the
general settings screen like any other key.

### Which Address The IP Scope Counts

The `ip` scope uses the client address resolved for a WebSocket handshake. For a
direct connection, that is the TCP peer. Behind a proxy, the peer is the proxy that
connects to the WebSocket listener unless that immediate peer is trusted below. If
the TCP peer address is unavailable, the client address is unknown.

`HILOS_TRUSTED_PROXIES` names the networks whose immediate TCP peers may supply a
different client address: a comma-separated list in CIDR notation, with a single
address written as `/32` or `/128`. Host names are not accepted because resolving
one would block the master's accept loop. The list is empty by default. In a
cluster, configure each WebSocket and HTTP endpoint with the networks of its
immediate trusted proxies.

There is no wildcard, and `0.0.0.0/0` is not the missing one: it is refused by the
parse, as is any entry whose prefix is zero bits long — `::/0` and `10.0.0.0/0`
alike, since the prefix decides and not the address. If every entry is refused, no
peer is trusted. A known TCP peer remains the address, so connections through the
same untrusted proxy share that peer address for the `ip` scope. Name the network
your proxy connects from, however small; if that is one machine, write it as `/32`.

At the WebSocket handshake, the framework first gets the TCP peer address. If it is
unavailable, the resolved client address is `null`. If the peer is outside the
configured networks, its address is used. If it is inside one of those networks,
the framework uses a valid IPv4 or IPv6 value from `X-Real-IP`; when that header is
missing or invalid, it falls back to the TCP peer. `X-Forwarded-For` is not read for
this choice.
The trusted immediate proxy must set `X-Real-IP` to the client address it has
verified and overwrite any value supplied by the request, including when that peer
is an external proxy or CDN. Hilos checks whether the immediate TCP peer is trusted
and whether the header is a valid IP address; validating the address's provenance
belongs to the proxy.

The resolved address is carried by the WebSocket connection and its action frames;
consumers include the auth throttle's `ip` scope and the analytics open record.
Changing `HILOS_TRUSTED_PROXIES` does not rewrite the address already attached to an
open connection. The framework does not resolve the peer or forwarding header again
for each frame, and a new WebSocket handshake resolves its own address.

An HTTP request follows the same rule, through the same
`AbstractClient::resolveClientIp()`, with two differences. The address is resolved for
each request anew, because a proxy may send different visitors' requests down one
kept connection. And it is resolved only while analytics collects, for the
[`api_request` record](analytics.md#2-four-http-requests-without-a-session-token)
alone: the `ip` scope counts WebSocket actions, and the resolved address is handed to
no route handler and no agent. When a client resets its connection right after its request,
the address is unknown and the request is still handled.

`AnalyticsCollector::trackWsConnectionIpChange()` can record
`ws_connection_ip_change`, but the current framework WebSocket flow does not call it
after opening a connection. The record type is not a live observer: the framework
does not detect a visitor moving between networks inside one socket.

What a deployment has to do:

- **Facing the network directly.** Nothing. The empty default is already correct,
  and it ignores an `X-Real-IP` a client sends of its own accord.
- **Behind your own nginx.** Put the network of the nginx that connects to the
  WebSocket and HTTP listeners in the variable, and set `X-Real-IP` to `$remote_addr`
  in every location it proxies to them (`proxy_set_header X-Real-IP $remote_addr;`).
- **Behind someone else's proxy or a CDN.** Same variable, naming the network that
  actually connects to you. That immediate proxy must validate the client address,
  overwrite any incoming `X-Real-IP` with its verified address, and pass that value
  to the WebSocket and HTTP listeners. If it receives a proxy chain, validating that chain
  and selecting the client address are the proxy's responsibility.

**A deployment that sits behind a proxy and leaves this empty gives every visitor it
has the same throttle key.** The ladder then counts the whole audience as a single
client, and the first person to trip it blocks all of them — a misconfiguration
that looks exactly like a working one until the day it refuses everybody. An entry
that cannot be parsed is dropped and logged once per process, for the same reason:
a narrowed list keeps serving traffic and says nothing about itself.

## No Captcha, By Decision

Owner's decision of 2026-08-22, taken on the acceptance of HIL-420 and written down
here by HIL-660. It has three parts and all three are binding.

1. **Hilos does not ship a captcha.** No provider, no keys, no widget in any of the
   three frontends, no step in the ladder, and no env value that would configure
   one. Outside this section, nothing under `framework/`, `demo/` or `docs/` so much
   as names the thing — and that emptiness is the intended state, not an omission
   waiting to be filled.
2. **Hilos does not forbid one.** A project built on the framework may add its own.
3. **There is no extension point in the ladder for it.** A project's captcha lives on
   the project's side — its own action, or its own screen in front of the call — and
   the verdict mechanism has no hook to receive it. Do not describe one as if it did:
   a seam named in a document and absent from the code is the same promise this
   decision was written to retract.

## What Else Limits Abuse

Four neighbours limit abuse without belonging to this layer. Their mechanics are
theirs to document; these are signposts only.

- **Attempt ceiling on one-time codes** — a wrong code that reaches the ceiling voids
  the challenge (`Hilos\Auth\Verification\VerificationService`, refusal
  `VerificationRejectReason::ATTEMPTS_EXHAUSTED`). See
  [verification-codes.md](verification-codes.md).
- **Two challenges with separate ceilings, and a single-use letter** — a magic link
  and its companion code answer independently, and answering either voids the other
  (`Hilos\Auth\MagicLink\MagicLinkService`).
- **One registration in flight per browser** — a submitted registration holds its
  identifier for the session that started it, several browsers may prove one
  address, and the first to save a password wins it
  (`Hilos\Auth\Registration\RegistrationReservationService`).
- **One ceiling on wrong app codes per person** — wherever a second-factor app code
  is typed, wrong ones are counted on the person's row, and too many in a day lock
  app codes on a ladder a new sign-in does not reset
  (`Hilos\Auth\SecondFactor\SecondFactorLockPolicy`, HIL-1285). See
  [second-factor.md](second-factor.md).

## Workflow: Guarding A New Action

1. Decide whether the action qualifies: reachable without a session, and it either
   guesses a secret or spends server resources on a stranger's word. If it needs a
   session, stop — it is not a brute-force door.
2. Add its name to `THROTTLED_ACTIONS` on the host that declares the action, and say
   in that constant's PHPDoc which half of the criterion it meets.
3. Change nothing under `framework/backend/Auth/Throttle/`. The layer is keyed by
   action name and needs no registration.
4. If the action authenticates a session, make sure the flow reports it
   (`ThrottleGate::reportAuthenticated()`), or that session's counters are never
   forgiven on success.
5. Run the topology validation. Two things are checked, and both fail the start
   rather than guard nothing in silence:
   - on an agent host, every name in `THROTTLED_ACTIONS` is checked against that
     agent's own `AGENT_ACTIONS`, so a name it does not own is refused;
   - for every parking agent — the agent itself for its actions, or a page's
     `SUBSCRIPTION_AGENT_TYPE` for that page's actions — its registered worker
     class must declare a non-empty `THROTTLE_VERDICT_SIGNAL`, own that name in
     `AGENT_SIGNALS` with exactly `ThrottleVerdictSignalData`, and, when
     `INDEXED`, declare `AgentSignalConfigKey::INDEX_FIELD => 'agentIndex'`.
     A route owned by another agent or a duplicate signal owner is refused.
     `ThrottleVerdictRoute` resolves the declared route from the active project
     topology; an invalid route is diagnosed without a fallback to the users
     library or an invented allowed verdict.

## Anti-Patterns

- **Adding a tier of a different kind past the end of the ladder** — a challenge, a
  captcha, a manual review. There is nothing beyond the last step, by decision. A
  ladder is durations and only durations: to refuse harder, lengthen the last one or
  append another to `HILOS_AUTH_THROTTLE_STEPS`.
- **Counting attempts from a worker.** A worker holds a replica, not the truth;
  writing it there changes one process's memory and nothing else. Send the check to
  `AuthThrottleAgent` and let the verdict come back.
- **Moving a host's `THROTTLED_ACTIONS` into the throttle layer "so nobody forgets
  it".** The list is a property of the surface that declares the actions; a layer
  holding it would need editing every time a project adds a door. Declare it on the
  host — that is what the constant is for.

## Validation

`composer run test:framework:unit` — the window and ladder arithmetic
(`AuthThrottleLadderTest`), the deferred-action pool and the refusal past the grace
(`PageSignalRouterThrottlePoolTest`), the measure of the agent's silence
(`AuthThrottleOutageGraceTest`), the agent-action guard rails
(`AgentActionRailsTest`), the trusted-proxy list and the address the handshake
settles on (`TrustedProxiesTest`, `WebSocketClientHandshakeClientIpTest`), the address
an HTTP request is recorded under (`HttpClientClientAddressTest`), and the
markdown rules that keep this file's links intact.
The framework's `FrameworkAgentRouteMapTest` pins the throttle agent's signals
and test-only reset command. In `demo/chat`, `composer run test:unit` checks the
agent's registration and placement in `ChatTopologyRegistryTest`.
In `demo/ecommerce-shop`, `throttle.spec.ts` is the refusal seen in a browser: a run
of wrong passwords ends in "Too many attempts…", and the right one is refused too
while the block holds.
On the cluster stand `binance-btc-tracker-cluster`, scenarios 20 (rt set width across
nodes) and 25 (freeze settles on every master) run with the throttle on and its one
agent wherever the policy put it.

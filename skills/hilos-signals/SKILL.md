---
name: hilos-signals
description: Work with Hilos signal routing, SignalRouter declarations, page subscription topology, signal payload DTOs, page subscriptions, group subscriptions, sendToUser, sendToGroup, sendToAgent, client-server actions, server-client signals, and signal delivery debugging. Use when adding, changing or tracing signal flow, routing a page to one entity’s agent, or choosing the frame for extra data a page needs to render. Use it too when writing, carrying or reading the words of a server refusal, when adding or reading an absolute moment in a payload and choosing its wire representation or time zone, or when a migrated moment enters or leaves DB_SYNC in row or previous and crosses from storage to wire. Use it when declaring a signal type's delivery — confirmed or unconfirmed — or handling how a sent signal ended. Use it to add, change, rename or remove a wire contract, work with samples or diagnose a WIRE-CONTRACT failure.
---

# Hilos Signals

Use this skill for every change that affects signal shape, route, subscription, or delivery. Start with `agents.md`, then read the matching signal document.

## Read First

- When adding, changing, renaming or removing a wire contract, working with
  samples or investigating a `WIRE-CONTRACT` failure, read
  `docs/agents/testing/wire-contracts.md`.
- For worker-to-daemon IPC roundtrips, read
  `docs/agents/testing/writing-tests.md#writing-new-tests`.
- Internal entity references, action targets, external code boundaries and
  delete/recreate review: `docs/agents/orm/entity-references.md`.

- Routing rules and tracing signal paths: `docs/agents/signals/routing.md`
- Declaring a signal type's delivery — confirmed or unconfirmed — or handling
  how a sent signal ended, its outcome and the closed list of refusal reasons:
  `docs/agents/architecture/transport.md#what-an-agents-code-sees` and
  `docs/agents/architecture/transport.md#the-outcome-a-sender-is-owed`
- A page served by the agent of ONE entity, and what that changes about the
  subscription's whole life: `docs/agents/signals/routing.md`
  (section "Per-instance page subscriptions")
- App topology for page subscription routing:
  `docs/agents/app-topology.md`
- Page/group subscriptions, send helpers, and the rule that one page
  subscription answers with everything the page renders:
  `docs/agents/signals/subscriptions.md`
- A stream of changes to an open page, or work whose part reaches a screen
  before it ends: `docs/agents/signals/work-in-portions.md`
- Writing, carrying or reading the words of a server refusal:
  `docs/agents/frontend/wire-protocol.md`
  (section "A failure reason is a domain sentence, never an engine message")
- The catalog trail carried by an eligible page subscription 404:
  `docs/agents/architecture/page-head.md#page-refusal-breadcrumbs`
- Adding or reading an absolute moment in a payload:
  `docs/agents/frontend/wire-protocol.md` (section "Moments on the wire")
  and `docs/agents/architecture/time-zones.md`
- A migrated moment entering or leaving DB_SYNC, its `row` and `previous`,
  and the boundary from storage to wire:
  `docs/agents/architecture/time-zones.md#database-moment-storage`
- Payload DTOs, preserving JSON object versus list shapes (`{}` / `{"0": ...}`
  vs `[]`) across `fromJson()` / `fromWireData()` and `stdClass` boundaries,
  agent-to-agent signals, and declaring an action payload's secret fields:
  `docs/agents/signals/dto-convention.md`
- The 4 MiB worker agent-signal limit and growing sets sent by reference:
  `docs/agents/signals/dto-convention.md#receiving-agent-to-agent-signal`
- You just wrote a fact and someone is looking at a screen it devalues right
  now — whether the server owes that screen a move, and which frame moves it:
  `docs/agents/signals/screen-invalidation.md`
- A table or page could not be delivered, and how it comes back without a
  reload — what the server owes, which facts pay the debt, and why no timer:
  `docs/agents/architecture/browser-source-fanout.md`
  (section "Coming Back Without A Reload")
- An action that changes what its page does not own — the route out to the
  owner, the deferred ack, and the frame that carries the refusal back:
  `docs/agents/architecture/entity-libraries.md`
  (section "The Lock Does Not Travel With The Name")
- Page action handler style: `docs/agents/code-style/page-action-handlers.md`
- Named signal handler style: `docs/agents/code-style/signal-handlers.md`

## Workflow

1. Identify the signal source and destination: WS, agent, DB sync, RT sync, cron, or system.
2. For project page subscription, page signal, action, or direct agent-signal
   ownership, update `SUBSCRIPTION_AGENT_TYPE`, `SIGNALS`, `ACTIONS`,
   `AGENT_SIGNALS`, and `Hilos::AGENTS` through `docs/agents/app-topology.md`;
   keep payload-dependent routes and the project facade hook in `SignalRouter`.
   For indexed multi-instance agents, set
   `AGENT_SIGNALS[$signal][AgentSignalConfigKey::INDEX_FIELD]` instead of
   overriding `SignalRouter::getDestinations()`. See
   `docs/agents/signals/routing.md` "Indexed agent signals".
3. When an action changes what its page does not own, check what closes the
   action today before deciding where its name lives: more than AUTHENTICATED
   means the name stays on the page, the write goes to the owner as an agent
   signal, the page defers its ack, and the refusal comes back as a frame
   carrying a reason as text (`docs/agents/architecture/entity-libraries.md`,
   section "The Lock Does Not Travel With The Name"). For the opposite case — a
   name that may be declared on the library, and an operation whose second
   entrance has no page — read the same file's "When A Name May Live On The
   Library".
4. Route named signal handlers with `switch ($name)` and explicit cases.
5. Omit empty `default` branches in partial shared-broadcast handlers; document
   the ignore contract in PHPDoc instead.
6. Follow the contract approval gate in `agents.md` before defining or
   updating payload DTOs and routes for a wire contract.
7. For wire contract changes and `WIRE-CONTRACT` failures, follow the sample
   guide above to check the declaration, shared file and both sides' tests.
8. Cover worker-to-daemon IPC with `fromArray(toArray())`, including new DTO
   fields. Add a separate test if the sample proof skips restoration or
   checks on the restored DTO.
9. For signals the browser receives, test recognition and the values read
   by the TypeScript parser or handler against the sample.
10. When the change writes a fact rather than answering a request, ask who is on
   an open screen the fact devalues. If that screen declared what you changed as
   its own source, the browser fan-out already carries it and you send nothing;
   if it did not, and the next action there now fails, read
   `docs/agents/signals/screen-invalidation.md` before choosing a frame.
11. For page routes, project agent routes, or project agent registrations,
   update the project's `*TopologyRegistryTest` and run its `test:unit`.
   For routes declared by framework agents, update `FrameworkAgentRouteMapTest`
   and run `test:framework:unit`. Follow each inherited entry to its declaring
   class as described in [step 13 of the topology workflow](../../docs/agents/app-topology.md#workflow).

## Hard Rules

- Never run `git commit` or `git push`.
- Keep routing declarative in `SignalRouter`.
- Keep project page subscription ownership on page `SUBSCRIPTION_AGENT_TYPE`,
  page signal ownership on page `SIGNALS`, and direct agent signal ownership on
  agent `AGENT_SIGNALS`.
- Do not duplicate page subscription ownership in project SignalRouter code;
  `SignalRouter` reads page owners from `Hilos::getPageRoutes()`.
- Do not hide subscription or delivery decisions inside unrelated business logic.
- Preserve envelope metadata when DTOs cross worker and daemon boundaries.
- Do not add a signal or an action a page waits for in order to draw its first
  render. One page subscription answers in one `page_response`; data the page
  is missing is read in its own `buildPagePayload()` /
  `onSubscribeBeforeResponse()`.

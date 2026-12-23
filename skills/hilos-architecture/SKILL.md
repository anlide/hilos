---
name: hilos-architecture
description: Work with Hilos daemon, worker, agent lifecycle, event loop, cron, startup, shutdown, server registration, sockets, I/O, and blocking behavior. Use when modifying process boundaries, lifecycle hooks, event-loop code, worker forking, daemon registration, cron handling, or cross-process behavior in a Hilos project, and when deciding how many nodes of a cluster run a given agent and which of them holds an entity, and when registering a `$fs` directory or passing a file to an agent that may run on another node. Use it too when setting process or database UTC at startup, choosing the project time zone, calculating cron and calendar retention boundaries, or planning moment storage or its migration and separating it from UTC and project/reader zones, and when designing the basis, invalidation, reset or rebuilding of a calculated result that depends on settings or environment values. Use it when adding or changing a frame between nodes or a message between master and worker, waiting on an answer from another process, or reacting to a cut link or a lost node.
---

# Hilos Architecture

Use this skill only inside a Hilos repository. Start by reading `agents.md`, then load the narrow architecture document that matches the task.

## Read First

- Daemon startup, cron, shutdown, server registration: `docs/agents/architecture/daemon-lifecycle.md`
- Changing which masters vote: `docs/agents/architecture/voter-set-change.md`
- Explicit UTC at process/database startup, the project time zone, cron and
  calendar retention boundaries, including backups and disk log timestamps:
  `docs/agents/architecture/time-zones.md`
- Planning moment storage or its migration, and the boundary with UTC and
  project/reader zones: `docs/agents/architecture/time-zones.md#database-moment-storage`;
  for the published research and census, `docs/agents/architecture/moment-storage.md`.
- A calculated result's basis, invalidation and rebuilding when settings or
  environment values change, and the approved research boundary with code:
  `docs/agents/architecture/calculated-results.md`
- Worker processes, forking, worker message handling: `docs/agents/architecture/worker-lifecycle.md`
- Agent creation, lifecycle hooks, signal sending: `docs/agents/architecture/agent-lifecycle.md`
- Sockets, event loop, I/O, blocking operations: `docs/agents/architecture/event-loop.md`
- A frame between nodes or a message between master and worker — its delivery
  class, lane and the node session it rides — waiting on an answer from another
  process, or reacting to a cut link or a lost node:
  `docs/agents/architecture/transport.md`; the class of each type is in
  `docs/agents/architecture/transport.md#delivery-class-of-every-message`
- Freezing a node for a destructive operation, or closing it to visitors by hand (manual maintenance): `docs/agents/architecture/protected-mode.md`
- Guarding an expensive auth action against brute force, and why there is no
  captcha: `docs/agents/architecture/auth-throttle.md`
- Spreading the holders of entities across cluster nodes, and what a caller
  on another node may read: `docs/agents/architecture/entity-libraries.md`
- Who owns a node's log directory, and how a file on another node is read
  through the agent of the node that holds it: `docs/agents/architecture/logs.md`
- Where a page gets what only the master knows, what the master may do to hand it
  on, and what never leaves a node: `docs/agents/architecture/daemon-section.md`
- Whose a `$fs` directory is — its node's or the cluster's — and why only
  names travel between nodes: `docs/agents/architecture/filesystem.md`
- Blocking risks in handlers or ticks: `docs/agents/antipatterns/blocking-in-ontick.md`
- Moving long or blocking work out of an agent, and why a child process is not the way: `docs/agents/antipatterns/child-process-for-long-work.md`
- Where a client presents a session token, key or signed state, and reading a query parameter: `docs/agents/antipatterns/secret-in-query.md`
- Declaring what an agent owns and what it reads, and the operations a claim
  carries: `docs/agents/architecture/truth-source.md`

## Workflow

1. Identify the boundary being changed: daemon, worker, agent, frontend connection, or DB/RT sync.
2. Read the matching architecture document before editing.
3. Keep lifecycle setup and teardown symmetric.
4. Keep event-loop, `onTick()`, and signal-handler work short and non-blocking.
5. Keep signal routing declarative in `SignalRouter`; do not hide routing decisions inside agents.
6. When the boundary is which node holds something, keep the two questions
   apart: how many instances exist, and who picks the node they run on.
   A node that does not hold a set reads it from its holder or from the
   database, never from its own memory.
7. When registering a `$fs` directory or handing a file to another agent,
   declare whose the directory is — the node's or the cluster's — and pass
   the directory's name and the file's name, never a path.
8. If the change affects tests or CLI commands, use `$hilos-testing-cli`.

## Hard Rules

- Never run `git commit` or `git push`.
- Never block in `onTick()`; it must complete in less than 0.1s.
- Only the truth source agent writes to its DB/RT collection, and only the
  operations its claim covers.
- All PHP files must use `declare(strict_types=1)`.

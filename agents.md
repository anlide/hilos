# Hilos Framework — Agent Index

Quick navigation for AI agents. Read the relevant file before starting work.

## Critical Git Rule

- **Never run `git push`.** origin carries only what the owner reviewed; pushing
  yourself walks around the one quality gate the whole scheme rests on.
- **Never commit to `master`.**
- **`git commit` is off by default.** Leave the change in the tree and hand the
  commit text over — the owner decides what becomes history.
- **Every commit message you compose ends with an authorship block** naming
  everyone whose work the commit carries, each with the step it ran at, and the
  exact model ids under them — see `skills/hilos-commit-text/SKILL.md`.

Exactly two things lift the commit ban, and nothing else does:

1. **The pipeline's headless agent**, driving a ticket by the procedure of its
   line — handed to it at launch, not kept in this repository. It commits to its
   own ticket branch `HIL-<n>` and squash-merges that branch into
   `total-refac` on Verify. Committing is not a liberty there but the mechanism: the
   watcher reads a moved HEAD as the proof that the step progressed, and the branch
   is what keeps red work out of the base — an agent forbidden to commit cannot work
   at all.
2. **The owner asked for it in this session** — either outright ("commit this") or
   by asking for work whose written procedure commits, such as running a watcher
   tick. The permission covers what he asked for and ends with it; it is not a
   standing licence for the rest of the session.

Both exceptions are about `git commit` only. The push ban has none.

---

## Architecture

| File | Read when... |
|---|---|
| [architecture/daemon-lifecycle.md](docs/agents/architecture/daemon-lifecycle.md) | working with daemon startup, cron, shutdown, server registration, or handing work out of the master |
| [architecture/voter-set-change.md](docs/agents/architecture/voter-set-change.md) | changing which masters vote, storing or reading a master's voter set, term or vote, or deciding what a master does after a restart or with an empty disk |
| [architecture/time-zones.md](docs/agents/architecture/time-zones.md) | storing a DB moment or changing its schema/writer/reader, deciding the boundary of a project's storage choice, carrying moments on the wire, choosing server/project/reader zones, calculating cron or retention boundaries, resolving project hour and day boundaries, or formatting dates and times |
| [architecture/moment-storage.md](docs/agents/architecture/moment-storage.md) | reading the published research and historical census of the completed moment-storage migration; the current norm is in time-zones.md |
| [architecture/calculated-results.md](docs/agents/architecture/calculated-results.md) | designing a result's calculation basis, invalidation or rebuilding when configuration changes: the approved research design, its cost, and the boundary with today's code |
| [architecture/worker-lifecycle.md](docs/agents/architecture/worker-lifecycle.md) | working with worker processes, forking, message handling |
| [architecture/agent-lifecycle.md](docs/agents/architecture/agent-lifecycle.md) | creating agents, onStart/onTick/onStop, sending signals |
| [architecture/event-loop.md](docs/agents/architecture/event-loop.md) | anything involving sockets, I/O, blocking operations |
| [architecture/transport.md](docs/agents/architecture/transport.md) | sending anything between processes or nodes — a peer frame, a master–worker message, an agent signal: its delivery class, lane and after-write mark, the node session and when it ends, the outcome a sender is owed and the closed list of refusal reasons, the timer ladder, and what the transport does not promise |
| [architecture/browser-source-fanout.md](docs/agents/architecture/browser-source-fanout.md) | DB/RT sync to browser payloads, source-change fan-out, worker-local subscription mirrors, what a failed table or page is owed and which facts bring it back without a reload |
| [architecture/admin-features.md](docs/agents/architecture/admin-features.md) | graduating or building an admin feature (page + browser table + actions): framework-owned vs project-owned-by-pattern, the framework/project boundary, extension points |
| [architecture/page-head.md](docs/agents/architecture/page-head.md) | building or redrawing a section or entity head: catalog identity, breadcrumbs, the owner and its tabs, the live instance name, and adopting the shared head one owner at a time |
| [architecture/admin-feature-scaffold.md](docs/agents/architecture/admin-feature-scaffold.md) | activating or building an admin feature in a project: the layer-by-layer scaffold order and the three activation paths (configure-only / bound-sources / project-owned) |
| [architecture/page-access-control.md](docs/agents/architecture/page-access-control.md) | gating a page subscription: DB_EXISTS / ACCESS guards, the resolveCurrentUserId identity hook, 403/404/401 errors, guards on every delivery path, the cross-agent guard rule |
| [architecture/admin-view-mode.md](docs/agents/architecture/admin-view-mode.md) | building or changing an admin page, table, or action so a non-admin viewer can look and not act: the switch and its prod latch, the view verdict, reading actions, personal fields on the wire, the view-mode controls, what a new admin section owes |
| [architecture/service-keys.md](docs/agents/architecture/service-keys.md) | declaring a key to an outside service — an env variable for a mail server, an SMS gateway, an outside model — making a key settable from the admin, showing a key in a section that uses it, or switching the Integrations section on: what a key is and what is an internal secret, who declares it, where its value comes from, why the value never reaches a browser, the settable key and its owner, the pointer a using section shows |
| [architecture/agent-http-routes.md](docs/agents/architecture/agent-http-routes.md) | an HTTP address answered by an agent instead of the master: declaring it, parking, reply, cluster, refusals |
| [architecture/site-mcp.md](docs/agents/architecture/site-mcp.md) | declaring or calling Site MCP operations, checking access, tracing replies, change receipts and analytics |
| [architecture/command-server.md](docs/agents/architecture/command-server.md) | CLI↔daemon control plane: the command socket, request/reply DTOs, held-parking, routing a command to an agent, admin:grant as the worked example, why no caller is ever authenticated and what guards the channel instead |
| [architecture/llm-routing.md](docs/agents/architecture/llm-routing.md) | choosing an LLM provider or adding an agent that talks to an LLM: named-profile routing, provider decoupled from credentials, env-default+settings-override resolution, the reserved worker/node placement seam |
| [architecture/protected-mode.md](docs/agents/architecture/protected-mode.md) | freezing a node for a destructive operation: the unconditional freeze row and its RtContext boundary, the agent-only entry with CLI as trigger, fail-closed guards, who the freeze lets through: nobody while it holds, and in the verification window the browser that asked, any holder of a code, and the verifier circle photographed at the freeze — a circle the freeze owns, not backup; what null means to the RT readers; and manual maintenance: closing the system to visitors by hand, straight into the verification window, and who may open it again |
| [architecture/backup-anonymization.md](docs/agents/architecture/backup-anonymization.md) | declaring a table's personal-data verdict, classifying a new table or column, choosing an anonymization strategy, reading a refusal from the coverage or compatibility gate |
| [architecture/filesystem-watch.md](docs/agents/architecture/filesystem-watch.md) | making an agent notice a change on disk it did not make itself: the one door over inotify and polling, the discard-then-read ordering, the coalescing window and the periodic backstop |
| [architecture/filesystem.md](docs/agents/architecture/filesystem.md) | registering a `$fs` directory or handing a file to an agent that may run on another node: whose a directory is — its node's or the cluster's, one disk or a shared volume every node and its nginx see, the guard, names never paths, other storages later |
| [architecture/entity-libraries.md](docs/agents/architecture/entity-libraries.md) | an entity is read or written by something other than the owner of its instance — lists, searches, creation, commands with no addressee: one entity one library, the two placement axes, the read path, and the refusal on an incomplete set |
| [architecture/table-agents.md](docs/agents/architecture/table-agents.md) | an agent answers for a table — the surface a page draws over an entity's set or over one instance: the address as the pair (table, subject), one holder per table per subject beside the library or the instance owner, the viewer's window as state inside it, reading without owning, the bulk action that outlives the window, and the refusal where no holder answers |
| [architecture/instance-owners.md](docs/agents/architecture/instance-owners.md) | a top-level entity gets an agent per instance: choosing the creator and the sole writer after creation, the executor's working rows, row/set declarations, ordinary hand-overs, erasure finishing mode, the merge loser finishing its operation, and the retained terminal paths until their live cutovers |
| [architecture/truth-source.md](docs/agents/architecture/truth-source.md) | declaring DB creators and the single changing writer of a row or non-overlapping set, distinguishing the current complete-only judge from the stricter DB norm, or declaring DB/RT ownership and reader interest: operation and width, inherited claims, readiness, readers past the agent and startup refusals |
| [architecture/verification-codes.md](docs/agents/architecture/verification-codes.md) | issuing, checking or spending a one-time code or link: the atomic single-use spend and its outcome, the attempt ceiling, and the send cap that is deliberately not atomic; the send-progress line the code screen shows and who is allowed to write it; also where a code issued on a stand is read: mail, SMS and Telegram all end in the stand's Mailpit, and no file on disk carries it; also the one registration that may skip the code: a passkey on an unconfirmed address, and the setting that allows it; also how long a row lives: the sweep, its two settings and the floor at the send window |
| [architecture/second-factor.md](docs/agents/architecture/second-factor.md) | touching two-step verification: the gate every proof passes at the session holder, the wait on the session row and the tabs that follow it, who owns which of its tables, why backup codes are not hashed, trust, the delayed removal with its sweep and cancel link, and the one ceiling on wrong app codes per person with its ladder, its notice and the command that lifts it |
| [architecture/step-up.md](docs/agents/architecture/step-up.md) | declaring or gating a protected operation — the person's own, or an administrator's action that takes something from another person's account — choosing its fresh proof, applying the no-double-code rule, or changing its browser-scoped confirmation window and the administrator's list of which operations ask |
| [architecture/account-deletion.md](docs/agents/architecture/account-deletion.md) | touching a person's own account deletion: today's request, cancel/complete race, common erasure transaction and project hook, and their transition to the detailed erasure canon |
| [architecture/account-operations.md](docs/agents/architecture/account-operations.md) | choosing the creator and single DB changing writer across the Writer Map, auditing ordinary transition debt, or preparing erasure and merge: durable obligations, participant order, owner preparation, transfer, receipt, cleanup, recovery and each single live cutover; guarantees and cost, with current paths in account-deletion.md, people-table.md and instance-owners.md |
| [architecture/people-table.md](docs/agents/architecture/people-table.md) | touching the person table `hilos_user`: extending it, renaming a person, a merged account, or a framework table that points at a person |
| [architecture/languages-and-countries.md](docs/agents/architecture/languages-and-countries.md) | touching languages, countries, locales or their names: the five `hilos_*` tables and the one library that holds them, known and own rows, the switch that freezes a row, the lock on an edited name, the built-in catalog and its reflow on start, the default language from env, deleting, addresses by code, switching the section on in a project |
| [architecture/legal-documents.md](docs/agents/architecture/legal-documents.md) | declaring legal revisions, computing acceptance coverage and deadlines, recording exact revision acceptances, or comparing and serving their text and history |
| [architecture/account-standing.md](docs/agents/architecture/account-standing.md) | reading or drawing an account's standing — blocked, frozen after a lapsed acceptance, deletion scheduled — or closing a page or an action to a frozen person: the one composer and its memory by epoch, the `account_frozen` step of the gate, exits declared at their place, the session and card wire, the holders that keep open tabs in step |
| [architecture/data-export.md](docs/agents/architecture/data-export.md) | building personal data copies, the project export seam, blocked-card confirmation, archive cleanup or authenticated downloads |
| [architecture/access-log.md](docs/agents/architecture/access-log.md) | touching the account access log or the address a session keeps: the two moments a row is written, what is never logged, the privacy text as the only switch and the start it refuses, the hourly sweep, erasure, merge and the export section |
| [architecture/uploads.md](docs/agents/architecture/uploads.md) | receiving a file over frame_binary: declaring it, signed chunks, checks, the upload's state on the wire, the browser client, cleanup |
| [architecture/moderation.md](docs/agents/architecture/moderation.md) | declaring moderation kinds, starting checks or applying verdicts, changing rules or models, or activating the Moderation section |
| [architecture/profile-photo.md](docs/agents/architecture/profile-photo.md) | a person's profile photo: activation, crop upload, optional check, publication, session refresh, erasure and data copy |
| [architecture/files-registry.md](docs/agents/architecture/files-registry.md) | publishing a received upload, storing, binding, serving it by id or sweeping a published file: the one owner of `hilos_file`, the storage seam, the project's `markBound()` after its own link, visibility and the project's `grantsRead()`, X-Accel or the daemon's own body, the janitor's row-then-file order and the foreign-key refusal, the reserved files directory |
| [architecture/images.md](docs/agents/architecture/images.md) | image variants of a registry picture: declaring them, their address, drawn on the first request by the images agent, what the agent remembers and how the library re-checks it, GD and its ceiling, what is served when a picture cannot be drawn |
| [architecture/auth-throttle.md](docs/agents/architecture/auth-throttle.md) | anti-abuse of expensive auth actions: the (scope, identity, action) key and its two scopes, the ladder and its day of forgiveness, where the guarded doors are declared, and why the framework ships no captcha |
| [architecture/logs.md](docs/agents/architecture/logs.md) | touching a node's log directory from code, adding a link to the chain that carries a node's log index to a screen, adding or reading a log setting, changing what leaves the archive, or changing what a container prints to `docker logs`: one daemon per log directory and the startup claim, the one owner per node, what the container log carries and what stays in the files, the whole-copy circulation node → aggregator → page, reading and following a file through its owner, rotation under the owner, recommend/confirm/delete, the three logging modes, settings above the environment |
| [architecture/analytics.md](docs/agents/architecture/analytics.md) | touching `Hilos::$ac` or `Core/Analytics`, adding an analytics event, writing an `hilos_analytics_*` table, or reading analytics tables for the admin section: the source in every process, the node's journal agent and its files, the one writer per cluster, the record catalog, loading a file once, the freeze, the losses settled for good, and the admin section's reading side: whose browser session it names and what it never shows |
| [architecture/daemon-section.md](docs/agents/architecture/daemon-section.md) | putting something into a node's picture in the Daemon section, handing the master's knowledge to its node agent, showing an environment value, restarting one agent, measuring the daemon's cores, load or memory, or switching the section on: the master frame, the node agent, collector and page mirror, what never leaves a node, restart placement by agent kind, measurement sources, the master's work limits, and project activation |
| [architecture/status-page.md](docs/agents/architecture/status-page.md) | declaring Status components, changing the candidate/outage machine, publishing static files and heartbeat, or reading public /status without a connection or under freeze |
| [architecture/contacts.md](docs/agents/architecture/contacts.md) | touching contact blocks, contacts or contact types, serving the public /contacts page, building or changing the /hilos/contacts admin section and its actions, or switching Contacts on in a project: the two journaled tables behind one library, the closed type list, the intro-line setting, live guest lists without hidden contacts or empty blocks, ↑/↓ ordering, and project activation |
| [architecture/setting-presets.md](docs/agents/architecture/setting-presets.md) | offering a group of presets on an admin section — modes an administrator picks as cards: declaring the group, why a preset names every key of its group, which key stays outside every preset, and how a drift from the applied preset reaches the screen |
| [architecture/change-log.md](docs/agents/architecture/change-log.md) | declaring a table journaled or placing a column of a journaled table, writing to the database from a new channel or handing a write to another agent, adding a trigger of any kind, touching the backup dump or the restore order, reading the journal for a screen, moving journal months to the archive or back or changing the retention. Covers the Entity's label and the column modes, what a service trigger writes, the receipt and its channels, the journal's own database, triggers as files and the start that refuses a stray one, custom project triggers — the file and its header, the check against the body, the journal rule and their column mode, one writer per column, read-back, delivery to the owners of the rows they touch, the restore order, what phase 1 leaves out, and the archive's retention, batches by receipt month, owner and cluster directory, transfer and return, backup and cluster behavior |
| [architecture/theme.md](docs/agents/architecture/theme.md) | deciding, storing, carrying or applying the page's theme — the header's theme menu, the profile's Theme row, the Appearance section, a person's pick in the account or the browser, the script in the head of a page: two modes and three positions, the one rule of what the page wears, where a pick lives at sign-in, sign-up and sign-out, the two live settings |
| [architecture/language-and-region.md](docs/agents/architecture/language-and-region.md) | deciding which language and region a tab shows — the two ladders, what is available to people, a guest's and an account's choice and where each lives, sign-in, sign-up and sign-out, what every tab and the server know, switching a language, locale or country off, the country of a connection, the formats a reader sees, the language of a letter |

## Framework Development

| File | Read when... |
|---|---|
| [framework-development.md](docs/agents/framework-development.md) | changing framework-level APIs, facade globals, extension points, framework subsystem exceptions; also what a setting is — a value that takes effect without restart through normal DB sync or a settings collection reread — and so whether a new knob is a setting or an environment value |
| [framework-first.md](docs/agents/framework-first.md) | about to write SQL of your own or read the database past `Hilos::$db`; about to give a class a static property, an instance field, or a local array to hold state — before either, find the mechanism the framework already has and name why you chose as you did |
| [public-repository-hygiene.md](docs/agents/public-repository-hygiene.md) | writing any text into the tracked tree — a rule file, a comment, a fixture, a README, a commit message — from a task, plan, note or tool output that named a machine, a directory on a host, or private tooling: what stays out, the public shapes that keep the meaning |

## Feature Development

| File | Read when... |
|---|---|
| [feature-development-flow.md](docs/agents/feature-development-flow.md) | starting a feature with AI assistance — tiers (spike/experimental/production), data-structure-first elicitation, the iterative planner, orchestration shape (working design) |

## App Topology

| File | Read when... |
|---|---|
| [app-topology.md](docs/agents/app-topology.md) | adding pages, page subscription routes, registered tables, browser-only tables, or page-table bindings |

## Frontend

| File | Read when... |
|---|---|
| [frontend/README.md](docs/agents/frontend/README.md) | any frontend change — routes to the core/connection, wire-protocol, data-model, table-subscription, table-sort-orders, conflict-resolution, SDK-packaging, multiframework-core, page-module file layout, toasts, styling, testing, and build specs, plus the AI-first premise and the rules/violations catalog |
| [frontend/toasts.md](docs/agents/frontend/toasts.md) | which surface an outcome belongs on — a toast, a banner, or a durable record — a toast's two addressees, and what must never interrupt an uninvolved user |
| [frontend/date-time-picker.md](docs/agents/frontend/date-time-picker.md) | implementing or consuming the DateTimePicker contract: date/time/datetime and single/range, one draft with preserved precision, explicit factors, gap/fold adapter, calendar/keyboard behavior and SDK views |

The frontend is rebuilt from zero on this branch (Path 1 rewrite) and its
specification is graduated ahead of the code. Frontend FE↔BE contract changes
(signals, signal/action DTOs, routes, entity/RT shapes) pass the Contract
approval gate below.

## Agent System

| File | Read when... |
|---|---|
| [agent-system/adding-agent.md](docs/agents/agent-system/adding-agent.md) | adding a new agent type to the project |
| [agent-system/ontick-rule.md](docs/agents/agent-system/ontick-rule.md) | writing or reviewing onTick() implementation |
| [agent-system/monopolistic-agent.md](docs/agents/agent-system/monopolistic-agent.md) | working with truth sources, shared state, declared long operations |

## Signals

| File | Read when... |
|---|---|
| [signals/routing.md](docs/agents/signals/routing.md) | adding routing rules, tracing signal path, signal not arriving |
| [signals/subscriptions.md](docs/agents/signals/subscriptions.md) | page/group subscriptions, sendToUser/sendToGroup, a page needs one more piece of data to render |
| [signals/dto-convention.md](docs/agents/signals/dto-convention.md) | creating signal payload DTOs, agent-to-agent signals, declaring an action payload's secret fields |
| [signals/screen-invalidation.md](docs/agents/signals/screen-invalidation.md) | a fact you just wrote devalues a screen someone is looking at now — an access verdict, a flow step in another tab, an answer a page is waiting for |
| [signals/work-in-portions.md](docs/agents/signals/work-in-portions.md) | work over several ticks or handlers, a stream of changes to an open page, records that only make sense together: what the screen may see before the end, and what a new attempt does after a failure |

## ORM

Start with [orm/README.md](docs/agents/orm/README.md) for any ORM change; it
routes to the mandatory entity, object, collection, bridge, accessor, and
migration documents.

For internal references and action targets, read
[orm/entity-references.md](docs/agents/orm/entity-references.md): declared primary
keys, external code boundaries, and stale targets after delete/recreate.

Minimum ORM rules before editing:

- Do not add Repository or Service layers over `DbCollection`; use typed
  `Hilos::$db` collection/item APIs directly.
- `actions` are write APIs; reads belong on collections, items, objects, or
  typed read APIs.
- If a DB item key is known, update/delete through that item's `actions`.
- Entity/Object layers keep persisted rows scalar; View items expose
  caller-facing relations and read shapes.
- A framework table is extended by subclassing its whole chain and mounting it
  under the framework key, never one layer
  ([orm/inheritance.md](docs/agents/orm/inheritance.md)).
- A transaction ends inside the handler that opened it; the framework never
  nests one, the announcements of its writes leave at the commit, and the
  memory of the process and the runtime roll back with it
  ([orm/transactions.md](docs/agents/orm/transactions.md)).
- DB entity shape changes require the contract approval gate before editing.

## Runtime

| File | Read when... |
|---|---|
| [runtime/rt-context.md](docs/agents/runtime/rt-context.md) | Hilos::$rt usage, runtime collections, sync between workers |
| [runtime/rt-state.md](docs/agents/runtime/rt-state.md) | creating RtState subclasses, writing/reading state items |
| [orm/collection-iteration.md](docs/agents/orm/collection-iteration.md) | walking a collection with foreach, or adding/removing rows during a walk |

## Anti-patterns (read before writing code)

| File | Read when... |
|---|---|
| [antipatterns/no-repository-service.md](docs/agents/antipatterns/no-repository-service.md) | any time you think about adding a Service or Repository class |
| [antipatterns/blocking-in-ontick.md](docs/agents/antipatterns/blocking-in-ontick.md) | any time you write code inside onTick() or signal handlers |
| [antipatterns/heavy-work-in-master.md](docs/agents/antipatterns/heavy-work-in-master.md) | any time you add DB, file, network, or blocking work to the master daemon / connection / handshake path, or weigh such an option |
| [antipatterns/rt-write-outside-actions.md](docs/agents/antipatterns/rt-write-outside-actions.md) | any time you write to a runtime collection, or register one on an RtContext — direct membership writes skip the owner check, and registration without `setRepresent()` leaves no view or actions |
| [antipatterns/secret-in-query.md](docs/agents/antipatterns/secret-in-query.md) | any time you read a query parameter, or choose where a client presents a session token, key, code or signed state |
| [antipatterns/action-outside-its-lock.md](docs/agents/antipatterns/action-outside-its-lock.md) | any time you write an action that changes what its page does not own — a name moved to the owning agent, or a new action written straight onto it — and need to know what closes it |
| [antipatterns/child-process-for-long-work.md](docs/agents/antipatterns/child-process-for-long-work.md) | any time you are about to move long or blocking work out of an agent — a child process, a background script, a process of your own — or weigh such an option |

## CLI

| File | Read when... |
|---|---|
| [cli/commands.md](docs/agents/cli/commands.md) | running migrations, schema checks, DB reset, monitoring, granting admin or merging two accounts, or deciding whether a new command belongs to the framework or to one project |
| [cli/command-execution.md](docs/agents/cli/command-execution.md) | adding a CLI command, moving work between a command and an agent, or writing from a CLI process something a running daemon also writes |

## Testing

| File | Read when... |
|---|---|
| [testing.md](docs/agents/testing.md) | where the testing rules live: the environment split — an agent works the test env, never the developer's sandbox — and the map from a section of the former single guide to the topic file that holds it now; every test runs through the composer scripts, never `phpunit` directly |
| [testing/backend-suites.md](docs/agents/testing/backend-suites.md) | running the framework's or a demo's PHP suites — the composer scripts that start the test databases, prepare their schemas and run unit, integration or one piece; never `phpunit` directly |
| [testing/phpunit-gates.md](docs/agents/testing/phpunit-gates.md) | a PHPUnit run is red without a failed assertion — a code-style rule or its baseline, a deprecation, notice or warning, an exhausted test time limit, a changed process environment — or a shared topology snapshot is red |
| [testing/selective.md](docs/agents/testing/selective.md) | choosing which tests a change needs; proving a cross-process defect on the stand before a second process; re-running a test and the state a run leaves |
| [testing/full-run.md](docs/agents/testing/full-run.md) | running or reading the full run — the step graph, lanes, `fe-dist`, a database per piece, a retried test making its step red, Playwright quarantine, narrow runs as evidence |
| [testing/stand-compose.md](docs/agents/testing/stand-compose.md) | adding or changing a stand's compose file — instance names and networks, CPU weight, log rotation, its own data root, file ownership on a non-root clone |
| [testing/ordinary-carriers.md](docs/agents/testing/ordinary-carriers.md) | the twelve ordinary demos as test carriers — activation state, running and cleaning up a stand, the runner's isolation, ordinary versus cluster phases |
| [testing/cluster-stands.md](docs/agents/testing/cluster-stands.md) | which demo's cluster stand carries a scenario, on what shape, and what each stand already proves |
| [testing/cluster-harness.md](docs/agents/testing/cluster-harness.md) | a cluster stand's compose model and the harness runner — its commands, scenario and browser steps, phases and artifacts |
| [testing/orm-forgetting.md](docs/agents/testing/orm-forgetting.md) | before using or proposing ORM forget in a test — by CLI, direct API or helper; never outside tests unless the owner explicitly asks |
| [testing/writing-tests.md](docs/agents/testing/writing-tests.md) | writing or changing a test — its kind and place, the reference to copy, a reproduction before its fix, why a green test may prove nothing, testing a protection without an attack on it (an honest mistake instead of a hostile input; access checks kept as feature tests), a second process in a unit test, time-based waits |
| [testing/wire-contracts.md](docs/agents/testing/wire-contracts.md) | adding, changing, renaming or removing a browser ↔ server wire contract, writing or reviewing its sample and tests, or diagnosing a `WIRE-CONTRACT` failure |
| [testing/integration-tests.md](docs/agents/testing/integration-tests.md) | writing or changing a rollback-scoped PHP integration test: its explicit marker, lifecycle, SQL boundary, rollback scope, and ORM reset |
| [stand-services.md](docs/agents/stand-services.md) | a spec needs an external service on the stand: adding a channel or an emulator, choosing between a stub and an emulator, or reading where a caught message lands |
| [manual-checks.md](docs/agents/manual-checks.md) | a change touches something only a person on a real device or a real provider sees — the passkey ceremony, a letter in a real mail client, a provider's consent screen: which items your hand-over names, and which platforms we promise |

## Code Style Rules

This table is a short way in, not the index: the full list of style rules is the
catalog linked in its first row. A new rule file does not owe this table a row —
add one only when the rule is broken by habit and its file name does not give
the rule away.

| File | Applies to | Read when... |
|---|---|---|
| [code-style/README.md](docs/agents/code-style/README.md) | both | choosing which small style rule applies to a code change — the full catalog, with the same *Applies to* column on every rule |
| [code-style/phpdoc.md](docs/agents/code-style/phpdoc.md) | PHP | writing PHPDoc, overriding inherited methods, adding `@see` links, explaining in a comment why a value can be trusted, or describing in a comment what the screen shows |
| [code-style/static-factories.md](docs/agents/code-style/static-factories.md) | PHP | writing or changing static factories (`fromArray`, `fromRow`, `create`) and their `self`/`static` return contract |
| [code-style/page-action-handlers.md](docs/agents/code-style/page-action-handlers.md) | PHP | editing `Page::onAction()`, action DTO routing, page action acks/errors |
| [code-style/signal-handlers.md](docs/agents/code-style/signal-handlers.md) | PHP | editing named signal handlers such as `onSignalAgent()` or `onSignalCron()` |
| [code-style/import-aliases-and-helper-names.md](docs/agents/code-style/import-aliases-and-helper-names.md) | PHP | adding or changing PHP import aliases or helper method names |
| [code-style/angular-select-options.md](docs/agents/code-style/angular-select-options.md) | frontend | writing a native Angular select or option — option value and selected bindings, late catalogs and empty choices |
| [code-style/frontend-import-paths.md](docs/agents/code-style/frontend-import-paths.md) | frontend | adding or changing a relative import in frontend TS — explicit `.js`, the barrel `index.js`, the "Import can be shortened" warning |
| [code-style/wire-key-ownership.md](docs/agents/code-style/wire-key-ownership.md) | frontend | naming a row-payload key in a frontend admin module — adding or renaming a table column, writing a row resolver, deciding what the core barrel exports |
| [code-style/warnings-and-ide.md](docs/agents/code-style/warnings-and-ide.md) | frontend | silencing a toolchain or IDE warning — the zero-warning bar, canonical shape over suppression, TSDoc-all-params, Angular `data-id` placement |
| [code-style/cross-layer-field-names.md](docs/agents/code-style/cross-layer-field-names.md) | both | naming a data field that crosses layers — one concept name from DB column to PHP entity to wire key to TS field |
| [code-style/table-names.md](docs/agents/code-style/table-names.md) | PHP | naming a database table — entity first then purpose; bridge tables order both entities by project dominance |
| [code-style/php-class-members.md](docs/agents/code-style/php-class-members.md) | PHP | adding or reordering PHP class constants, properties, or methods |
| [code-style/local-variables.md](docs/agents/code-style/local-variables.md) | PHP | introducing temporary variables or reviewing one-use locals |
| [code-style/reflection.md](docs/agents/code-style/reflection.md) | PHP | adding or changing a Reflection call in production PHP, judging an existing one, or asking whether a subclass overrides a method |
| [code-style/error-suppression.md](docs/agents/code-style/error-suppression.md) | PHP | writing `@` in front of a PHP call in production, or deciding how a failing builtin reports |
| [code-style/random-source.md](docs/agents/code-style/random-source.md) | PHP | drawing a random value in backend PHP — which axis of `RandomHelper` a token, id or name comes from |
| [code-style/blocking-resolution.md](docs/agents/code-style/blocking-resolution.md) | PHP | turning a host name into an address in backend PHP — the six builtins that block the loop on a nameserver, and why `gethostname()` is not one of them |
| [code-style/process-fork.md](docs/agents/code-style/process-fork.md) | PHP | forking the PHP process in backend PHP — why children inherit parent state, and why `pcntl_fork()` is banned |
| [code-style/catalog-backed-accessors.md](docs/agents/code-style/catalog-backed-accessors.md) | PHP | reading a value out of `Hilos::$env` or `Hilos::$setting` in backend PHP, or building a third accessor of that kind — the one way in, what is not a second one, and how the catalog is asked |
| [code-style/magic-values.md](docs/agents/code-style/magic-values.md) | both | writing or reviewing a bare number or string in production PHP or PHP/TS tests — TS is covered only in tests; see Tests for their limited scope |

## AI Tool Integration

See [ai-tools.md](docs/agents/ai-tools.md) for Codex, Claude, Cursor, skill
wrappers, and rule-authoring integration.

Read [rule-authoring.md](docs/agents/rule-authoring.md) before adding or editing
any sentence under `docs/agents/`, in a code change as much as in a docs change,
and link source or test files there by path and symbol name, without `#L<n>`
line anchors.
For setup, upgrade, operating or acceptance instructions in a project README
or a guide under `docs/new-project/`,
read [A Sentence Is Checked Against Its Code](docs/agents/rule-authoring.md#a-sentence-is-checked-against-its-code).

---

## Contract approval gate (hard stop)

Before implementing any change in the following contract surfaces, stop and ask
the user for explicit confirmation:

- RT item state shape: adding, removing, renaming, or changing fields on
  concrete `Runtime/State/Item/*` rows, including their `create()`, `fromRow()`,
  `applyDiff()`, or `toArray()` field contract. This does not apply to RT
  collection-only changes.
- DB entity shape: adding, removing, renaming, or changing entity-level persisted
  fields, table mapping, schema/migration shape, or `Database/Entity/Item/*`
  row contracts.
- Signals and routes: adding, removing, renaming, or changing signal constants,
  signal DTO payload shape, topology DTO class declarations in page `SIGNALS`
  or agent `AGENT_SIGNALS`, or declarative routing in `SignalRouter`,
  `PageSignalRouter`, or worker/page route config.
- Time in tests: real-clock waits in PHP tests, e2e real-clock waits outside
  the temporary exception below, or a stand that shortens a production timer
  through test env or a compose overlay. Only temporary e2e waits totaling at
  most 3000 ms per test under the canonical
  [Time rules](docs/agents/frontend/testing-strategy.md#time--a-command-brings-the-moment-to-now)
  need no confirmation. The feature's own test-only command that brings the
  moment to now remains the default and needs no confirmation under this gate
  ([command rules](docs/agents/cli/commands.md#time-based-features-no-universal-clock)).

The confirmation request must list the exact RT item fields, DB entity fields,
signals, DTOs, and routes that would change, and for time in tests the timer,
its production value and why no command can bring it to now. If implementation
discovers an additional change in one of these surfaces, stop and ask again
before editing it.

On the headless line the stop has one more form — the "plan is incomplete" door of the
line's own procedure, which the agent receives at launch rather than from this repository.
When the approved plan is silent about a change in these surfaces that the leaf cannot be
built without, the executor makes the narrowest such change — every written line of the plan
stays true and the leaf does not widen — announces it with ⚠️ and files a proposal for the
owner to confirm or reverse. A plan that is wrong — it contradicts itself, the code or a
rule — still goes back to the interview.

## Key rules (always apply)

1. **Never** use Repository or Service on top of DbCollection — call `Hilos::$db->collection->actions->...` directly
2. Keep `onTick()` and signal handlers under 0.1 seconds except for work inside a [declared long operation](docs/agents/agent-system/monopolistic-agent.md#timing-in-a-dedicated-worker).
3. **Only the truth source agent** writes to its DB/RT collection, and only the operations its claim covers — a list of `TruthSourceOperation` (see [architecture/truth-source.md](docs/agents/architecture/truth-source.md))
4. All PHP files: `declare(strict_types=1)` at top
5. Signal routing is **declarative** in `SignalRouter` — do not add routing logic in agents
6. For code style, use the matching small rule from [code-style/README.md](docs/agents/code-style/README.md)
7. Internal backend API uses typed parameters, DTOs, value objects, or typed collections — unstructured arrays need a boundary or explicit reason; do not leave magic-string keys in internal structured arrays — use named constants at minimum, a value object preferably
8. DB/RT `actions` are write APIs; put read-only helpers on collections, items, objects, or typed read APIs
9. If a DB/RT item key is known, update/delete that one item through `Hilos::$db/$rt->collection[$key]->actions`, not through collection actions that accept the key
10. A page subscription answers in **one** `page_response` with everything that page needs for its first render — no second action, companion signal, or standalone catalog request to draw it; assemble it in that page's `buildPagePayload()` / `onSubscribe()` (see [signals/subscriptions.md](docs/agents/signals/subscriptions.md))
11. When a change affects what a project offers or how it runs, update the affected lists and instructions in its README and in the guides under `docs/new-project/` in the same commit. A change that makes an existing sentence false — under `docs/`, in a comment (migration SQL excepted) or an `.env.example` — corrects it in the same commit: search by the previous outcome and by a neighboring entry, not only by the old name. Under `docs/agents/`, describe what the code does today and mark behavior another leaf will land with `(not in the code yet — HIL-<n>)` at the end of the sentence. When you land marked behavior, grep `docs/` for your `HIL-<n>` key, correct the sentence against your code and clear its marker in the same commit (see [rule-authoring.md](docs/agents/rule-authoring.md#a-sentence-is-checked-against-its-code))
12. Outside tests, do not use or propose ORM forget for approval; use it only when the owner explicitly asks. This covers CLI, direct API, and indirect use; see [Forgetting loaded ORM state](docs/agents/testing/orm-forgetting.md#forgetting-loaded-orm-state).
13. The tree and its history are public. A machine name, a host's directory, a private pipeline or a link into a private note that came with the task never enters a tracked file or a commit message; keep the meaning in a public shape (see [public-repository-hygiene.md](docs/agents/public-repository-hygiene.md))
14. Until the owner declares a production installation, no data an earlier version of the code wrote is owed compatibility: write no reader, conversion or bridge for an old format, and do not stop to ask. What every change still owes, and where production is declared: [orm/migrations.md](docs/agents/orm/migrations.md#whose-data-is-owed-compatibility)
15. A test proves a protection without attacking it. **Never** write a test whose input is composed to get past a guard — not even to reproduce a vulnerability the change closes; test the guard through an honest mistake it catches or a valid input the feature must accept, name the mistake and not the attack, and keep access checks — no right, a wrong token, no sign-in — as feature tests (see [testing/writing-tests.md](docs/agents/testing/writing-tests.md#a-protection-is-tested-without-attacking-it))

## Project docs (existing)

- [docs/code-style.md](docs/code-style.md) — PHP/TS code style rules
- [docs/quality.md](docs/quality.md) — application quality guidelines
- [docs/reference.md](docs/reference.md) — API reference
- [docs/cli-commands.md](docs/cli-commands.md) — CLI reference (legacy, prefer docs/agents/cli/commands.md)
- [docs/new-project/README.md](docs/new-project/README.md) — creating a new Hilos project (backend + frontend), routes to the per-framework frontend parts

## Demo docs

Each demo documents itself: an index at `<demo>/agents.md`, the demo's own
documentation under `<demo>/spec/**`. These describe one demo's behavior and
never override a framework rule — see
[rule-authoring.md](docs/agents/rule-authoring.md), *Per-Demo Documentation*.

| File | Read when... |
|---|---|
| [demo/chat/agents.md](demo/chat/agents.md) | working in the chat demo: its agents, pages, data flows, runtime state, moderation/LLM setup, known issues |

## Branches

`total-refac` is the base of all current work. `master` holds the original
Hilos — a different codebase (`App/`, `Daemon/`, `Service/` at the root), not
an older state of this one. `master` is the default branch because this
framework moves there once it is usable.

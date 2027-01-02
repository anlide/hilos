# Frontend

Start here for any Hilos frontend change. This file routes to the specification
documents by touched surface; it does not replace them.

The frontend is a single-page, no-refresh WebSocket application with a
**framework-agnostic core** and thin per-framework view layers (Vue first;
React and Angular as conformance demos). The specification is graduated from
the rewrite vision ahead of the code — read the foundations before any topic
document.

> **Status:** specification graduation in progress. Document names and scope are
> locked here; normative text lands incrementally, one document per commit. An
> entry stays a `code` filename until its document is authored, then becomes a
> link.

## Foundations (read first)

- [ai-first-premise.md](ai-first-premise.md) — why this specification is large and precise, and why
  collapsing a page definition into one place or one language is a non-goal.
- [rules-and-violations.md](rules-and-violations.md) — the enforced rules and the catalog of "gross Hilos
  violation" patterns that apply across every topic below.

## Reading Matrix

| Working on... | Read |
|---|---|
| connection / authentication / authorization state, the authoritative-backend rule, per-datum loading and placeholder state, disconnect and stale-data UX, the one step that brings another language to the screen, the protected-mode exception to no-refresh | [core-and-connection.md](core-and-connection.md) |
| the handshake and cookie auth, the server-side session store, signals / actions / subscribe, discriminated-union parsing, requestId correlation, backend-authored refusal words and safe exception messages, build-version forced refresh | [wire-protocol.md](wire-protocol.md) |
| the entity store, the four scopes (page / session / user / group), the normalizer boundary, entity references, the rowKey / sourceKey / entityType keys | [data-model.md](data-model.md) |
| tables: viewport subscriptions, the live-change taxonomy and Apply, sort-key window deltas, selection and bulk actions, progress bars, custom filters, search-as-filter, departed-record geometry, shared text-height declarations, and Vue/React/Angular text/parts reading | [table-subscription.md](table-subscription.md) |
| historical HIL-1321 research on departed-record geometry, column-width retention and proposed height declarations; use [table-subscription.md](table-subscription.md) for the current core/Vue/React/Angular implementation boundary | [table-row-geometry-research.md](table-row-geometry-research.md) |
| which sort orders a table may declare, what it refuses when asked for another, and what it answers — the index under every order, the primary key at its end, computed fields, mixed directions, stale sources, in-memory sets | [table-sort-orders.md](table-sort-orders.md) |
| editing or creating in a known live place in a modal, the baseline / draft / incoming 3-way merge, surfacing conflicts, entity-deleted-while-open | [conflict-resolution.md](conflict-resolution.md) |
| a window, dialog or menu that sends an action and may be closed or reopened before the reply | [rules-and-violations.md](rules-and-violations.md), section E |
| deleting — where the delete button stands, the confirmation modal it opens, and when it may not ask | [rules-and-violations.md](rules-and-violations.md), section E; the core machine under that modal — [conflict-resolution.md](conflict-resolution.md#the-delete-window) |
| SDK packaging, the monorepo workspace, the two-tier component model and slots, Composer / tarball distribution | [sdk-packaging.md](sdk-packaging.md) |
| adding or upgrading a frontend dependency — how every npm root that carries Angular declares its Angular versions, which ranges are deliberate, how a version moves, and what to do instead of deleting a lockfile on `ERESOLVE` | [sdk-packaging.md](sdk-packaging.md) |
| the framework-agnostic core, the signal primitive, Vue / React / Angular adapters, the conformance demos | [multiframework-core.md](multiframework-core.md) |
| the DateTimePicker contract — date/time/datetime, single/range, explicit factors, preserved precision, gap/fold resolution, keyboard/calendar behavior and SDK ownership | [date-time-picker.md](date-time-picker.md) |
| creating, moving, or naming the files of a page — the per-page folder, the view / `…Page` selectors / `…Actions` files, and whether a type is domain or page-local | [page-module-structure.md](page-module-structure.md) |
| the app's page registry — the `pages/` folder (keys, routes, entity-slot types) and the `bindPageScope` / `PAGE_SIGNAL_SCHEMAS` / `createAppPageRouter` SDK binding | [page-registry.md](page-registry.md) |
| building or redrawing a section or entity head — catalog identity, breadcrumbs, owner tabs, live name and adoption | [../architecture/page-head.md](../architecture/page-head.md) |
| the application boot — the thin `src/index.ts` entry, the `bootstrap/` module (connection / session / main), and the `createHilosConnection` / `sessionUserName` / `bootHilos` core boot helpers | [bootstrap-structure.md](bootstrap-structure.md) |
| which surface an outcome belongs on — a toast, a banner, or a durable record — and the toast store behind the shell's corner stack | [toasts.md](toasts.md) |
| styling — the Bootstrap-only rule, the Sass customization layer, painting so a surface holds in both themes | [styling-rules.md](styling-rules.md) |
| the page's theme — what decides it, where a person's pick lives, the script that sets it before the app loads, the two live settings | [../architecture/theme.md](../architecture/theme.md) |
| accessibility — WCAG 2.1 AA: the four pillars, the app-shell a11y layer, the ARIA / heading / use-of-color patterns, and what Bootstrap covers | [accessibility.md](accessibility.md) |
| tests — vitest across the monorepo, Playwright multi-context, [backend state and test-owned preconditions](testing-strategy.md#backend-state--clean-runs-and-test-owned-preconditions), stable-id selectors, the shared e2e toolbox | [testing-strategy.md](testing-strategy.md) |
| the build, the dev / unit / e2e / prod matrix, Docker dev, the Windows-Docker HMR spike; building the component stands or adding a stand page | [build-and-docker.md](build-and-docker.md) |

When a change touches more than one surface, read every matching document
before editing.

## Document Roles

- [ai-first-premise.md](ai-first-premise.md) — the framing premise: Hilos is built and extended by an
  AI agent reading a large, precise spec, so the dense rule-set is the product,
  not overhead.
- [rules-and-violations.md](rules-and-violations.md) — the cross-cutting enforced rules and gross-violation
  catalog referenced by every topic document.
- [core-and-connection.md](core-and-connection.md) — the no-refresh SPA model: three orthogonal state
  machines (connection / authentication / authorization), the per-datum state
  machine, the authoritative-backend / no-optimistic-update rule, the
  translation set that brings another language to the screen whole, and the one
  exception to no-refresh — the node frozen for a destructive operation, which
  admits the browser session that started it and reloads everybody on the way out.
- [wire-protocol.md](wire-protocol.md) — the handshake as the authorization step, the cookie-only
  auth credential and server-side session store, and the signal / action /
  subscribe protocol with layered discriminated-union parsing.
- [data-model.md](data-model.md) — the scope-partitioned entity store, the single normalizer
  boundary, entity references, and the keying invariants.
- [table-subscription.md](table-subscription.md) — viewport-scoped table subscriptions, the
  live-change taxonomy and Apply, retained data-free departure slots, shared-core text
  height declarations, Vue/React/Angular text/parts reading, and the landed
  core/Vue/React/Angular geometry boundary.
- [table-row-geometry-research.md](table-row-geometry-research.md) — historical HIL-1321
  decisions and proposals for departed geometry, retained widths and declared heights;
  current implementation status is in `table-subscription.md`.
- [table-sort-orders.md](table-sort-orders.md) — the sort orders a table may declare as a
  capability: the six rules, why each holds, and the three-part reply to a
  request for an order the table refuses.
- [conflict-resolution.md](conflict-resolution.md) — modal-owned editing with a baseline / draft /
  incoming 3-way merge and its edge cases.
- [sdk-packaging.md](sdk-packaging.md) — the dev monorepo, the two-tier SDK, the slot-first
  extension model, Composer-vendored distribution, and how every npm root that
  carries Angular declares and moves its Angular versions.
- [multiframework-core.md](multiframework-core.md) — the agnostic core, the neutral signal primitive,
  and the per-framework view adapters proven by conformance demos.
- [date-time-picker.md](date-time-picker.md) — the normative picker contract:
  canonical values, one draft, explicit factors, exact zone resolution and
  field/calendar accessibility, with implementation markers per leaf.
- [page-module-structure.md](page-module-structure.md) — one folder per page under `views/`, the
  view / selectors / actions / optional error files and their per-engine names,
  and the domain-versus-page-local split for TypeScript types.
- [page-registry.md](page-registry.md) — the project's page topology: the
  `pages/` folder (keys, routes, optional entity-slot types) and the three
  `@hilos/core` exports that bind it (the page-scope binder, the page schema,
  and the app router).
- [../architecture/page-head.md](../architecture/page-head.md) — the shared
  head's owner, catalog identity, breadcrumb, tabs and live name; the adoption
  sequence and implementation markers keep legacy owners distinct.
- [bootstrap-structure.md](bootstrap-structure.md) — the composition root: a
  one-import `src/index.ts` entry, the `bootstrap/` module that owns the
  connection and session singletons and mounts the app, and the boot sequence
  lifted into `bootHilos`.
- [styling-rules.md](styling-rules.md) — Bootstrap-only styling, the Sass layer as the sole home
  for custom declarations, and the painting rule of the two themes.
- [accessibility.md](accessibility.md) — the normative WCAG 2.1 AA checklist: the four pillars,
  the application-shell a11y layer, the per-component ARIA / heading / use-of-color
  patterns, the parts Bootstrap delivers for free, and the new-page checklist.
- [testing-strategy.md](testing-strategy.md) — the unit and end-to-end strategy, the three e2e
  categories, and the shared toolbox in `framework/frontend/e2e/` a spec looks in
  first and grows as it goes.
- [build-and-docker.md](build-and-docker.md) — the build, the environment and test matrix, the
  component stands build, and the Windows-Docker dev-server research.

## Working Rule

Frontend FE↔BE contract changes — signals, signal and action DTO payloads,
routes, and DB / RT entity shapes — pass the Contract approval gate in
[agents.md](../../../agents.md) before implementation, exactly as backend
changes do. The specification can move; each move is a deliberate, confirmed
step.

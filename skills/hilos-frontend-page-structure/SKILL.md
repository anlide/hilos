---
name: hilos-frontend-page-structure
description: Organize frontend page files into one folder per page and place page types correctly. Use when creating, moving, or reviewing the files of a frontend page (view, selectors, actions, error handling), choosing a page folder or file name across the Vue/React/Angular demos, or deciding whether a TypeScript type belongs in src/types or a page's own types folder. Use it too when a page also needs one more piece of data to render, before wiring anything that fetches it, or when building or redrawing a page head and its entity block content.
---

# Hilos Frontend Page Module Structure

Use this skill when you create, move, rename, or review the files that make up a
frontend page, or when you place a frontend TypeScript type. Start with
`agents.md`, then read the canonical rule.

## Read First

- Before building or redrawing a page head or its entity block content:
  `docs/agents/architecture/page-head.md`
- The catalog identity required when a page draws its own breadcrumb markup:
  `docs/agents/architecture/page-head.md#manual-breadcrumbs`
- Page module structure (canonical rule): `docs/agents/frontend/page-module-structure.md`
- The render-state rule — a page shows a placeholder until its subscription
  answers, never page content early: `docs/agents/frontend/core-and-connection.md`
- What that one answer must contain — the page subscription replies with
  everything the page renders, so a page never fetches a missing piece for its
  first render: `docs/agents/signals/subscriptions.md`
- Frontend routing matrix and overview: `docs/agents/frontend/README.md`
- Entity store, scopes, and the normalizer boundary the types describe: `docs/agents/frontend/data-model.md`
- The agnostic core and per-framework view adapters: `docs/agents/frontend/multiframework-core.md`
- Row-payload key ownership — where a table column key is declared and what the
  core barrel exports: `docs/agents/code-style/wire-key-ownership.md`
- How each page file itself must look: `$hilos-code-style-typescript` (and its
  `-vue` / `-react` / `-angular` wrapper)

## Workflow

Before a head redraw, read the adoption workflow and implementation status in
`docs/agents/architecture/page-head.md`, then place the page's block content.

1. Put every page in one folder under `views/` (Angular: `src/app/views/`); the
   folder name is the page key — `PascalCase` for Vue/React, `kebab-case` for
   Angular.
2. Name the files by page-key prefix + role, cased by the engine idiom: the
   view file is the page name with no suffix (`Main.vue` / `Main.tsx` /
   `main.ts`), plus `…Page.ts` (selectors), `…Actions.ts` (outbound actions),
   and `…Error.ts` only when error logic is not tied to one action.
3. Keep `…Page.ts` read-only (payload → view-models) and `…Actions.ts` to
   client→server actions plus their `action_error`; inbound signals are
   ingested centrally by the SDK page-scope binder (`bindPageScope`), not per
   page.
4. Place page-local types in `views/<Page>/types/`: group list-row `…Item`
   view-models under `types/lists/`, keep page-local value types directly in
   `types/`; keep domain entities and shared value types in `src/types/`.
5. Do not add a barrel `index.ts` inside a page folder, an empty `…Error.ts`, or
   a `…View`-suffixed view file inside a same-named folder.
6. Until the page subscription answers (a data snapshot or a guard result such
   as an AUTHENTICATED 401), the view renders a placeholder, never page content
   or a surface built on an assumed outcome — early content races the reply and a
   second UI gets swapped mid-state. The auth-gate, not the page, owns the
   sign-in form (`core-and-connection.md`).
7. That one answer is the whole answer. When the page also needs something the
   payload does not carry, add it to what the backend sends — do not fire an
   action on mount, wait for a companion signal, or request a catalog of your
   own. Ask "would the page render complete without this?"; only a lazily
   opened modal, a scrolled-to table window, or a downloaded file may arrive
   later (`docs/agents/signals/subscriptions.md`).
8. A frontend FE↔BE contract change (signals, signal/action DTO payloads,
   routes, DB/RT shapes) still passes the Contract approval gate in `agents.md`
   before implementation — this rule only governs file layout, not the wire.

## Hard Rules

- One folder per page under `views/`; the folder name is the page key.
- The view file is the page name with no suffix; in Angular the class and
  selector drop the legacy suffix too (`class Main`, `app-main`).
- Page-specific types live in the page's `types/` (list-row `…Item` view-models
  under `types/lists/`); domain entities and shared value types live in `src/types/`.
- No barrel `index.ts` inside a page folder.
- Nothing a page needs for its first render is fetched by the page itself; it
  arrives in the one `page_response` that answers the subscription.

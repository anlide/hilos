# Frontend Bootstrap and Src Root

Read this before adding, moving, renaming, or reviewing a file at the `src/`
root of a frontend project, or the application's boot wiring.

## Core Rule

The `src/` root holds only the thin entry and the root view component. Every
Hilos boot-wiring file lives in `src/bootstrap/` (Angular: `src/app/bootstrap/`):
`connection.ts`, `session.ts`, and `main`. The entry imports the bootstrap and
nothing else. Do not scatter setup files across the src root, and do not
re-implement in a project what the core boot helpers already do.

## The composition root

A Hilos SPA boots in one shape, exposed through `@hilos/core/base` so a project
configures rather than re-implements:

- `createHilosConnection(options)` — the single connection, with the framework
  session and page schemas merged, the action-error store attached, and the
  stale-build reload wired.
- No session cookie is minted here: the daemon issues the httpOnly session
  cookie on the WebSocket handshake, and the frontend never mints it.
- `bindSessionScope` / `sessionUserName` — route the handshake response into the
  session scope and expose the current user.
- `bootHilos({ connection, actions, scopes, router, viewLayer, projectViews?, pageEntityTypes?, pageResponseMatchers?, pageTitles?, appName? })`
  — bind the session scope, the page scope, and the page-ready gate, build the
  navigator, open the socket, apply the URL, and return the navigator to provide
  to the view. `actions` is the application's one action reply lifecycle (the
  `actions` of `createHilosConnection`): the shell dispatches its own tracked
  controls on it — Stop on the impersonation strip (HIL-1064) — and a second
  lifecycle on the same connection would mint colliding request ids. `pageTitles` (the project's page key → browser-tab title) and
  `appName` feed the navigator's `currentTitle`, which the app shell binds to
  `document.title` and a page-change live region (WCAG 2.4.2); framework admin
  and footer pages are titled from their own catalogs, so a project lists only
  its own pages. `viewLayer` is the kit's `HILOS_VIEW_LAYER`, selecting the unbuilt-page registry slice; `projectViews` names pages (and their sections) the project implements itself.
- `pageResponseMatchers` maps a page key to an optional address check for
  replies that carry their subscribed identity in the payload, such as a slug.
  For a configured key, the current subscription must have that key and the
  matcher must accept its active params and the response payload. The connection
  applies this check before publishing the response or buffering it for replay,
  so only accepted replies reach the scope, the ready latch and table windows.
  Other keys and subscription errors follow the usual delivery path.

The page-ready gate is the part of that sequence a project never sees but a
return route depends on. `bindPageReady` latches the first page answer — a
`page_response` or a `subscription_page_error` alike — before the socket opens,
and `whenPageReady` resolves once it has. A route entered by a full browser load
(`/auth/magic`, `/auth/callback`, `/auth/second-factor/cancel`) mounts its relay
in the same tick the socket starts opening, and a frame sent before the socket
connects is DROPPED, not queued: without the gate the relay reports that the
server could not be reached for a request the server never received (HIL-607).
On a page that is subscribed, what is waited on is that page's answer rather
than the welcome handshake: the answer arrives only after the session that
judges the page. A return path is not a page. It subscribes nobody, so no page
answer is coming, and the confirms it sends are agent actions — they route
with no page subscription. Boot opens the same latch when the session response
lands on such a path, which is after the socket can carry a frame and after
the server has a session to bind the sign-in to. A plain miss is not opened.
The gate itself never times out; the relay screen showing the spinner owns the
backstop, since it is the only layer that can say what to do next.

## Workflow

1. **Entry** `src/index.ts` is a single `import './bootstrap/main'` (Angular:
   `import './app/bootstrap/main'`). It is referenced by `index.html` (Vite) or
   `angular.json` `browser` (Angular). Put no application logic here, ever.
2. **`bootstrap/connection.ts`** owns the connection singleton from
   `createHilosConnection(...)`. State only the project's endpoint policy
   (defaults to same-origin `/ws`; pass `url: import.meta.env.VITE_WS_URL` when
   supporting environments with a separate WebSocket hostname like preview stacks)
   and any extra project signal schemas. When a deployment serves the socket on
   a separate host via `VITE_WS_URL`, declare `HILOS_SESSION_COOKIE_DOMAIN`,
   keep both the page host and the socket host at or under that domain (same
   site for the shared `SameSite=Strict` session cookie), and configure the
   reverse proxy to forward the socket's real `Host` header so the daemon can
   decide `Domain`; cross-site deployments (different registrable domains) are
   not supported. Export `connection` and `actions` — `actions` goes to
   `bootHilos` — and `actionErrors` only when the project reads action errors.
3. **`bootstrap/session.ts`** owns the `ScopeManager` singleton and exports
   `currentUserName` from `sessionUserName(scopes)`. It mints no cookie: the
   daemon issues the session cookie on the WebSocket handshake.
4. **`bootstrap/main`** (`main.ts` / `main.tsx`) calls `bootHilos(...)` with the
   project's `connection`, `actions`, `scopes`, page `router`, and optional
   `pageEntityTypes`, `pageResponseMatchers`, `pageTitles`, and `appName` (the latter two from
   `pages/pageTitles.ts`), then mounts the view and provides the returned
   navigator (Vue `hilosRouterKey`, React `HilosRouterContext`, Angular
   `HILOS_ROUTER`).
5. A new cross-cutting app-setup concern (error reporting, analytics, i18n,
   feature flags) gets its own `bootstrap/` file, wired from `bootstrap/main`. It
   never lands at the src root.

## Why connection and scopes are project singletons

`scopes` and `connection` are imported at module level across `src/types/*`
(`entityCollection(scopes, …)`) and `views/*`. They must therefore be module
singletons, created in `bootstrap/connection.ts` and `bootstrap/session.ts` and
imported from there. `bootHilos` **wires and starts** them rather than creating
and returning them, so the singletons stay statically importable and the entry
never has to import `App` to hand them down (which would cycle the entry against
the view tree).

## Preferred Shape

```
src/
  index.ts            # import './bootstrap/main' — and nothing else
  App.vue             # the root view component (stays at the root)
  bootstrap/
    connection.ts     # createHilosConnection → connection (+ actionErrors)
    session.ts        # ScopeManager + currentUserName
    main.ts           # bootHilos(...) + mount + provide navigator
  pages/              # page registry (keys, routes, entity-slot types, titles)
  types/              # domain entities and shared value types
  views/              # one folder per page
```

```ts
// bootstrap/connection.ts
import { createHilosConnection } from '@hilos/core/base'

export const { connection } = createHilosConnection({
  // Optional override; defaults to same-origin /ws (proxied in dev and prod).
  // Separate socket host requires HILOS_SESSION_COOKIE_DOMAIN (same site,
  // proxy forwarding real Host); cross-site hosts are not supported.
  url: import.meta.env.VITE_WS_URL,
})
```

```ts
// bootstrap/session.ts
import { ScopeManager, sessionUserName } from '@hilos/core/base'

export const scopes = new ScopeManager()
export const currentUserName = sessionUserName(scopes)
```

Angular keeps the same three files under `src/app/bootstrap/`, and the root view
component (`App`) stays in `src/app/`, as the Angular layout already places it.

## Anti-Patterns

- Application logic, store creation, or the mount in `src/index.ts` — put it in
  `bootstrap/`; keep the entry a single import.
- `connection.ts` / `session.ts` / `main` left at the src root — move them under
  `bootstrap/`.
- Re-implementing the handshake-response ingest, the current-user selector, or
  the boot sequence in the project — use `bindSessionScope` / `sessionUserName`
  and `bootHilos` from `@hilos/core/base`. Minting the session cookie in the
  project is wrong too: the daemon issues it on the handshake.
- Calling `connection.connect()` by hand — `bootHilos` opens the socket after the
  scopes are bound.
- A barrel `index.ts` inside `bootstrap/`.

## Exceptions

- The root view component (`App.vue` / `App.tsx`) stays at the src root; Angular's
  `App` stays in `src/app/`. It is the view tree root, not boot wiring.
- Toolchain shims the bundler expects at the root (`env.d.ts`,
  `vite-env.d.ts`) stay where the toolchain looks for them.

## Contract Gate

This rule governs file layout and client wiring only — not gated. Changing what
the session or page handling does on the wire (the handshake-response signal, the
scope payload shape, signal or route constants) is contract-gated in
[agents.md](../../../agents.md); the bootstrap files only consume the SDK that
owns those.

## Validation

- Per demo: `composer -d demo/<name> run test:check` (typecheck, lint and
  format of the frontend and the e2e package) and
  `composer -d demo/<name> run test:e2e-build` (entry wiring + bundling).
- SDK: `composer test:framework:frontend` (check, unit, lint, format).

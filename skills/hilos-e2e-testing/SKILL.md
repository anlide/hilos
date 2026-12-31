---
name: hilos-e2e-testing
description: >
  Choose or review Hilos e2e coverage before adding a spec or test; create,
  edit, move, split or port specs and helpers, including Node-only network
  wrappers. Use when extending an entity scenario, preparing command fixtures
  and cleanup, distinguishing behavior from cosmetics, choosing a demo or
  spec owner, checking geometry, clipping, movement or blocked actions,
  moving an SDK component stand, reusing helpers, or adding selectors, input,
  submit, socket-state assertions, themes or viewports to a Playwright test,
  or when a scenario meets a timer (an expiry, a cooldown, a window, an
  interval, a heartbeat)
  or reads a calendar period (today, this week), or a framework schedule can
  change what it checks.
  For which suites to run use $hilos-selective-testing; for how to run them
  use $hilos-testing-cli.
---

# Hilos E2E Testing

Use this skill when **choosing or reviewing e2e coverage**, or creating, editing,
moving, splitting or porting a spec or helper, including a Node-only network
wrapper. It routes scenario choice to the canon and browser/network mechanics
to their shared homes. For deciding *which* suites a
change warrants use `$hilos-selective-testing`; for *how to run* a chosen command
use `$hilos-testing-cli`.

## Read First

- Before adding a spec/test or reviewing assertions:
  `docs/agents/frontend/testing-strategy.md`, "Choose the scenario before adding
  coverage" and "What assertions prove — seven rules", including the behavioral,
  accessibility and geometry exceptions, and
  `docs/agents/testing/writing-tests.md#a-green-test-is-not-yet-a-proof`
  (including conditional stand branches that a direct green pass never entered).
- Before choosing a demo or measuring a component, read
  [Geometry — clipping, movement and blocked actions](../../docs/agents/frontend/testing-strategy.md#geometry--clipping-movement-and-blocked-actions).
  For a stand move, start at [Source vs build](../../docs/agents/frontend/testing-strategy.md#source-vs-build)
  and follow the [migration map](../../docs/agents/frontend/testing-strategy.md#component-stand-migration-map)
  and [run dependencies](../../docs/agents/testing/full-run.md#component-stands-in-the-graph).
- Before writing or reviewing literals in e2e specs or shared helpers:
  `docs/agents/code-style/magic-values.md`, "Tests".
- Before a scenario proves a protection — a refusal, a validation, an escaping,
  a limit — or a change closes a vulnerability:
  [A protection is tested without attacking it](../../docs/agents/testing/writing-tests.md#a-protection-is-tested-without-attacking-it)
  — no input composed to get past the guard; access checks stay scenarios.
- Before choosing or reviewing a browser time zone:
  [Explicit browser time zones](../../docs/agents/frontend/testing-strategy.md#explicit-browser-time-zones)
  — fixed literals, the authoring command and inherited context defaults.
- The demo-local Playwright `test` entry, its adaptive overall test cap and
  extension log: `docs/agents/frontend/testing-strategy.md`, "The shared
  toolbox" and "Timeouts come from the host, not from the lanes". The individual
  test-budget rules below still apply.
- Which demo a new spec belongs in, and whether it carries a `spec-owner`
  line: `docs/agents/frontend/testing-strategy.md`, "Which demo carries a spec".
- Before sharing a screen scenario already repeated across SDKs:
  `docs/agents/frontend/testing-strategy.md`, "Shared behavior across view
  frameworks", "Which demo carries a spec" and "Shared screen scenario
  registration" — the narrow exception retains one carrier for server proof
  and each screen spec's local `test`/`expect` and fixtures.
- Selectors — stable action hooks and semantic h1 lookup — filling inputs,
  submit discipline, source-vs-build, test categories and the shared toolbox:
  `docs/agents/frontend/testing-strategy.md`.
- Before writing or copying helpers, inspect both shared homes:
  `framework/frontend/e2e/index.ts` and the relevant
  `framework/frontend/scripts/*.mjs` modules — for example `standCommand.mjs`,
  `commandChannel.mjs`, `i18n.mjs`, `i18nFixtures.mjs`, `testUser.mjs`, `mail.mjs`
  and `standMailbox.mjs`.
- A scenario meets a timer — the feature command, setups without clock waiting,
  the temporary e2e real-wait exception and approval boundaries:
  [Time — a command brings the moment to now](../../docs/agents/frontend/testing-strategy.md#time--a-command-brings-the-moment-to-now).
- When a scenario reads a calendar period or a framework schedule can change
  what it checks, read [Unrequested clock events](../../docs/agents/frontend/testing-strategy.md#unrequested-clock-events).
- Test-owned setup/cleanup, account preparation and how long a test's people live:
  `docs/agents/frontend/testing-strategy.md`, "Preconditions — test commands with
  owned cleanup" and "People and administrators as preconditions".
- Clean cycles between demo runs, with product tests sharing the DB and daemon:
  `docs/agents/frontend/testing-strategy.md`, "Backend state"; re-run mechanics
  in `docs/agents/testing/selective.md`, "Re-running tests and state between runs".
- Static quarantine tags and affected parameterized variants:
  `docs/agents/frontend/testing-strategy.md`, "Quarantine — a static tag and one attempt after main".
- The spec needs an external service on the stand — adding a channel or an
  emulator, a stub against an emulator, where a caught message lands:
  `docs/agents/stand-services.md`.

## Workflow

1. Before adding a test/spec, name action → visible result → unique failure not
   already caught by unit tests or an existing scenario. Find the entity's
   existing journey and extend it with `test.step` when appropriate. A new entity
   or independent behavioral boundary may need a new scenario; a ticket or CRUD
   command alone does not. A cosmetic change adds no e2e; read the canon's
   assertion rules and exceptions when reviewing mixed tests.
2. Before choosing a demo, separate controlled SDK states on a component stand
   from page data, permissions, persistence and subscription answers in the
   product. A new server spec goes to the least-loaded demo where its
   feature is on and its stand carries the needed services. Use the
   shortest `check` + `php` + `e2e` chain in the
   summary of the latest green full run, not in `$demos` of
   `scripts/test-suite.php`. A new test in an existing spec goes into that
   spec. A spec of a screen stays with its view framework and area; a feature
   switched on only in chat leaves chat as the only candidate.
3. Whenever you touch a spec, [check its owner](../../docs/agents/frontend/testing-strategy.md#whose-a-spec-is--the-spec-owner-line).
   `demo` needs that demo's product. `stand` covers an emulator or a dedicated
   SDK fixture without the product. A framework spec could travel by switching
   its feature on. Add or fix the single
   `// spec-owner: demo — <why>` or `// spec-owner: stand — <why>` line under
   the imports, above the header; a framework spec has no line. Whole tests
   of both sides in one file mean a split, with the framework half keeping
   the file name; one assertion of the other side does not.
   Keep Chat's and Ecommerce Shop's mixed SDK and product groups in their
   current `a11y.spec.ts` files through product edits until the Vue table move
   (HIL-2930) and React table move (HIL-2936), respectively. Keep PMD's
   `table-geometry` in PMD until HIL-2930. The linked rule identifies the
   groups that move with the table. Product cases stay in the demo.
4. Use the configured desktop viewport and light theme. Follow
   [Light theme, desktop width](../../docs/agents/frontend/testing-strategy.md#light-theme-desktop-width--no-dark-theme-and-no-narrow-screen)
   for the theme choice exception and the exact-path permission to run a
   dedicated geometry spec of a real SDK component on its own stand at
   1440, 768 and 375 in light mode. Replace the old exact path with the new
   one on a move. Keep desktop width for product, ordinary and shared specs
   that include geometry checks.
   Check the explicit, fixed browser time zone too; use the demo's authoring
   command for a new or replacement literal and preserve suitable saved roles:
   [Explicit browser time zones](../../docs/agents/frontend/testing-strategy.md#explicit-browser-time-zones).
5. Before driving code or a move/split/port, inspect both toolbox homes above
   and use the existing calls. A moved spec changes imports and product
   composition; it does not copy helpers. A demo's `tests/e2e/helpers/` keeps
   only its own fixtures and composition; see the Chat sign-up example in
   "The shared toolbox" of `docs/agents/frontend/testing-strategy.md`.
6. An operation with the same meaning for another demo, view framework or stand
   belongs in the shared home **from its first consumer**: browser action/check
   in `framework/frontend/e2e/`, network-only work in
   `framework/frontend/scripts/`. Read stand addresses from the runner
   environment through the shared helpers. Checks receive the spec's `expect`;
   scenario order and navigation stay in the spec or its explicit shared screen
   registrar. Before extracting one, follow "Shared screen scenario registration"
   in `docs/agents/frontend/testing-strategy.md`; ordinary helpers do not own
   that order.
7. Use test-command operations for available preconditions with test-scoped,
   awaited cleanup, including failures and timeouts. Reserve cleanup before a
   UI creation that is itself the subject. Prepare an ordinary admin once per
   scenario with `grantAdminToSelf` by default, or use `createAdminStorageState`
   within one worker only under the
   [conditions for reusing an admin session](../../docs/agents/frontend/testing-strategy.md#people-and-administrators-as-preconditions).
   Use existing account helpers when needed.
   Keep subject-specific UI sign-up/session transitions; follow the canon's
   ownership, teardown and missing-command contract rules.
8. Select actions by **stable `data-id`**, not text or position; find the page
   heading with `getByRole('heading', { level: 1 })`. The hook is a locator, not
   an outcome to assert with `toHaveAttribute('data-id', ...)`.
9. Enter an ordinary value with `await typeInto(field, value)`. Standalone
   clearing and the native-date, disabled-input and append cases keep their
   specific keyboard behavior; see "Filling inputs" in
   `docs/agents/frontend/testing-strategy.md`.
10. Submit with `await clickSubmit(expect, button)`. It retries preparation before
    one click; the calling scenario then waits explicitly for its action's
    success or refusal. The helper does not wait for server or subscription data.
11. After triggering an action, wait for it to **settle** — loading cleared, the
    surface/dialog closed on success, or the inline error shown — before asserting
    its result. Asserting through an in-flight action races the reply and flakes.
12. Use [the right entry helper](../../docs/agents/frontend/testing-strategy.md#opening-a-product-page-or-a-component-stand).
    For a live product page, use `gotoPage` and wait for state over the socket.
    For a static stand, use `openTableFixture` and wait for the component state.
    Do not substitute fixed timeouts. Bring a timer the assertion depends on
    to now with the feature's own test-only command by default. A missing
    command is the leaf's contract work.
    Follow the canonical [Time rules](../../docs/agents/frontend/testing-strategy.md#time--a-command-brings-the-moment-to-now)
    for setups without clock waiting, the temporary e2e exception and approval
    boundaries, including stand timer changes. Keep
    [unrequested clock events](../../docs/agents/frontend/testing-strategy.md#unrequested-clock-events)
    out of the check when a scheduled run, calendar boundary or clock change
    could affect the result.
13. Where the action makes the application **reload itself** — today the lift of
    protected mode — do not navigate at all: mark the document beforehand with
    `markDocument`, wait for the mark to go with `expectSelfReload`, then add
    `expectPageReady` if the spec asserts what is on screen, or a `gotoPage` if it
    needs a different address. Both navigations carry the same url, so the failure
    reads as a browser oddity rather than as a race.
14. When a toast raised by a previous step is only in the way, sweep the stack
    with `dismissToasts(page)` before the click it covers. A spec that is
    *about* a notice asserts on it instead and never sweeps.
15. Use the shared geometry toolbox. For [clipping](../../docs/agents/frontend/testing-strategy.md#clipping),
    choose `fitsInScrollport`, `fitsWithoutOverflow` or `fitsWithoutSidewaysScroll`.
    Measure a short menu immediately after opening it, before scrolling.
    For a long panel, exercise a scroll available to the user and check the
    needed target.
    For [movement](../../docs/agents/frontend/testing-strategy.md#movement), take a
    `watchTop`, `watchHeight` or `watchFirstRowTop` bookmark before acting.
    Wait for the expected state and call `unchanged()` on the original bookmark.
    Assert expected visibility explicitly when using `watchTop` or `watchHeight`. For
    [blocked actions](../../docs/agents/frontend/testing-strategy.md#blocked-actions),
    check reachability and the click's effect, then keyboard and focus.
16. Rebuild the **artifact** after a frontend change. Run backend-dependent
    product scenarios with a booted daemon and reset before re-running a
    data-mutating spec. Static stands use the [current demo cycle](../../docs/agents/frontend/testing-strategy.md#running-the-whole-suite)
    until their move. Preserve local `test`/`expect`, fixtures, original
    browser zones and independent cases when moving them.
17. A test whose own work outlives the base cap declares its own ceiling —
    `test.slow()` or a named factor over `test.info().timeout` — with the reason
    in a comment: `docs/agents/frontend/testing-strategy.md`, "A test longer than
    the cap declares its own".
18. A test that ran out of its cap gets 15 seconds more only when it was already
    near the cap on the base (two thirds or more), passes alone with the extra,
    and its steps are no slower than on the base. Otherwise the timeout is a
    finding — a slowdown or a hang — not a budget: same file, "A test that ran
    out of its cap".

19. When parking an identified flake, keep its reason, date and body and declare
    `@quarantine:F-NNN` statically on the affected variant; follow the linked
    quarantine section instead of adding a runtime `test.fixme`. A test that
    failed on its own test timeout is not quarantined: switch it off with a
    static `test.fixme`, and its cluster phase in `FLAKY_SKIP`, per the same
    section.

## Hard Rules

- Choose coverage before a new test/file; extend the existing journey when it
  fits. Assert behavior, not cosmetics, under the canon's seven rules and
  exceptions; a cosmetic change adds no e2e.
- For foreign vocabulary in specs and shared helpers, use the existing owner
  for supporting values and keep the subject literal; see
  `docs/agents/code-style/magic-values.md`, "Tests".
- Never write a test whose input is composed to get past a protection, not
  even for a vulnerability the change closes: prove the guard through an honest
  mistake it catches or a valid input the feature must accept, name the mistake
  and not the attack, and keep access checks as feature tests
  (`docs/agents/testing/writing-tests.md`, "A protection is tested without attacking it").
- Use available test-command preconditions and owned cleanup; UI creation or
  sign-up stays when it is the subject. Prepare accounts per scenario by
  default. Reuse an admin session only under the
  [precondition rules](../../docs/agents/frontend/testing-strategy.md#people-and-administrators-as-preconditions)
  and keep a fresh browser context per test.
  The people a scenario makes, what it does around them and the admin rights it
  grants live until the clean cycle between runs: the test does not owe their
  cleanup, touches only its own people and does not rely on another test's.
- Keep light and desktop defaults. Only theme tests may prove the dark
  choice. Only exact paths for dedicated geometry on a component's own stand
  may use 1440, 768 and 375 as a set or loop over them, in light mode.
  No directory or demo gets that permission.
- Keep an explicit, fixed browser zone distinct from UTC and the project zone;
  draw new literals with the authoring command, never during test runs. Follow
  [Explicit browser time zones](../../docs/agents/frontend/testing-strategy.md#explicit-browser-time-zones).
- A spec of a demo's own product or of the stand carries
  `// spec-owner: demo|stand — <why>`; a framework spec carries none.
  Follow the table stand transition in the
  [spec owner rule](../../docs/agents/frontend/testing-strategy.md#whose-a-spec-is--the-spec-owner-line).
- Select actions by stable `data-id`; find the page h1 by role. Do not assert
  the hook itself or replace action hooks with text/position selectors.
- Reuse both toolbox homes when creating or moving specs/helpers; put a missing
  shared operation there with its first consumer, not after a second copy.
- Use `typeInto` for ordinary input and `clickSubmit` for submit preparation,
  instead of repeating their steps or setting a value with bare `fill(value)`.
  Keep the input exceptions in the canon and the action's outcome wait in the
  caller.
- Never assert an action's result while the action is still in flight — wait for
  it to settle (success or error) first.
- Never navigate a page the application is about to reload by itself — wait the
  reload out instead, and steer afterwards if a different address is wanted.
- Never measure boxes in a spec. Use shared checks for fit and reachability
  and shared bookmarks for movement.
- Never lean on the host timeout factor, and never add a floor under it to cure
  one test.
- Never raise a test's cap that was not already near it on the base, and never
  raise an `expect`, action or navigation timeout to cure a red test.
- Import a demo's `test` from its local `tests/e2e/test.js` entry by relative
  path. `expect`, Playwright types, `defineConfig` and `devices` may still come
  from `@playwright/test`. See "The shared toolbox" in the canonical strategy.
- A file in `framework/frontend/e2e/` imports from `@playwright/test` with
  `import type` and nothing else — a value import loads a second Playwright and
  the runner refuses the run. Checks, including `clickSubmit` preparation, take
  the spec's `expect` as their first parameter; helpers without checks need not.
- Inside either toolbox, import the sibling module directly, not its own index
  barrel.
- Never run `git commit` or `git push`.

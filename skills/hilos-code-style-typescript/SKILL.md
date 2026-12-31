---
name: hilos-code-style-typescript
description: Apply Hilos code style to frontend TypeScript — relative import paths and the `.js` extension, row-payload key ownership, cross-layer field names, the zero-warning bar and TSDoc, American spelling, scaffold markers, the room a live message or a step takes, painting a surface so it holds in both themes, and unit/component test behavior, accessibility and placement. Use when writing, reviewing, or refactoring a `.ts`/`.tsx` file under `framework/frontend/**` or `demo/*/frontend/**`, whatever the view framework, including TS tests and shared e2e helpers there or under `demo/*/tests/**`, or when creating, changing, reviewing or moving a unit/component test, when a surface gains a message that appears and disappears, or when reading or displaying refusal words. Use it too when parsing or displaying a moment, or choosing the reader's time zone, or formatting a date or a number for a reader in the formats of the tab's region. Vue, React, and Angular add their own wrapper on top of this one; for backend code use `$hilos-code-style-php`.
---

# Hilos Code Style — TypeScript

Use this skill for style-sensitive edits to frontend TypeScript — the agnostic
core, the SDK view packages, and the demos — including TS tests and shared e2e
helpers under `framework/frontend/**`, `demo/*/frontend/**` and `demo/*/tests/**`.
Start with `agents.md`, then read the smallest rule that applies.

The framework-specific wrappers (`$hilos-code-style-vue`,
`$hilos-code-style-react`, `$hilos-code-style-angular`) route here first and add
only what is specific to their view layer.

This wrapper only routes. When it disagrees with a rule file, the canon in
`docs/agents/` wins.

## Read First

| Rule file | Read when... |
|---|---|
| `docs/agents/code-style/README.md` | choosing which small rule applies, or the change is not covered below |
| `docs/agents/architecture/time-zones.md` | parsing or displaying a moment, or choosing the reader's time zone |
| `docs/agents/architecture/language-and-region.md` | formatting a date or a number for a reader — whose region's formats, where the tab learns them, the first weekday |
| `docs/agents/code-style/frontend-import-paths.md` | adding or changing a relative import — the explicit `.js` extension, the barrel `index.js`, the "Import can be shortened" warning |
| `docs/agents/code-style/wire-key-ownership.md` | naming a row-payload key in a frontend admin module — adding or renaming a table column, writing a row resolver, deciding what the core barrel exports |
| `docs/agents/code-style/warnings-and-ide.md` | silencing a toolchain or IDE warning, or writing a TSDoc block |
| `docs/agents/code-style/cross-layer-field-names.md` | naming a data field that crosses DB → PHP → wire → TypeScript |
| `docs/agents/code-style/spelling.md` | writing an English identifier, string key, route, UI copy, comment, or TSDoc |
| `docs/agents/rule-authoring.md#a-sentence-is-checked-against-its-code` | before changing what a module handles, sends, shows or refuses, or writing a TSDoc block or a comment that describes behavior — include the comments and `docs/` sentences the change makes false, even when none is in the diff |
| `docs/agents/code-style/comment-language.md` | writing a comment, a doc block or a parking label — in English |
| `docs/agents/code-style/scaffold-markers.md` | leaving code wired but intentionally uncalled |
| `docs/agents/code-style/vendor-cli-launch.md` | starting a process through `child_process` or from an npm script, or when `VENDOR-CLI-LAUNCH` failed |
| `docs/agents/code-style/magic-values.md` | writing or reviewing literals in TS unit/component/e2e tests or shared helpers — read Tests, the limited PHP/TS test rule; it does not extend to production TS |
| `docs/agents/frontend/testing-strategy.md` | creating, changing or reviewing unit/component tests — "Unit and component assertions — behavior, accessibility and semantics"; tests of shared SDK behavior — "Shared behavior across view frameworks" and its rollout; creating or moving their files — "Where a unit test file lives" |
| `docs/agents/testing/writing-tests.md#a-green-test-is-not-yet-a-proof` | writing, changing or reviewing any unit/component test, e2e spec or shared helper — what makes a green test prove nothing |
| `docs/agents/testing/writing-tests.md#a-protection-is-tested-without-attacking-it` | writing or reviewing a unit/component test, an e2e spec or a shared helper whose subject is a protection — a refusal, a validation, an escaping, a limit — or a test for a change that closes a vulnerability |
| `docs/agents/frontend/build-and-docker.md` | adding a source file under `framework/frontend/core/src`, or when a packaging check answers `unapproved core source path` — the manual inventory of the first load |
| `docs/agents/frontend/wire-protocol.md` | reading or displaying refusal words, or adding a local fallback — the section "A failure reason is a domain sentence, never an engine message" |
| `docs/agents/frontend/styling-rules.md` | adding a message that appears and disappears on a surface — a refusal, a strip about work, a bar about new rows — the section "The room a live message takes"; or building a surface that steps through screens in one frame — the section "The room a step takes" |
| `docs/agents/frontend/styling-rules.md` | putting a color on a surface, in any view framework — the section "Theming": the classes that follow the theme, the classes pinned to one mode and their replacements, who writes `data-bs-theme` |

## Hard Rules

- A relative import carries the explicit `.js` extension of its compiled target,
  and a barrel import names `index.js` in full — do not shorten `'…/index.js'` to
  the directory (`frontend-import-paths.md`).
- A new file under `framework/frontend/core/src` that the base entry reaches
  through static imports is added to
  `framework/frontend/core/bin/core-initial-sources.json` in the same commit; only
  `composer run test:framework:frontend:dist`, after a build, turns red without it
  (`docs/agents/frontend/build-and-docker.md`).
- A row-payload key is declared once as a named constant in the `@hilos/core`
  module owning the view-model it resolves into; every site reads that constant
  (`wire-key-ownership.md`).
- Declare that constant as `<NAME>_FIELD` or as an entry of an `as const`
  `*RowKey` map: the form is what the `WIRE-KEY-CASE` guard reads, and a key
  declared outside it is judged by nobody (`wire-key-ownership.md`).
- Before the commit, run the format check in every package you touched —
  `composer run test:framework:frontend:format-check` for `framework/frontend/**`,
  `composer run test:check` from `demo/<demo>` for its frontend and its e2e
  package; green vitest, `tsc` and ESLint say nothing about it. Named vitest
  files check no types and skip the other tests of what you changed: after
  touching `framework/frontend/**`, run
  `composer run test:framework:frontend:check` and add every test file that
  mounts the changed component to the named run
  (`docs/agents/testing/selective.md`, "What a narrow frontend run still
  owes").
- Keep `tsc` / `vue-tsc` / `eslint` at zero warnings, and a TSDoc block that
  carries any `@param` lists **every** parameter (`warnings-and-ide.md`).
- A docblock, a `//` file header and any other comment that describes behavior
  say what the code does today, whoever worded them: search the tree before
  writing *every*, *only*, a count or a list of callers, and read the branch
  before writing its condition (`docs/agents/rule-authoring.md`, "A Sentence
  Is Checked Against Its Code").
- One data field keeps the same words through every layer — only the case
  convention changes (`snake_case` in SQL and PHP, `camelCase` on the wire and in
  TypeScript); no synonym, predicate prefix, or grammatical change at a boundary
  (`cross-layer-field-names.md`).
- Use American English spelling in identifiers, wire keys, routes, and UI copy
  (`spelling.md`).
- Code left wired but intentionally uncalled carries the marker at the code site,
  not only in the commit message (`scaffold-markers.md`).
- For every branch, guard and fallback the change adds, name the test that turns
  red when that line is removed, give it an input on which the broken code
  answers differently, and for a branch gated by live stand state force the
  condition or confirm from run evidence that the branch actually ran
  (`docs/agents/testing/writing-tests.md`, "A green test is not yet a proof").
- Unit/component/e2e tests and shared helpers follow only FOREIGN VOCABULARY:
  use the existing owner for supporting values and keep the subject literal;
  see `magic-values.md`, "Tests".
- Unit/component tests prove behavior, accessibility and semantic structure,
  without freezing Bootstrap styling utilities, colors or layout; do not move
  cosmetic e2e assertions into unit tests (`frontend/testing-strategy.md`).
- Never write a test whose input is composed to get past a protection, not
  even for a vulnerability the change closes: prove the guard through an honest
  mistake it catches or a valid input the feature must accept, name the mistake
  and not the attack, and keep access checks as feature tests
  (`docs/agents/testing/writing-tests.md`, "A protection is tested without attacking it").
- A test file sits beside its module if and only if that module is a Vue SFC;
  every other test lives in its package's `test/` mirror, whose shape differs
  per package (`frontend/testing-strategy.md`).
- A surface that has live messages takes their room before there is anything to
  say, and the room never changes height; what arrives truncates behind a
  button, counts, or scrolls inside it, and drawing the message over the content
  is a way around the rule (`frontend/styling-rules.md`).
- Paint with classes that follow the theme (`bg-body-tertiary`,
  `text-body-emphasis`, the `-subtle` / `-emphasis` forms); never a class pinned
  to one mode — `bg-light`, `text-bg-light`, `text-dark`, `btn-outline-dark`,
  any color class whose color word is `light`, `dark`, `white` or `black` — nor
  a color written by hand, and never write `data-bs-theme`
  (`frontend/styling-rules.md`, "Theming").

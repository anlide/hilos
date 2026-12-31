---
name: hilos-code-style-php
description: Apply Hilos code style to backend PHP — PHPDoc and `@throws` contracts, exception choice, method contracts, payload readers (`fromArray`/`fromJson`), static factories, magic values, class member order, local variables, Reflection, and error suppression. Use when writing, reviewing, or refactoring a `.php` file under `framework/backend/**`, `demo/*/backend/**`, `scripts/**`, `tests/**`, `framework/tests/**`, or `demo/*/tests/**`, or when a PHP style guard fails. Use it too when storing a moment or changing its schema, writer, reader or project storage representation, carrying a moment in a payload or server text, choosing the language a letter or an SMS is written in, choosing a process or project time zone, or calculating cron and retention boundaries. For frontend code use `$hilos-code-style-typescript` and its per-framework wrappers.
---

# Hilos Code Style — PHP

Use this skill for style-sensitive PHP edits and reviews. Start with `agents.md`,
then read the smallest rule that applies — not the whole catalog.

This wrapper only routes. When it disagrees with a rule file, the canon in
`docs/agents/` wins.

## Read First

| Rule file | Read when... |
|---|---|
| `docs/agents/code-style/README.md` | choosing which small rule applies, or the change is not covered below |
| `docs/agents/framework-development.md` | changing framework-level APIs, facade globals, extension points, or framework subsystem exceptions — via `$hilos-framework-development` |
| `docs/agents/architecture/time-zones.md` | carrying a moment in a payload or server text, choosing a process or project time zone, or calculating cron and retention boundaries |
| `docs/agents/architecture/time-zones.md#database-moment-storage` | storing a moment or changing its schema, writer, reader or project storage representation |
| `docs/agents/architecture/language-and-region.md` | choosing the language and the region a letter or an SMS is written in — the section "The Language Of A Letter" |
| `docs/agents/code-style/qualified-names.md` | writing a class name in code — a `catch`, a `new`, a base class, a static access, or a type in a signature — or removing a leading backslash from one |
| `docs/agents/rule-authoring.md#a-sentence-is-checked-against-its-code` | before registering a feature or page, changing what a class handles, sends or reports, or writing a PHPDoc summary — include existing summaries even when no comment is in the diff |
| `docs/agents/code-style/phpdoc.md` | creating a method, changing a signature, visibility, parameters, return type, or thrown exceptions, overriding a method, adding `@see` links, explaining in a comment why a value can be trusted, or describing in a comment what the screen shows |
| `docs/agents/code-style/exceptions.md` | choosing an exception class, documenting `@throws`, handling validation or business errors, or keeping client values and secrets out of logs when PHP warnings fire before `catch` |
| `docs/agents/code-style/method-contracts.md` | changing a return type, a success/failure contract, a command method, a predicate, or a result-consumption API — also owns the empty string minted as a "no value" marker, and reading a field inside a payload or runtime-row reader |
| `docs/agents/signals/dto-convention.md#reading-the-payload-in-fromarray` | decoding JSON where `{}` or numeric string keys (`"0"`) must stay distinct from `[]`, choosing `stdClass` vs PHP array across a protocol or admission boundary, or restoring shapes in `fromJson()` / `fromWireData()` |
| `docs/agents/code-style/static-factories.md` | adding or changing `fromArray`, `fromRow`, `create`, or another named constructor |
| `docs/agents/code-style/internal-backend-api.md` | changing backend contracts, DB actions, table actions, DTO/value-object boundaries, or typed collections |
| `docs/agents/code-style/magic-values.md` | writing or reviewing a bare number or string in production PHP or PHP tests — tests follow only the Tests section |
| `docs/agents/testing/writing-tests.md#a-green-test-is-not-yet-a-proof` | writing, changing or reviewing any PHP test — what makes a green test prove nothing |
| `docs/agents/testing/writing-tests.md#a-protection-is-tested-without-attacking-it` | writing or reviewing a PHP test whose subject is a protection — a refusal, a validation, an escaping, a limit — or a test for a change that closes a vulnerability |
| `docs/agents/code-style/page-action-handlers.md` | editing `Page::onAction()`, action DTO routing, or action acks/errors |
| `docs/agents/code-style/signal-handlers.md` | editing a named signal handler such as `onSignalAgent()` or `onSignalCron()` |
| `docs/agents/code-style/php-class-members.md` | adding or reordering class constants, properties, or methods |
| `docs/agents/code-style/line-length.md` | a line runs long, or a class declaration or a call no longer fits on one |
| `docs/agents/code-style/local-variables.md` | introducing a temporary or one-use local, or an item/state alias |
| `docs/agents/code-style/import-aliases-and-helper-names.md` | adding or changing a PHP import alias or a helper method name |
| `docs/agents/code-style/table-names.md` | naming a database table |
| `docs/agents/code-style/php-language-level.md` | choosing between an old and a new PHP syntax form, or weighing an 8.4-only construct |
| `docs/agents/code-style/reflection.md` | adding or changing a `Reflection*` call, judging an existing one, or asking whether a subclass overrides a method |
| `docs/agents/code-style/error-suppression.md` | writing `@` in front of a PHP call, or deciding how a failing builtin reports |
| `docs/agents/code-style/wiring-refusals.md` | writing a `catch` around a read of `Hilos::$db` or `Hilos::$rt`, or deciding what an accessor answers to a collection it cannot read |
| `docs/agents/code-style/random-source.md` | drawing a random value — minting a token, id or name — or judging a `RandomHelper` call |
| `docs/agents/code-style/blocking-resolution.md` | turning a host name into an address, or judging a call that waits on a nameserver |
| `docs/agents/code-style/process-fork.md` | forking the PHP process, or judging a pcntl_fork call |
| `docs/agents/code-style/vendor-cli-launch.md` | starting a process from a script or a test, or when `VENDOR-CLI-LAUNCH` failed |
| `docs/agents/code-style/catalog-backed-accessors.md` | reading a value out of `Hilos::$env` or `Hilos::$setting`, adding a method to either accessor, or building a new accessor backed by a catalog |
| `docs/agents/code-style/automated-checks.md` | a style guard failed, a rule should stop depending on memory, or the known-debt baseline needs a record |
| `docs/agents/code-style/cross-layer-field-names.md` | naming a data field that crosses DB → PHP → wire → TypeScript |
| `docs/agents/code-style/spelling.md` | writing an English identifier, string key, UI copy, comment, or PHPDoc |
| `docs/agents/code-style/comment-language.md` | writing a comment, a doc block or a parking label — in English |
| `docs/agents/code-style/scaffold-markers.md` | leaving code wired but intentionally uncalled |
| `docs/code-style.md` | the baseline: PSR-12, `declare(strict_types=1)`, LF endings |
| `docs/quality.md` | judging application quality beyond the local code shape |

## Hard Rules

- Audit every direct callee before finalizing a docblock and propagate its
  documented `@throws`; the `THROWS-PROPAGATION` guard fails `test:framework:unit`
  on the call forms it resolves in production and script roots, and the audit
  answers for the rest. A suite root (`framework/tests`, `demo/*/tests`) owes no
  `@throws` by decision (`phpdoc.md`).
- A docblock says what the code does today, whoever worded it: search the tree
  before writing *every*, *only*, a count or a list of callers, and read the
  branch before writing its condition (`docs/agents/rule-authoring.md`, "A
  Sentence Is Checked Against Its Code").
- In production PHP, two quantities that merely happen to be equal get two
  constants, and a repeated number is cured by a name carrying the unit, never
  the digits (`magic-values.md`).
- For every branch, guard and fallback the change adds, name the test that turns
  red when that line is removed, and give it an input on which the broken code
  answers differently (`docs/agents/testing/writing-tests.md`, "A green test is
  not yet a proof").
- PHP tests follow only FOREIGN VOCABULARY: use the existing owner for supporting
  values and keep the subject literal; see `magic-values.md`, "Tests".
- Never write a test whose input is composed to get past a protection, not
  even for a vulnerability the change closes: prove the guard through an honest
  mistake it catches or a valid input the feature must accept, name the mistake
  and not the attack, and keep access checks as feature tests
  (`docs/agents/testing/writing-tests.md`, "A protection is tested without attacking it").
- A constant named in camelCase declares a wire field key, so its value is
  camelCase too; the `WIRE-KEY-CASE` guard fails `test:framework:unit` otherwise
  (`cross-layer-field-names.md`).
- Do not return `bool` as a success flag from a method that performs work, and do
  not mint a "no value" marker with `?? ''`, a ternary branch or a `match`
  `default` arm — in a test suite either (`method-contracts.md`).
- A payload field has two roles and no third: `BaseDTO::require*` for one the
  signal has no meaning without, `optional*` for one the sender may omit. Falling
  back to `''`, `0` or `0.0` fails the `PAYLOAD-SENTINEL` guard in
  `test:framework:unit`, and the guard judges the runtime-row readers too —
  `fromRow()`, `hydrateBase()` and `hydrateOwn()` beside `fromArray()` /
  `fromJson()` (`method-contracts.md`).
- `json_decode(..., true)` and `(array)$stdClass` collapse `{}` and `{"0": ...}`
  into PHP lists and leave nested objects unnormalized on a shallow cast: keep
  `stdClass` across JSON boundaries until every object-vs-list check has run,
  and when a DTO frame recovers a JSON object shape, restore it in `fromJson()`
  as well as in `factoryWorkerDTO()` / `fromWireData()`
  (`docs/agents/signals/dto-convention.md`).
- Inside `applyDiff()`, `applyBaseDiff()` or `applyOwnDiff()` an absent key means
  the field did not change, so read it with `RtState::patch*`; the same guard
  reports an `optional*` call there, which would clear a field the diff never
  carried (`method-contracts.md`).
- A factory typed `: static` or `@return static` returns `new static()`, never
  `new self()` (`static-factories.md`).
- Catching `Throwable` does not keep a PHP warning out of the journal:
  `BaseManager::errorHandler()` logs the raw warning and requests process stop
  before throwing `ErrorException`, and `WorkerManager` masks that message only
  around POST `onSignalHttpRequest()` and `McpOperationDelivery::deliver()` —
  validate inputs ahead of engine warnings and wrap any other scope whose client
  values or secrets must stay out of logs in a temporary masking error handler
  restored in `finally`, as `McpOperationErrorMask::run()` does (`exceptions.md`).
- A surviving `@` carries `// warning-suppressed: <what is checked instead>` on
  the line directly above the call, and the `ERROR-SUPPRESSION` guard fails
  `test:framework:unit` without it; the marker does not buy a file primitive the
  right to owe an exception outside `Hilos\Fs\FsPath`, which the `FS-SEAM` guard
  fails on in the same run, nor does leaving the `@` off: a checked unsuppressed
  path primitive is an `FS-SEAM` hit too, because inside a Hilos process the
  warning ends the process before the check runs (`error-suppression.md`).
- A line is at most 150 characters wide, counted in characters and not in bytes;
  the `LINE-LENGTH` guard fails `test:framework:unit` on a wider one, and only a
  heredoc body is outside it (`line-length.md`).
- A class member line is indented by exactly four spaces relative to the line
  that opened the class body; the `MEMBER-INDENT` guard fails
  `test:framework:unit` on any other indentation (`docs/code-style.md`).
- Do not alias `$this->_state` in a concrete `Runtime/View/Item/*`, and do not
  add a pass-through local for a single immediate member call
  (`local-variables.md`).

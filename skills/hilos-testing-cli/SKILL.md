---
name: hilos-testing-cli
description: Run or choose Hilos tests, migration, schema, DB reset, monitoring, and CLI commands, or write a PHP integration test. Use when validating Hilos changes, writing or changing PHP integration tests, running framework or demo tests, checking migrations, resetting test databases, running frontend tests, deciding the correct composer script, or considering forgetting loaded ORM state through CLI, direct API, or a helper. Use it too when a test's subject is a protection — a refusal, a validation, an escaping, a limit — or the change closes a vulnerability, before choosing the test's input. Use it to add, change, rename or remove a wire contract, work with samples or diagnose a WIRE-CONTRACT failure.
---

# Hilos Testing CLI

Use this skill whenever validation or CLI commands are needed. Start with `agents.md`, then read the test or CLI guide before running commands.

## Read First

- When adding, changing, renaming or removing a wire contract, working with
  samples or investigating a `WIRE-CONTRACT` failure, read
  `docs/agents/testing/wire-contracts.md`.
- Before considering ORM forget by CLI, API, or helper:
  [Forgetting loaded ORM state](../../docs/agents/testing/orm-forgetting.md#forgetting-loaded-orm-state).
- Test commands: `docs/agents/testing/backend-suites.md`; test-writing rules: `docs/agents/testing/writing-tests.md`
- Before writing or reviewing a test of a protection — a refusal, a validation,
  an escaping, a limit — or a test for a change that closes a vulnerability:
  [A protection is tested without attacking it](../../docs/agents/testing/writing-tests.md#a-protection-is-tested-without-attacking-it).
- Before writing or changing a rollback-scoped PHP integration test:
  [Rollback-scoped integration tests](../../docs/agents/testing/integration-tests.md)
  — a concrete `#[IntegrationTest]` class may override only
  `setUpInTransaction()` and `ormResetTargets()`, never
  `prepareIntegrationEnvironment()` or `releaseIntegrationEnvironment()`.
- The step graph, lanes, full-run verdict and narrow diagnostic repeats:
  `docs/agents/testing/full-run.md`, section "The full run — one graph, a bounded number of lanes".
- Retry evidence and attribution:
  `docs/agents/frontend/testing-strategy.md`, section
  "A retried test makes the step red, and its cause must be traced".
- Shared Playwright entry, quarantine ledger/artifacts and diagnostic repeats:
  `docs/agents/testing/full-run.md`, "Playwright quarantine" and "Narrow runs collect evidence".
- Migrations, schema checks, DB reset, monitoring: `docs/agents/cli/commands.md`
- Legacy CLI reference only if needed: `docs/cli-commands.md`

## Workflow

1. Pick the narrowest validation that covers the changed behavior.
   For wire contracts and `WIRE-CONTRACT` failures, follow the sample guide
   above. Check the actual send and what the receiver recognized and read.
   For worker-to-daemon IPC, check restoration as described in
   `docs/agents/testing/writing-tests.md#writing-new-tests`.
2. Run tests through composer scripts only.
3. For framework tests, run composer scripts from the repo root.
4. For demo/chat tests, run composer scripts from `demo/chat`.
5. Use DB setup/reset scripts before integration tests that require a clean schema.
6. Report any skipped tests and the reason. Read quarantine failed/not-run
   observations separately from main's rc; an explicit diagnostic repeat does
   not contribute quarantine statistics or override the full-run verdict.

## Common Choices

- Framework backend unit loop: `composer run test:framework:unit`
- Framework frontend loop: `composer run test:framework:frontend`
- Format check before committing frontend or e2e TypeScript:
  `composer run test:framework:frontend:format-check`; for a demo's frontend and
  e2e packages, `composer run test:check` from `demo/<demo>`. Type check after
  touching `framework/frontend/**`: `composer run test:framework:frontend:check`.
  Named vitest files:
  `docs/agents/testing/selective.md`, "What a narrow frontend run still owes"
- Demo backend unit loop from `demo/chat`: `composer run test:unit`
- Demo frontend loop from `demo/chat`: `composer run test:frontend`
- Full framework pass: `composer run test:framework:all`
- Full demo/chat pass from `demo/chat`: `composer run test:all`
- One e2e spec or grep, full clean cycle, from `demo/<demo>`: `composer run test:e2e-full -- <spec | --grep "…">`
- Everything, as one graph: `composer run test:suite`
- One step of that graph, alone: `php scripts/run-test-suite.php <id> --lanes=1`
- Named tests of one e2e step, alone: `php scripts/run-test-suite.php <id> --lanes=1 --tests=tests/a.spec.ts:71`
- Five diagnostic observations on `total-refac`: `php scripts/run-test-suite.php <id> --lanes=1 --tests=tests/a.spec.ts:71 --repeat=5`

## Hard Rules

- Outside tests, do not use or propose ORM forget for approval; use it only
  when the owner explicitly asks. This covers CLI, direct API, and indirect use;
  follow the linked canon.
- Never run `git commit` or `git push`.
- Never write a test whose input is composed to get past a protection, not
  even for a vulnerability the change closes: prove the guard through an honest
  mistake it catches or a valid input the feature must accept, name the mistake
  and not the attack, and keep access checks as feature tests
  (`docs/agents/testing/writing-tests.md`, "A protection is tested without attacking it").
- A unit test may spawn a second process only as the last step of the ladder in
  `docs/agents/testing/selective.md`, section "A cross-process defect is an e2e defect
  first", and its docblock must name what stopped e2e and the stand gateway.
- Never run `phpunit` or `vendor/bin/phpunit` directly from the host.
- Prefer composer scripts documented in `docs/agents/testing/backend-suites.md`.
- The full run owns the verdict. A retried success makes the step red; a narrow
  green run on the same HEAD does not override it. Use narrow runs for debugging
  and evidence as described in `docs/agents/testing/full-run.md`, "Narrow runs collect evidence".
- Read `=== unstable: ... ===`, name the tests and trace their history. Attribution
  does not change the verdict; report a foreign cause without fixing it in this ticket.

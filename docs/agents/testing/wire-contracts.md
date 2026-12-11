# Testing — Wire Contracts

Read this when a `WIRE-CONTRACT` line fails the code-style guard, when you
declare, rename or remove a name the server reads off the wire, or when you
write the sample and the tests that cover one.

This is a short instruction for the time the wire-contract epic is in progress:
the rule document of HIL-2597 rewrites this file whole. Until then the rule is
`framework/tests/CodeStyle/Rule/WireContractCoverageRule.php`, run in the
cross-file piece of `CodeStyleGuardTest`
([automated-checks.md](../code-style/automated-checks.md)).

Checked automatically: `WIRE-CONTRACT`, see
[automated-checks.md](../code-style/automated-checks.md).

## Baseline while the epic is in progress

### What the guard knows

The guard reads every contract the server declares off the cross-file index, in
three kinds:

- **action** — a key of a page's own `ACTIONS` or an agent's own
  `AGENT_ACTIONS`;
- **page** — the reply to a page subscription: a page whose own `BROWSER`
  carries the signal key, named by the `PAGE` its parent chain resolves;
- **frame** — a `case` label of `WebSocketClient::onFrame`, a frame the core
  reads off a browser socket.

A page whose own `BROWSER` carries no signal key answers its subscription with
`page_response` all the same — every accepted subscription is answered — but the
guard does not read those replies yet: they are neither reported nor recorded.

A contract's address is its sample, `<home>/<kind>/<name>.json`, where the home
is `framework/tests/wire-contracts` or `demo/<name>/tests/wire-contracts`. The
owner is the framework or the demo whose `backend` declares the name on the
wire: an action's `ACTIONS` or `AGENT_ACTIONS`, a page reply's `PAGE`. A demo
that only mounts a framework page through its own `BROWSER` owns no contract of
that page.

### Covered

A contract is covered when three things hold at once:

1. its sample file exists at its address;
2. a PHP test of the same owner — a `*Test.php` under `framework/tests` or
   `demo/<name>/tests` — names the literal `'<kind>/<name>.json'`;
3. a browser test of the same owner — a `*.test.ts` or `*.test.tsx` under
   `framework/frontend/core`, `vue`, `react` or `angular`, or under
   `demo/<name>/frontend` — names the same literal.

The guard does not parse the tests; it only looks for the quoted literal in
their text. Some files name addresses and still cover nothing: the sample
readers' own tests read a sample out of a temporary home under made-up
addresses (`framework/tests/Unit/WireContractSampleTest.php`,
`framework/frontend/core/test/wireContract/wireContract.test.ts`), and the
guards' fixtures under `framework/tests/CodeStyle/Fixtures`, with the test that
pins this guard's report over them
(`framework/tests/Unit/CodeStyle/WireContractCoverageFixtureTest.php`), name
whatever their case needs.

An uncovered contract is one report line at its address, line 1; the
declaration is named in the message — the class line for an action or a page,
since the index carries no line of a constant, and the `case` label line for a
frame:

```text
WIRE-CONTRACT framework/tests/wire-contracts/action/backup_create.json:1 — action 'backup_create' declared by AbstractHilosBackupPage::ACTIONS at framework/backend/Pages/Backup/AbstractHilosBackupPage.php:78 is not covered: no sample file; no PHP test names 'action/backup_create.json'; no browser test names 'action/backup_create.json' (see docs/agents/testing/wire-contracts.md)
```

### The record

One record per contract, the count always 1, the ticket the leaf that covers
it:

```text
WIRE-CONTRACT framework/tests/wire-contracts/action/backup_create.json 1 # HIL-2587
```

The records stand in their own section at the end of
`framework/tests/CodeStyle/baseline.txt`, under its explanation line. The file
format is the one every rule shares
([The baseline](../code-style/automated-checks.md#the-baseline)).

### Groups, and why a header stays

The records of one covering leaf stand together under a header line
`# HIL-nnn <section>`, the groups in the order of their keys, the records of a
group by address. A covering leaf deletes its own records and leaves its header
in place, empty group or not. Git merges the deletion of adjacent lines from
two branches with a conflict; one unchanged line between two groups lets two
leaves pay off in parallel and merge clean. The strict guard of HIL-2596 removes
the empty headers (not in the code yet — HIL-2596).

### Paying off

A covered contract turns its record into
`baseline record "WIRE-CONTRACT <address>" is paid off — delete the line`.
Delete the line by hand, or run the guard with `CODESTYLE_BASELINE_UPDATE=1`
(the command is under [The baseline](../code-style/automated-checks.md#the-baseline)):
the cross-file piece rewrites its records in place and leaves every other line —
the explanation, the headers, the order — as it was.

### A new contract

While the epic is in progress, a new contract without its sample is recorded by
hand, under the header of the leaf of its section, as long as that group still
has records. When the group is empty, or no leaf's section takes the contract,
record it under `# HIL-2596 strict guard`. The update mode never adds a record.

### A declaration the guard cannot read

A name on the wire is a class constant whose value, followed through constants,
is a string literal. A declaration read any other way — an `ACTIONS` key that is
not such a constant, a `PAGE` that is not a string, a `BROWSER` top-level key not
spelled `Class::CONSTANT`, a frame reader overridden outside `framework/backend`
— is a report line at its own place. So is a name that resolves to the empty
string, as the `PAGE` a page inherits from `AbstractPage` does, and an anchor the
guard reads by that the index no longer holds — the page or agent base, the frame
reader, the signal key — or an `onFrame` without a `case` label; an anchor that
is gone has no place, so its line stands on the rule file, line 1. It is never
passed in silence and never recorded in the baseline: fix the declaration.

### The browser half

The frontend guard keeps the same record form, the same groups and the same
rule for a new contract in its own baseline,
`framework/frontend/codestyle/baseline.txt` (not in the code yet — HIL-2570).

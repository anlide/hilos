# Testing — Wire Contracts

Read this when a `WIRE-CONTRACT` line fails the code-style guard, when you
declare, rename or remove a name the server reads off the wire, when the
browser comes to accept a new frame type, or when you write the sample and the
tests that cover one.

This is a short instruction for the time the wire-contract epic is in progress:
the rule document of HIL-2597 rewrites this file whole. Until then the rule is
written in two halves under one id:
`framework/tests/CodeStyle/Rule/WireContractCoverageRule.php`, run in the
cross-file piece of `CodeStyleGuardTest`, reads what the server declares, and
`framework/frontend/codestyle/wireContractCoverage.ts`, run in
`framework/frontend/codestyle/guard.test.ts`, reads what the browser accepts
([automated-checks.md](../code-style/automated-checks.md)).

Checked automatically: `WIRE-CONTRACT`, see
[automated-checks.md](../code-style/automated-checks.md).

## Baseline while the epic is in progress

### What the guard knows

The sections up to [The browser half](#the-browser-half) are written for the
server half; what the browser half shares with them, and where it differs,
stands there.

The server half reads every contract the server declares off the cross-file
index in three kinds:

- **action** — a key of a page's own `ACTIONS` or an agent's own
  `AGENT_ACTIONS`;
- **page** — the reply to a page subscription: a page whose own `BROWSER`
  carries the signal key, named by the `PAGE` its parent chain resolves;
- **frame** — a `case` label of `WebSocketClient::onFrame`, a frame the core
  reads off a browser socket;
- **text frame** — a frame of the same kind that is text and not JSON, so it
  never reaches `onFrame`: a comparison of the frame's whole payload with a class
  constant in `WebSocketClient::handleFrame`, either operand first —
  `$frame->payload === WebSocketConstants::KEEPALIVE_TEXT_PING` declares
  `frame/ping.json`. The line it is reported at is the comparison's. A
  `handleFrame` that compares no payload declares no text frame;
- **binary frame** — the `case self::OPCODE_BINARY` in
  `WebSocketClient::handleFrame` calls `onFrameBinary`. The constant in the
  `SignalType` it queues gives the address, `frame/frame_binary.json`.

The sample of a text frame holds a text case instead of a frame:
`{"from": "browser", "text": "ping"}` — exactly one of `frame` and `text`, the
text as it crosses the wire, in a `frame` sample only, and the file name is the
text itself. Text that parses as JSON is refused (a JSON frame is written as
`frame`), and so is `any` on a text case; the check "sends exactly this" is the
equality of two strings. The two readers,
`framework/tests/Fixtures/WireContract.php` and
`framework/frontend/core/test/wireContract/wireContract.ts`, keep that format and
its refusals in one list.

A binary case holds `from` and `hex`, for example
`{"from": "browser", "hex": "02753100ff"}`. The hex encodes the application
payload after WebSocket framing is removed. The browser proof compares the
bytes it sends with the sample. The server proof feeds the sample into the
binary reader and checks what it receives against independently chosen values.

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
since the index carries no line of a constant. For a frame the declaration is
at the `case` label, the text comparison or the queued binary `SignalType`:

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
string, as the `PAGE` a page inherits from `AbstractPage` does, a payload
compared in `handleFrame` with anything but a class constant — a string literal,
a call, an expression — and an anchor the guard reads by that the index no longer
holds — the page or agent base, the frame reader or its `handleFrame`, the signal
key — or an `onFrame` without a `case` label; an anchor that is gone has no
place, so its line stands on the rule file, line 1. It is never passed in silence
and never recorded in the baseline: fix the declaration.

A missing binary dispatch or handler, or a queued signal whose type cannot be
read as a class constant resolving to a non-empty string, earns a line at the
unreadable declaration.

A text frame is read only where the whole payload — `$<variable>->payload` or
`$<variable>?->payload`, as in `$frame->payload` — stands as one operand of
`===`, `!==`, `==` or `!=`. A
payload read any other way — a `switch` or a `match` on it, `in_array`, a call
that wraps it first — is no comparison: it declares no text frame and is no line,
so this guard passes it in silence. Catching those forms is the strict guard's
work, HIL-2596.

### The browser half

What the server sends the browser is declared whole only on the browser side, so
the browser half reads every frame type the browser accepts and asks of it what
the server half asks of its own contracts. All of them are the `frame` kind.

A type is declared in four places:

1. a `case` label of the switch in `parseSignalValue`, the core's parser;
2. a key of a signal registry that `createHilosConnection` spreads into
   `projectSchemas`;
3. a key of a registry a demo hands `createHilosConnection` in
   `projectSchemas`;
4. a type an `unknownSignal` listener compares the signal's `type` with.

The sources read are the `src` of the SDK packages and each demo's
`frontend/src`, test files aside. A registry has one of two forms: an object
literal keyed by `[CONSTANT]`, or `settingPresetsSignalSchemas(CONSTANT)`.
Every name is an identifier of a `const` holding a non-empty string literal,
followed through the file's own declarations, its relative imports and
re-exports, and a `const` set to another; a name imported from `@hilos/core` is
not followed. Sources are read as syntax: no module is executed and no type is
inferred.

`action_success`, `action_error` and `page_response` are skipped: they reply to
an action and to a page subscription, so they are contracts of the action and
page kinds, which the server half holds.

#### Owner and cover

The owner is where the type is declared: the framework for a source under
`framework/frontend`, a demo for one under its own `frontend`.
[Covered](#covered) means the same three things, with one addition: a type a
view package — `vue`, `react` or `angular` — declares is proven in the browser
only by a test of that package.

An uncovered contract is one report line at its address, line 1, naming the
first declaration that accepts it:

```text
WIRE-CONTRACT framework/tests/wire-contracts/frame/protected_mode.json:1 — frame 'protected_mode' accepted by parseSignalValue at framework/frontend/core/src/protocol/parseSignal.ts:417 is not covered: no sample file; no PHP test names 'frame/protected_mode.json'; no browser test names 'frame/protected_mode.json' (see docs/agents/testing/wire-contracts.md)
```

#### The record in the frontend baseline

The records stand in their own section at the end of
`framework/frontend/codestyle/baseline.txt`, under the same explanation line, in
the same form and the same groups, and a new contract is recorded by the same
rule ([A new contract](#a-new-contract)). A covered contract turns its record
into the same `is paid off` line; the frontend run with
`CODESTYLE_BASELINE_UPDATE=1` rewrites the records in place and adds none
([The frontend has a baseline of its own](../code-style/automated-checks.md#the-frontend-has-a-baseline-of-its-own)).

#### A declaration the browser half cannot read

Each of these is a report line at its own place, fixed and never recorded:

- a name that is not an identifier, or does not resolve to a `const` holding a
  non-empty string literal;
- the options a demo hands `createHilosConnection`, or a `projectSchemas`, that
  are not an object literal;
- an entry of `projectSchemas` that is not a spread registry — the slot the
  factory spreads for the project's own registries aside;
- a registry that does not resolve to a `const`, has an entry not keyed by
  `[CONSTANT]`, or has neither of the two forms;
- an `unknownSignal` listener that is not an inline function of one named
  parameter, or never compares its `type` with a constant;
- a type declared outside `framework/frontend` and `demo/<name>/frontend`.

An anchor that is gone — `parseSignalValue`, its switch or the switch's labels,
`createHilosConnection`, the `HilosConnection` it constructs, or the
`projectSchemas` it hands that connection — is a line on
`framework/frontend/codestyle/wireContractCoverage.ts`, line 1.

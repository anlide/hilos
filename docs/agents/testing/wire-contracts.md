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
([automated-checks.md](../code-style/automated-checks.md)). The full suite's
`wire-contract-samples` step uses both readers to check existing sample addresses.

Checked automatically: `WIRE-CONTRACT`, see
[automated-checks.md](../code-style/automated-checks.md).

## Coverage checks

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
  `frame/ping.json`. The line it is reported at is the comparison's. Other
  payload discriminators are checked as described below;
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
coverage guard requires proof only when the page declares a `BROWSER` signal.
The page's declared `PAGE` keeps an existing reply sample live.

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

The guard looks for the quoted literal in the test source. Some files name
addresses and still cover nothing: the sample
readers' own tests read a sample out of a temporary home under made-up
addresses (`framework/tests/Unit/WireContractSampleTest.php`,
`framework/frontend/core/test/wireContract/wireContract.test.ts`), and the
guards' fixtures under `framework/tests/CodeStyle/Fixtures`, with the test that
pins this guard's report over them
(`framework/tests/Unit/CodeStyle/WireContractCoverageFixtureTest.php`), name
whatever their case needs.

Missing evidence fails the guard. An uncovered contract is one report line at
its address, line 1. The message names the class for an action or page, or the
`case` label, text comparison or queued binary `SignalType` for a frame.

```text
WIRE-CONTRACT framework/tests/wire-contracts/action/backup_create.json:1 — action 'backup_create' declared by AbstractHilosBackupPage::ACTIONS at framework/backend/Pages/Backup/AbstractHilosBackupPage.php:78 is not covered: no sample file; no PHP test names 'action/backup_create.json'; no browser test names 'action/backup_create.json' (see docs/agents/testing/wire-contracts.md)
```

### Conditional browser proof for four server declarations

The PHP guard always requires the sample and PHP proof. For these four sample
paths, the frontend guard checks the owner's browser proof. The proof may be
absent under the conditions below.

| Sample | Condition |
|---|---|
| `framework/tests/wire-contracts/frame/group_update_subscription.json` | Production frontend source has no recognized sender for `group_update_subscription`. |
| `framework/tests/wire-contracts/frame/page_update_subscription.json` | Production frontend source has no recognized sender for `page_update_subscription`. |
| `demo/chat/tests/wire-contracts/action/superfan_agent_run_start.json` | Production frontend source has no recognized sender for this action, both Superfan pages remain marked unbuilt for Vue, React and Angular, and Chat registers neither page as a project view. |
| `demo/chat/tests/wire-contracts/action/superfan_agent_run_stop.json` | Production frontend source has no recognized sender for this action, both Superfan pages remain marked unbuilt for Vue, React and Angular, and Chat registers neither page as a project view. |

The two updates enter the shared framework reader, so a sender in any demo or
SDK package makes browser proof mandatory. Use a confirmed SDK connection's
`.send(JSON.stringify({ type, page, params }))` or the corresponding group
form. For a Superfan action, use the SDK connection's `.sendAction(name, ...)`
or Chat's SDK `actions.dispatch(name, ...)`. Write the whole name as a string
literal in the argument or in a string constant in the same module. A function
can contain the send, including a named function expression.

The frontend code-style guard reports a production use of any of these names
that it cannot tie to a confirmed send. The finding points to the use and names the
sample. Move the static name to the send or its local string constant. This
includes a name handed to a generic wrapper, a Superfan name imported from the
SDK and used in Chat, and a send to a preview receiver whose type parameter
shadows the SDK import. An object key or method name leaves a same-named constant unread. A shorthand
property reads its value. The guard binds names through current TypeScript and
JavaScript sources, including imports and re-exports, and reads Vue scripts and
live event handlers. A missing browser proof is reported at line 1 of the
sample. Runtime names, test sources, comments, styles and Superfan sends under
other owners are outside this check.

### Samples with no live declaration

The `wire-contract-samples` step walks `framework/tests/wire-contracts` and
`demo/<name>/tests/wire-contracts`, including homes without any current
declarations. It reports a sample at line 1 if neither reader declares its
full address. The owner, kind and name must all match. Each reader reads the
current tree, and a read failure or an unreadable declaration fails the step.
The suite step and the direct guards share their respective declaration readers.
The direct frontend guard separately checks browser sends and Superfan view
registrations for the four conditional proofs. The `from` field still identifies
the sender in sample cases and in the tests that execute them.

Run the check and its dependency setup with
`composer run test:suite -- wire-contract-samples`. With dependencies already
installed, `sh scripts/check-wire-contract-samples.sh` runs just the check in
the PHP and Node test CLI containers. The Node reader runs as the checkout
owner without preparing SDK build outputs. It can run before or alongside
`fe-build`. The `framework-down` step waits for the check, so
`test:framework:all` also includes it.

### Baseline records

Both parsers reject a record whose rule ID is `WIRE-CONTRACT` at any path,
including a well-formed record and one matching an actual finding. Remove the
record by hand. `CODESTYLE_BASELINE_UPDATE=1` refuses to rewrite a file that has
such a record. Supply the missing evidence, fix the unreadable declaration or
remove the sample if its contract has been retired.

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

An unreadable `PAGE` declared in a product page is reported on that PHP class,
even when the page has no `BROWSER` configuration and no sample.

A missing binary dispatch or handler, or a queued signal whose type cannot be
read as a class constant resolving to a non-empty string, earns a line at the
unreadable declaration.

A text frame is declared by comparing the whole `$frame->payload` directly
with a class constant using `===`, `!==`, `==` or `!=`. Either operand order
and parentheses around either operand are allowed. The constant must resolve
to a non-empty string.

`handleFrame` can read the DTO's `opcode` and `fin`, assign or append the
payload to `$this->fragmentedPayload` in a standalone statement, and pass it
straight to `onFrame`, `onFrameBinary` or `sendPong`. It can read the fragment
buffer for the completed message passed to `onFrame` or `onFrameBinary`.
These transport operations require no text-frame sample. Other uses of the raw
payload or the whole DTO earn a finding at the use. This includes comparing
the result of a buffer assignment, storing the raw payload in a local variable
or reference, passing the DTO to another method, using the payload in
`switch`, `match` or `in_array`, and computing another value from it. The
reader points to the raw use, before any subsequent condition involving a
temporary variable. A nested function's own parameter is independent of the
input DTO even when it shares the DTO's name.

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

The browser coverage check skips `action_success`, `action_error` and
`page_response` as individual contracts. The server half requires proofs for
the named actions and page replies. The shared sample check still reads these
envelope names from the browser parser wherever it declares them.

#### Owner and cover

The owner is where the type is declared: the framework for a source under
`framework/frontend`, a demo for one under its own `frontend`.
[Covered](#covered) means the same three things, with one addition: a type a
view package — `vue`, `react` or `angular` — declares is proven in the browser
only by a test of that package.

Missing evidence fails the guard. An uncovered contract is one report line at
its address, line 1, naming the first declaration that accepts it.

```text
WIRE-CONTRACT framework/tests/wire-contracts/frame/protected_mode.json:1 — frame 'protected_mode' accepted by parseSignalValue at framework/frontend/core/src/protocol/parseSignal.ts:417 is not covered: no sample file; no PHP test names 'frame/protected_mode.json'; no browser test names 'frame/protected_mode.json' (see docs/agents/testing/wire-contracts.md)
```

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

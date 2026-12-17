# Testing — Wire Contracts

Read this when adding, changing, renaming or removing a browser ↔ server wire
contract, writing or reviewing its sample and tests, or investigating a
`WIRE-CONTRACT` failure.

A wire contract says what one side sends and what the other side must recognize
and read. Both sides test against **one hand-written sample in Git**. A change
that makes the two implementations agree can still break the agreed format.

Before changing a signal, DTO, route or any other protected surface, follow the
[Contract approval gate](../../../agents.md#contract-approval-gate-hard-stop).
Get approval for the exact changes. A sample cannot grant that approval.

## Find the address

Start at the declaration. Its owner supplies the sample directory,
`framework/tests/wire-contracts` or `demo/<name>/tests/wire-contracts`.
An action belongs to the owner of the declaring `ACTIONS` or `AGENT_ACTIONS`.
For a page reply, follow `PAGE` to the class that declares it. Mounting a
framework page in a demo leaves its contract in the framework. For a frame,
find the reader that declares the type. The framework owns declarations in
its backend or SDK packages. Each demo owns declarations in its own sources.

In each test, pass the path below that directory as **one single-quoted
literal** `'<kind>/<name>.json'`. Use the name on the wire verbatim, without
adding a version.

| Address | What identifies a JSON frame in this file |
|---|---|
| `frame/<type>.json` | Either side sends `type` equal to `<type>`. |
| `action/<action>.json` | The browser sends `type: "action"` with `action` equal to `<action>`. Server replies are cases in the same file with `type` equal to `action_success` or `action_error` and `data.action` equal to `<action>`. |
| `page/<page>.json` | The server sends `type: "page_response"` with `data.page` equal to `<page>`. |

A shared envelope and a named contract have different addresses.
[frame/action_success.json](../../../framework/tests/wire-contracts/frame/action_success.json)
exercises the success envelope across actions. It cannot cover the success
reply of [action/hilos_browser_erase.json](../../../framework/tests/wire-contracts/action/hilos_browser_erase.json).

## Write the sample

The file is a JSON object with just one key, `cases`. Its value is a non-empty
object keyed by case names matching `^[a-z][a-z0-9-]*$`. Give each case a
distinct scenario and values that expose a swapped or missing field. Here is
[Chat's action/message.json](../../../demo/chat/tests/wire-contracts/action/message.json).

```json
{
  "cases": {
    "request": {
      "from": "browser",
      "frame": {
        "type": "action",
        "action": "message",
        "data": { "content": "Hello, chat", "attachments": [] }
      }
    },
    "refused": {
      "from": "server",
      "frame": {
        "type": "action_error",
        "data": { "action": "message", "reason": "Message cannot be empty" },
        "outcome": "fail"
      }
    }
  }
}
```

Each case is an object with `from` (the sender, `browser` or `server`) and
exactly one of the following keys. Only a `frame` case may also have `any`.

- `frame` holds the entire JSON object as sent, including a non-empty string
  `type`. Keep all the identifying fields in the table exact.
- `text` holds the exact non-empty string for a non-JSON frame. It must equal
  the file name without `.json` in the `frame` directory. The readers reject
  text that parses as any JSON value. See [ping.json](../../../framework/tests/wire-contracts/frame/ping.json)
  for `{"from": "browser", "text": "ping"}`.
- `hex` holds the application payload after WebSocket framing is removed, as
  one or more pairs of lowercase hexadecimal digits. Only the browser sends
  this case, only in [frame/frame_binary.json](../../../framework/tests/wire-contracts/frame/frame_binary.json).
  Its `file-chunk` case uses `"02753100ff"`.

Use `any` only for a time generated at send time (`"time"`) or a random
identifier (`"id"`). It is an object mapping JSON Pointers relative to `frame`
to those labels. Each pointer must resolve to a string, number or boolean.
Keep a real example there for the receiver. The sender check still requires
the field and the same JSON type. Never mark an identifying field from the
table. In [handshake_response.json](../../../framework/tests/wire-contracts/frame/handshake_response.json),
the guest case keeps `1765530000000` and uses
`"any": {"/data/data/serverTimeMs": "time"}`.

## Add a contract

1. Find the owner, kind and wire name. Check whether the file exists at
   `<owner>/tests/wire-contracts/<kind>/<name>.json`. If it does, reuse it
   and add any missing cases by hand. Otherwise, create the file and write
   the named cases by hand. For example, the sample and PHP proof for
   `page_update_subscription` may already exist when you add its first
   browser sender.

   Track the sample alongside the tests. Use the same file in
   [PHP](../../../framework/tests/Fixtures/WireContract.php) and
   [TypeScript](../../../framework/frontend/core/test/wireContract/wireContract.ts).
   The framework directory is the default. A demo passes its own sample
   directory as the second argument, a path in PHP and a URL in TypeScript.
2. Call `WireContract::read(...)->prove(...)` and
   `await readWireContract(...).prove(...)`. Each call must supply exactly
   the names in `cases`. For each case, `from` decides which test proves
   sending and which proves receipt. The roles can swap within one file.
3. **Sender.** Give the real handler inputs chosen independently of the
   sample. Encode the resulting server signal with `WireContractServer::frame()`
   or capture the browser's actual socket send. Pass the result to
   `$case->assertSent(...)` or `contractCase.expectSent(...)`. These compare
   the whole frame, including missing and extra keys, JSON types, values and
   array order. Object key order is immaterial. `{}` and `[]` differ.
   Numbers compare by value. Text must match exactly. Pass raw bytes for
   binary comparison. The check compares both content and length.
4. **Receiver.** Feed `$case->text()` or `contractCase.text` through the real
   entry point. For binary input use `$case->bytes()`. Assert which contract
   the receiver recognized and compare what it read with `$case->frame` or
   `contractCase.frame`. For text and bytes check the resulting behavior and
   values. A successful parse alone leaves a wrong dispatch or lost field
   undetected.
5. If the signal crosses worker → daemon IPC, check whether the proof covers
   the [serialization roundtrip](writing-tests.md#writing-new-tests). Add a
   separate test if it skips restoration or the checks on the restored DTO.

### Follow both cases in Chat

[MainPageMessageValidationTest.php](../../../demo/chat/tests/Integration/MainPageMessageValidationTest.php)
uses `WireContract::read('action/message.json', dirname(__DIR__) . '/wire-contracts')->prove(...)`.
[mainActions.test.ts](../../../demo/chat/frontend/test/views/Main/mainActions.test.ts)
uses `await readWireContract('action/message.json', SAMPLES).prove(...)`.

| Case | Browser | Server |
|---|---|---|
| `request` | Calls `sendChatMessage('Hello, chat', [])` and compares the socket send with the sample. | Feeds the sample to `onFrame`, checks the queued action and compares the decoded payload with the sample data. |
| `refused` | Delivers the sample as a socket message and checks that `messageError` receives its reason. | Dispatches a message containing only spaces and no attachments, then compares the encoded refusal with the sample. |

Prove shared core behavior once. Where views implement the behavior themselves,
exercise each implementation against the same file. For example,
[Vue](../../../framework/frontend/vue/src/public/HilosPrivacyPage.test.ts),
[React](../../../framework/frontend/react/test/HilosPrivacyPage.test.tsx) and
[Angular](../../../framework/frontend/angular/test/HilosPrivacyPage.test.ts)
each mount their own privacy page for `'action/hilos_browser_erase.json'`.

## Change or rename a contract

Tests only read samples. On a mismatch, use the file, case and JSON Pointer
(or byte offset) to compare expected and actual values against the approved
meaning. Fix the implementation if it drifted. For an approved contract
change, edit the sample by hand and update both sides' proofs in the same
change. Never generate the expectation from the output under test.

On a rename, move the file and update the declarations, identifying fields
in every affected case and test literals on both sides. Check whether another
declaration still uses the old address before retiring it.

## Remove a case or contract

- Remove a case from every proof set when you remove it from the file. Keep
  `cases` non-empty.
- Before deleting a file, check **both** declaration readers for the same
  owner, kind and name. While either side still declares that address, keep
  the sample and the tests it needs.
- When the last declaration goes, remove that contract's file, test references
  and proofs. Keep any shared envelope or other named contract still in use.
  Retain independent behavior, error and IPC tests while they still apply.

## Diagnose WIRE-CONTRACT

The [WIRE-CONTRACT row](../code-style/automated-checks.md#what-is-checked-by-machine)
describes the two direct code-style checks. They read declarations and look
for files and test literals. **Run the proofs too.** A literal alone says
nothing about what a test sends, reads or asserts.

### Missing evidence

A new contract without a sample fails. A finding at line 1 of the sample path
names the missing evidence, such as `no PHP test names 'action/message.json'`.
If the message says `declared by` or `accepted by`, follow the file and line
it gives for the declaration. Check the owner's sample path and test roots
for the missing file or literal.

For a missing conditional browser proof, the finding at line 1 gives the
address without a declaration location, as in
`no browser test names 'action/superfan_agent_run_start.json'`. Look up the
owner and trigger in [Four conditional browser proofs](#four-conditional-browser-proofs).
Check for the exact single-quoted address in the owner's browser tests.

- PHP looks for `*Test.php` under the owner's `tests`.
- Browser tests end in `.test.ts` or `.test.tsx` under the demo's `frontend`
  or the framework's `frontend/core`, `frontend/vue`, `frontend/react` or
  `frontend/angular`. A frame declared by a view package needs a browser test
  in that package.
- Use the literal in the test itself. The sample readers' own tests and the
  PHP guard's fixtures and coverage fixture test do not count.

Both baseline parsers reject a `WIRE-CONTRACT` record at any path, even one
matching a finding. `CODESTYLE_BASELINE_UPDATE=1` also refuses to rewrite a
baseline containing one. Delete the record and fix the reported cause.

### Unreadable declarations

Fix an unreadable declaration at the reported source location. If a reader
loses an anchor, such as a PHP base class or the TypeScript parser switch,
look for a finding at line 1 of the rule file.

The [PHP guard](../../../framework/tests/CodeStyle/Rule/WireContractCoverageRule.php)
runs in the cross-file check of `CodeStyleGuardTest` and reads the server's
declarations under `backend`. Use class constants that resolve to non-empty
string literals for wire names.

- Write a page's own `ACTIONS`, an agent's own `AGENT_ACTIONS` and a page's
  own `BROWSER` as array literals keyed by class constants. A `BROWSER` with
  `BrowserConfigKey::SIGNAL` requires proof for the resolved `PAGE`. Even
  without that key, a declared `PAGE` keeps an existing reply sample live
  and an unreadable page name is a finding.
- Use `case Class::CONSTANT` in `WebSocketClient::onFrame`. Keep the binary
  dispatch from `case self::OPCODE_BINARY` in `handleFrame` to `onFrameBinary`
  and the queued `SignalType` readable. Overrides of `onFrame`,
  `onUnknownFrame` or `onFrameBinary` outside `framework/backend` fail.
- For text, compare the whole `$frame->payload` directly with a class
  constant in `handleFrame` using `===`, `!==`, `==` or `!=` in either order.
  Reading `opcode` and `fin`, passing the payload directly to `onFrame`,
  `onFrameBinary` or `sendPong` and assigning or appending it to
  `$this->fragmentedPayload` in a standalone statement declare no text
  frames. Other uses of the raw payload or whole DTO fail at the use,
  including a local copy, a computed discriminator or a `switch` on the payload.

The [TypeScript guard](../../../framework/frontend/codestyle/wireContractCoverage.ts)
runs in `framework/frontend/codestyle/guard.test.ts`. It reads frame types
accepted by the browser in SDK packages' `src` and demos' `frontend/src`.

- Use a `const` identifier resolving to a non-empty string literal in
  `parseSignalValue` cases, registry keys and `unknownSignal` comparisons.
  The reader follows local constants and relative imports and re-exports.
  It cannot resolve a name imported from `@hilos/core`.
- Use object literals for demo connection options and `projectSchemas`.
  Spread registries into `projectSchemas` in `createHilosConnection` or its
  demo caller. Declare each registry as a `const` with `[CONSTANT]` keys or
  as `settingPresetsSignalSchemas(CONSTANT)`.
- Give an inline `unknownSignal` listener one named parameter and compare
  its `.type` with a constant using `===` or `!==`.

The direct TypeScript check skips the shared `action_success`, `action_error`
and `page_response` envelopes. PHP checks the named actions and page replies.
The shared sample check still sees envelope declarations in the browser parser.

### Four conditional browser proofs

PHP always requires the file and PHP test for these four addresses. Only the
[frontend check](../../../framework/frontend/codestyle/wireContractBrowserSurface.ts)
decides when the owner's **browser test** becomes mandatory.

| Owner | Address | When browser proof is required |
|---|---|---|
| Framework | `frame/page_update_subscription.json` | First production SDK or demo send of this frame. |
| Framework | `frame/group_update_subscription.json` | First production SDK or demo send of this frame. |
| Chat | `action/superfan_agent_run_start.json` | First send of this action in Chat or first Superfan view. |
| Chat | `action/superfan_agent_run_stop.json` | First send of this action in Chat or first Superfan view. |

The first view of either `hilos_superfan` or `hilos_superfans` requires **both**
Chat proofs. Without a send, the check allows the proofs to be absent only
while Chat registers neither page as a project view and `HILOS_UNBUILT_PAGES`
lists both as unbuilt in Vue, React and Angular. A send in another demo
cannot trigger a Chat proof.

If the check cannot tie a static name to an SDK send, it reports the use.
Put the literal or a string constant from the same module directly in the
send. A name passed through a generic wrapper or imported into Chat from
the SDK can trigger this finding. For updates use the SDK connection's
`.send(JSON.stringify({ type, page, params }))` or the corresponding group
form. For Chat actions use `.sendAction(name, ...)` or the SDK action
lifecycle's `.dispatch(name, ...)`. Test sends do not count. These conditions
govern proof only. A send does not declare a contract.

### Orphan samples and verification

The required [wire-contract-samples](../../../scripts/check-wire-contract-samples.mjs)
suite step checks the reverse direction separately. It compares existing
files, including those under owners with no declarations left, with the
**union** of PHP and TypeScript declarations from the same revision. A
reader failure or unreadable declaration fails the step. For `sample has no
live wire declaration at this address`, check the full path. The same name
under another demo or kind cannot keep a file live.

Run `composer run test:suite -- wire-contract-samples` from the repository
root for that check. Run the affected PHP and browser tests and their direct
guards. When the protocol changes, follow [selective testing](selective.md)
and also exercise the cross-boundary path with one affected demo's
`test:e2e-full`.

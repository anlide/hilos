# Testing — Writing New Tests

Read this when writing a new test: which kind it is and where it lives, the
reference to copy, a reproduction landing before its fix, how a protection is
tested without an attack on it, a second process inside a unit test, and what
a time-based test may wait on.

## Writing new tests

- **PHPUnit unit tests** (`tests/Unit/`): pure, no DB, no Hilos runtime.
  Use PHPUnit's `TestCase` directly. See
  `demo/chat/tests/Unit/MessageActionDTOTest.php` for reference.
- **Rollback-scoped PHPUnit integration tests** (`tests/Integration/`): opt in
  with `#[IntegrationTest]` on a concrete class and follow
  [Rollback-scoped integration tests](integration-tests.md). Existing
  unmarked classes and their bases keep their current lifecycle.
- For a browser ↔ server exchange, follow [Wire contracts](wire-contracts.md)
  to prove both sending and receipt against one sample.
- **Cover the `fromArray(toArray())` roundtrip whenever a signal DTO crosses
  worker → daemon IPC**, whether the destination is another agent or a
  browser. This includes a new field on an existing DTO. Give it a value
  distinct from its default and check it after restoration. An omitted
  field can silently revert to its default. If typed restoration fails,
  `SignalDTO` can fall back to generic `SignalData` and lose envelope metadata.

  A sample proof covers the roundtrip only if it actually restores the DTO
  and then checks its type, relevant fields and meaningful metadata. Otherwise
  add a separate roundtrip test for that crossing. A browser destination
  alone calls for no second test.

  - [PageSignalRouterActionReplyTest](../../../framework/tests/Unit/PageSignalRouterActionReplyTest.php)
    passes the queued signal straight to `WireContractServer::frame()`.
    [parseSignal.test.ts](../../../framework/frontend/core/test/protocol/parseSignal.test.ts)
    reads the same `'frame/action_success.json'` sample. Neither exercises
    restoration. Keep the separate check in
    [PageActionSuccessSignalDataTest](../../../framework/tests/Unit/PageActionSuccessSignalDataTest.php).
    Its `testRoundtripPreservesSuccessMarkerAndRequestId` checks
    `WebSocketEnvelopeAware`, `outcome` and `requestId` after restoration.
  - [HandshakeResponseIntegrationTest](../../../framework/tests/Integration/HandshakeResponseIntegrationTest.php)
    restores queued signals with `SignalDTO::fromArray($queued->toArray())`
    in `carryFrames()`. It checks the restored response type and target
    before comparing the encoded response with the sample.
- A test that reproduces the defect lands **before** the fix, in its own commit. When the
  fix changes a signature, write that test against the signature as it stands and adapt
  the call in the fix commit — what has to survive is the scenario, not the call. **Never
  keep the old signature, add a parallel parameter, or introduce an overload so the test
  text can stay untouched:** the test exists for the code, not the other way round.
  A closed vulnerability is the one defect that gets no reproducing test — see
  [A protection is tested without attacking it](#a-protection-is-tested-without-attacking-it).
- Before choosing a fixture, trace the behavior you promise to the assertion
  that would fail if it broke. See
  [A green test is not yet a proof](#a-green-test-is-not-yet-a-proof).
- **A second process inside a unit test is the last step of that ladder.** The
  ladder is [A cross-process defect is an e2e defect first](selective.md#a-cross-process-defect-is-an-e2e-defect-first): e2e first, the
  stand gateway when the missing participant is an external service, a second
  process last. A test that takes the last step says so in its docblock — or in
  the docblock of the helper that spawns the process — in one sentence naming
  what e2e could not see and why the stand gateway did not fit. Without that
  sentence the test reads as chosen for convenience, and the next author copies
  its form without knowing its price: that is how `exec()` travelled into HIL-874
  from `framework/tests/Unit/BackupRestoreCommandTest.php:547` and let a case go
  green on a broken reader.

  The trap the step is written for: **the tool a test uses to watch or arrange
  what happens can itself destroy the state the test checks.** Measured on PHP
  8.4.24 in the `hilos-cli-test` container, five probes per condition, one
  condition at a time (HIL-874). The stat cache is dropped by `exec()`, by
  `popen()`, by `proc_open()` with pipes on any write into a pipe, by `fopen()`,
  and by **any PHPUnit assertion** placed between the other process's write and
  the repeated question about the file. What survives: `proc_open()` **without
  pipes** plus `proc_close()`, and not one assertion inside the measured window —
  "the child appended nothing" is asserted after the window, not inside it.
  `exec()` is not banned as a tool; it is banned as the way to arrange or observe
  state the test then reads through file metadata. Building a fixture with it
  stays legitimate, and the suite does so in three places:
  `framework/tests/Unit/AiToolingInstallerTest.php:234`,
  `framework/tests/Unit/BackupRestoreCommandTest.php:547`,
  `framework/tests/Integration/BackupRestorerIntegrationTest.php:677`.

  A fork is a form of its own. Forking is banned by the `PROCESS-FORK` guard
  (see [process-fork.md](../code-style/process-fork.md)) and admitted only by an
  allow-list entry backed by the owner's decision. The child inherits the live
  PHPUnit run, so: an immediate `exit()` at the end of the child's branch; not
  one assertion on the child's path — a red one there does not fail the test, it
  carries the child to the end of the run and prints a second PHPUnit report;
  and the wait in `finally`, through `pcntl_waitpid()`. The suite carries no fork
  today: its only one, the regression of HIL-732, left with HIL-929 once a
  scenario on the stand turned red on the defect every time. History keeps the
  form — `serveTlsResponseInChild()` in
  `framework/tests/Unit/AsyncHttpClientTest.php` as of `c32457783` (`:441`; the
  `exit` at `:494`, the wait at `:155`).

  Two samples, and what picks between them. `framework/tests/Unit/OrphanReaperTest.php`
  (HIL-450) is the sample of **structure**: real children through the
  framework's `Hilos\Core\Process`, stopped in `tearDown()` (`:57-70`), a
  readiness barrier instead of a blind sleep, and its own trap of the same kind
  in the class docblock (`:22-29`). But `Process` opens three pipes by default
  (`framework/backend/Core/Process.php:100-102`, `:122`), so a test that measures
  **file metadata** cannot use it; that form is the bare pipeless `proc_open()`
  of `framework/tests/Unit/Log/LogLineReaderAppendedTest.php:244`
  (`appendFromAnotherProcess()`, docblock `:226-243`). Measuring the live process
  table — `Process`; measuring a file's metadata — bare `proc_open()` without
  pipes.
- **Peer connection faults in unit tests.** Use
  [ScriptedPeerNetwork](../../../framework/tests/Unit/Cluster/Peer/ScriptedPeerNetwork.php)
  to run real peer servers and [ScriptedPeerPipe](../../../framework/tests/Unit/Cluster/Peer/ScriptedPeerPipe.php)
  to cut after a chosen frame or hold one direction. `releaseFrame()` delivers one
  held frame at a time: the oldest, or one of a named unguaranteed type ahead of
  the older ones. It does not keep the order of a real link, where the answer to a
  poll or a vote request never overtakes the voter record published before it: a
  test that delivers such an answer first takes a harsher order on purpose.
  `link(held: true)` holds both directions from the first byte. This is reason 2 on the
  [testing ladder](selective.md#a-cross-process-defect-is-an-e2e-defect-first).
  Use `restart($nodeId, silently: true)` to leave the neighbors' old links open.
  Neighbors can drain bytes already readable. Subsequent reads stay empty without EOF,
  and writes to the vanished end succeed at full length and are discarded.
  The fault window is shorter than a stand tick. The stand exercises the whole chain.
  Start any subsystem the scenario needs inside the owning node's `within()`.
  The network has no clock controls. A feature that needs a deadline to fall due
  moves its own moment as described in [Time-based features](../cli/commands.md#time-based-features-no-universal-clock).
  Existing socket-pair tests keep using `NamedPeerTestTransport`.
- **Time-based features** (grace periods, token/session expiry, digests,
  scheduled rounds/settlement, cron rules, delivery windows, polling and
  reporting intervals, heartbeats and staleness, cooldowns, rotations by age,
  delayed answers): there is no global clock to mock — see `cli/commands.md`
  § "Time-based features: no universal clock". Add a small, per-feature
  test-only CLI (`extends TestOnlyCommand`) that brings the one moment to now
  and stamps it where its reader reads it; never build a shared time-travel
  knob. For a setup without clock waiting or a short temporary e2e real wait,
  follow the canonical
  [Time rules](../frontend/testing-strategy.md#time--a-command-brings-the-moment-to-now).
  Real-clock waits outside that exception, every such PHP-test wait regardless
  of duration, and shortening a stand's production timer through env or a
  compose overlay require the owner's approval in the leaf's contract
  ([approval gate](../../../agents.md#contract-approval-gate-hard-stop)).

## A green test is not yet a proof

When planning, writing or reviewing a PHP, TypeScript or end-to-end test,
start from the behavior the change must deliver or preserve. For each claim,
trace one example from input to observation.

- **Where does the decision happen?** Enter before it. Passing an already
  parsed DTO skips the parser. Calling the agent directly skips worker dispatch.
- **What would go wrong on this path?** Pick an input that distinguishes that
  failure from a similar one. A missing table can prove how a query error is
  reported. To prove what happens on reconnect, exercise a lost connection.
- **Who could tell, and when?** Assert what that consumer receives at that
  point. Check assembled text in the response and callback state inside the
  callback. If the claim is about a particular attempt, tie the observation
  to that attempt.

**For every branch, guard and fallback the change adds, name the test that
turns red when that line is removed.** If the example bypasses the decision
or the assertion still passes, the claim remains unproved. Answer the
question even when the test came from a plan. Temporarily breaking the line
and restoring it is optional. The verdict still comes from one full run.

A test that stays green on a broken line usually has one of four shapes:

1. **The input gives the same answer without the branch.** "The country goes only
   to the tab that connected" proves nothing when the other tab has no country:
   the answer is null with the guard and without it. Choose an input on which the
   broken code answers differently — two tabs with two countries, a list whose
   first entry is unavailable and second is not, repeated values for the code
   that removes repeats, an expected value that is not also the default.
2. **An absence, or a conditional stand path, with no proof that it ran.**
   "Nothing was sent" is green when the pass never ran; "the row is gone" is
   green on a table page that never held it; a setup, retry or cleanup branch
   gated by live placement or timing is green when the stand took the direct
   path and never entered it. Assert the presence first in the same place — the
   same search, page or queue — or assert that the pass ran; for a conditional
   stand branch, force the condition in a deterministic test or on the stand and
   confirm from assertions or run evidence that the branch executed.
3. **A comparison looser than the claim.** Before counting a reply as success,
   check it against the receiver's contract, using its schema where available.
   Validate required fields, types and ranges on each side before comparing
   readings. Two snapshots can agree on an invalid election term. Compare
   the whole promised value and, where repeats matter, the count. To prove
   links and values survived a load, check the linked keys and the values
   that must stay unchanged afterwards. A row count can hide both errors.
4. **A result another cause also produces.** A choice kept "without a reload" is
   there after a reload too. Assert the cause beside the result: `markDocument`
   and `expectDocumentUnchanged` in `framework/frontend/e2e/page.ts`.

A test's name and docblock promise no more than its assertions prove: a test
named "without creating it" asserts that the directory is absent.

When the line is a protection, its input follows the next section.

## A protection is tested without attacking it

This section binds every test in the repository — PHP unit and integration,
TypeScript unit and component, e2e, cluster scenarios — together with their
fixtures, data providers and shared helpers, and it binds a plan or a task
that lists the tests to write.

### Core rule

**Never write a test that emulates an attack: an input composed to get past a
protection, whatever outcome the test expects — a refusal, a harmless rendering
or an unchanged read.** What counts, in words:

- a statement hidden behind a quote or a comment;
- markup that would run as a script when it is shown;
- a path that climbs out of its own directory;
- bytes that shift the escaping in a multibyte encoding;
- a load sized to exhaust a resource.

The list gives the shape, not the boundary: any input whose point is to deceive
a guard is the same thing.

The ban holds when the change closes exactly that hole, and it overrides the
reproduction rule above: **a closed vulnerability gets no reproducing test —
neither a red one before the fix nor a green one after it.** It holds whoever
asked for the test: a task, a plan or a review comment that names an attack
input is answered with the tests described below, and the hand-over says so.

### How the protection is tested

A protection is tested, always — through what an honest author does, not
through what an attacker would send.

1. **Pick an honest mistake the protection catches, or a valid input the
   feature must accept.** A person who meant no harm produces the first; the
   feature's own contract demands the second.
2. **Use the smallest input that walks the refusal branch.** It carries no
   hidden second action and nothing that would do damage if the protection
   were gone: with the guard removed the test turns red, and nothing else
   happens — no row is lost, no file is read, no script runs.
3. **Name the mistake, not the attack.** Test names, case and data-provider
   names, fixture names, comments and commit messages say what the author got
   wrong and what the feature answered. They do not say `injection`, `exploit`,
   `attack`, `smuggle` or "reproduces the vulnerability", nor `payload` in the
   sense of an attack's cargo; the payload of a signal, a page, a frame or a
   reader keeps its name.
4. **Leave the rest to reading and to the full run.** That the guard holds
   against inputs nobody listed is a property of how it is built; the review
   of the code judges it, and the full run shows the feature still works
   around it.

The shape to copy: *a body written for a server where the backslash escapes is
refused on a session that runs with `NO_BACKSLASH_ESCAPES`* — an honest porting
mistake — in place of a string with a second statement hidden inside it.

| The protection | A test that proves it |
|---|---|
| a statement boundary read under the session's SQL mode | a body written for another mode is refused under this one; the same body in this mode's own spelling is accepted |
| text escaped on output | text with the characters markup gives a meaning to — an ampersand, a word in angle brackets — is shown exactly as typed |
| a file name that stays inside its directory | a name carrying a separator where a bare name is required is refused; a name the feature allows is accepted |
| text escaped for a multibyte connection | valid multibyte text is stored and read back unchanged |
| a limit on size, count or rate | one over the declared limit is refused; exactly the limit is accepted |

### Access checks stay feature tests

A test in which somebody who lacks a right asks through the feature's ordinary
door and is refused is not an attack: who may do what is the feature's
contract, and the refusal is half of it. Keep these tests and write new ones
with every new right:

- a viewer without the right gets a refusal;
- a wrong or an expired token is turned down;
- a request without a sign-in is turned down.

Three live ones:

- `demo/binance-btc-tracker/tests/e2e/tests/status.spec.ts`, "real publication
  and plain-text update are acknowledged, live, masked for viewers and reject
  forged writes" — a viewer in the admin view mode submits a write and is
  refused;
- `demo/polls/tests/e2e/tests/auth.spec.ts`, "walks both halves of the sign-in
  link, and turns a tampered one down" — a sign-in link carrying a token that
  was never mailed is turned down;
- `demo/chat/tests/e2e/tests/attachment.spec.ts`, "a sent image opens from the
  feed, and its address refuses a request without a session" — the file's
  address answers 401 without a session and 401 with a token no session owns.

The line between the two: an access check sends an ordinary request from
somebody not entitled to it, or with a credential that is simply not the right
one. An attack emulation composes the input itself so that a parser, an
escaper or a limit misreads it. The first is this section's subject only to
say it stays; the second is what the core rule bans.

### Why

- **The tree and its history are public.** An input that walks past a guard,
  kept in a test, is a working recipe against every installation that has not
  taken the fix yet, and it stays in the history after the test is deleted.
- **An attack sample proves one string.** The protection holds because of how
  it is built — a boundary read by the server's own rules, a value bound and
  never spliced, a path resolved before it is compared. A test around one
  hostile string reads as proof and covers none of its neighbors; the honest
  mistake pins the same branch, and the construction is judged where it can
  be — in the code.
- **Composing an attack is work an executor is right to decline.** A rule that
  demands the attack as a test stops the very change that closes the hole.

No guard checks this rule. The reading of the diff before hand-over — the test
inputs, the names, the commit message — is the check.

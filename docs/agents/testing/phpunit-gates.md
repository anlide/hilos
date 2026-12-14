# Testing — What Fails a PHPUnit Run

Read this when a PHPUnit run is red for a reason other than a failed assertion —
a code-style rule or its baseline, a deprecation, notice or warning, a test past
60 seconds, a process environment left changed — or when a shared topology
snapshot test is red and you must tell your lines from another leaf's.

## Code-style guard and its baseline

`composer run test:framework:unit` also runs the machine-checkable code-style
rules over `framework/backend`, `framework/tests`, `demo/*/backend`, and
`demo/*/tests`. A failure names the file, the line, the rule id, and the document
that owns the rule.

Existing debt lives in `framework/tests/CodeStyle/baseline.txt`, anchored to a
file and a count, and every record names the leaf that will remove it. The
baseline can only shrink: a fresh hit fails, and so does a record that has
nothing left to cover. After paying debt off, regenerate it with
`CODESTYLE_BASELINE_UPDATE=1` — the run rewrites the file and then fails on
purpose so the diff gets reviewed. Regeneration goes downwards only: it lowers
counts and drops records, while raising a count or adding a record stays a
person's hand-written decision. Full command and the `--user` caveat are in
[code-style/automated-checks.md](../code-style/automated-checks.md).

Moment storage has a separate source guard, `MomentStorageGuardTest`, run by
`composer run test:framework:unit`. It scans the available framework and demo
backend roots and requires zero `MOMENT-WRITE` findings, reporting each
diagnostic. There is no moment storage registry or allowance; see
[Moment Storage Checks](../code-style/automated-checks.md#moment-storage-checks).

Live schema checks are an opt-in integration door, separate from the unit
source scan. `composer run test:framework:integration` includes
`MomentStorageSchemaIntegrationTest`; run it after
`composer run test:framework:up` and `composer run test:framework:databases` as
in the framework setup of [backend-suites.md](backend-suites.md#framework-backend-framework). The existing demo suites — chat, polls, tasks,
binance-btc-tracker, online-testing, ecommerce-shop, preferans and
concert-tickets — run their live moment audit through `EntitySchemaConsistencyTest` with that demo's usual
`composer run test:integration` command from its root after the documented
`test:up` and `test:db-reset` setup. These runs cover the physical axes
`moment_column_missing`, `moment_type` and `moment_auto_write`; the framework
unit source rule reports `MOMENT-WRITE`. A source-only green result does not
replace the live schema pass.

---

## An issue fails the run

Every `phpunit.xml` in the repository — `framework/tests` and each demo's
`tests` — sets `failOnDeprecation`, `failOnNotice` and `failOnWarning` to
`true`. It also sets `failOnPhpunitWarning` to `true`: a warning raised by
PHPUnit is a red run too. This catches failures while an extension bootstraps
or an event subscriber runs; PHPUnit turns exceptions from either into its own
warning, and without this flag a broken time-limit extension could leave a run
green without enforcing its limit. A deprecated call, a notice or a warning is
therefore a red run, not a line in a summary nobody reads. PHPUnit prints the
details itself: each `failOn*` raises the matching `displayDetailsOn*`, so the
output names the file, the line and the test that triggered the issue.

`failOnAllIssues` is deliberately **not** used: it also turns on
`failOnSkipped`, `failOnIncomplete`, `failOnRisky` and
`failOnEmptyTestSuite`, and the tree carries 15 deliberate skips that each have
their own reason. `failOnPhpunitDeprecation` is not used either — PHPUnit's own
deprecations arrive with a version bump, not with a change someone made, so the
line would go red on a defect nobody introduced.

**The way out is per test, never per config.** A test that must live with an
issue carries `#[IgnoreDeprecations]` (class or method) for a deprecation, or
`#[WithoutErrorHandler]` (method) for a warning or a notice, with a comment
saying why. PHPUnit 11 has no narrower attribute for warnings and notices.
Removing one of the four attributes from a configuration is **not** a way out
— it is undoing the gate, and it takes a person's decision.

`PhpunitIssueGateTest` in the framework unit suite keeps the gate on: it reads
every configuration — the framework's and one per demo — and requires the
four attributes and both the process-environment and time-limit extensions.
The next demo is added to the list inside that test — a demo born without its
gate fails there instead of running quiet.

*Why the gate exists.* The warning that a walk over a mutating collection was
skipping a row was printed on every run and counted by nobody, and it stayed in
the tree until it cost a wrong session (HIL-673).

<a id="a-test-that-runs-past-60-seconds-fails"></a>

## A test that runs past its time limit fails

Every `phpunit.xml` registers
`Hilos\Testing\TimeLimit\TestTimeLimitExtension`. The default wall-clock
limit for a test is 60 seconds. Each configured run reads
`framework/tests/phpunit-time-limits.json` from the tree it runs. A row pairs
the Composer package name (`project`) with the exact PHPUnit event ID (`test`),
including any dataset suffix. The `seconds` value is an integer from 75 to 300
in 15-second steps. Tests without a row use the default. A run without XML that
explicitly loads the extension also uses the default. PHPUnit validates the
registry for configured runs.

In ordinary PHPUnit the individual limit starts before `setUp()` and covers
the test through `tearDown()` until PHPUnit announces a result. An early
result, including a skip in `setUp()`, returns the alarm to the shared
60-second limit for the remaining cleanup. The suite and class hooks
`setUpBeforeClass()` and `tearDownAfterClass()` also use the shared limit.

In an isolated PHPUnit child the individual limit covers
`setUp()`, the method and `tearDown()`. The child covers its class hooks at
60 seconds and sends alarm diagnostics through stderr. The parent pauses its
alarm while the child runs and while PHPUnit processes the child's result.
When that processing ends, an announced test outcome gives parent cleanup a
fresh 60-second interval. Until an outcome arrives, the paused phase keeps
its remaining time.

When the alarm fires, it prints the exact ID and the active limit. A test
that catches the first alarm still gets a PHPUnit error. If it keeps running
for another 10 seconds, the second alarm aborts the process and prints the
same ID and limit with the stack at the abort point. In an ordinary run, a
class hook that swallows the first alarm can finish during the grace period
without causing a PHPUnit error. In an isolated child, the first diagnostic
on stderr already makes the result an error. Data providers are outside this
coverage. For a C call that hangs without returning to PHP, the overall run
limit remains the last line of defense.

Use the original step log to confirm that the test alarm fired for the exact
ID and active limit. When an ID contains a line break, the diagnostic escapes
backslashes, LF and CR and ends with `[escaped ID]`. `RED-SUMMARY` restores
the exact ID, lists each distinct ID and limit, and points back to the alarm
diagnostic and interrupted stack.

Replace a real wait with the feature's test command that
brings the moment to now ([Time rules](../frontend/testing-strategy.md#time--a-command-brings-the-moment-to-now),
[time-based CLI features](../cli/commands.md#time-based-features-no-universal-clock)).
Split long computation across tests so each test fits, as in `CodeStyleGuardTest`.
Keep individual limits in the registry. The PHPUnit size attributes,
`enforceTimeLimit`, `defaultTimeLimit`, `timeoutFor*` settings and extension
parameters have no role in this gate.

For a confirmed expiry with an available step, the executor of the one
responsible ticket commits a 15-second increase for that exact test in the
ticket's branch and checks the new commit. In sliced work the coordinator
assigns the executor and hands over the evidence. Reviewers and train judges
pass the evidence through the usual return and attribution flow. A train
without a responsible ticket follows its usual rerun procedure. A 300-second
limit, an already used step, a class or suite alarm, and an overall step
timeout go through ordinary failure triage.

Before handing off the ticket, the coordinator compares trusted snapshots of
the registry from the ticket's base and its final commit, covering the whole
branch including all slices. Use `[]` for a base that predates the registry.

```sh
php scripts/check-phpunit-time-limits.php BASE.json HEAD.json
```

For each project and test pair, the comparison accepts an unchanged limit or
one 15-second increase for the entire branch. A new row starts at 75 seconds.

*Why the limit exists.* The full run for HIL-2056 on 12 November 2026 spent 90
minutes printing dots without identifying the test. `PhpunitIssueGateTest`
requires the time-limit extension in every configuration.

---

## A test leaves the process environment as it found it

Every `phpunit.xml` registers
`Hilos\Testing\ProcessEnvironment\ProcessEnvironmentExtension`. It snapshots
`getenv()` on the way into a test and into a test class, and puts that snapshot
back on the way out: a name the test changed returns to its previous value, and
a name the test added is removed. A variable set in `setUpBeforeClass` lives for
the whole class and leaves with it. A test that fails or is skipped in `setUp`
leaves no environment behind for the next test either.

A test does not put environment variables back itself. An `<env>` value in the
configuration (`APP_ENV=test`) reaches every test, whatever the previous one
removed. Statics sit outside the extension; the test that changed one puts it
back.

*Why.* The framework gate splits integration into pieces by the crc32 of a
class's short name. A test that cleared `APP_ENV` in `tearDown` stayed green
only while the class that needed the variable ran in another piece. A new class,
or a rename, put the two in one piece (HIL-1916, HIL-2097).

---

## Attributing a red snapshot guard

The project `*TopologyRegistryTest` snapshots are **shared** across tickets that
touch the same project registry, so a single red run can carry more than one
ticket's missing entries at once. Before blaming a red snapshot on a foreign or
pre-existing change, read the failure diff **per entry**: check every missing
line against your own change. If any belongs to what you just registered — a
page, an agent, an `ACTIONS` / `SIGNALS` / `AGENT_SIGNALS` line — it is yours to
add, even when the rest of the diff is another ticket's debt. Do not declare
your change clean because the failure is "mostly" someone else's, and do not
route the whole test to a human on that basis. Attribute at the granularity of
the failing line, not the whole test: add your own lines, and reopen the culprit
ticket for the entries that are genuinely foreign.

When a framework agent route changes, the ticket that changed the declaration
fixes the corresponding entry in `FrameworkAgentRouteMapTest` and runs
`composer run test:framework:unit`. Keep that route expectation in the shared
framework snapshot. See [step 13 of the topology workflow](../app-topology.md#workflow)
for the ownership of inherited entries.

---


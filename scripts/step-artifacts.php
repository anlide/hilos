<?php

declare(strict_types=1);

/**
 * What one step of a test run left behind, taken beside the verdict that step just
 * got, so that reading red starts from evidence instead of from a guess.
 *
 * Until this file, a red step was argued from memory: the log said a spec timed
 * out, the next step had already torn the stand down, and whether the node came up
 * frozen, never came up at all, or came up and stopped answering was three
 * hypotheses with nothing to tell them apart. The runner is the only place where
 * the step's id, its working directory, its exit code and a stand that is still
 * standing are all in hand at once, which is why the collecting lives here and not
 * in the wrapper or in a composer script (HIL-841).
 *
 * A snapshot is taken at EVERY outcome rather than only at red. A rule that fires
 * sometimes grows a second question — "why is this one empty?" — and the price of
 * dropping the condition is measured rather than assumed: a whole green run is
 * about 2.5 MB against the 139 MB the run store already holds. What the outcome
 * decides is the WORD in the header, and from that word whether there is anything
 * to triage at all.
 *
 * Collecting never changes a verdict. Docker refusing to answer, a directory that
 * cannot be written, a stand that is already down — each is a line under the
 * header's `missing` key, never a different exit code and never a stopped run.
 *
 * This file only declares functions and executes nothing, so that
 * `scripts/run-test-suite.php` and `framework/tests/Unit/StepArtifactsTest.php` can
 * both require it.
 */

require_once __DIR__ . '/stand-registry.php';

/**
 * How long one external command the collector runs may take before it is killed.
 * Docker answers a healthy box in under a second; a probe still silent after half a
 * minute is answering the question by not answering it.
 */
const ARTIFACT_COMMAND_TIMEOUT_SECONDS = 30;

/**
 * How long the whole snapshot of one step may take. Past this the remaining phases
 * are skipped and say so, because a run that waits on its own evidence gathering
 * costs more than the evidence is worth.
 */
const ARTIFACT_BUDGET_SECONDS = 180;

/** Permissions for an artifact directory the runner or the collector has to create. */
const ARTIFACT_DIR_MODE = 0o755;

/** How often a command the collector started is looked at again, in microseconds. */
const ARTIFACT_POLL_INTERVAL_MICROSECONDS = 100_000;

/**
 * The signal sent to a command that overran its own timeout. Not a polite one: the
 * collector is leaving that command behind either way, and a probe that ignored
 * `TERM` would only spend the whole snapshot's budget dying.
 */
const ARTIFACT_KILL_SIGNAL = 9;

/**
 * How several entries share the one line their key gets in the header. The header
 * is `key: value` per line, so a list is joined rather than wrapped, and a
 * semicolon survives values that already carry commas and colons.
 */
const ARTIFACT_VALUE_SEPARATOR = '; ';

/** Where a stand's daemon, workers and agents write, relative to the STAND's working directory. */
const STAND_LOG_DIR = 'data/logs-test';

/** The browser steps whose evidence belongs to separate cluster nodes. */
const CLUSTER_BROWSER_STEPS = [
    'binance-btc-tracker-cluster-e2e',
    'concert-tickets-cluster-e2e',
    'ecommerce-shop-cluster-e2e',
    'file-gallery-manager-cluster-e2e',
    'online-testing-cluster-e2e',
    'roblox-game-server-cluster-e2e',
];

/** Node log trees, emptied at the start of each fresh cluster browser run. */
const CLUSTER_LOG_DIR = 'data/logs-cluster';

/**
 * The stand's own files worth keeping, by glob. The patterns overlap on purpose —
 * `worker-*.log` matches an error log too — because listing what a run happens to
 * have produced is not the collector's job; resolving them and dropping the
 * duplicates is.
 *
 * `archive/` is not among them and is not descended into: on the tree it is 18 MB
 * against 188 KB of live logs, and it describes runs that are not this one.
 *
 * @var array<int, string>
 */
const STAND_LOG_PATTERNS = [
    'daemon.log',
    'daemon-error.log',
    'worker-*.log',
    'worker-*.error.log',
    'agent-*.log',
    'agent-*.error.log',
    'protected-mode.state.json',
    'protected-mode.state.json.tmp',
];

/**
 * Playwright output directories relative to the step's Playwright project,
 * mapped to their destinations inside the snapshot.
 *
 * @var array<string, string>
 */
const PLAYWRIGHT_OUTPUT_DIRS = [
    'playwright-report' => 'playwright/report',
    'test-results' => 'playwright/test-results',
];

/** The header of a snapshot, the one file the collector always writes itself. */
const ARTIFACT_SNAPSHOT_FILE = 'SNAPSHOT.txt';

/**
 * The triage, written only for a step that has something to explain. The name is
 * the one the ticket gave it and is kept even though the file now appears for a
 * flaky green step too: it is the name the playbook and the run store already say.
 */
const ARTIFACT_TRIAGE_FILE = 'RED-SUMMARY.txt';

/** The word a step earns when there is nothing about it to explain. */
const ARTIFACT_REASON_GREEN = 'green';

/**
 * What a node writes when it restarts into a freeze it never left; the framework
 * prints it from `framework/backend/Core/Daemon/DaemonManager.php`. A step behind
 * this line was judged on a stand that could not have passed it.
 */
const FROZEN_STAND_SIGNATURE = 'Protected mode: this node came up still frozen for';

/**
 * What a demo's Playwright global setup throws when the stack never answers it. It
 * says the waiting ended and nothing about why, which is exactly why the two
 * hypotheses below it have to be told apart by docker.
 */
const STAND_NOT_READY_SIGNATURE = 'did not become ready within';

/**
 * What docker compose prints when it will not start a service because a container the
 * service depends on fails its own health check. The step behind it ran no test at all,
 * and the reason the check failed is in that container's log, not in the step's.
 */
const UNHEALTHY_DEPENDENCY_PATTERN = '/dependency failed to start: container (\S+) is unhealthy/';

/** The final alarm suffix on a line leaves any quoted timeout in the test ID. */
const TEST_TIME_LIMIT_PATTERN = '/Test (.+) exceeded the time limit of (\d+) seconds'
    . '(?: and did not stop within \d+ more seconds; the run is aborted)?( \[escaped ID\])?\r?$/m';

/** How much of an unhealthy dependency's log is lifted into the triage: its last refusals, not its boot. */
const UNHEALTHY_DEPENDENCY_TAIL_LINES = 3;

/**
 * What makes a worker's error log worth quoting. Both words, because the two halves
 * of the framework's own reporting use one each.
 *
 * @var array<int, string>
 */
const WORKER_ERROR_SIGNATURES = ['ERROR', 'Exception'];

/** How much of a worker's error log is lifted into the triage before it stops being a summary. */
const WORKER_ERROR_HEAD_LINES = 5;

/**
 * Where a reader looks inside a snapshot when nothing points anywhere in particular,
 * in the order worth trying. Only the entries this snapshot actually holds are named:
 * a red framework step has none of them, and sending its reader to a stand's log
 * would teach him that the triage does not know what it is looking at.
 *
 * @var array<int, string>
 */
const TRIAGE_READING_ORDER = ['stand/daemon.log', 'docker/ps.json', 'db/migration-status.txt', 'playwright/report'];

/**
 * How much of a container's output is kept. Five thousand lines reaches back past
 * a stand's whole boot on every demo, and a container that has said more than that
 * has said it about a run this snapshot is not about.
 */
const DOCKER_LOG_TAIL_LINES = 5000;

/**
 * The variable that turns the full database dump on for one run. Off by default:
 * the schema and exact row counts answer "did the data arrive" at a hundredth of
 * the size, and a dump is wanted only when the question is what the rows say.
 */
const ARTIFACT_DB_DUMP_VAR = 'HILOS_TEST_ARTIFACT_DB_DUMP';

/** The value of {@see ARTIFACT_DB_DUMP_VAR} that turns the dump on. */
const ARTIFACT_DB_DUMP_ON = '1';

/**
 * The schema without a single row of data. Read inside the container, where the
 * credentials already live, and handed to the client through `MYSQL_PWD` rather than
 * on a command line — a password on a command line is visible in the container's own
 * process list and earns a warning in the middle of the artifact.
 *
 * The client is named for MariaDB because the image is: `mariadb:11.4` no longer
 * ships the `mysql`-named symlinks, and a script calling `mysqldump` writes its own
 * `not found` into the artifact instead of a schema.
 */
const DATABASE_SCHEMA_QUERY = <<<'SH'
    set -e
    export MYSQL_PWD="$MYSQL_PASSWORD"
    exec mariadb-dump --no-data --single-transaction -u"$MYSQL_USER" "$MYSQL_DATABASE"
    SH;

/**
 * One `table<TAB>rows` line per table, counted rather than estimated. The estimate in
 * `information_schema.TABLE_ROWS` is worthless here: the question a red step raises is
 * whether the rows arrived at all, and that is the question the estimate answers badly.
 */
const DATABASE_ROW_COUNT_QUERY = <<<'SH'
    set -e
    export MYSQL_PWD="$MYSQL_PASSWORD"
    tables=$(mariadb -N -B -u"$MYSQL_USER" -D"$MYSQL_DATABASE" -e 'SHOW TABLES')
    for table in $tables; do
        printf '%s\t' "$table"
        mariadb -N -B -u"$MYSQL_USER" -D"$MYSQL_DATABASE" -e "SELECT COUNT(*) FROM \`$table\`"
    done
    SH;

/** The data as well, for the one run that asked for it through {@see ARTIFACT_DB_DUMP_VAR}. */
const DATABASE_DUMP_QUERY = <<<'SH'
    set -e
    export MYSQL_PWD="$MYSQL_PASSWORD"
    exec mariadb-dump --single-transaction -u"$MYSQL_USER" "$MYSQL_DATABASE"
    SH;

/**
 * How a demo says which of its containers holds the database. A label rather than a
 * name, because the three demos call that service three different things
 * (`mysql-test`, `tasks-mysql-test`, `polls-mysql-test`) and a rule written on the
 * suffix of a name would break silently the first time a fourth demo spelled it
 * differently.
 */
const STAND_DATABASE_LABEL = 'hilos.role=database';

/**
 * How a demo says which of its containers runs the application, so that a command
 * of the demo's own CLI can be run inside a container that is ALREADY up. The
 * collector never starts one: `docker compose run` would pull the whole
 * `depends_on` chain up with it, and a stand raised by the collector is no longer
 * the stand under investigation.
 */
const STAND_APP_LABEL = 'hilos.role=app';

/** At least one container of this stand is in State running. */
const STAND_STATE_UP = 'up';

/** Docker holds containers of this stand, and none of them is running. */
const STAND_STATE_STOPPED = 'stopped';

/** Docker holds none of this stand, or the probe could not answer — the reason is in missing. */
const STAND_STATE_DOWN = 'down';

/** The step named no stand. */
const STAND_STATE_NONE = 'none';

/** The `State` field of a `docker compose ps` row that is running. */
const CONTAINER_STATE_RUNNING = 'running';

/**
 * Take one step's snapshot, and report where it went and what it says.
 *
 * The order of the phases is the order in which the evidence disappears. The facts
 * around the step are read first because they are true only now; the stand's files
 * are copied next because the next step of the same demo overwrites them; docker is
 * asked last because it is the one source that can be slow, and starting there
 * would mean not getting the rest.
 *
 * The stand is resolved once, at the top, out of the registry the step names — never
 * out of the shape of the step's own directory. Both halves of the answer travel
 * together that way: log-streams runs from the repository root while its stand lives in
 * `demo/tasks`, and a resolution that carried only the file would look right and snapshot
 * nothing.
 *
 * @param string $root Repository root; the step's `cwd` is relative to it.
 * @param string $id The step the snapshot is about.
 * @param array{cwd: string, stand?: string, database?: string, playwrightDir?: string} $step Its manifest entry.
 * @param array{rc: int, at: string, seconds: float,
 *     unstable: array{count: int, tests: array<int, string>}} $finished How the step went.
 * @param array{lanes: int, logPath: string, neighborsAtStart: array<int, string>,
 *     neighborsAtFinish: array<int, string>} $context What the run around the step looked like,
 *     and where the step's own captured output is — the triage reads it for the line a
 *     Playwright setup prints when it gives up on the stand.
 * @param string $artifactDir The directory all of this run's snapshots go under.
 * @return array{path: string, reason: string, standCommand: string|null, missing: array<int, string>}
 */
function collectStepArtifacts(
    string $root,
    string $id,
    array $step,
    array $finished,
    array $context,
    string $artifactDir,
): array {
    $deadline = microtime(true) + ARTIFACT_BUDGET_SECONDS;
    $path = $artifactDir . '/' . $id;
    $reason = artifactReason($finished['rc'], $finished['unstable']);
    if (!makeArtifactDir($path)) {
        return [
            'path' => $path,
            'reason' => $reason,
            'standCommand' => null,
            'missing' => ['artifacts: could not create ' . $path],
        ];
    }

    $standId = $step['stand'] ?? null;
    $stand = $standId === null ? null : standById($root, $standId);
    $missing = $standId !== null && $stand === null
        ? ['stand: step names an unknown stand ' . $standId]
        : [];
    $head = runArtifactCommand('head', 'git rev-parse --short HEAD 2>&1', $root, ARTIFACT_COMMAND_TIMEOUT_SECONDS);
    $status = runArtifactCommand('git-status', 'git status --short 2>&1', $root, ARTIFACT_COMMAND_TIMEOUT_SECONDS);
    $missing = [...$missing, ...$head['missing'], ...$status['missing']];

    $missing = [...$missing, ...copyStepLogs($root, $id, $stand, $path, $finished['at'])];
    $missing = [...$missing, ...copyStepPlaywrightOutput($root, $step, $path, $finished['at'])];

    $probe = artifactBudgetLeft($deadline)
        ? probeStand($root, $stand)
        : [
            'state' => STAND_STATE_DOWN,
            'command' => null,
            'raw' => '',
            'containers' => [],
            'missing' => ['docker: the snapshot ran out of its budget'],
        ];
    $missing = [...$missing, ...$probe['missing']];
    if ($stand !== null && standKeepsContainers($probe['state'])) {
        $missing = [...$missing, ...collectDockerArtifacts($root, $stand, $probe, $path, $deadline)];
        if (standAnswersDatabase($probe['state'], $stand)) {
            $missing = [...$missing, ...collectDatabaseArtifacts(
                $root,
                $stand,
                $probe,
                $path,
                $deadline,
                $step['database'] ?? null,
            )];
        }
    }

    if (artifactReasonNeedsTriage($reason)) {
        file_put_contents($path . '/' . ARTIFACT_TRIAGE_FILE, artifactTriageText(
            $id,
            $reason,
            matchTriageSignatures(triageInput($path, readArtifactFile($context['logPath']), $probe['containers'])),
        ));
    }

    writeArtifactSnapshot($path . '/' . ARTIFACT_SNAPSHOT_FILE, [
        'step' => $id,
        'reason' => $reason,
        'rc' => (string)$finished['rc'],
        'started' => $finished['at'],
        'finished' => date('c'),
        'seconds' => sprintf('%.1f', $finished['seconds']),
        'stand' => $probe['state'],
        'lanes' => (string)$context['lanes'],
        'neighbors-at-start' => implode(ARTIFACT_VALUE_SEPARATOR, $context['neighborsAtStart']),
        'neighbors-at-finish' => implode(ARTIFACT_VALUE_SEPARATOR, $context['neighborsAtFinish']),
        'load' => artifactLoad(),
        'head' => trim($head['output']),
        'git-status' => implode(ARTIFACT_VALUE_SEPARATOR, artifactLines($status['output'])),
        'unstable' => artifactUnstableValue($finished['unstable']),
        'missing' => implode(ARTIFACT_VALUE_SEPARATOR, $missing),
    ]);

    return [
        'path' => $path,
        'reason' => $reason,
        'standCommand' => standEntryCommand($probe, $stand),
        'missing' => $missing,
    ];
}

/**
 * The one word a snapshot's header opens with, and the only thing about a snapshot
 * that the step's outcome decides.
 *
 * A step can be both red and flaky, and then it is neither of the two alone: the
 * word is compound so that a reader looking for the flicker still finds this
 * snapshot when the step also failed outright.
 *
 * @param int $rc The step's exit code.
 * @param array{count: int} $unstable What the step reported about tests that only passed on a retry.
 * @return string One of `green`, `flaky`, `red`, `red+flaky`.
 */
function artifactReason(int $rc, array $unstable): string
{
    if ($rc !== 0) {
        return $unstable['count'] > 0 ? 'red+flaky' : 'red';
    }

    return $unstable['count'] > 0 ? 'flaky' : ARTIFACT_REASON_GREEN;
}

/**
 * Whether this step's word means there is something to explain. A clean green step
 * gets no triage file at all: a triage that is always there, and empty most of the
 * time, teaches the reader not to open it.
 *
 * @param string $reason What {@see artifactReason()} returned.
 * @return bool
 */
function artifactReasonNeedsTriage(string $reason): bool
{
    return $reason !== ARTIFACT_REASON_GREEN;
}

/**
 * The command that opens a stand still up, or nothing: a stopped stand cannot
 * be entered.
 *
 * @param array{state: string, command: string|null} $probe What {@see probeStand()} answered.
 * @param array{cwd: string}|null $stand The registry record, or none.
 * @return string|null The probe's command with the stand's cwd, or null.
 */
function standEntryCommand(array $probe, ?array $stand): ?string
{
    return $probe['state'] === STAND_STATE_UP && $stand !== null
        ? $probe['command'] . ' (from ' . $stand['cwd'] . ')'
        : null;
}

/**
 * The line printed straight after a step's closing `=== END ... ===`, so that the
 * path to the evidence sits where the verdict is read rather than in a directory
 * someone has to think of looking in.
 *
 * A standing stand gets a second sentence with the command that opens it, because
 * that stand is about to be torn down by whatever runs next: the reader has minutes,
 * and looking up how to ask docker costs some of them.
 *
 * The command is not composed here: it is the very string the probe ran, carried out
 * of the collecting. A second builder would drift from the first without a word, and
 * the reader would walk in on a set of containers other than the one in the snapshot.
 *
 * @param string $id The step the snapshot is about.
 * @param array{path: string, reason: string, standCommand: string|null} $result What the
 *     collecting produced.
 * @return string One line, without its newline.
 */
function artifactPointerLine(string $id, array $result): string
{
    $line = sprintf('--- artifacts %s (%s): %s', $id, $result['reason'], $result['path']);
    if ($result['standCommand'] === null) {
        return $line;
    }

    return $line . ' — stand is UP: ' . $result['standCommand'];
}

/**
 * The run summary's list of snapshots, printed after the table of steps, or nothing
 * at all when there are none.
 *
 * Silence at zero is the same rule the flaky section keeps: a section printed every
 * run stops being read, and this one is worth reading precisely when it is not
 * empty of the step someone is looking for.
 *
 * @param array<string, array{reason: string, path: string}> $byStep What was collected, keyed by step
 *     id, in the order the summary listed the steps.
 * @return string Whole lines, ready to write.
 */
function artifactSummarySection(array $byStep): string
{
    if ($byStep === []) {
        return '';
    }

    $section = "=== artifacts ===\n";
    foreach ($byStep as $id => $result) {
        $section .= sprintf("  %-20s %-9s %s\n", $id, $result['reason'], $result['path']);
    }

    return $section;
}

/**
 * The hypotheses this snapshot fits, each one saying what to open to confirm it.
 *
 * Hypotheses and not verdicts: every entry names the evidence that would settle it,
 * because a triage that asserts is a triage that will one day assert something
 * false and be believed. Nothing here talks to docker or to the filesystem — it
 * reads texts that have already been collected, which is what makes the whole set
 * testable without a stand.
 *
 * The last entry has no condition. When nothing matched, silence would read as "all
 * clear", and all clear is the one thing a red step is not.
 *
 * The daemon's own log is what says a master ran at all. A step can have a demo's
 * log directory without ever starting a daemon — every `<demo>-check` does — so a
 * missing worker log is only news once the master has been heard from.
 *
 * @param array{daemonLog: string, workerErrors: array<string, string>,
 *     workerLogs: array<int, string>, stepLog: string, holds: array<int, string>,
 *     containers: array<int, array<string, mixed>>, dockerLogs: array<string, string>} $collected
 *     What was gathered: the stand's daemon log, its workers' error logs by file name, the names
 *     of its workers' plain logs, the step's own captured output, which of the snapshot's places
 *     exist, the rows `docker compose ps` returned, and the containers' logs by file name.
 * @return array<int, string> One paragraph per hypothesis, in the order to consider them.
 */
function matchTriageSignatures(array $collected): array
{
    $matched = [];
    if (str_contains($collected['daemonLog'], FROZEN_STAND_SIGNATURE)) {
        $matched[] = 'The stand came up already frozen: daemon.log carries "' . FROZEN_STAND_SIGNATURE
            . '". This step was judged on a node that could not have passed it, so its verdict is'
            . " not about this step.\n"
            . '  Check: stand/protected-mode.state.json in this snapshot, and its time against'
            . ' `started` in SNAPSHOT.txt.';
    }
    if (str_contains($collected['stepLog'], STAND_NOT_READY_SIGNATURE)) {
        $matched[] = triageOfAStandThatWasWaitedFor($collected['containers']);
    }
    preg_match_all(UNHEALTHY_DEPENDENCY_PATTERN, $collected['stepLog'], $unhealthy);
    foreach (array_unique($unhealthy[1]) as $container) {
        $matched[] = triageOfAnUnhealthyDependency($container, $collected['containers'], $collected['dockerLogs']);
    }
    foreach ($collected['workerErrors'] as $file => $text) {
        $head = triageWorkerErrorHead($text);
        if ($head !== '') {
            $matched[] = 'A worker reported an error, in stand/' . $file . ":\n" . $head
                . "\n  Check: this is the first thing to read — a worker's error log is what found both"
                . ' roots of HIL-717.';
        }
    }
    if ($collected['daemonLog'] !== '' && $collected['workerLogs'] === []) {
        $matched[] = 'The master forked no workers: this stand\'s daemon wrote a log, and not one worker'
            . " did.\n"
            . '  Check: stand/daemon.log from its first line, where the master says what it started.';
    }
    preg_match_all(TEST_TIME_LIMIT_PATTERN, $collected['stepLog'], $pastTimeLimit, PREG_SET_ORDER);
    if ($pastTimeLimit !== []) {
        $matched[] = triageOfATestPastItsTimeLimit($pastTimeLimit);
    }

    return $matched === [] ? [triageOfNothingMatched($collected['holds'])] : $matched;
}

/**
 * The hypotheses a step that gave up waiting for its stand is between, told apart by
 * what docker was holding at the time.
 *
 * This is the fork that cost HIL-717 its third run: the waiting message is the same
 * whichever way it went, so the run was read as a freeze, which could never have
 * produced that message at all.
 *
 * Holding NOTHING is its own answer and not the healthy one. Zero containers means
 * the collector has no picture of the stand — either the chain fell over before it
 * was raised, or it had already been torn down — and calling that "everything was
 * healthy" would be the same false comfort this whole file exists to end.
 *
 * @param array<int, array<string, mixed>> $containers What `docker compose ps` listed.
 * @return string
 */
function triageOfAStandThatWasWaitedFor(array $containers): string
{
    if ($containers === []) {
        return 'The step waited for a stand that was not there: it gave up ("' . STAND_NOT_READY_SIGNATURE
            . '") and docker was holding no container of this project at all, so what it was waiting for'
            . " had either never been raised or was already gone.\n"
            . '  Check: SNAPSHOT.txt says `stand`, and the step log above the waiting says how far the'
            . ' chain that raises the stand got.';
    }

    $unhealthy = unhealthyStandContainers($containers);
    if ($unhealthy !== []) {
        return 'The stack never came up: the step waited for it and gave up ("' . STAND_NOT_READY_SIGNATURE
            . '"), and docker was holding ' . count($unhealthy) . ' container(s) neither running nor healthy: '
            . implode(ARTIFACT_VALUE_SEPARATOR, $unhealthy) . ".\n"
            . '  Check: docker/logs/ of those containers. The Playwright report records only the waiting,'
            . ' so it has nothing to say here.';
    }

    return 'The daemon came up and stopped answering: the step gave up waiting ("'
        . STAND_NOT_READY_SIGNATURE . '") while every container docker held was running and healthy.'
        . "\n  Check: the tail of stand/daemon.log, and db/migration-status.txt — a schema behind the code"
        . ' is one way a node stands there and answers nothing.';
}

/**
 * @param array<int, array{0: string, 1: string, 2: string, 3?: string}> $diagnostics Alarm matches, with a marker for escaped IDs.
 * @return string Each distinct ID and limit in first-appearance order, followed by triage guidance.
 */
function triageOfATestPastItsTimeLimit(array $diagnostics): string
{
    $entries = [];
    foreach ($diagnostics as $diagnostic) {
        [, $testId, $seconds] = $diagnostic;
        if (isset($diagnostic[3])) {
            $testId = stripcslashes($testId);
        }
        $entries[] = '  ' . $seconds . ' seconds for ' . $testId;
    }

    return "PHPUnit time limits were exceeded.\n"
        . implode("\n", array_unique($entries))
        . "\n  Check the step log for the alarm diagnostic and interrupted stack."
        . "\n  A confirmed overrun can justify one 15-second increase for an eligible exact test ID."
        . "\n  Class hooks and suites use the shared 60-second limit.";
}

/**
 * What to say about a stand docker compose would not raise because a container it
 * depends on failed its own health check.
 *
 * The step's log names the container and nothing more, so the triage carries the end
 * of that container's own log: a database refusing its health check says so there,
 * one line every two seconds, and nowhere else.
 *
 * @param string $container The container's name, as compose printed it.
 * @param array<int, array<string, mixed>> $containers What `docker compose ps` listed.
 * @param array<string, string> $dockerLogs The snapshot's container logs, by file name.
 * @return string
 */
function triageOfAnUnhealthyDependency(string $container, array $containers, array $dockerLogs): string
{
    $text = 'The stand never came up: docker compose would not start a service because ' . $container
        . ', which it depends on, failed its own health check, so no test ran.';
    foreach ($containers as $row) {
        $fileName = ($row['Name'] ?? null) === $container ? containerLogFileName($containers, $row) : null;
        if ($fileName !== null && isset($dockerLogs[$fileName])) {
            $tail = array_slice(artifactLines($dockerLogs[$fileName]), -UNHEALTHY_DEPENDENCY_TAIL_LINES);

            return $text . "\n  Its log ends with:\n"
                . implode("\n", array_map(static fn(string $line): string => '    ' . $line, $tail))
                . "\n  Check: docker/logs/" . $fileName . ' — why the check fails is in this log, not in the'
                . " step's.";
        }
    }

    return $text . "\n  Check: this snapshot holds no log of " . $container . '; its own `docker logs` is the'
        . ' next place, while the stand is still up.';
}

/**
 * What to say when no signature fits, which is a statement rather than an absence.
 *
 * The reading order names only what is there. A step with no stand — the framework
 * suite, the frontend build — is the commonest red of all, and pointing its reader at
 * a daemon log that was never written is worse than pointing him nowhere.
 *
 * @param array<int, string> $holds The places inside this snapshot that exist.
 * @return string
 */
function triageOfNothingMatched(array $holds): string
{
    return "No signature matched. That is not a clean bill of health: it means this snapshot holds\n"
        . "nothing the collector has been taught to recognise, and the reading starts from scratch.\n"
        . '  Check, in this order: ' . implode(', ', [ARTIFACT_SNAPSHOT_FILE, ...$holds])
        . ", and the step's own log beside this snapshot.";
}

/**
 * The error a worker's log reports and the lines under it, so that the triage carries
 * the error itself rather than a pointer to it.
 *
 * Quoted from the reporting line and not from the top of the file: deciding by one
 * line and quoting another is how a triage ends up saying "a worker reported an
 * error" above five lines in which nothing is wrong.
 *
 * @param string $text The error log.
 * @return string The quoted lines, indented, or an empty string when the log says nothing.
 */
function triageWorkerErrorHead(string $text): string
{
    $lines = artifactLines($text);
    foreach ($lines as $index => $line) {
        if (triageLineReportsAnError($line)) {
            return implode("\n", array_map(
                static fn(string $quoted): string => '    ' . $quoted,
                array_slice($lines, $index, WORKER_ERROR_HEAD_LINES),
            ));
        }
    }

    return '';
}

/**
 * Whether one line of a log is the framework reporting a failure.
 *
 * @param string $line The line.
 * @return bool
 */
function triageLineReportsAnError(string $line): bool
{
    foreach (WORKER_ERROR_SIGNATURES as $signature) {
        if (str_contains($line, $signature)) {
            return true;
        }
    }

    return false;
}

/**
 * The services docker was holding in a state the stand cannot work in — stopped,
 * or running but failing its own health check.
 *
 * @param array<int, array<string, mixed>> $containers What `docker compose ps` listed.
 * @return array<int, string> Their service names.
 */
function unhealthyStandContainers(array $containers): array
{
    $wrong = [];
    foreach ($containers as $container) {
        $service = $container['Service'] ?? null;
        if (!is_string($service)) {
            continue;
        }
        if (($container['State'] ?? null) !== CONTAINER_STATE_RUNNING || ($container['Health'] ?? null) === 'unhealthy') {
            $wrong[] = $service;
        }
    }

    return $wrong;
}

/**
 * Gather the texts the signatures read, out of what has already been copied into the
 * snapshot. The copies rather than the sources on purpose: the triage then describes
 * the same bytes the reader will open, even if the stand writes another line a
 * second later.
 *
 * @param string $path The step's snapshot directory.
 * @param string $stepLog The step's own captured output.
 * @param array<int, array<string, mixed>> $containers What `docker compose ps` listed.
 * @return array{daemonLog: string, workerErrors: array<string, string>,
 *     workerLogs: array<int, string>, stepLog: string, holds: array<int, string>,
 *     containers: array<int, array<string, mixed>>, dockerLogs: array<string, string>}
 */
function triageInput(string $path, string $stepLog, array $containers): array
{
    $errorFiles = glob($path . '/stand/worker-*.error.log') ?: [];
    $workerErrors = [];
    foreach ($errorFiles as $file) {
        $workerErrors[basename($file)] = readArtifactFile($file);
    }
    // `worker-*.log` matches an error log too, so the plain ones are what is left.
    $plain = array_diff(glob($path . '/stand/worker-*.log') ?: [], $errorFiles);
    $dockerLogs = [];
    foreach (glob($path . '/docker/logs/*.log') ?: [] as $file) {
        $dockerLogs[basename($file)] = readArtifactFile($file);
    }

    return [
        'daemonLog' => readArtifactFile($path . '/stand/daemon.log'),
        'workerErrors' => $workerErrors,
        'workerLogs' => array_values(array_map('basename', $plain)),
        'stepLog' => $stepLog,
        'holds' => array_values(array_filter(
            TRIAGE_READING_ORDER,
            static fn(string $place): bool => file_exists($path . '/' . $place),
        )),
        'containers' => $containers,
        'dockerLogs' => $dockerLogs,
    ];
}

/**
 * The triage file: what this step is, and every hypothesis that fits it.
 *
 * @param string $id The step.
 * @param string $reason The word from its header.
 * @param array<int, string> $matched What {@see matchTriageSignatures()} returned.
 * @return string Whole lines, ready to write.
 */
function artifactTriageText(string $id, string $reason, array $matched): string
{
    return sprintf("=== %s (%s) ===\n\n", $id, $reason) . implode("\n\n", $matched) . "\n";
}

/**
 * Which of up, stopped or down docker's container list is.
 *
 * Empty is down: docker holds nothing of this stand. One running container is
 * up, mixed included. Everything present and none running is stopped — the
 * collector then keeps those containers' logs rather than treating the stand
 * as gone.
 *
 * @param array<int, array<string, mixed>> $containers What `docker compose ps` listed.
 * @return string One of STAND_STATE_UP, STAND_STATE_STOPPED, STAND_STATE_DOWN.
 */
function standStateOfContainers(array $containers): string
{
    if ($containers === []) {
        return STAND_STATE_DOWN;
    }
    foreach ($containers as $row) {
        if (($row['State'] ?? null) === CONTAINER_STATE_RUNNING) {
            return STAND_STATE_UP;
        }
    }

    return STAND_STATE_STOPPED;
}

/**
 * Whether docker is holding anything for this step, and what it is holding.
 *
 * The state is asked of docker rather than deduced from the outcome, because "the
 * stack never came up" and "the stack came up and the tests failed" are the two
 * answers a red e2e step is most often between, and only docker can tell them
 * apart.
 *
 * The word is one of four. `up` — at least one container of this stand is in
 * State running. `stopped` — docker holds containers of this stand and none of
 * them is running, so their output is kept. `down` — docker holds none of them.
 * `none` — the step named no stand. A probe that cannot answer leaves the stand
 * called `down`: the collector may not claim a stand it did not see, and the
 * reason it could not see one is written into `missing` beside it.
 *
 * The command it ran comes back with the answer, because the pointer line under the
 * verdict prints that command verbatim and the two must not be built twice.
 *
 * @param string $root Repository root.
 * @param array{id: string, cwd: string, composeFile: string, mode: string,
 *     profiles: array<int, string>}|null $stand The record of the stand the step named.
 * @return array{state: string, command: string|null, raw: string,
 *     containers: array<int, array<string, mixed>>, missing: array<int, string>}
 */
function probeStand(string $root, ?array $stand): array
{
    if ($stand === null) {
        return ['state' => STAND_STATE_NONE, 'command' => null, 'raw' => '', 'containers' => [], 'missing' => []];
    }

    $services = standPsServices($root, $stand);
    if ($services['missing'] !== []) {
        return ['state' => STAND_STATE_DOWN, 'command' => null, 'raw' => '', 'containers' => [], 'missing' => $services['missing']];
    }

    $command = standPsCommand($stand, $services['services']);
    $ran = runArtifactCommand(
        'docker',
        $command . ' --all --format json 2>&1',
        $root . '/' . $stand['cwd'],
        ARTIFACT_COMMAND_TIMEOUT_SECONDS,
    );
    $containers = $ran['missing'] === [] ? decodeComposePs($ran['output']) : [];

    return [
        'state' => standStateOfContainers($containers),
        'command' => $command,
        'raw' => $ran['output'],
        'containers' => $containers,
        'missing' => $ran['missing'],
    ];
}

/**
 * The `docker compose ps` that lists this stand's containers and nobody else's.
 *
 * A `project` stand owns its whole compose file, so the project is already the stand and
 * the wildcard profile only reaches the services that hide behind one. A `profile` stand
 * shares its file — the framework's holds the owner's preview lane under the same project
 * name — and is narrowed by NAMING its services: `ps` ignores `--profile` and answers for
 * the whole project (measured on compose v5.4.0), so the flag would leave three of the
 * owner's containers in the evidence of every framework step and, worse, report the stand
 * standing whenever his preview lane is up.
 *
 * @param array{composeFile: string, mode: string} $stand The record of the stand.
 * @param array<int, string> $services What {@see standPsServices()} resolved, empty for a
 *     `project` stand.
 * @return string The command, without the flags shaping its output.
 */
function standPsCommand(array $stand, array $services): string
{
    $file = 'docker compose -f ' . escapeshellarg($stand['composeFile']);
    if ($stand['mode'] !== 'profile') {
        return $file . ' --profile "*" ps';
    }

    return $file . ' ps ' . implode(' ', array_map(escapeshellarg(...), $services));
}

/**
 * The compose services a `profile` stand is made of, asked of compose itself.
 *
 * Asked rather than declared: the registry deliberately lists profiles and not services, so
 * that a service added to a profile is covered without an edit there. A `project` stand needs
 * no list at all and pays for no command.
 *
 * An empty answer is a failure and not an empty stand. A `profile` stand that resolved to
 * nothing would produce a `ps` naming no service — which is the wide one, over the whole
 * shared project — so the caller is told what went wrong instead, and the stand goes
 * unclaimed. This is the read-side twin of the guard the teardown puts on a stand that
 * declared no network.
 *
 * The one collector command that does NOT fold stderr into its output, because this output is
 * a list and every line of it becomes an argument. A warning about an unset variable would
 * otherwise be read as a service, and the `ps` built from it would fail for a reason that has
 * nothing to do with the stand. Nothing is lost by dropping it: the text is parsed and never
 * kept, and a command that failed still arrives as its exit code.
 *
 * @param string $root Repository root.
 * @param array{id: string, cwd: string, composeFile: string, mode: string,
 *     profiles: array<int, string>} $stand The record of the stand.
 * @return array{services: array<int, string>, missing: array<int, string>}
 */
function standPsServices(string $root, array $stand): array
{
    $command = standServicesCommand($stand);
    if ($command === null) {
        return ['services' => [], 'missing' => []];
    }

    $ran = runArtifactCommand(
        'docker',
        $command . ' 2>/dev/null',
        $root . '/' . $stand['cwd'],
        ARTIFACT_COMMAND_TIMEOUT_SECONDS,
    );
    if ($ran['missing'] !== []) {
        return ['services' => [], 'missing' => $ran['missing']];
    }

    $services = artifactLines($ran['output']);

    return $services === []
        ? ['services' => [], 'missing' => ['docker: stand ' . $stand['id'] . ' holds no service to ask about']]
        : ['services' => $services, 'missing' => []];
}

/**
 * Docker is holding something of this stand, so its containers' output answers
 * why one of them stopped — a PHP fatal prints into the container's stream
 * (HIL-1015).
 *
 * @param string $state The probe's stand word.
 * @return bool True for a stand that is up or stopped.
 */
function standKeepsContainers(string $state): bool
{
    return in_array($state, [STAND_STATE_UP, STAND_STATE_STOPPED], true);
}

/**
 * Keep what docker is holding: its own answer about the containers, and the tail of
 * each one's output.
 *
 * Reachable whenever docker holds a container of this stand, running or stopped.
 * `docker logs` returns a stopped container's output without starting anything.
 * The stand is NOT raised to get the evidence — a stand the collector put up is
 * no longer the stand the step failed on.
 *
 * @param string $root Repository root.
 * @param array{cwd: string} $stand The record of the stand out of the registry.
 * @param array{raw: string, containers: array<int, array<string, mixed>>} $probe What
 *     {@see probeStand()} found.
 * @param string $path The step's snapshot directory.
 * @param float $deadline When the whole snapshot's budget runs out.
 * @return array<int, string> What could not be collected, with the reason.
 */
function collectDockerArtifacts(string $root, array $stand, array $probe, string $path, float $deadline): array
{
    if (!makeArtifactDir($path . '/docker/logs')) {
        return ['docker: could not create ' . $path . '/docker/logs'];
    }
    file_put_contents($path . '/docker/ps.json', $probe['raw']);

    $cwd = $root . '/' . $stand['cwd'];
    $missing = [];
    foreach ($probe['containers'] as $container) {
        $fileName = containerLogFileName($probe['containers'], $container);
        if ($fileName === null) {
            continue;
        }
        if (!artifactBudgetLeft($deadline)) {
            $missing[] = 'docker: out of budget before the logs of ' . $container['Service'];
            break;
        }
        // By id rather than by name: the id is what ps just handed over, and a
        // container renamed between the two calls would otherwise be logged as absent.
        $missing = [...$missing, ...runArtifactCommand(
            'docker',
            'docker logs --tail ' . DOCKER_LOG_TAIL_LINES . ' ' . escapeshellarg($container['ID'])
                . ' > ' . escapeshellarg($path . '/docker/logs/' . $fileName) . ' 2>&1',
            $cwd,
            ARTIFACT_COMMAND_TIMEOUT_SECONDS,
        )['missing']];
    }

    return $missing;
}

/**
 * The log file a container's stdout is kept under, unique within this snapshot.
 *
 * A service that appears once keeps the name the collector has always used. Two
 * runners of the same service — two steps of one stand overlapping in time —
 * would otherwise overwrite each other, and which one kept the bare name would
 * depend on the order `ps` listed them.
 *
 * @param array<int, array<string, mixed>> $containers What `docker compose ps` listed.
 * @param array<string, mixed> $container The one row whose file is being named.
 * @return string|null Null when the row has no string id or service.
 */
function containerLogFileName(array $containers, array $container): ?string
{
    $id = $container['ID'] ?? null;
    $service = $container['Service'] ?? null;
    if (!is_string($id) || !is_string($service)) {
        return null;
    }

    $sameService = 0;
    foreach ($containers as $candidate) {
        if (($candidate['Service'] ?? null) === $service) {
            $sameService++;
        }
    }

    return $sameService === 1 ? $service . '.log' : $service . '-' . $id . '.log';
}

/**
 * Whether the collector should ask this stand for its database.
 *
 * A stand that holds none is not a stand whose database failed to come up: the
 * missing line for a labeled container would be a false absence. The default is
 * true so a forgotten key keeps today's behavior and is caught by the unit that
 * requires every record to say.
 *
 * @param array<string, mixed>|null $stand The registry record, or none when the step named no stand.
 * @return bool True when the stand exists and holds a database.
 */
function standHoldsDatabase(?array $stand): bool
{
    return $stand !== null && ($stand['holdsDatabase'] ?? true) === true;
}

/**
 * A stopped stand cannot be asked for its database.
 *
 * @param string $state The probe's stand word.
 * @param array<string, mixed>|null $stand The registry record, or none when the step named no stand.
 * @return bool True only while the stand is up and holds a database.
 */
function standAnswersDatabase(string $state, ?array $stand): bool
{
    return $state === STAND_STATE_UP && standHoldsDatabase($stand);
}

/** Use a step's own database for its snapshot when the stand holds several databases. */
function databaseQuery(string $query, ?string $database): string
{
    return $database === null ? $query : 'MYSQL_DATABASE=' . escapeshellarg($database) . "\n" . $query;
}

/**
 * Keep what the database says about itself: its schema, an exact count of every
 * table's rows, the demo's own view of its migrations, and — only when this run was
 * told to — the data as well.
 *
 * Every query runs INSIDE the database's container. The credentials are already in
 * that container's environment, so the collector never learns them and never carries
 * them across a command line; and the counts are real `COUNT(*)` rather than the
 * estimate in `information_schema`, because the question a red step raises is
 * precisely whether the rows arrived.
 *
 * @param string $root Repository root.
 * @param array{cwd: string, composeFile: string} $stand The record of the stand out of the registry.
 * @param array{containers: array<int, array<string, mixed>>} $probe What {@see probeStand()} found.
 * @param string $path The step's snapshot directory.
 * @param float $deadline When the whole snapshot's budget runs out.
 * @param string|null $selectedDatabase The step's database, or the stand's default.
 * @return array<int, string> What could not be collected, with the reason.
 */
function collectDatabaseArtifacts(
    string $root,
    array $stand,
    array $probe,
    string $path,
    float $deadline,
    ?string $selectedDatabase,
): array {
    $database = labelledStandService($probe['containers'], STAND_DATABASE_LABEL);
    if ($database === null) {
        return ['db: no container labelled ' . STAND_DATABASE_LABEL];
    }
    if (!makeArtifactDir($path . '/db')) {
        return ['db: could not create ' . $path . '/db'];
    }

    $missing = [];
    $queries = ['schema.sql' => DATABASE_SCHEMA_QUERY, 'row-counts.txt' => DATABASE_ROW_COUNT_QUERY];
    if (getenv(ARTIFACT_DB_DUMP_VAR) === ARTIFACT_DB_DUMP_ON) {
        $queries['dump.sql'] = DATABASE_DUMP_QUERY;
    }
    foreach ($queries as $file => $query) {
        $missing = [...$missing, ...runStandCommand(
            'db',
            $root,
            $stand,
            $database,
            'sh -c ' . escapeshellarg(databaseQuery($query, $selectedDatabase)),
            $path . '/db/' . $file,
            $deadline,
        )];
    }

    $app = labelledStandService($probe['containers'], STAND_APP_LABEL);
    if ($app === null) {
        return [...$missing, 'db: no container labelled ' . STAND_APP_LABEL];
    }

    return [...$missing, ...runStandCommand(
        'db',
        $root,
        $stand,
        $app,
        'sh /hilos/framework/docker/test-writer-exec.sh /app -- php backend/Bootstrap/cli.php db:migration:status',
        $path . '/db/migration-status.txt',
        $deadline,
    )];
}

/**
 * Run one command inside a container of the stand and put its whole output — the
 * error text included — into one file of the snapshot.
 *
 * `exec` and never `run`: `run` would start a container, and with it everything the
 * service depends on, which is the one thing collecting must not do.
 *
 * The service is named outright, which is all compose needs to find it: a definition sitting
 * behind a profile nobody enabled still resolves, so `exec` carries no profile flag.
 *
 * @param string $label What to blame in `missing`.
 * @param string $root Repository root.
 * @param array{cwd: string, composeFile: string} $stand The record of the stand out of the registry.
 * @param string $service The compose service to run it in.
 * @param string $command The command, already quoted for a shell.
 * @param string $target Where its output goes.
 * @param float $deadline When the whole snapshot's budget runs out.
 * @return array<int, string> What stopped it, or nothing when it ran.
 */
function runStandCommand(
    string $label,
    string $root,
    array $stand,
    string $service,
    string $command,
    string $target,
    float $deadline,
): array {
    if (!artifactBudgetLeft($deadline)) {
        return [$label . ': out of budget before ' . basename($target)];
    }

    $ran = runArtifactCommand(
        $label,
        'docker compose -f ' . escapeshellarg($stand['composeFile']) . ' exec -T ' . escapeshellarg($service)
            . ' ' . $command . ' > ' . escapeshellarg($target) . ' 2>&1',
        $root . '/' . $stand['cwd'],
        ARTIFACT_COMMAND_TIMEOUT_SECONDS,
    );

    return array_map(static fn(string $reason): string => $reason . ' (' . basename($target) . ')', $ran['missing']);
}

/**
 * The compose service of the container carrying one of the stand's role labels, or
 * null when this stand has none.
 *
 * The labels arrive as one comma-joined `key=value` string, so the pair is matched
 * whole rather than parsed: a value elsewhere in that string containing a comma can
 * then split into anything at all without ever producing a false match.
 *
 * @param array<int, array<string, mixed>> $containers What `docker compose ps` listed.
 * @param string $label The `key=value` pair to look for.
 * @return string|null
 */
function labelledStandService(array $containers, string $label): ?string
{
    foreach ($containers as $container) {
        $labels = $container['Labels'] ?? null;
        $service = $container['Service'] ?? null;
        if (is_string($labels) && is_string($service) && in_array($label, explode(',', $labels), true)) {
            return $service;
        }
    }

    return null;
}

/**
 * What `docker compose ps --format json` said, as rows.
 *
 * Two shapes are read because docker has printed both: one JSON array of objects,
 * and one object per line. Anything that parses as neither is dropped rather than
 * guessed at — an unreadable answer means the collector knows nothing about the
 * containers, which is the same thing it knows when docker did not answer.
 *
 * @param string $output What the command printed.
 * @return array<int, array<string, mixed>>
 */
function decodeComposePs(string $output): array
{
    $whole = json_decode(trim($output), true);
    if (is_array($whole) && array_is_list($whole)) {
        return array_values(array_filter($whole, static fn(mixed $row): bool => is_array($row)));
    }

    $rows = [];
    foreach (artifactLines($output) as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
    }

    return $rows;
}

/**
 * Run one command for the collector, bounded, and report what stopped it from
 * answering — nothing at all when it answered.
 *
 * The output goes to a file rather than to a pipe: a pipe nobody drains fills and
 * deadlocks, and the collector has nothing useful to do while it waits.
 *
 * @param string $label What to blame in `missing`; it names the subject, not the binary,
 *     so two `git` calls do not report as one.
 * @param string $command A shell line.
 * @param string $cwd Where to run it.
 * @param int $timeoutSeconds How long it may take.
 * @return array{output: string, missing: array<int, string>}
 */
function runArtifactCommand(string $label, string $command, string $cwd, int $timeoutSeconds): array
{
    $outputPath = tempnam(sys_get_temp_dir(), 'hilos-artifact-');
    if ($outputPath === false) {
        return ['output' => '', 'missing' => [$label . ': no temporary file to capture the output in']];
    }

    $handle = proc_open($command, [1 => ['file', $outputPath, 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
    if (!is_resource($handle)) {
        unlink($outputPath);

        return ['output' => '', 'missing' => [$label . ': could not be started']];
    }

    $deadline = microtime(true) + $timeoutSeconds;
    while (proc_get_status($handle)['running']) {
        if (microtime(true) > $deadline) {
            proc_terminate($handle, ARTIFACT_KILL_SIGNAL);
            proc_close($handle);
            $output = readArtifactFile($outputPath);
            unlink($outputPath);

            return ['output' => $output, 'missing' => [$label . ': timed out after ' . $timeoutSeconds . 's']];
        }
        usleep(ARTIFACT_POLL_INTERVAL_MICROSECONDS);
    }
    $rc = proc_close($handle);
    $output = readArtifactFile($outputPath);
    unlink($outputPath);

    return ['output' => $output, 'missing' => $rc === 0 ? [] : [$label . ': exited rc=' . $rc]];
}

/**
 * Keep the cluster browser's node trees, including this run's rotations. Other steps
 * keep their ordinary stand logs. A missing cluster root is evidence lost, not an
 * invitation to substitute the same demo's unrelated single-node logs.
 *
 * @param string $root Repository root.
 * @param string $id Step being collected.
 * @param array{cwd: string}|null $stand Resolved stand, if any.
 * @param string $path Step snapshot directory.
 * @param string $startedAt When the step started, as the runner recorded it (`date('c')`).
 * @return array<int, string> Missing sources or failed copies.
 */
function copyStepLogs(string $root, string $id, ?array $stand, string $path, string $startedAt): array
{
    if (!in_array($id, CLUSTER_BROWSER_STEPS, true)) {
        return copyStandLogs($root, $stand, $path, $startedAt);
    }
    if ($stand === null) {
        return ['nodes: cluster stand is unknown'];
    }

    $source = $root . '/' . $stand['cwd'] . '/' . CLUSTER_LOG_DIR;
    if (!is_dir($source)) {
        return ['nodes: missing ' . $source];
    }

    return copyArtifactTree('nodes', $source, $path . '/nodes');
}

/**
 * Copy the stand's own logs, whatever this demo happened to write. A step with no
 * stand directory copies nothing and says nothing about it: having no daemon is not
 * a failure to collect one.
 *
 * Read from the STAND's directory rather than the step's. For every demo step the two are
 * the same place; for log-streams, which runs from the repository root against the stand
 * of `demo/tasks`, they are not.
 *
 * A log last changed before the step started belongs to an earlier life of the stand,
 * and stays out, by the rule {@see copyPlaywrightOutput()} keeps. A step that failed
 * before its stand cleared the directory left exactly such logs there, and its triage
 * quoted a worker error an hour older than the step as the first thing to read.
 *
 * @param string $root Repository root.
 * @param array{cwd: string}|null $stand The record of the stand the step named, or null.
 * @param string $path The step's snapshot directory.
 * @param string $startedAt When the step started, as the runner recorded it (`date('c')`);
 *     a moment that cannot be read takes every log, as before.
 * @return array<int, string> What could not be copied, with the reason.
 */
function copyStandLogs(string $root, ?array $stand, string $path, string $startedAt): array
{
    if ($stand === null) {
        return [];
    }

    $source = $root . '/' . $stand['cwd'] . '/' . STAND_LOG_DIR;
    if (!is_dir($source)) {
        return [];
    }
    if (!makeArtifactDir($path . '/stand')) {
        return ['stand: could not create ' . $path . '/stand'];
    }

    $found = [];
    foreach (STAND_LOG_PATTERNS as $pattern) {
        $found = [...$found, ...(glob($source . '/' . $pattern) ?: [])];
    }

    $since = strtotime($startedAt);
    // The runner lives through the whole run, and a stand's log keeps its path from one step to the next.
    clearstatcache();
    $missing = [];
    foreach (array_unique($found) as $file) {
        $changed = filemtime($file);
        if ($since !== false && $changed !== false && $changed < $since) {
            continue;
        }
        if (!is_readable($file) || !copy($file, $path . '/stand/' . basename($file))) {
            $missing[] = 'stand: could not copy ' . basename($file);
        }
    }

    return $missing;
}

/**
 * Copy one directory into the snapshot, whole. A source that is not there is not
 * reported: a step that never ran Playwright has no report to be missing.
 *
 * @param string $label What to blame in `missing`.
 * @param string $source The directory to copy.
 * @param string $target Where it goes.
 * @return array<int, string> What could not be copied, with the reason.
 */
function copyArtifactTree(string $label, string $source, string $target): array
{
    if (!is_dir($source)) {
        return [];
    }
    if (!is_readable($source)) {
        return [$label . ': could not read ' . $source];
    }
    if (!makeArtifactDir($target)) {
        return [$label . ': could not create ' . $target];
    }

    $missing = [];
    foreach (scandir($source) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (is_dir($source . '/' . $entry)) {
            $missing = [...$missing, ...copyArtifactTree($label, $source . '/' . $entry, $target . '/' . $entry)];
            continue;
        }
        if (!is_readable($source . '/' . $entry) || !copy($source . '/' . $entry, $target . '/' . $entry)) {
            $missing[] = $label . ': could not copy ' . $source . '/' . $entry;
        }
    }

    return $missing;
}

/**
 * Collect the report and test results from the step's Playwright project.
 *
 * @param string $root Repository root.
 * @param array{cwd: string, playwrightDir?: string} $step Manifest entry with an optional project directory relative to cwd.
 * @param string $path Step snapshot directory.
 * @param string $startedAt When the step started, as the runner recorded it.
 * @return array<int, string> Copy failures and their reasons.
 */
function copyStepPlaywrightOutput(string $root, array $step, string $path, string $startedAt): array
{
    $projectDir = $root . '/' . $step['cwd'] . '/' . ($step['playwrightDir'] ?? 'tests/e2e');
    $missing = [];
    foreach (PLAYWRIGHT_OUTPUT_DIRS as $source => $target) {
        $missing = [...$missing, ...copyPlaywrightOutput($projectDir . '/' . $source, $path . '/' . $target, $startedAt)];
    }

    return $missing;
}

/**
 * Copy the Playwright output the step wrote, each file in its own place, and leave the
 * rest where it lies.
 *
 * Every step of a demo runs in the demo's directory, and nothing there is cleared whole:
 * each Playwright run of the demo empties only its own subdirectory (`main`,
 * `cluster-live`, `quarantine/…`), and an entry no config writes any more stays for
 * good. Taken whole, that directory went into the php, check, build and cluster steps of
 * the demo as well, and a red e2e step whose traces took 0.8 GB took 4.3 GB of the run
 * store. A file last changed before the step started is an earlier step's evidence —
 * that step's own snapshot holds it — or nobody's at all. A step running beside this one
 * in the same directory can still leave a file in both snapshots; keeping the run's
 * identical files once is the run store's business, not the collector's.
 *
 * @param string $source The directory Playwright writes; a missing one has nothing to copy.
 * @param string $target Where the step's files go; made only when there is one to put there.
 * @param string $startedAt When the step started, as the runner recorded it (`date('c')`);
 *     a moment that cannot be read takes every file, as before.
 * @return array<int, string> What could not be copied, with the reason.
 */
function copyPlaywrightOutput(string $source, string $target, string $startedAt): array
{
    $since = strtotime($startedAt);
    // The runner lives through the whole run, and a report file keeps its path from one run to the next.
    clearstatcache();
    $missing = [];
    foreach (artifactFilesUnder($source) as $file) {
        $changed = filemtime($file);
        if ($since !== false && $changed !== false && $changed < $since) {
            continue;
        }
        $copy = $target . substr($file, strlen($source));
        if (!makeArtifactDir(dirname($copy))) {
            $missing[] = 'playwright: could not create ' . dirname($copy);
            continue;
        }
        if (!is_readable($file) || !copy($file, $copy)) {
            $missing[] = 'playwright: could not copy ' . $file;
        }
    }

    return $missing;
}

/**
 * Every file under a directory, depth first in name order. A directory that is not
 * there lists nothing.
 *
 * @param string $dir The directory.
 * @return array<int, string> The paths of its files.
 */
function artifactFilesUnder(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }

    $files = [];
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $files = is_dir($dir . '/' . $entry)
            ? [...$files, ...artifactFilesUnder($dir . '/' . $entry)]
            : [...$files, $dir . '/' . $entry];
    }

    return $files;
}

/**
 * Write the header: one `key: value` per line, in the order the keys were given,
 * which is the order a reader goes down them.
 *
 * @param string $path Where the header goes.
 * @param array<string, string> $keys The header's keys and their rendered values.
 */
function writeArtifactSnapshot(string $path, array $keys): void
{
    $text = '';
    foreach ($keys as $key => $value) {
        $text .= $key . ': ' . $value . "\n";
    }
    file_put_contents($path, $text);
}

/**
 * Create a directory the snapshot needs, and say whether it is there afterwards. A
 * directory another phase already made is a success, not a race to report.
 *
 * @param string $path The directory.
 * @return bool
 */
function makeArtifactDir(string $path): bool
{
    return is_dir($path) || mkdir($path, ARTIFACT_DIR_MODE, true) || is_dir($path);
}

/**
 * A file the collector wrote or copied, or an empty string when it cannot be read
 * back. Absence is the answer here rather than an error: a command that printed
 * nothing and a command whose output went missing are equally silent.
 *
 * @param string $path The file.
 * @return string
 */
function readArtifactFile(string $path): string
{
    if (!is_readable($path)) {
        return '';
    }
    $contents = file_get_contents($path);

    return $contents === false ? '' : $contents;
}

/**
 * The non-empty lines of some output, so that a header value made of them carries
 * no blanks.
 *
 * @param string $text The output.
 * @return array<int, string>
 */
function artifactLines(string $text): array
{
    $lines = preg_split('/\R/', trim($text));
    if ($lines === false) {
        return [];
    }

    return array_values(array_filter(array_map('trim', $lines), static fn(string $line): bool => $line !== ''));
}

/**
 * Whether there is any of the snapshot's budget left to start another phase with.
 *
 * @param float $deadline When the budget runs out, as `microtime(true)`.
 * @return bool
 */
function artifactBudgetLeft(float $deadline): bool
{
    return microtime(true) < $deadline;
}

/**
 * This machine's load as `/proc/loadavg` states it, whole, or an empty value on a
 * platform that has no such file. The line is taken as it stands rather than picked
 * apart: the running and total process counts at its end answer "was it crowded"
 * as directly as the three averages do.
 *
 * @return string
 */
function artifactLoad(): string
{
    return trim(readArtifactFile('/proc/loadavg'));
}

/**
 * The flaky count and the names beside it, joined the way every other list in the
 * header is. The names sit inside parentheses after the count, which is the one thing
 * a reader needs from this line: a step reporting none says so with a bare zero.
 *
 * @param array{count: int, tests: array<int, string>} $unstable What the step reported.
 * @return string
 */
function artifactUnstableValue(array $unstable): string
{
    if ($unstable['count'] === 0) {
        return (string)$unstable['count'];
    }

    return $unstable['count'] . ' (' . implode(ARTIFACT_VALUE_SEPARATOR, $unstable['tests']) . ')';
}

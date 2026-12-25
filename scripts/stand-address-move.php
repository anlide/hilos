<?php

declare(strict_types=1);

/**
 * Run the e2e suite of the tasks stand, and move the stand's primary address for one scenario (HIL-2818).
 *
 * An installation moves to another primary address by a new first entry in `HILOS_ORIGINS` and a
 * restart of the daemon. A test cannot do that from inside its container, so it asks: the runner
 * writes the name of an operation into a directory it shares with this command, the command
 * recreates the daemon with the other environment, waits until it answers, and writes back the
 * addresses it now has. `framework/frontend/scripts/standAddressMove.mjs` is the asking half and
 * `scripts/stand-address-move-requests.php` decides what may be asked.
 *
 * Usage, from `demo/tasks`, on a stand that is up (`composer run test:e2e-up`):
 *   composer run test:e2e                      the main run, then the address-move cycle
 *   composer run test:e2e -- <arguments>       the main run alone, with these Playwright arguments
 *   composer run test:e2e-address-move         the cycle alone
 *
 * The cycle returns the stand to its own addresses before the scenario and after it, however the
 * scenario ended. A cycle that was killed outright leaves the stand moved and its runner alive;
 * the next one starts by removing that runner and returning the stand.
 *
 * Exit codes of the cycle: 0 the scenario passed; 1 it is red, or compose exited with 1 without
 * starting its runner; 2 the cycle could not do its job — docker failed, or a request was refused;
 * 3 the stand did not return to its addresses; 128 and the signal's number when a signal interrupted
 * the cycle or its runner and the stand is back. The suite answers with the main run's own code when
 * that is not 0, and with the cycle's otherwise. An interrupted main run is not followed by the cycle.
 */

$root = dirname(__DIR__);
require_once $root . '/scripts/stand-instance.php';
require_once $root . '/scripts/step-artifacts.php';
require_once $root . '/scripts/stand-address-move-requests.php';

/** The mode that runs the demo's e2e suite and, after a whole one, the cycle. */
const ADDRESS_MOVE_MODE_SUITE = 'e2e';

/** The mode that runs the cycle alone. */
const ADDRESS_MOVE_MODE_CYCLE = 'cycle';

/** The directory of the demo whose stand moves, relative to the repository root. */
const ADDRESS_MOVE_DEMO_DIRECTORY = 'demo/tasks';

/**
 * The name of the cycle's runner before the instance suffix. It names no run, so the next cycle on
 * this stand finds the runner of one that was killed.
 */
const ADDRESS_MOVE_RUNNER_CONTAINER_BASE = 'tasks-e2e-address-move';

/** What the exchange directory's name begins with, before the id of its run. */
const ADDRESS_MOVE_EXCHANGE_PREFIX = 'hilos-address-move-';

/** The exchange directory's mode: the runner writes into it as the owner of the repository. */
const ADDRESS_MOVE_EXCHANGE_MODE = 0777;

/** How many random bytes name a run. */
const ADDRESS_MOVE_RUN_ID_BYTES = 16;

/** The file a request arrives in. */
const ADDRESS_MOVE_REQUEST_FILE = 'request.json';

/** The file its answer is left in. */
const ADDRESS_MOVE_RESPONSE_FILE = 'response.json';

/** Where an answer is written before it takes that name. */
const ADDRESS_MOVE_RESPONSE_DRAFT = 'response.tmp';

/** The generated compose file of the cycle's runner. */
const ADDRESS_MOVE_OVERLAY_FILE = 'runner.json';

/** Asks the daemon, inside its own container, whether it answers. */
const ADDRESS_MOVE_STATUS_SHELL = 'sh /hilos/framework/docker/test-writer-exec.sh /app -- php backend/Bootstrap/cli.php daemon:status';

/** What the daemon's answer says once it is up. */
const ADDRESS_MOVE_ONLINE_PATTERN = '/\|\s*Status\s*\|\s*ONLINE\b/';

/** Reads the addresses the daemon's container was given. */
const ADDRESS_MOVE_ORIGINS_SHELL = 'printenv HILOS_ORIGINS';

/**
 * Makes nginx resolve the daemon's name again, and waits until no process of before the reload takes
 * connections: `nginx -s reload` only signals the master, and a connection an old worker accepts
 * after it goes to the container that is gone. A worker that stopped accepting says so in its title.
 */
const ADDRESS_MOVE_NGINX_SHELL = <<<'SHELL'
    accepting() { [ "$(tr -d '\0' 2>/dev/null < "/proc/$1/cmdline")" = 'nginx: worker process' ]; }
    before=
    for process in /proc/[0-9]*; do
        if accepting "${process#/proc/}"; then before="$before ${process#/proc/}"; fi
    done
    [ -n "$before" ] || { echo 'nginx has no worker process' >&2; exit 1; }
    nginx -s reload || exit 1
    for worker in $before; do
        attempts=0
        while accepting "$worker"; do
            attempts=$((attempts + 1))
            [ "$attempts" -lt 300 ] || { echo "nginx worker $worker kept accepting after the reload" >&2; exit 1; }
            sleep 0.1
        done
    done
    SHELL;

/** How long the recreation of the daemon's container may take, docker's own hang-ups included. */
const ADDRESS_MOVE_LAYOUT_TIMEOUT_SECONDS = 180;

/** How long one docker command against the standing stand may take. */
const ADDRESS_MOVE_COMMAND_TIMEOUT_SECONDS = 60;

/** How long the daemon is given to answer. */
const ADDRESS_MOVE_READY_DEADLINE_SECONDS = 240;

/** How often the daemon is asked again; every question costs a process inside its container. */
const ADDRESS_MOVE_READY_POLL_INTERVAL_MICROSECONDS = 500_000;

/** How long the runner's client is given to leave once it was told to. */
const ADDRESS_MOVE_RUNNER_LEAVE_SECONDS = 30;

/** How often a child process and the exchange directory are looked at. */
const ADDRESS_MOVE_POLL_INTERVAL_MICROSECONDS = 50_000;

exit(standAddressMove($root . '/' . ADDRESS_MOVE_DEMO_DIRECTORY, array_slice($argv, 1)));

/**
 * Run the mode the command line names.
 *
 * @param string $directory The demo's directory.
 * @param array<int, string> $arguments The mode, then the Playwright arguments.
 * @return int The exit code.
 */
function standAddressMove(string $directory, array $arguments): int
{
    $mode = array_shift($arguments);
    if ($mode !== ADDRESS_MOVE_MODE_SUITE && $mode !== ADDRESS_MOVE_MODE_CYCLE) {
        fwrite(STDERR, 'usage: php scripts/stand-address-move.php '
            . ADDRESS_MOVE_MODE_SUITE . '|' . ADDRESS_MOVE_MODE_CYCLE . " [Playwright arguments]\n");

        return ADDRESS_MOVE_HARNESS;
    }

    $interruption = addressMoveInterruption();
    if ($mode === ADDRESS_MOVE_MODE_CYCLE) {
        return runAddressMoveCycle($directory, $arguments, $interruption);
    }

    try {
        $main = runAddressMoveMain($directory, $arguments, $interruption);
    } catch (RuntimeException $failure) {
        fwrite(STDERR, 'address-move: ' . $failure->getMessage() . "\n");

        return ADDRESS_MOVE_HARNESS;
    }
    $signal = $interruption();
    if ($signal !== null) {
        return ADDRESS_MOVE_SIGNAL_CODE_BASE + $signal;
    }
    if (!addressMoveFollowsMainRun($arguments, $main)) {
        return $main;
    }

    return addressMoveSuiteCode($main, runAddressMoveCycle($directory, [], $interruption));
}

/**
 * Take note of SIGINT and SIGTERM instead of dying of them, so that an interrupted run still returns
 * the stand. A PHP without pcntl dies as it always did, and the next cycle returns the stand.
 *
 * @return Closure(): ?int The first of the two signals that arrived, or null.
 */
function addressMoveInterruption(): Closure
{
    $received = null;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, static function (int $number) use (&$received): void {
                $received ??= $number;
            });
        }
    }

    return static function () use (&$received): ?int {
        return $received;
    };
}

/**
 * Run the demo's e2e suite the way it runs without a cycle, passing an interruption on to it.
 *
 * @param string $directory The demo's directory.
 * @param array<int, string> $arguments The Playwright arguments.
 * @param Closure(): ?int $interruption The signal that arrived, or null.
 * @return int The suite's own exit code.
 * @throws RuntimeException When docker could not be started.
 */
function runAddressMoveMain(string $directory, array $arguments, Closure $interruption): int
{
    $suite = startAddressMoveChild(addressMoveMainRunCommand($arguments), $directory);
    $passedOn = false;
    $status = proc_get_status($suite);
    while ($status['running']) {
        $signal = $interruption();
        if ($signal !== null && !$passedOn) {
            proc_terminate($suite, $signal);
            $passedOn = true;
        }
        usleep(ADDRESS_MOVE_POLL_INTERVAL_MICROSECONDS);
        $status = proc_get_status($suite);
    }
    proc_close($suite);

    return addressMoveChildCode($status);
}

/**
 * Return the stand, run the scenario while answering its requests, and return the stand again.
 *
 * @param string $directory The demo's directory.
 * @param array<int, string> $arguments The Playwright arguments.
 * @param Closure(): ?int $interruption The signal that arrived, or null.
 * @return int The exit code of the cycle.
 */
function runAddressMoveCycle(string $directory, array $arguments, Closure $interruption): int
{
    $startedAt = microtime(true);
    $container = ADDRESS_MOVE_RUNNER_CONTAINER_BASE . standInstanceSuffix();
    $runId = bin2hex(random_bytes(ADDRESS_MOVE_RUN_ID_BYTES));
    $exchange = sys_get_temp_dir() . '/' . ADDRESS_MOVE_EXCHANGE_PREFIX . $runId;
    $runner = null;
    $served = ['code' => ADDRESS_MOVE_GREEN, 'failed' => false];
    try {
        removeAddressMoveRunner($directory, $container);
        changeAddressMoveLayout($directory, ADDRESS_MOVE_OPERATION_RESTORE, $interruption);
        createAddressMoveExchange($exchange, $runId);
        $runner = startAddressMoveChild(
            addressMoveCycleRunCommand($exchange . '/' . ADDRESS_MOVE_OVERLAY_FILE, $container, $arguments),
            $directory,
        );
        $served = serveAddressMoveRequests($runner, $directory, $exchange, $runId, $interruption);
    } catch (RuntimeException $failure) {
        fwrite(STDERR, 'address-move: ' . $failure->getMessage() . "\n");
        $served['failed'] = true;
    } finally {
        $returned = returnAddressMoveStand($directory);
        $removed = dismissAddressMoveRunner($runner, $directory, $container);
        removeAddressMoveExchange($exchange);
    }
    $code = addressMoveCycleCode($served['code'], $served['failed'] || !$removed, $returned, $interruption());
    fwrite(STDOUT, sprintf("address-move: cycle rc=%d, took %.1fs\n", $code, microtime(true) - $startedAt));

    return $code;
}

/**
 * Answer the requests of the scenario until its runner leaves or the run is interrupted.
 *
 * A refused request or a failed operation is answered with its reason and the scenario goes on to
 * report it; the run is no longer green whatever the scenario makes of the answer.
 *
 * @param resource $runner The process of the runner's client.
 * @param string $directory The demo's directory.
 * @param string $exchange The exchange directory.
 * @param string $runId The run being served.
 * @param Closure(): ?int $interruption The signal that arrived, or null.
 * @return array{code: int, failed: bool} The scenario's exit code — green when a signal to this command
 *     ended the serving, because the cycle then answers with the signal — and whether a request was
 *     refused or failed.
 * @throws RuntimeException When a request could not be answered at all.
 */
function serveAddressMoveRequests($runner, string $directory, string $exchange, string $runId, Closure $interruption): array
{
    $sequence = 1;
    $failed = false;
    $status = proc_get_status($runner);
    while ($status['running']) {
        if ($interruption() !== null) {
            return ['code' => ADDRESS_MOVE_GREEN, 'failed' => $failed];
        }
        $request = takeAddressMoveRequest($exchange);
        if ($request !== null) {
            $answer = answerAddressMoveRequest($request['payload'], $directory, $runId, $sequence, $interruption);
            writeAddressMoveFile($exchange, ADDRESS_MOVE_RESPONSE_DRAFT, $answer['response']);
            if (!rename($exchange . '/' . ADDRESS_MOVE_RESPONSE_DRAFT, $exchange . '/' . ADDRESS_MOVE_RESPONSE_FILE)) {
                throw new RuntimeException('the answer to an address-move request could not be left in ' . $exchange);
            }
            $sequence += $answer['accepted'] ? 1 : 0;
            $failed = $failed || array_key_exists(ADDRESS_MOVE_FIELD_ERROR, $answer['response']);
        }
        usleep(ADDRESS_MOVE_POLL_INTERVAL_MICROSECONDS);
        $status = proc_get_status($runner);
    }

    return ['code' => addressMoveChildCode($status), 'failed' => $failed];
}

/**
 * Take the request out of the exchange directory.
 *
 * @param string $exchange The exchange directory.
 * @return array{payload: mixed}|null What it decoded to, null inside when it is not JSON; null when there is none.
 * @throws RuntimeException When the request is there and cannot be read.
 */
function takeAddressMoveRequest(string $exchange): ?array
{
    $path = $exchange . '/' . ADDRESS_MOVE_REQUEST_FILE;
    if (!is_file($path)) {
        return null;
    }
    $text = file_get_contents($path);
    if ($text === false || !unlink($path)) {
        throw new RuntimeException('the address-move request in ' . $exchange . ' could not be taken');
    }

    return ['payload' => json_decode($text, true)];
}

/**
 * Do what one request asks, or say why not.
 *
 * @param mixed $payload What the request decoded to.
 * @param string $directory The demo's directory.
 * @param string $runId The run being served.
 * @param int $sequence The number the request has to carry.
 * @param Closure(): ?int $interruption The signal that arrived, or null.
 * @return array{response: array<string, mixed>, accepted: bool} The answer, and whether the request
 *     was one of this run's, in its turn — such a one spends its number even when the operation failed.
 */
function answerAddressMoveRequest(mixed $payload, string $directory, string $runId, int $sequence, Closure $interruption): array
{
    // The answer names the number it answers, so that the asking side can tell it from another's
    $response = [ADDRESS_MOVE_FIELD_SEQUENCE => is_array($payload) ? $payload[ADDRESS_MOVE_FIELD_SEQUENCE] ?? null : null];
    $accepted = false;
    try {
        $operation = addressMoveRequestedOperation($payload, $runId, $sequence);
        $accepted = true;
        $response[ADDRESS_MOVE_FIELD_RESULT] = [
            ADDRESS_MOVE_FIELD_ORIGINS => changeAddressMoveLayout($directory, $operation, $interruption),
        ];
    } catch (InvalidArgumentException | RuntimeException $failure) {
        fwrite(STDERR, 'address-move: ' . $failure->getMessage() . "\n");
        $response[ADDRESS_MOVE_FIELD_ERROR] = $failure->getMessage();
    }

    return ['response' => $response, 'accepted' => $accepted];
}

/**
 * Put the stand into the layout of an operation: the daemon answers on its addresses, and nginx
 * leads every one of them to it. A stand already there is left as it is.
 *
 * @param string $directory The demo's directory.
 * @param string $operation One of ADDRESS_MOVE_OPERATIONS.
 * @param Closure(): ?int $interruption The signal that arrived, or null.
 * @return array<int, string> The addresses of the installation, the primary one first.
 * @throws RuntimeException When docker failed, or the daemon did not come up.
 */
function changeAddressMoveLayout(string $directory, string $operation, Closure $interruption): array
{
    $startedAt = microtime(true);
    runAddressMoveCommand(
        'the recreation of ' . ADDRESS_MOVE_DAEMON_SERVICE,
        $directory,
        addressMoveLayoutCommand($operation),
        ADDRESS_MOVE_LAYOUT_TIMEOUT_SECONDS,
    );
    awaitAddressMoveDaemon($directory, $interruption);
    runAddressMoveCommand(
        'the reload of ' . ADDRESS_MOVE_NGINX_SERVICE,
        $directory,
        addressMoveExecCommand(ADDRESS_MOVE_NGINX_SERVICE, ADDRESS_MOVE_NGINX_SHELL),
        ADDRESS_MOVE_COMMAND_TIMEOUT_SECONDS,
    );
    try {
        $origins = addressMoveOrigins(runAddressMoveCommand(
            'the reading of HILOS_ORIGINS',
            $directory,
            addressMoveExecCommand(ADDRESS_MOVE_DAEMON_SERVICE, ADDRESS_MOVE_ORIGINS_SHELL),
            ADDRESS_MOVE_COMMAND_TIMEOUT_SECONDS,
        ));
    } catch (InvalidArgumentException $failure) {
        throw new RuntimeException($failure->getMessage(), previous: $failure);
    }
    fwrite(STDOUT, sprintf("address-move: %s took %.1fs, the primary address is %s\n", $operation, microtime(true) - $startedAt, $origins[0]));

    return $origins;
}

/**
 * Wait until the daemon answers over its command socket, asked inside its own container.
 *
 * @param string $directory The demo's directory.
 * @param Closure(): ?int $interruption The signal that arrived, or null.
 * @throws RuntimeException When it did not answer in time, or the wait was interrupted.
 */
function awaitAddressMoveDaemon(string $directory, Closure $interruption): void
{
    $command = addressMoveShellLine(addressMoveExecCommand(ADDRESS_MOVE_DAEMON_SERVICE, ADDRESS_MOVE_STATUS_SHELL));
    $deadline = microtime(true) + ADDRESS_MOVE_READY_DEADLINE_SECONDS;
    while (true) {
        $status = runArtifactCommand('daemon:status', $command, $directory, ADDRESS_MOVE_COMMAND_TIMEOUT_SECONDS);
        if (preg_match(ADDRESS_MOVE_ONLINE_PATTERN, $status['output']) === 1) {
            return;
        }
        if ($interruption() !== null) {
            throw new RuntimeException('interrupted while the daemon was coming up');
        }
        if (microtime(true) >= $deadline) {
            throw new RuntimeException(sprintf(
                "the daemon did not answer within %ds; last answer:\n%s",
                ADDRESS_MOVE_READY_DEADLINE_SECONDS,
                $status['output'],
            ));
        }
        usleep(ADDRESS_MOVE_READY_POLL_INTERVAL_MICROSECONDS);
    }
}

/**
 * Return the stand to its own addresses, whatever state the cycle left it in, and say so loudly when
 * it did not come back.
 *
 * @param string $directory The demo's directory.
 * @return bool Whether the stand is back.
 */
function returnAddressMoveStand(string $directory): bool
{
    try {
        // Not cut short by the signal that ended the cycle, unlike every operation before it
        changeAddressMoveLayout($directory, ADDRESS_MOVE_OPERATION_RESTORE, static fn(): ?int => null);
    } catch (RuntimeException $failure) {
        fwrite(STDERR, "address-move: the stand did not return to its addresses\n" . $failure->getMessage() . "\n");

        return false;
    }

    return true;
}

/**
 * End the runner of the cycle, if it is still there.
 *
 * Its client goes first: a client stopped before its container exists starts none afterwards.
 *
 * @param resource|null $runner The process of the runner's client; null when none was started.
 * @param string $directory The demo's directory.
 * @param string $container The name of the runner's container.
 * @return bool Whether no runner is left.
 */
function dismissAddressMoveRunner($runner, string $directory, string $container): bool
{
    if ($runner !== null) {
        $deadline = microtime(true) + ADDRESS_MOVE_RUNNER_LEAVE_SECONDS;
        if (proc_get_status($runner)['running']) {
            proc_terminate($runner);
        }
        while (proc_get_status($runner)['running']) {
            if (microtime(true) >= $deadline) {
                proc_terminate($runner, ARTIFACT_KILL_SIGNAL);
                break;
            }
            usleep(ADDRESS_MOVE_POLL_INTERVAL_MICROSECONDS);
        }
        proc_close($runner);
    }
    try {
        removeAddressMoveRunner($directory, $container);
    } catch (RuntimeException $failure) {
        fwrite(STDERR, 'address-move: the runner could not be removed: ' . $failure->getMessage() . "\n");

        return false;
    }

    return true;
}

/**
 * Remove the runner's container, if there is one.
 *
 * @param string $directory The demo's directory.
 * @param string $container Its name.
 * @throws RuntimeException When docker could not be asked, or did not remove it.
 */
function removeAddressMoveRunner(string $directory, string $container): void
{
    $found = trim(runAddressMoveCommand(
        'the search for ' . $container,
        $directory,
        ['docker', 'ps', '-aq', '--filter', 'name=^/' . $container . '$'],
        ADDRESS_MOVE_COMMAND_TIMEOUT_SECONDS,
    ));
    if ($found !== '') {
        runAddressMoveCommand(
            'the removal of ' . $container,
            $directory,
            ['docker', 'rm', '-f', $found],
            ADDRESS_MOVE_COMMAND_TIMEOUT_SECONDS,
        );
    }
}

/**
 * Create the exchange directory of a run, writable for the runner, with the runner's compose file in it.
 *
 * @param string $exchange The directory to create.
 * @param string $runId The run it belongs to.
 * @throws RuntimeException When it could not be created or written.
 */
function createAddressMoveExchange(string $exchange, string $runId): void
{
    // chmod as well: the mode given to mkdir is cut by the umask
    if (!mkdir($exchange, ADDRESS_MOVE_EXCHANGE_MODE) || !chmod($exchange, ADDRESS_MOVE_EXCHANGE_MODE)) {
        throw new RuntimeException('the exchange directory ' . $exchange . ' could not be created');
    }
    writeAddressMoveFile($exchange, ADDRESS_MOVE_OVERLAY_FILE, addressMoveRunnerOverlay($exchange, $runId));
}

/**
 * Remove the exchange directory of a run, if it was created.
 *
 * @param string $exchange The directory.
 */
function removeAddressMoveExchange(string $exchange): void
{
    if (!is_dir($exchange)) {
        return;
    }
    foreach (array_diff(scandir($exchange), ['.', '..']) as $file) {
        unlink($exchange . '/' . $file);
    }
    rmdir($exchange);
}

/**
 * Write one JSON file into the exchange directory.
 *
 * @param string $exchange The directory.
 * @param string $file The file's name.
 * @param array<string, mixed> $content What it holds.
 * @throws RuntimeException When it could not be written whole.
 */
function writeAddressMoveFile(string $exchange, string $file, array $content): void
{
    // What docker printed goes into an answer as it is, and need not be UTF-8
    $json = json_encode($content, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || file_put_contents($exchange . '/' . $file, $json) !== strlen($json)) {
        throw new RuntimeException($file . ' could not be written into ' . $exchange);
    }
}

/**
 * Start a command in the demo's directory on this command's own stdin, stdout and stderr.
 *
 * @param array<int, string> $command The command and its arguments.
 * @param string $directory The demo's directory.
 * @return resource The process.
 * @throws RuntimeException When it could not be started.
 */
function startAddressMoveChild(array $command, string $directory)
{
    $child = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $directory);
    if (!is_resource($child)) {
        throw new RuntimeException('could not be started: ' . addressMoveShellLine($command));
    }

    return $child;
}

/**
 * The exit code of a child that has left, a signal's included.
 *
 * @param array{signaled: bool, termsig: int, exitcode: int} $status What `proc_get_status()` said of it.
 */
function addressMoveChildCode(array $status): int
{
    return $status['signaled'] ? ADDRESS_MOVE_SIGNAL_CODE_BASE + $status['termsig'] : $status['exitcode'];
}

/**
 * Run one command to its end and hand back what it printed.
 *
 * @param string $label What the command does, for the message of its failure.
 * @param string $directory The demo's directory.
 * @param array<int, string> $command The command and its arguments.
 * @param int $timeoutSeconds How long it may take.
 * @return string What it printed.
 * @throws RuntimeException When it failed or ran out of time.
 */
function runAddressMoveCommand(string $label, string $directory, array $command, int $timeoutSeconds): string
{
    $ran = runArtifactCommand($label, addressMoveShellLine($command), $directory, $timeoutSeconds);
    if ($ran['missing'] !== []) {
        throw new RuntimeException(implode('; ', $ran['missing']) . "\n" . $ran['output']);
    }

    return $ran['output'];
}

/**
 * A command and its arguments as one shell line.
 *
 * @param array<int, string> $command The command and its arguments.
 */
function addressMoveShellLine(array $command): string
{
    return implode(' ', array_map(escapeshellarg(...), $command));
}

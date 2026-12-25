<?php

declare(strict_types=1);

/**
 * What the move of the tasks stand's primary address decides, without docker in the room (HIL-2818).
 *
 * Moving the primary address of an installation is changing the first entry of `HILOS_ORIGINS`,
 * which a daemon reads once, at its start. On the stand that means recreating the daemon's
 * container with another environment, and only the host can do it. The parts are split the way
 * the log-stream check is: `scripts/stand-address-move.php` is the COMMAND — docker, the runner,
 * the exchange directory; this file is the pure half. It says whether a request of the test is one
 * the stand answers, which compose command an operation is, whether a run is followed by the
 * address-move cycle, and what the exit code is. Nothing here opens a file or starts a process, so
 * `framework/tests/Unit/StandAddressMoveRequestsTest.php` can require it by path.
 *
 * A test sends the name of an operation and nothing else: no target, command, path or compose
 * argument ever comes from the browser's side. The names of the services and of the compose files
 * are constants, for the one stand that moves.
 */

/** The operation that gives the stand another primary address. */
const ADDRESS_MOVE_OPERATION_MOVE = 'move';

/** The operation that gives the stand its own primary address back. */
const ADDRESS_MOVE_OPERATION_RESTORE = 'restore';

/**
 * Every operation a request may name.
 *
 * @var array<int, string>
 */
const ADDRESS_MOVE_OPERATIONS = [ADDRESS_MOVE_OPERATION_MOVE, ADDRESS_MOVE_OPERATION_RESTORE];

/** The field of a request naming the run it belongs to. */
const ADDRESS_MOVE_FIELD_RUN = 'runId';

/** The field of a request, and of its answer, counting the requests of the run from one. */
const ADDRESS_MOVE_FIELD_SEQUENCE = 'sequence';

/** The field of a request naming its operation. */
const ADDRESS_MOVE_FIELD_OPERATION = 'operation';

/** The field of an answer carrying what the operation left. */
const ADDRESS_MOVE_FIELD_RESULT = 'result';

/** The field of a result listing the addresses of the installation, the primary one first. */
const ADDRESS_MOVE_FIELD_ORIGINS = 'origins';

/** The field of an answer saying why the operation was not done. */
const ADDRESS_MOVE_FIELD_ERROR = 'error';

/**
 * The fields of a request: these three and no other.
 *
 * @var array<int, string>
 */
const ADDRESS_MOVE_REQUEST_FIELDS = [ADDRESS_MOVE_FIELD_RUN, ADDRESS_MOVE_FIELD_SEQUENCE, ADDRESS_MOVE_FIELD_OPERATION];

/** The compose service of the daemon, the one container an operation recreates. */
const ADDRESS_MOVE_DAEMON_SERVICE = 'tasks-daemon-test';

/** The compose service of the nginx in front of it. */
const ADDRESS_MOVE_NGINX_SERVICE = 'tasks-nginx-test';

/** The compose service of the e2e runner. */
const ADDRESS_MOVE_RUNNER_SERVICE = 'tasks-e2e-runner';

/** The stand itself, relative to the demo's directory. */
const ADDRESS_MOVE_STAND_FILE = 'docker/docker-compose.test.yml';

/**
 * The main run's own file: it puts the runner into the daemon's PID namespace. The address-move
 * cycle goes without it, because recreating the daemon would take the runner down with it.
 */
const ADDRESS_MOVE_MAIN_RUN_FILE = 'docker/docker-compose.e2e-restart.yml';

/** The environment of the daemon after the move. */
const ADDRESS_MOVE_MOVED_FILE = 'docker/docker-compose.e2e-address-move.yml';

/** The compose profile of nginx and of the runner. */
const ADDRESS_MOVE_PROFILE = 'e2e';

/** The Playwright entry, relative to the runner's working directory. */
const ADDRESS_MOVE_PLAYWRIGHT_ENTRY = '../../../../framework/frontend/scripts/playwright-run.mjs';

/** The Playwright configuration of the cycle, relative to the runner's working directory. */
const ADDRESS_MOVE_PLAYWRIGHT_CONFIG = 'playwright.address-move.config.ts';

/** Where the exchange directory is mounted inside the runner. */
const ADDRESS_MOVE_CONTROL_MOUNT = '/address-move-control';

/** The runner's variable naming the exchange directory; `standAddressMove.mjs` reads it. */
const ADDRESS_MOVE_CONTROL_DIR_VAR = 'STAND_ADDRESS_MOVE_CONTROL_DIR';

/** The runner's variable naming the run; `standAddressMove.mjs` reads it. */
const ADDRESS_MOVE_RUN_ID_VAR = 'STAND_ADDRESS_MOVE_RUN_ID';

/** What separates two addresses in `HILOS_ORIGINS`. */
const ADDRESS_MOVE_ORIGIN_SEPARATOR = ',';

/** The scenario passed and the stand is back. */
const ADDRESS_MOVE_GREEN = 0;

/** The scenario is red; the stand is back. */
const ADDRESS_MOVE_RED = 1;

/** The cycle could not do its job: docker failed, or a request was refused. The stand is back. */
const ADDRESS_MOVE_HARNESS = 2;

/** The stand did not return to its addresses, whatever the scenario said. */
const ADDRESS_MOVE_NOT_RETURNED = 3;

/** What a shell adds to the number of the signal that ended a process. */
const ADDRESS_MOVE_SIGNAL_CODE_BASE = 128;

/**
 * What a runner stopped by SIGINT or SIGTERM exits with. In a terminal this code is all that is
 * known of Ctrl-C: `docker compose run` hands the terminal to the container, so the key becomes a
 * signal there and none arrives here.
 *
 * @var array<int, int>
 */
const ADDRESS_MOVE_INTERRUPTED_CODES = [130, 143];

/**
 * What docker exits with when the runner did not start, or its command did not.
 *
 * @var array<int, int>
 */
const ADDRESS_MOVE_NOT_STARTED_CODES = [125, 126, 127];

/**
 * The operation a request asks for, once it is one this run may make.
 *
 * @param mixed $request What the request file decoded to; null when it was not JSON.
 * @param string $runId The run being served.
 * @param int $sequence The number the next request of the run carries.
 * @return string One of ADDRESS_MOVE_OPERATIONS.
 * @throws InvalidArgumentException When the request departs from that in anything.
 */
function addressMoveRequestedOperation(mixed $request, string $runId, int $sequence): string
{
    if (
        !is_array($request)
        || count($request) !== count(ADDRESS_MOVE_REQUEST_FIELDS)
        || array_diff(ADDRESS_MOVE_REQUEST_FIELDS, array_keys($request)) !== []
    ) {
        throw new InvalidArgumentException(
            'an address-move request is an object of exactly ' . implode(', ', ADDRESS_MOVE_REQUEST_FIELDS),
        );
    }
    if ($request[ADDRESS_MOVE_FIELD_RUN] !== $runId) {
        throw new InvalidArgumentException('the address-move request belongs to another run');
    }
    if ($request[ADDRESS_MOVE_FIELD_SEQUENCE] !== $sequence) {
        throw new InvalidArgumentException('the address-move request is not number ' . $sequence . ' of its run');
    }
    if (!in_array($request[ADDRESS_MOVE_FIELD_OPERATION], ADDRESS_MOVE_OPERATIONS, true)) {
        throw new InvalidArgumentException('an address-move operation is one of ' . implode(', ', ADDRESS_MOVE_OPERATIONS));
    }

    return $request[ADDRESS_MOVE_FIELD_OPERATION];
}

/**
 * The command that puts the daemon into the layout of an operation.
 *
 * Compose recreates the container only when its environment differs from the running one's, so the
 * same operation twice is one recreation.
 *
 * @param string $operation One of ADDRESS_MOVE_OPERATIONS.
 * @return array<int, string> The command and its arguments.
 */
function addressMoveLayoutCommand(string $operation): array
{
    return [
        ...addressMoveCompose($operation === ADDRESS_MOVE_OPERATION_MOVE ? [ADDRESS_MOVE_MOVED_FILE] : []),
        'up',
        '-d',
        '--no-deps',
        ADDRESS_MOVE_DAEMON_SERVICE,
    ];
}

/**
 * The command that runs one shell line inside a running service of the stand.
 *
 * @param string $service The compose service.
 * @param string $shell The shell line.
 * @return array<int, string> The command and its arguments.
 */
function addressMoveExecCommand(string $service, string $shell): array
{
    return [...addressMoveCompose([]), 'exec', '-T', $service, 'sh', '-c', $shell];
}

/**
 * The main run: the demo's e2e suite with the arguments it was given.
 *
 * @param array<int, string> $arguments The Playwright arguments.
 * @return array<int, string> The command and its arguments.
 */
function addressMoveMainRunCommand(array $arguments): array
{
    return [
        ...addressMoveCompose([ADDRESS_MOVE_MAIN_RUN_FILE]),
        'run',
        '--rm',
        ADDRESS_MOVE_RUNNER_SERVICE,
        'node',
        ADDRESS_MOVE_PLAYWRIGHT_ENTRY,
        ...$arguments,
    ];
}

/**
 * The run of the address-move scenario, in a container of its own name.
 *
 * @param string $overlay The generated file of `addressMoveRunnerOverlay()`.
 * @param string $container The name to give the runner's container.
 * @param array<int, string> $arguments The Playwright arguments.
 * @return array<int, string> The command and its arguments.
 */
function addressMoveCycleRunCommand(string $overlay, string $container, array $arguments): array
{
    return [
        ...addressMoveCompose([$overlay]),
        'run',
        '--rm',
        '--no-deps',
        '--name',
        $container,
        ADDRESS_MOVE_RUNNER_SERVICE,
        'node',
        ADDRESS_MOVE_PLAYWRIGHT_ENTRY,
        '--config=' . ADDRESS_MOVE_PLAYWRIGHT_CONFIG,
        ...$arguments,
    ];
}

/**
 * What the runner of the cycle gets on top of the stand's own file: the exchange directory and the
 * run it belongs to.
 *
 * @param string $exchange The exchange directory on the host.
 * @param string $runId The run being served.
 * @return array{services: array<string, array{volumes: array<int, string>, environment: array<string, string>}>}
 */
function addressMoveRunnerOverlay(string $exchange, string $runId): array
{
    return [
        'services' => [
            ADDRESS_MOVE_RUNNER_SERVICE => [
                'volumes' => [$exchange . ':' . ADDRESS_MOVE_CONTROL_MOUNT],
                'environment' => [
                    ADDRESS_MOVE_CONTROL_DIR_VAR => ADDRESS_MOVE_CONTROL_MOUNT,
                    ADDRESS_MOVE_RUN_ID_VAR => $runId,
                ],
            ],
        ],
    ];
}

/**
 * The addresses a value of `HILOS_ORIGINS` lists.
 *
 * @param string $value The value as the daemon's container holds it.
 * @return array<int, string> The addresses, the primary one first.
 * @throws InvalidArgumentException When the value lists none.
 */
function addressMoveOrigins(string $value): array
{
    $origins = array_values(array_filter(array_map(trim(...), explode(ADDRESS_MOVE_ORIGIN_SEPARATOR, $value))));
    if ($origins === []) {
        throw new InvalidArgumentException('the daemon container holds no HILOS_ORIGINS');
    }

    return $origins;
}

/**
 * Whether the main run is followed by the address-move cycle.
 *
 * Only a whole suite is, a red one included. A run given arguments is somebody's selection, or a
 * listing, a help or a UI session, and none of them asked for the stand to be moved; whoever
 * interrupted a run asked for it to end.
 *
 * @param array<int, string> $arguments The Playwright arguments.
 * @param int $main The code of the main run.
 */
function addressMoveFollowsMainRun(array $arguments, int $main): bool
{
    return $arguments === [] && !in_array($main, ADDRESS_MOVE_INTERRUPTED_CODES, true);
}

/**
 * The exit code of the main run and the cycle after it.
 *
 * @param int $main The code of the main run.
 * @param int $cycle The code of the cycle.
 * @return int The main run's code when it is red, the cycle's otherwise.
 */
function addressMoveSuiteCode(int $main, int $cycle): int
{
    return $main !== ADDRESS_MOVE_GREEN ? $main : $cycle;
}

/**
 * The exit code of one cycle: the worst thing that happened to the stand first, the scenario last.
 *
 * @param int $runner The exit code of the scenario's runner.
 * @param bool $harnessFailed Whether docker failed or a request was refused.
 * @param bool $returned Whether the stand is back on its own addresses.
 * @param int|null $signal The signal that interrupted the cycle, or null.
 * @return int One of the four codes above, or the code of the signal that interrupted the cycle or its runner.
 */
function addressMoveCycleCode(int $runner, bool $harnessFailed, bool $returned, ?int $signal): int
{
    return match (true) {
        !$returned => ADDRESS_MOVE_NOT_RETURNED,
        $signal !== null => ADDRESS_MOVE_SIGNAL_CODE_BASE + $signal,
        in_array($runner, ADDRESS_MOVE_INTERRUPTED_CODES, true) => $runner,
        $harnessFailed, in_array($runner, ADDRESS_MOVE_NOT_STARTED_CODES, true) => ADDRESS_MOVE_HARNESS,
        $runner !== ADDRESS_MOVE_GREEN => ADDRESS_MOVE_RED,
        default => ADDRESS_MOVE_GREEN,
    };
}

/**
 * Compose over the stand's own file and the ones given on top of it.
 *
 * @param array<int, string> $overlays The files laid over it, in order.
 * @return array<int, string> The beginning of a compose command.
 */
function addressMoveCompose(array $overlays): array
{
    $compose = ['docker', 'compose'];
    foreach ([ADDRESS_MOVE_STAND_FILE, ...$overlays] as $file) {
        $compose[] = '-f';
        $compose[] = $file;
    }

    return [...$compose, '--profile', ADDRESS_MOVE_PROFILE];
}

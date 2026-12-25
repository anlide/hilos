<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../scripts/stand-address-move-requests.php';

/**
 * The parts of the stand's address move that answer without docker: which request is answered,
 * which compose command an operation is, when the main run is followed by the cycle, and what the
 * exit code says.
 *
 * Moving the stand is out of scope on purpose — the cycle after the tasks demo's e2e run does that,
 * and nothing short of a daemon recreated under a browser proves it. What is pinned here is what a
 * green cycle does not show: a request it should not have answered, a runner sharing the daemon's
 * PID namespace, a pointed run that moves the stand, a stand left moved and reported as a red
 * scenario.
 *
 * The file under test is a plain script rather than a class, so it is required by path, the same
 * way `scripts/stand-address-move.php` requires it.
 */
final class StandAddressMoveRequestsTest extends TestCase
{
    /** The run whose requests are answered. */
    private const string RUN = 'run-a';

    /** The number its next request carries. */
    private const int NEXT = 2;

    /** How a compose command over the stand's own file alone begins. */
    private const array STAND = ['docker', 'compose', '-f', 'docker/docker-compose.test.yml', '--profile', 'e2e'];

    #[DataProvider('operations')]
    public function testARequestOfThisRunInItsTurnNamesItsOperation(string $operation): void
    {
        $request = ['operation' => $operation, 'sequence' => self::NEXT, 'runId' => self::RUN];

        self::assertSame($operation, addressMoveRequestedOperation($request, self::RUN, self::NEXT));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function operations(): array
    {
        return ['move' => ['move'], 'restore' => ['restore']];
    }

    #[DataProvider('departures')]
    public function testARequestThatDepartsInAnythingIsRefusedWithItsReason(mixed $request, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        addressMoveRequestedOperation($request, self::RUN, self::NEXT);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function departures(): array
    {
        $sound = ['runId' => self::RUN, 'sequence' => self::NEXT, 'operation' => 'move'];
        $fields = 'an object of exactly runId, sequence, operation';

        return [
            'not JSON' => [null, $fields],
            'a field too many' => [[...$sound, 'service' => 'tasks-daemon-test'], $fields],
            'a field missing' => [['runId' => self::RUN, 'sequence' => self::NEXT], $fields],
            'a field under another name' => [['runId' => self::RUN, 'sequence' => self::NEXT, 'action' => 'move'], $fields],
            'another run' => [[...$sound, 'runId' => 'run-b'], 'belongs to another run'],
            'a number again' => [[...$sound, 'sequence' => 1], 'is not number 2 of its run'],
            'a number skipped' => [[...$sound, 'sequence' => 3], 'is not number 2 of its run'],
            'a number as text' => [[...$sound, 'sequence' => '2'], 'is not number 2 of its run'],
            'an unknown operation' => [[...$sound, 'operation' => 'stop'], 'is one of move, restore'],
        ];
    }

    public function testAMoveLaysItsFileOverTheStandAndTouchesTheDaemonAlone(): void
    {
        self::assertSame(
            [
                'docker', 'compose',
                '-f', 'docker/docker-compose.test.yml',
                '-f', 'docker/docker-compose.e2e-address-move.yml',
                '--profile', 'e2e',
                'up', '-d', '--no-deps', 'tasks-daemon-test',
            ],
            addressMoveLayoutCommand('move'),
        );
    }

    public function testARestoreIsTheSameCommandOverTheStandAlone(): void
    {
        self::assertSame([...self::STAND, 'up', '-d', '--no-deps', 'tasks-daemon-test'], addressMoveLayoutCommand('restore'));
    }

    public function testAShellLineReachesTheServiceAsOneArgument(): void
    {
        self::assertSame(
            [...self::STAND, 'exec', '-T', 'tasks-nginx-test', 'sh', '-c', 'nginx -s reload'],
            addressMoveExecCommand('tasks-nginx-test', 'nginx -s reload'),
        );
    }

    public function testTheMainRunJoinsTheDaemonsPidNamespaceAndPassesItsArgumentsOn(): void
    {
        self::assertSame(
            [
                'docker', 'compose',
                '-f', 'docker/docker-compose.test.yml',
                '-f', 'docker/docker-compose.e2e-restart.yml',
                '--profile', 'e2e',
                'run', '--rm', 'tasks-e2e-runner',
                'node', '../../../../framework/frontend/scripts/playwright-run.mjs',
                '--grep', 'signs in',
            ],
            addressMoveMainRunCommand(['--grep', 'signs in']),
        );
    }

    public function testTheCycleRunsOutsideThatNamespaceUnderANameOfItsOwn(): void
    {
        self::assertSame(
            [
                'docker', 'compose',
                '-f', 'docker/docker-compose.test.yml',
                '-f', '/tmp/exchange/runner.json',
                '--profile', 'e2e',
                'run', '--rm', '--no-deps', '--name', 'address-move-runner', 'tasks-e2e-runner',
                'node', '../../../../framework/frontend/scripts/playwright-run.mjs',
                '--config=playwright.address-move.config.ts',
                '--headed',
            ],
            addressMoveCycleRunCommand('/tmp/exchange/runner.json', 'address-move-runner', ['--headed']),
        );
    }

    public function testTheRunnerIsGivenTheExchangeDirectoryAndItsRun(): void
    {
        self::assertSame(
            ['services' => ['tasks-e2e-runner' => [
                'volumes' => ['/tmp/exchange:/address-move-control'],
                'environment' => [
                    'STAND_ADDRESS_MOVE_CONTROL_DIR' => '/address-move-control',
                    'STAND_ADDRESS_MOVE_RUN_ID' => self::RUN,
                ],
            ]]],
            addressMoveRunnerOverlay('/tmp/exchange', self::RUN),
        );
    }

    public function testTheAddressesAreReadInTheirOrder(): void
    {
        self::assertSame(
            ['https://new.example.test', 'https://old.example.test'],
            addressMoveOrigins("https://new.example.test, https://old.example.test\n"),
        );
    }

    public function testAContainerWithoutAddressesIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('holds no HILOS_ORIGINS');

        addressMoveOrigins("\n");
    }

    /**
     * @param array<int, string> $arguments The Playwright arguments of the run.
     */
    #[DataProvider('mainRuns')]
    public function testOnlyAWholeSuiteLeftToItsEndIsFollowedByTheCycle(array $arguments, int $main, bool $followed): void
    {
        self::assertSame($followed, addressMoveFollowsMainRun($arguments, $main));
    }

    /**
     * @return array<string, array{array<int, string>, int, bool}>
     */
    public static function mainRuns(): array
    {
        return [
            'a whole suite' => [[], 0, true],
            'a whole suite that is red' => [[], 1, true],
            'a suite interrupted from the terminal' => [[], 130, false],
            'a suite that was terminated' => [[], 143, false],
            'a listing' => [['--list'], 0, false],
            'help' => [['--help'], 0, false],
            'help by its letter' => [['-h'], 0, false],
            'a UI session' => [['--ui'], 0, false],
            'a UI session on a host' => [['--ui-host=0.0.0.0'], 0, false],
            'a UI session on a port' => [['--ui-port', '9323'], 0, false],
            'one spec' => [['tests/prerender.spec.ts'], 0, false],
        ];
    }

    #[DataProvider('suiteCodes')]
    public function testARedMainRunKeepsItsCodeAndAGreenOneAnswersWithTheCycles(int $main, int $cycle, int $expected): void
    {
        self::assertSame($expected, addressMoveSuiteCode($main, $cycle));
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function suiteCodes(): array
    {
        return [
            'both green' => [0, 0, 0],
            'the main run is red' => [1, 0, 1],
            'the cycle is red' => [0, 3, 3],
            'the cycle was interrupted' => [0, 130, 130],
            'both are red' => [1, 3, 1],
        ];
    }

    #[DataProvider('cycleCodes')]
    public function testACycleAnswersWithTheWorstThatHappenedToTheStand(
        int $runner,
        bool $harnessFailed,
        bool $returned,
        ?int $signal,
        int $expected,
    ): void {
        self::assertSame($expected, addressMoveCycleCode($runner, $harnessFailed, $returned, $signal));
    }

    /**
     * @return array<string, array{int, bool, bool, int|null, int}>
     */
    public static function cycleCodes(): array
    {
        return [
            'green' => [0, false, true, null, 0],
            'a red scenario' => [1, false, true, null, 1],
            'a runner docker could not start' => [125, false, true, null, 2],
            'a runner whose command could not be run' => [126, false, true, null, 2],
            'a runner whose command was not found' => [127, false, true, null, 2],
            'a refused request under a red scenario' => [1, true, true, null, 2],
            'a refused request the scenario outlived' => [0, true, true, null, 2],
            'interrupted, the stand is back' => [0, true, true, 15, 143],
            'interrupted from the terminal' => [130, false, true, null, 130],
            'a runner that was terminated' => [143, false, true, null, 143],
            'interrupted from the terminal while a request failed' => [130, true, true, null, 130],
            'the stand is not back after a green scenario' => [0, false, false, null, 3],
            'the stand is not back after an interruption' => [0, true, false, 15, 3],
            'the stand is not back after an interruption from the terminal' => [130, false, false, null, 3],
        ];
    }
}

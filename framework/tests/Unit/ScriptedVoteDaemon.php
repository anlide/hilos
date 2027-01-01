<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Constants\CommandConstants;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Socket\Command\DTO\CommandReplyDTO;

/**
 * Scripted daemon for the operator's commands that change a vote, with a clock of its own.
 *
 * A test class names the command it runs in `COMMAND`, a class string, and its terminal name in `NAME`. Every run
 * also checks that the request for the change left at most once and that all requests of the run carry one
 * identifier. Nothing here waits: a silent daemon and a pause only move the clock.
 */
trait ScriptedVoteDaemon
{
    private const string STATUS = 'cluster:vote:status';
    private const string ADDRESS = '127.0.0.1:8094';
    private const string CHANGE_ID = '9f2c0a7be4d1c35e';
    private const string OTHER_CHANGE_ID = '0123456789abcdef';

    /** Seconds the scripted daemon and the pauses have taken */
    private float $elapsed = 0.0;

    /** @var list<array{string, array<string, mixed>, ?float}> Command, payload and wait budget of every request */
    private array $requests = [];

    /** @var list<float> Seconds of every pause between two readings */
    private array $pauses = [];

    /**
     * @param string $result Result the daemon tells
     * @param int $number Number of the accepted voter set
     * @param list<string> $voters Its masters
     * @param ?string $changeId Change that created it, null for the one the request names; the first voter set has none
     * @param array<string, mixed> $with Fields to replace or add
     * @return Closure(array<string, mixed>): CommandReplyDTO Answer to a request
     */
    private static function answer(string $result, int $number, array $voters, ?string $changeId = null, array $with = []): Closure
    {
        return static function (array $request) use ($result, $number, $voters, $changeId, $with): CommandReplyDTO {
            $record = new VoterSetRecord(3, $number, self::pairs($voters), $number === 1 ? null : $changeId ?? $request['changeId']);
            return CommandReplyDTO::ok('cid', [
                'nodeId' => $request['nodeId'],
                'result' => $result,
                'voterSet' => $record->toArray(),
                'quorumSize' => $record->quorumSize(),
                ...$with,
            ]);
        };
    }

    /**
     * @param string $result Result without an accepted voter set
     * @return Closure(array<string, mixed>): CommandReplyDTO Answer that leaves the end of the change open
     */
    private static function open(string $result): Closure
    {
        return static fn (array $request): CommandReplyDTO => CommandReplyDTO::ok('cid', [
            'nodeId' => $request['nodeId'], 'result' => $result, 'voterSet' => null, 'quorumSize' => null,
        ]);
    }

    /**
     * @param string $message Reason given by the daemon
     * @return Closure(): CommandReplyDTO Refusal of any request
     */
    private static function refusal(string $message): Closure
    {
        return static fn (): CommandReplyDTO => new CommandReplyDTO('cid', CommandConstants::STATUS_ERROR, ['message' => $message]);
    }

    /**
     * @param list<string> $names Masters in ascending order
     * @return list<VoterPair> Voters with a file each
     */
    private static function pairs(array $names): array
    {
        return array_map(static fn (string $name): VoterPair => new VoterPair($name, md5($name)), $names);
    }

    /**
     * @param string $argument Node as the line prints it
     * @param int $number Number of the voter set the change starts from
     * @return string Line to repeat the change
     */
    private static function repeatLine(string $argument, int $number = 1): string
    {
        return 'To check or finish this change: php cli.php ' . self::NAME . " {$argument} --change={$number}-" . self::CHANGE_ID;
    }

    /**
     * Runs the command against the scripted daemon.
     *
     * @param list<Closure|CommandChannelResult|null> $ends End of each round-trip in order, null for a daemon that stays
     *     silent for the whole wait; the last one repeats
     * @param int $exitCode Expected exit code
     * @param ?string $stdout Expected result, null when an earlier run of the same test has stated it
     * @param list<string> $stderr Expected diagnostics in order
     * @param array<string, string> $options Parsed options
     * @param string $nodeId Node as entered
     */
    private function assertRun(
        array $ends, int $exitCode, ?string $stdout, array $stderr, array $options = [], string $nodeId = 'm4',
    ): void {
        $lines = [];
        $this->pauses = [];
        $command = $this->createPartialMock(
            self::COMMAND, ['sendCommand', 'writeToStandardError', 'commandChannelSeconds', 'pauseBeforeReading'],
        );
        $command->method('commandChannelSeconds')->willReturnCallback(fn (): float => 100.0 + $this->elapsed);
        $command->method('pauseBeforeReading')->willReturnCallback(function (float $seconds): void {
            $this->pauses[] = $seconds;
            $this->elapsed += $seconds;
        });
        $command->method('writeToStandardError')->willReturnCallback(static function (string $text) use (&$lines): void {
            $lines[] = $text;
        });
        $command->method('sendCommand')->willReturnCallback(
            function (string $name, array $payload, ?float $waitSeconds = null) use (&$ends): CommandChannelResult {
                $this->requests[] = [$name, $payload, $waitSeconds];
                $end = count($ends) > 1 ? array_shift($ends) : $ends[0];
                if ($end === null) {
                    $this->elapsed += $waitSeconds ?? 15.0;
                    return CommandChannelResult::timedOut(self::ADDRESS);
                }
                return $end instanceof Closure ? CommandChannelResult::replied($end($payload), self::ADDRESS) : $end;
            },
        );

        if ($stdout !== null) {
            $this->expectOutputString($stdout);
        }
        self::assertSame($exitCode, $command->execute($options, [$nodeId]));
        self::assertSame($stderr, str_replace($this->requests[0][1]['changeId'], self::CHANGE_ID, $lines));
        self::assertLessThanOrEqual(1, count(array_keys(array_column($this->requests, 0), self::NAME, true)), 'The change is requested once');
        self::assertCount(1, array_unique(array_column(array_column($this->requests, 1), 'changeId')), 'All requests name one change');
    }
}

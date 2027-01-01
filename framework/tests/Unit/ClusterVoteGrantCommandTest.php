<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Constants\AppEnv;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\ClusterVoteGrantCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Core\CLI\Commands\CommandExecutionSite;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The operator's command that gives a master a vote, against a scripted daemon and a clock of its own.
 *
 * Every exchange also checks that the request for a vote left at most once and that all requests of a run
 * carry one identifier. Nothing here waits: a silent daemon and a pause only move the clock.
 */
final class ClusterVoteGrantCommandTest extends TestCase
{
    private const string NAME = 'cluster:vote:grant';
    private const string STATUS = 'cluster:vote:status';
    private const string ADDRESS = '127.0.0.1:8094';
    private const string CHANGE_ID = '9f2c0a7be4d1c35e';
    private const string CHANGE = '1-' . self::CHANGE_ID;
    private const string OTHER_CHANGE_ID = '0123456789abcdef';
    private const array THREE = ['m1', 'm2', 'm3'];
    private const array FOUR = ['m1', 'm2', 'm3', 'm4'];

    private const string GRANTED = "Node m4: vote granted. Voter set 2: m1, m2, m3, m4 (majority 3)\n";
    private const string CHANGE_ACCEPTED = 'Node m4: change ' . self::CHANGE . " is accepted. Voter set 2: m1, m2, m3, m4 (majority 3)\n";
    private const string UNREAD = 'Node m4: the voter set could not be read, no vote was requested';
    private const string NOT_GRANTED = 'Node m4: vote not granted. Voter set 1: m1, m2, m3 (majority 2).'
        . ' The reason did not reach this command, repeat it to see the reason.';
    private const string MOVED_ON = 'Node m4: the voter set has changed since this command. Voter set 3: m1, m2 (majority 2)';
    private const string UNKNOWN = 'Node m4: vote outcome unknown';
    private const string UNANSWERED = 'The daemon did not answer cluster:vote:grant within 15s';

    /** Seconds the scripted daemon and the pauses have taken */
    private float $elapsed = 0.0;

    /** @var list<array{string, array<string, mixed>, ?float}> Command, payload and wait budget of every request */
    private array $requests = [];

    /** @var list<float> Seconds of every pause between two readings */
    private array $pauses = [];

    public function testDatabaseFreeDaemonCommandAppearsInHelp(): void
    {
        $cli = new CliManager(['cli.php']);
        self::assertSame(ClusterVoteGrantCommand::class, $cli->commandClasses()[self::NAME]);
        self::assertSame(CommandExecutionSite::DAEMON, $cli->executions()[self::NAME]->site);
        self::assertFalse($cli->requiresDatabase(self::NAME));
        self::assertSame(['change'], ClusterVoteGrantCommand::OPTIONS);
        self::assertArrayNotHasKey(self::STATUS, $cli->commandClasses(), 'Reading an outcome has no terminal command');
        ob_start();
        try {
            self::assertSame(ExitCode::SUCCESS, $cli->run());
            self::assertMatchesRegularExpression('/Daemon Management:\n(?:  [^\n]+\n)*  cluster:vote:grant +Give a vote/', ob_get_contents());
        } finally {
            ob_end_clean();
        }

        $help = new ClusterVoteGrantCommand()->getHelp();
        self::assertStringContainsString('Command: cluster:vote:grant <nodeId> [--change=<number>-<identifier>]', $help);
        self::assertStringContainsString("php cli.php cluster:vote:grant m4\n  " . trim(self::GRANTED), $help);
        self::assertStringContainsString('for up to 30 seconds', $help);
        self::assertMatchesRegularExpression('/Exit codes:\n  0 .+(?:\n     .+)*\n  1 .+(?:\n     .+)*\n  2 .+\n  3 .+/', $help);
        $this->expectOutputString(str_repeat("\n" . $help . "\n", 2));
        self::assertSame(ExitCode::SUCCESS, new CliManager(['cli.php', 'help', self::NAME])->run());
        self::assertSame(ExitCode::SUCCESS, new CliManager(['cli.php', self::NAME, '--help'])->answerWithoutRunning());
    }

    /** @return iterable<string, array{list<string>, array<string, mixed>, string}> Arguments, options and the line that refuses them */
    public static function invalidInput(): iterable
    {
        $usage = 'Usage: php cli.php cluster:vote:grant <nodeId> [--change=<number>-<identifier>]';
        yield 'no node' => [[], [], $usage];
        yield 'empty node' => [[''], [], $usage];
        yield 'blank node' => [[" \t "], [], $usage];
        yield 'two nodes' => [['m4', 'm5'], [], $usage];
        yield 'change without a node' => [[], ['change' => self::CHANGE], $usage];
        foreach ([
            'no value' => true,
            'number alone' => '1',
            'identifier alone' => self::CHANGE_ID,
            'no number' => '-' . self::CHANGE_ID,
            'number zero' => '0-' . self::CHANGE_ID,
            'number with a leading zero' => '01-' . self::CHANGE_ID,
            'number with a sign' => '+1-' . self::CHANGE_ID,
            'number beyond an integer' => '99999999999999999999-' . self::CHANGE_ID,
            'identifier cut short' => substr(self::CHANGE, 0, -1),
            'identifier too long' => self::CHANGE . '0',
            'identifier in upper case' => strtoupper(self::CHANGE),
            'copied with the end of a sentence' => self::CHANGE . '.',
        ] as $case => $change) {
            yield $case => [['m4'], ['change' => $change], 'Use --change=<number>-<identifier> as an earlier run printed it'];
        }
    }

    /**
     * @param list<string> $args Positional arguments as entered
     * @param array<string, mixed> $options Parsed options
     * @param string $refusal Expected line on stderr
     */
    #[DataProvider('invalidInput')]
    public function testInvalidInputStopsBeforeSending(array $args, array $options, string $refusal): void
    {
        $command = $this->createPartialMock(ClusterVoteGrantCommand::class, ['sendCommand', 'writeToStandardError']);
        $command->expects(self::never())->method('sendCommand');
        $command->expects(self::once())->method('writeToStandardError')->with($refusal);

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $command->execute($options, $args));
    }

    /**
     * @param string $option Option as entered
     * @param string $name Name the manager refuses it under
     */
    #[TestWith(['--change=', '--change='])]
    #[TestWith(['--node=m5', '--node'])]
    public function testAnEmptyChangeAndAnUndeclaredOptionStopAtTheCliGate(string $option, string $name): void
    {
        $cli = $this->getMockBuilder(CliManager::class)
            ->setConstructorArgs([['cli.php', self::NAME, 'm4', $option]])
            ->onlyMethods(['writeToStandardError'])
            ->getMock();
        $cli->expects(self::once())->method('writeToStandardError')
            ->with("Unknown option {$name} for cluster:vote:grant; see php cli.php help cluster:vote:grant");

        $this->expectOutputString('');
        self::assertSame(ExitCode::INVALID_ARGUMENT, $cli->answerWithoutRunning());
    }

    /**
     * @param string $host Configured daemon host
     * @param string $port Configured command port
     * @param array<string, string> $options Parsed options: either run starts with another request
     */
    #[TestWith(['localhost:8094', '8094', []])]
    #[TestWith(['daemon.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.example', '8094', []])]
    #[TestWith(['daemon.aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.example', '8094', ['change' => self::CHANGE]])]
    #[TestWith(['127.0.0.1', '0', []])]
    #[TestWith(['127.0.0.1', '65536', ['change' => self::CHANGE]])]
    #[TestWith(['127.0.0.1', 'default', []])]
    public function testInvalidChannelSettingsStopBeforeConnecting(string $host, string $port, array $options): void
    {
        $command = $this->createPartialMock(ClusterVoteGrantCommand::class, ['createCommandClient', 'writeToStandardError']);
        $command->expects(self::never())->method('createCommandClient');
        $command->expects(self::once())->method('writeToStandardError')->with('Missing or invalid daemon command channel configuration');

        $previousEnv = Hilos::$env;
        try {
            foreach ([
                EnvConstants::APP_ENV->name => AppEnv::PROD->value,
                EnvConstants::HILOS_DAEMON_HOST->name => $host,
                EnvConstants::COMMAND_PORT->name => $port,
            ] as $name => $value) {
                putenv("{$name}={$value}");
            }
            Hilos::$env = new EnvAccessor();

            $this->expectOutputString('');
            self::assertSame(ExitCode::CONFIG_ERROR, $command->execute($options, ['m4']));
        } finally {
            Hilos::$env = $previousEnv;
        }
    }

    public function testAVoteIsAskedForFromTheNumberThatWasRead(): void
    {
        $this->assertRun(
            [self::answer('not_started', 5, self::THREE, self::OTHER_CHANGE_ID), self::answer('accepted', 6, ['M4', ...self::THREE])],
            ExitCode::SUCCESS, "Node M4: vote granted. Voter set 6: M4, m1, m2, m3 (majority 3)\n", [], nodeId: " \tM4 ",
        );

        $changeId = $this->requests[0][1]['changeId'];
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $changeId);
        self::assertSame([
            [self::STATUS, ['nodeId' => 'M4', 'voterSetNumber' => null, 'changeId' => $changeId], null],
            [self::NAME, ['nodeId' => 'M4', 'voterSetNumber' => 5, 'changeId' => $changeId], null],
        ], $this->requests);

        $this->requests = [];
        $this->assertRun(
            [self::answer('not_started', 1, self::THREE), self::refusal('Node m4: no_majority')],
            ExitCode::ERROR, null, ['Refused: Node m4: no_majority'],
        );
        self::assertNotSame($changeId, $this->requests[0][1]['changeId'], 'Another command is another change');
    }

    public function testAMasterThatHasItsVoteIsASuccess(): void
    {
        $this->assertRun(
            [self::answer('not_started', 2, self::FOUR, self::OTHER_CHANGE_ID), self::answer('already_voter', 2, self::FOUR, self::OTHER_CHANGE_ID)],
            ExitCode::SUCCESS, "Node m4: already has a vote. Voter set 2: m1, m2, m3, m4 (majority 3)\n", [],
        );
        self::assertSame([self::STATUS, self::NAME], array_column($this->requests, 0));
    }

    /** @return iterable<string, array{Closure|CommandChannelResult|null, list<string>}> End of the first reading and the lines it leaves */
    public static function unreadVoterSets(): iterable
    {
        foreach (['not_leader', 'no_leader', 'change_in_flight. Another change is on its way. Repeat the command after it ends.'] as $reason) {
            yield $reason => [self::refusal("Node m4: {$reason}"), ["Refused: Node m4: {$reason}"]];
        }
        yield 'silence' => [null, ['The daemon did not answer cluster:vote:status within 15s', self::UNREAD]];
        yield 'no daemon' => [
            CommandChannelResult::unreachable(self::ADDRESS), ['Cannot reach the daemon command channel at ' . self::ADDRESS, self::UNREAD],
        ];
        yield 'unknown' => [self::open('unknown'), [self::UNREAD]];
        yield 'an end of a change nobody asked for' => [self::answer('accepted', 2, self::FOUR), [self::UNREAD]];
        yield 'voter set of another question' => [self::answer('not_started', 1, self::THREE, with: ['nodeId' => 'm5']), [self::UNREAD]];
        yield 'refusal without a reason' => [self::refusal(' '), [self::UNREAD]];
    }

    /**
     * @param Closure|CommandChannelResult|null $reading End of the first reading
     * @param list<string> $stderr Expected lines
     */
    #[DataProvider('unreadVoterSets')]
    public function testWithoutAVoterSetNoVoteIsRequested(Closure|CommandChannelResult|null $reading, array $stderr): void
    {
        $this->assertRun([$reading], ExitCode::ERROR, '', $stderr);
        self::assertSame([self::STATUS], array_column($this->requests, 0));
    }

    public function testARefusalOfANewCommandIsFinal(): void
    {
        $reason = 'Node m4: candidate_not_linked (voter set 1: m1, m2, m3; majority 2). It has no link to m3. Restore these links.'
            . ' The vote of a voter that is gone has to be removed first.';
        $this->assertRun([self::answer('not_started', 1, self::THREE), self::refusal($reason)], ExitCode::ERROR, '', ["Refused: {$reason}"]);
        self::assertSame([self::STATUS, self::NAME], array_column($this->requests, 0), 'The refused change is not read');
    }

    /** @return iterable<string, array{Closure|CommandChannelResult|null, list<Closure|CommandChannelResult|null>, int, string, list<string>}> */
    public static function lostAnswers(): iterable
    {
        $notStarted = self::answer('not_started', 1, self::THREE);
        $accepted = self::answer('accepted', 2, self::FOUR);
        $granted = [ExitCode::SUCCESS, self::GRANTED, []];
        foreach ([
            'silence' => null,
            'cut connection' => CommandChannelResult::unreachable(self::ADDRESS),
            'unknown' => self::open('unknown'),
            'in flight' => self::open('in_flight'),
            'refusal without a reason' => self::refusal(''),
        ] as $case => $lost) {
            yield "{$case}, accepted" => [$lost, [$accepted], ...$granted];
        }
        yield 'asked again until the next leader knows' => [
            null,
            [
                CommandChannelResult::unreachable(self::ADDRESS), self::refusal('Node m4: no_leader'), self::refusal('Node m4: leader_unconfirmed'),
                self::refusal('Node m4: change_in_flight'), self::open('in_flight'), self::open('unknown'), $accepted,
            ],
            ...$granted,
        ];
        yield 'carried out after the first reading' => [null, [$notStarted, $accepted], ...$granted];
        yield 'found missing twice, but not in a row' => [
            null, [$notStarted, self::refusal('Node m4: no_leader'), $notStarted, $accepted], ...$granted,
        ];
        yield 'missing twice in a row' => [null, [$notStarted, $notStarted], ExitCode::ERROR, '', [self::NOT_GRANTED, self::repeatLine('m4')]];
        yield 'voter set moved on' => [
            null, [self::answer('stale_number', 3, ['m1', 'm2'], self::OTHER_CHANGE_ID)], ExitCode::ERROR, '', [self::MOVED_ON],
        ];
    }

    /**
     * @param Closure|CommandChannelResult|null $lost End of the request for a vote
     * @param list<Closure|CommandChannelResult|null> $readings Ends of the readings after it, all of them needed
     * @param int $exitCode Expected exit code
     * @param string $stdout Expected result
     * @param list<string> $stderr Expected diagnostics
     */
    #[DataProvider('lostAnswers')]
    public function testALostAnswerIsReadByTheSameIdentifier(
        Closure|CommandChannelResult|null $lost, array $readings, int $exitCode, string $stdout, array $stderr,
    ): void {
        $this->assertRun([self::answer('not_started', 1, self::THREE), $lost, ...$readings], $exitCode, $stdout, $stderr);

        $changeId = $this->requests[0][1]['changeId'];
        self::assertSame([self::STATUS, self::NAME, ...array_fill(0, count($readings), self::STATUS)], array_column($this->requests, 0));
        foreach (array_slice($this->requests, 2) as [, $payload]) {
            self::assertSame(['nodeId' => 'm4', 'voterSetNumber' => 1, 'changeId' => $changeId], $payload);
        }
        self::assertSame(array_fill(0, count($readings) - 1, 1.0), $this->pauses, 'The first reading follows at once, the next ones a second apart');
    }

    /**
     * @param string $nodeId Node named by the operator
     * @param string $argument The same node in the line to repeat
     */
    #[TestWith(['m4', 'm4'])]
    #[TestWith(['Узел_1.eu:a-b', 'Узел_1.eu:a-b'])]
    #[TestWith(['m 4', "'m 4'"])]
    #[TestWith(["East's", "'East'\\''s'"])]
    public function testASilentDaemonLeavesTheOutcomeUnknownAfterThirtySeconds(string $nodeId, string $argument): void
    {
        $this->assertRun(
            [self::answer('not_started', 1, self::THREE), null], ExitCode::ERROR, '',
            [self::UNANSWERED, "Node {$nodeId}: vote outcome unknown", self::repeatLine($argument)], nodeId: $nodeId,
        );
        self::assertSame([null, null, 15.0, 14.0], array_column($this->requests, 2), 'The last reading gets what is left of the thirty seconds');
        self::assertSame(15.0 + 30.0, $this->elapsed);
    }

    public function testReadingsThatDecideNothingEndWithTheSameThirtySeconds(): void
    {
        $this->assertRun(
            [self::answer('not_started', 1, self::THREE), self::open('in_flight')], ExitCode::ERROR, '', [self::UNKNOWN, self::repeatLine('m4')],
        );
        self::assertSame([null, null, ...array_fill(0, 16, 15.0), ...range(14.0, 1.0, -1.0)], array_column($this->requests, 2));
        self::assertSame(30.0, $this->elapsed);

        $this->requests = [];
        $this->elapsed = 0.0;
        $inFlight = array_fill(0, 29, self::open('in_flight'));
        $this->assertRun(
            [self::answer('not_started', 1, self::THREE), self::open('unknown'), ...$inFlight, self::answer('not_started', 1, self::THREE)],
            ExitCode::ERROR, '', [self::UNKNOWN, self::repeatLine('m4')],
        );
        self::assertSame(30.0, $this->elapsed, 'The change was missing once, in the last reading');
    }

    public function testARepeatedChangeIsReportedWithoutReadingTheVoterSet(): void
    {
        $options = ['change' => self::CHANGE];
        $this->assertRun([self::answer('accepted', 2, self::FOUR)], ExitCode::SUCCESS, self::CHANGE_ACCEPTED, [], $options);
        $request = [self::NAME, ['nodeId' => 'm4', 'voterSetNumber' => 1, 'changeId' => self::CHANGE_ID], null];
        self::assertSame([$request], $this->requests);

        $this->requests = [];
        $this->assertRun(
            [self::answer('accepted', 2, self::FOUR)], ExitCode::ERROR, null,
            ['Node m5: change ' . self::CHANGE . ' is accepted, but this node is not in voter set 2: m1, m2, m3, m4 (majority 3)'],
            $options, 'm5',
        );
        self::assertCount(1, $this->requests);
    }

    /** @return iterable<string, array{Closure|null, list<Closure|null>, int, string, list<string>}> End of the repeat, readings and the outcome */
    public static function repeatsWithoutAnAnswer(): iterable
    {
        $accepted = [[self::answer('accepted', 2, self::FOUR)], ExitCode::SUCCESS, self::CHANGE_ACCEPTED, []];
        $notStarted = self::answer('not_started', 1, self::THREE);
        $movedOn = [[self::answer('stale_number', 3, ['m1', 'm2'], self::OTHER_CHANGE_ID)], ExitCode::ERROR, '', [self::MOVED_ON]];
        foreach (['leader_unconfirmed', 'no_leader', 'stale_number'] as $reason) {
            $refusal = self::refusal("Node m4: {$reason}");
            $refused = "Refused: Node m4: {$reason}";
            yield "{$reason}, accepted" => [$refusal, ...$accepted];
            yield "{$reason}, not there" => [$refusal, [$notStarted, $notStarted], ExitCode::ERROR, '', [$refused]];
            yield "{$reason}, moved on" => [$refusal, ...$movedOn];
            yield "{$reason}, silence" => [$refusal, [null, null], ExitCode::ERROR, '', [$refused, self::UNKNOWN, self::repeatLine('m4')]];
        }
        yield 'silence, accepted' => [null, ...$accepted];
        yield 'silence, not there' => [null, [$notStarted, $notStarted], ExitCode::ERROR, '', [self::NOT_GRANTED, self::repeatLine('m4')]];
        yield 'silence' => [null, [null, null], ExitCode::ERROR, '', [self::UNANSWERED, self::UNKNOWN, self::repeatLine('m4')]];
    }

    /**
     * @param ?Closure $end End of the repeated request
     * @param list<?Closure> $readings Ends of the readings after it, all of them needed
     * @param int $exitCode Expected exit code
     * @param string $stdout Expected result
     * @param list<string> $stderr Expected diagnostics
     */
    #[DataProvider('repeatsWithoutAnAnswer')]
    public function testARepeatThatIsRefusedOrLostIsReadBeforeAnythingIsPrinted(
        ?Closure $end, array $readings, int $exitCode, string $stdout, array $stderr,
    ): void {
        $this->assertRun([$end, ...$readings], $exitCode, $stdout, $stderr, ['change' => self::CHANGE]);
        self::assertSame([self::NAME, ...array_fill(0, count($readings), self::STATUS)], array_column($this->requests, 0));
        self::assertSame([self::CHANGE_ID], array_values(array_unique(array_column(array_column($this->requests, 1), 'changeId'))));
    }

    /** @return iterable<string, array{0: Closure, 1: Closure, 2?: int}> Answers to the request and to every reading, number the change starts from */
    public static function unreliableAnswers(): iterable
    {
        $record = new VoterSetRecord(3, 2, self::pairs(self::FOUR), self::OTHER_CHANGE_ID)->toArray();
        foreach ([
            'another node' => self::answer('accepted', 2, self::FOUR, with: ['nodeId' => 'M4']),
            'another majority' => self::answer('accepted', 2, self::FOUR, with: ['quorumSize' => 2]),
            'majority as text' => self::answer('accepted', 2, self::FOUR, with: ['quorumSize' => '3']),
            'no voter set' => self::answer('accepted', 2, self::FOUR, with: ['voterSet' => null, 'quorumSize' => null]),
            'broken voter set' => self::answer('accepted', 2, self::FOUR, with: ['voterSet' => [...$record, 'voters' => []]]),
            'voter set of another change' => self::answer('accepted', 2, self::FOUR, self::OTHER_CHANGE_ID),
            'voter set without the node' => self::answer('accepted', 2, self::THREE),
            'more than asked' => self::answer('accepted', 2, self::FOUR, with: ['message' => 'Node m4: no_majority']),
            'unfamiliar result' => self::answer('applied', 2, self::FOUR),
            'result of another kind' => self::answer('accepted', 2, self::FOUR, with: ['result' => true]),
        ] as $case => $answer) {
            yield $case => [$answer, $answer];
        }
        $wrongStatus = static fn (array $request): CommandReplyDTO =>
            new CommandReplyDTO('cid', 'pending', self::answer('accepted', 2, self::FOUR)($request)->payload);
        yield 'unfamiliar status' => [$wrongStatus, $wrongStatus];
        $short = static fn (array $request): CommandReplyDTO =>
            CommandReplyDTO::ok('cid', array_diff_key(self::answer('accepted', 2, self::FOUR)($request)->payload, ['quorumSize' => true]));
        yield 'less than asked' => [$short, $short];
        $renamed = static fn (array $request): CommandReplyDTO => CommandReplyDTO::ok('cid', [...$short($request)->payload, 'majority' => 3]);
        yield 'majority under another name' => [$renamed, $renamed];

        $unknown = self::open('unknown');
        yield 'has a vote in a voter set without it' => [self::answer('already_voter', 1, self::THREE), $unknown];
        yield 'reading told as a request' => [$unknown, self::answer('already_voter', 2, self::FOUR, self::OTHER_CHANGE_ID)];
        yield 'request told as a reading' => [self::answer('not_started', 1, self::THREE), $unknown];
        yield 'missing under another number' => [$unknown, self::answer('not_started', 2, self::FOUR, self::OTHER_CHANGE_ID)];
        yield 'missing in its own voter set' => [$unknown, self::answer('not_started', 2, self::FOUR), 2];
        yield 'moved on to the same number' => [$unknown, self::answer('stale_number', 1, self::THREE)];
        yield 'moved on to its own voter set' => [$unknown, self::answer('stale_number', 2, self::FOUR)];
    }

    /**
     * @param Closure $grant Answer to the request for a vote
     * @param Closure $reading Answer to every reading after it
     * @param int $number Number of the voter set the change starts from
     */
    #[DataProvider('unreliableAnswers')]
    public function testAnAnswerThatDoesNotFitTheRequestDecidesNothing(Closure $grant, Closure $reading, int $number = 1): void
    {
        $this->assertRun(
            [self::answer('not_started', $number, self::THREE, self::OTHER_CHANGE_ID), $grant, $reading],
            ExitCode::ERROR, '', [self::UNKNOWN, self::repeatLine('m4', $number)],
        );
        self::assertSame(30.0, $this->elapsed);
    }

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
        return "To check or finish this change: php cli.php cluster:vote:grant {$argument} --change={$number}-" . self::CHANGE_ID;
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
            ClusterVoteGrantCommand::class, ['sendCommand', 'writeToStandardError', 'commandChannelSeconds', 'pauseBeforeReading'],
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
        self::assertLessThanOrEqual(1, count(array_keys(array_column($this->requests, 0), self::NAME, true)), 'The vote is requested once');
        self::assertCount(1, array_unique(array_column(array_column($this->requests, 1), 'changeId')), 'All requests name one change');
    }
}

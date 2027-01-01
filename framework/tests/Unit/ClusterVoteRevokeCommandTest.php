<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\CliManager;
use Hilos\Core\CLI\Commands\ClusterVoteGrantCommand;
use Hilos\Core\CLI\Commands\ClusterVoteRevokeCommand;
use Hilos\Core\CLI\Commands\CommandExecutionSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The operator's command that removes the vote of a master, against a scripted daemon and a clock of its own.
 *
 * Only what a removal does in its own way: the course it shares with a grant is checked in
 * {@see ClusterVoteGrantCommandTest}.
 */
final class ClusterVoteRevokeCommandTest extends TestCase
{
    use ScriptedVoteDaemon;

    private const string COMMAND = ClusterVoteRevokeCommand::class;
    private const string NAME = 'cluster:vote:revoke';
    private const string CHANGE = '2-' . self::CHANGE_ID;
    private const array THREE = ['m1', 'm2', 'm3'];
    private const array FOUR = ['m1', 'm2', 'm3', 'm4'];

    private const string REMOVED = "Node m4: vote removed. Voter set 3: m1, m2, m3 (majority 2)\n";
    private const string NO_VOTE = "Node m4: has no vote, nothing was removed. Voter set 3: m1, m2, m3 (majority 2)\n";
    private const string UNKNOWN = 'Node m4: vote removal outcome unknown';

    public function testDatabaseFreeDaemonCommandAppearsInHelp(): void
    {
        $cli = new CliManager(['cli.php']);
        self::assertSame(ClusterVoteRevokeCommand::class, $cli->commandClasses()[self::NAME]);
        self::assertSame(CommandExecutionSite::DAEMON, $cli->executions()[self::NAME]->site);
        self::assertFalse($cli->requiresDatabase(self::NAME));
        self::assertSame(['change'], ClusterVoteRevokeCommand::OPTIONS);
        ob_start();
        try {
            self::assertSame(ExitCode::SUCCESS, $cli->run());
            self::assertMatchesRegularExpression('/Daemon Management:\n(?:  [^\n]+\n)*  cluster:vote:revoke +Remove the vote/', ob_get_contents());
        } finally {
            ob_end_clean();
        }

        $help = new ClusterVoteRevokeCommand()->getHelp();
        self::assertStringContainsString('Command: cluster:vote:revoke <nodeId> [--change=<number>-<identifier>]', $help);
        self::assertStringContainsString("php cli.php cluster:vote:revoke m4\n  " . trim(self::REMOVED), $help);
        self::assertStringContainsString('for up to 30 seconds', $help);
        self::assertMatchesRegularExpression('/Exit codes:\n  0 .+(?:\n     .+)*\n  1 .+(?:\n     .+)*\n  2 .+\n  3 .+/', $help);
        self::assertMatchesRegularExpression('/^No such name:\n  "has no vote, nothing was removed" (?:.+\n)+.*exit code 0\./m', $help);
        self::assertStringContainsString('give a vote to another master with' . "\n  cluster:vote:grant.", $help);
        self::assertStringContainsString('remove the vote of a gone voter with cluster:vote:revoke.', new ClusterVoteGrantCommand()->getHelp());
        $this->expectOutputString("\n" . $help . "\n");
        self::assertSame(ExitCode::SUCCESS, new CliManager(['cli.php', self::NAME, '--help'])->answerWithoutRunning());
    }

    public function testAVoteIsRemovedFromTheVoterSetThatWasRead(): void
    {
        $this->assertRun(
            [self::answer('not_started', 5, ['M4', ...self::THREE], self::OTHER_CHANGE_ID), self::answer('accepted', 6, self::THREE)],
            ExitCode::SUCCESS, "Node M4: vote removed. Voter set 6: m1, m2, m3 (majority 2)\n", [], nodeId: " \tM4 ",
        );

        $changeId = $this->requests[0][1]['changeId'];
        self::assertSame([
            [self::STATUS, ['nodeId' => 'M4', 'voterSetNumber' => null, 'changeId' => $changeId], null],
            [self::NAME, ['nodeId' => 'M4', 'voterSetNumber' => 5, 'changeId' => $changeId], null],
        ], $this->requests);
    }

    /** @return iterable<string, array{0: list<?Closure>, 1: list<string>, 2?: array<string, string>, 3?: string, 4?: string}> */
    public static function mastersWithoutAVote(): iterable
    {
        $current = self::answer('not_started', 3, self::THREE, self::OTHER_CHANGE_ID);
        $noVote = self::answer('not_voter', 3, self::THREE, self::OTHER_CHANGE_ID);
        $lost = [self::STATUS, self::NAME, self::STATUS, self::STATUS];
        yield 'told at once' => [[$current, $noVote], [self::STATUS, self::NAME]];
        yield 'silence' => [[$current, null, $current, $current], $lost];
        yield 'open end' => [[$current, self::open('unknown'), $current, $current], $lost];
        yield 'silence after a repeat' => [[null, $current, $current], array_slice($lost, 1), ['change' => '3-' . self::CHANGE_ID]];
        $four = self::answer('not_started', 2, self::FOUR, self::OTHER_CHANGE_ID);
        yield 'name in another case' => [
            [$four, self::answer('not_voter', 2, self::FOUR, self::OTHER_CHANGE_ID)], [self::STATUS, self::NAME], [], 'M4',
            "Node M4: has no vote, nothing was removed. Voter set 2: m1, m2, m3, m4 (majority 3)\n",
        ];
    }

    /**
     * @param list<?Closure> $ends End of each round-trip, all of them needed
     * @param list<string> $commands Commands that were sent
     * @param array<string, string> $options Parsed options
     * @param string $nodeId Node as entered
     * @param string $stdout Expected result
     */
    #[DataProvider('mastersWithoutAVote')]
    public function testAMasterWithoutAVoteIsASuccessThatRemovesNothing(
        array $ends, array $commands, array $options = [], string $nodeId = 'm4', string $stdout = self::NO_VOTE,
    ): void {
        $this->assertRun($ends, ExitCode::SUCCESS, $stdout, [], $options, $nodeId);
        self::assertSame($commands, array_column($this->requests, 0));
    }

    public function testARefusalIsPrintedWithItsReasonEvenWhenTheMasterHasNoVote(): void
    {
        $leads = 'Node m1: acting_leader (voter set 2: m1, m2, m3, m4; majority 3). It leads the cluster now.';
        $this->assertRun(
            [self::answer('not_started', 2, self::FOUR, self::OTHER_CHANGE_ID), self::refusal($leads)],
            ExitCode::ERROR, '', ["Refused: {$leads}"], nodeId: 'm1',
        );
        self::assertSame([self::STATUS, self::NAME], array_column($this->requests, 0), 'The refused change is not read');

        // Another change is on its way, and it can be the one that gives this master its vote.
        $current = self::answer('not_started', 3, self::THREE, self::OTHER_CHANGE_ID);
        $inFlight = 'Node m4: change_in_flight. Another change is on its way. Repeat the command after it ends.';
        $this->requests = [];
        $this->assertRun([$current, self::refusal($inFlight)], ExitCode::ERROR, '', ["Refused: {$inFlight}"]);
        self::assertSame([self::STATUS, self::NAME], array_column($this->requests, 0));

        $this->requests = [];
        $options = ['change' => '3-' . self::CHANGE_ID];
        $this->assertRun([self::refusal($inFlight), $current, $current], ExitCode::ERROR, '', ["Refused: {$inFlight}"], $options);
        self::assertSame([self::NAME, self::STATUS, self::STATUS], array_column($this->requests, 0), 'A repeat is read before its refusal is told');
    }

    public function testALostAnswerIsReadAsRemovedOrNotRemoved(): void
    {
        $current = self::answer('not_started', 2, self::FOUR, self::OTHER_CHANGE_ID);
        $this->assertRun([$current, null, self::answer('accepted', 3, self::THREE)], ExitCode::SUCCESS, self::REMOVED, []);
        self::assertSame([self::STATUS, self::NAME, self::STATUS], array_column($this->requests, 0));

        $this->requests = [];
        $this->assertRun([$current, null, $current, $current], ExitCode::ERROR, null, [
            'Node m4: vote not removed. Voter set 2: m1, m2, m3, m4 (majority 3).'
                . ' The reason did not reach this command, repeat it to see the reason.',
            self::repeatLine('m4', 2),
        ]);
        self::assertSame([self::STATUS, self::NAME, self::STATUS, self::STATUS], array_column($this->requests, 0));
    }

    public function testASilentDaemonLeavesTheRemovalUnrequestedOrUnknown(): void
    {
        $this->assertRun([null], ExitCode::ERROR, '', [
            'The daemon did not answer cluster:vote:status within 15s', 'Node m4: the voter set could not be read, no removal was requested',
        ]);
        self::assertSame([self::STATUS], array_column($this->requests, 0));

        $this->requests = [];
        $this->elapsed = 0.0;
        $this->assertRun([self::answer('not_started', 2, self::FOUR, self::OTHER_CHANGE_ID), null], ExitCode::ERROR, '', [
            'The daemon did not answer cluster:vote:revoke within 15s', self::UNKNOWN,
            'To check or finish this change: php cli.php cluster:vote:revoke m4 --change=' . self::CHANGE,
        ]);
        self::assertSame(15.0 + 30.0, $this->elapsed);
    }

    public function testARepeatedRemovalTellsWhetherTheMasterIsStillAVoter(): void
    {
        $options = ['change' => self::CHANGE];
        $this->assertRun(
            [self::answer('accepted', 3, self::THREE)], ExitCode::SUCCESS,
            'Node m4: change ' . self::CHANGE . " is accepted. Voter set 3: m1, m2, m3 (majority 2)\n", [], $options,
        );
        self::assertSame([[self::NAME, ['nodeId' => 'm4', 'voterSetNumber' => 2, 'changeId' => self::CHANGE_ID], null]], $this->requests);

        $this->requests = [];
        $this->assertRun([self::answer('accepted', 3, self::THREE)], ExitCode::ERROR, null, [
            'Node m3: change ' . self::CHANGE . ' is accepted, but this node is still in voter set 3: m1, m2, m3 (majority 2)',
        ], $options, 'm3');
        self::assertCount(1, $this->requests);
    }

    /** @return iterable<string, array{Closure, Closure}> Answers to the request and to every reading */
    public static function answersWithTheMasterAmongTheVoters(): iterable
    {
        $unknown = self::open('unknown');
        $accepted = self::answer('accepted', 3, self::FOUR);
        yield 'removed' => [$accepted, $unknown];
        yield 'removed, in a reading' => [$unknown, $accepted];
        yield 'has no vote' => [self::answer('not_voter', 2, self::FOUR, self::OTHER_CHANGE_ID), $unknown];
        yield 'has a vote, as a grant is told' => [self::answer('already_voter', 2, self::FOUR, self::OTHER_CHANGE_ID), $unknown];
    }

    /**
     * @param Closure $removal Answer to the request
     * @param Closure $reading Answer to every reading after it
     */
    #[DataProvider('answersWithTheMasterAmongTheVoters')]
    public function testAnAnswerThatKeepsTheMasterAmongTheVotersIsNoSuccess(Closure $removal, Closure $reading): void
    {
        $this->assertRun(
            [self::answer('not_started', 2, self::FOUR, self::OTHER_CHANGE_ID), $removal, $reading],
            ExitCode::ERROR, '', [self::UNKNOWN, self::repeatLine('m4', 2)],
        );
        self::assertSame(30.0, $this->elapsed);
    }
}

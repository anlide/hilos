<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\ClusterVoteGrantCommand;
use Hilos\Socket\Client\CommandClient;
use PHPUnit\Framework\TestCase;

/**
 * An operator gives a master a vote through the command port of any node (HIL-2792).
 *
 * Masters A, B and C vote and A leads in term 2, D is a master without a vote, and the worker keeps no voter
 * file and only knows who leads. Real peer servers and voter files over scripted links; every command enters
 * through a real {@see CommandClient}, and in the first case {@see ClusterVoteGrantCommand} itself sends it.
 * Time is virtual: it moves only when the test gives the masters a turn.
 */
final class VoterGrantNetworkTest extends TestCase
{
    use ScriptedVoterCommands;

    private const string GRANT_D = 'd00000000000000d';
    private const string GRANT_E = 'e00000000000000e';

    /** Virtual seconds after which masters without a leader have certainly elected another one */
    private const float ELECTION = 4.0;

    protected function setUp(): void
    {
        $this->openNetwork();
    }

    protected function tearDown(): void
    {
        $this->closeCommandPorts();
        $this->closeNetwork();
    }

    public function testAVoteAskedForOnAWorkerIsGivenByTheLeaderAndSavedByAllFourMasters(): void
    {
        $this->leadWithCandidate();
        $kept = $this->state('a')->record;
        $exchanges = [];
        $command = $this->commandOn(ClusterVoteGrantCommand::class, 'worker', $exchanges);

        // The nodes log to the same output, so the result is looked for as a line of its own.
        $this->expectOutputRegex('/^Node d: vote granted\. Voter set 2: a, b, c, d \(majority 3\)$/m');
        self::assertSame(ExitCode::SUCCESS, $command->execute([], ['d']));

        $changeId = $exchanges[0][0]->payload['changeId'];
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), $changeId);
        self::assertEquals([
            [$this->statusRequest('d', null, $changeId), $this->answer('d', 'not_started', $kept, 2)],
            [$this->grantRequest('d', 1, $changeId), $this->answer('d', 'accepted', $written, 3)],
        ], $exchanges);
        $this->assertSavedByAll($written);
        foreach (['a', 'b', 'c', 'd'] as $node) {
            self::assertSame(3, $this->coordinator($node)->quorumSize(), "Threshold of {$node}");
            self::assertSame('a', $this->coordinator($node)->leaderId(), "Leader of {$node}");
        }
        self::assertTrue($this->coordinator('d')->hasVote());
    }

    public function testARepeatIsToldOfTheSameVoteAndChangesNothing(): void
    {
        $this->leadWithCandidate();
        $written = $this->giveVoteToD();

        $accepted = $this->answer('d', 'accepted', $written, 3);
        self::assertEquals($accepted, $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)), 'The same command again');
        self::assertEquals(
            $accepted,
            $this->ask('b', $this->grantRequest('d', 2, self::GRANT_D)),
            'The identifier is compared before the number',
        );
        self::assertEquals(
            $this->answer('d', 'already_voter', $written, 3),
            $this->ask('worker', $this->grantRequest('d', 2, self::GRANT_E)),
            'A new command for a master that has its vote',
        );
        self::assertEquals(
            $this->answer('a', 'already_voter', $written, 3),
            $this->ask('worker', $this->grantRequest('a', 2, self::GRANT_E)),
            'The leader has a vote too, though it holds no link to itself',
        );
        $this->pass(0.5);
        $this->assertSavedByAll($written);
    }

    public function testACandidateThatIsNotReadyOrMissesALinkIsRefusedWithTheVoterSetThatStays(): void
    {
        $this->lead();
        $this->addCandidate('d', 'a', 'b');
        $record = $this->state('a')->record;

        self::assertEquals(
            $this->refusal('Node worker: candidate_not_ready (voter set 1: a, b, c; majority 2). It must run as a master, have a working link'
                . ' to the leader and have saved this voter set. Check its role, link and log, then repeat the command.'),
            $this->ask('worker', $this->grantRequest('worker', 1, self::GRANT_E)),
        );
        self::assertEquals(
            $this->refusal('Node d: candidate_not_linked (voter set 1: a, b, c; majority 2). It has no link to c. Restore these links.'
                . ' The vote of a voter that is gone has to be removed first with cluster:vote:revoke.'),
            $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)),
        );
        $this->pass(0.5);
        self::assertEquals($record, $this->state('a')->record);

        $this->connect('c', 'd');
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        $this->pass(0.5);
        self::assertSame('accepted', $read()[0]->payload['result'], 'The refused command had started nothing, so the same one goes through');
    }

    public function testASecondChangeIsRefusedWithoutAVoterSetWhileTheFirstOneIsOnItsWay(): void
    {
        $this->leadWithCandidate();
        $before = $this->state('a')->record;
        $inFlight = $this->answer('d', 'in_flight', null, null);
        $another = ': change_in_flight. Another change is on its way. Repeat the command after it ends.';

        // The candidate is being asked, and the voter set of before still stands.
        $this->pipe('a', 'd')->hold('d');
        $first = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        self::assertEquals($this->refusal('Node e' . $another), $this->ask('b', $this->grantRequest('e', 1, self::GRANT_E)));
        self::assertEquals($inFlight, $this->ask('b', $this->grantRequest('d', 1, self::GRANT_D)));
        self::assertEquals($inFlight, $this->ask('b', $this->statusRequest('d', 1, self::GRANT_D)));
        self::assertEquals($this->answer('e', 'not_started', $before, 2), $this->ask('b', $this->statusRequest('e', null, self::GRANT_E)));
        self::assertEquals($before, $this->state('a')->record);

        // The record is written, and the next leader could still cancel it.
        $this->pipe('a', 'd')->release('d');
        $this->network->run();
        self::assertSame(2, $this->state('a')->record->number, 'Precondition: the record of the change is on disk');
        self::assertEquals($this->refusal('Node e' . $another), $this->ask('b', $this->grantRequest('e', 2, self::GRANT_E)));
        self::assertEquals($this->refusal('Node e' . $another), $this->ask('b', $this->statusRequest('e', null, self::GRANT_E)));
        self::assertEquals($inFlight, $this->ask('b', $this->grantRequest('d', 1, self::GRANT_D)));
        self::assertEquals($inFlight, $this->ask('b', $this->statusRequest('d', 1, self::GRANT_D)));
        self::assertSame([], $first(), 'The first caller still waits for its own answer');

        $this->pass(0.5);
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        self::assertEquals([$this->answer('d', 'accepted', $written, 3)], $first());
    }

    public function testAnAnswerLostOnTheWayIsUnknownAndReadByTheSameIdentifier(): void
    {
        $this->leadWithCandidate();
        $this->pipe('a', 'worker')->hold('a');
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        $this->pass(0.5);
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        $this->assertSavedByAll($written);
        self::assertSame([], $read());

        $this->pipe('a', 'worker')->cut();
        $this->network->run();
        $this->network->outlast('worker', 'a');
        $this->network->run();
        self::assertEquals([$this->answer('d', 'unknown', null, null)], $read());

        $this->connect('worker', 'a');
        self::assertEquals($this->answer('d', 'accepted', $written, 3), $this->ask('worker', $this->statusRequest('d', 1, self::GRANT_D)));
        $this->assertSavedByAll($written);
    }

    public function testANextLeaderThatHasTheRecordReportsTheChangeOfTheFormerOneAsAccepted(): void
    {
        $this->leadWithCandidate();
        foreach (['b', 'c'] as $node) {
            $this->connect('worker', $node);
        }
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        self::assertSame([2, 2, 2, 2], $this->savedNumbers(), 'Precondition: the record has reached the others with the state of A');
        self::assertSame([], $read(), 'Precondition: A has not asked anybody yet, so nothing is accepted');

        $this->loseA();
        self::assertEquals([$this->answer('d', 'unknown', null, null)], $read());
        $this->pass(self::ELECTION);

        $leader = $this->coordinator('b')->leaderId();
        self::assertNotNull($leader);
        $completed = new VoterSetRecord($this->coordinator($leader)->term(), 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        self::assertGreaterThan(2, $completed->term, 'The next leader has written the record in its own term');
        self::assertEquals($this->answer('d', 'accepted', $completed, 3), $this->ask('worker', $this->statusRequest('d', 1, self::GRANT_D)));
    }

    public function testANextLeaderWithoutTheRecordReportsTheChangeAsNotStartedAndARepeatAppliesItOnce(): void
    {
        $this->leadWithCandidate();
        foreach (['b', 'c'] as $node) {
            $this->connect('worker', $node);
        }
        $this->pipe('a', 'd')->hold('d');
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        foreach (['b', 'c', 'd'] as $node) {
            $this->pipe('a', $node)->hold('a');
        }
        $this->pipe('a', 'd')->release('d');
        $this->network->run();
        self::assertSame([2, 1, 1, 1], $this->savedNumbers(), 'Precondition: only A has the record of the change');

        $this->loseA();
        self::assertEquals([$this->answer('d', 'unknown', null, null)], $read());
        $this->pass(self::ELECTION);

        $leader = $this->coordinator('b')->leaderId();
        self::assertNotNull($leader);
        $term = $this->coordinator($leader)->term();
        $kept = new VoterSetRecord($term, 1, $this->pairs('a', 'b', 'c'), null);
        self::assertEquals($this->answer('d', 'not_started', $kept, 2), $this->ask('worker', $this->statusRequest('d', 1, self::GRANT_D)));

        $this->bringBack('a', 'b', 'c', 'd');
        $this->pass(0.5);
        self::assertEquals($kept, $this->state('a')->record, 'A gives up the record that only it had');
        $repeat = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        $this->pass(0.5);
        $written = new VoterSetRecord($term, 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        self::assertEquals([$this->answer('d', 'accepted', $written, 3)], $repeat());
        self::assertEquals($this->answer('d', 'accepted', $written, 3), $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)));
        $this->assertSavedByAll($written);
    }

    public function testACommandFromAFormerNumberIsToldTheCurrentVoterSet(): void
    {
        $this->leadWithCandidate();
        $written = $this->giveVoteToD();

        self::assertEquals(
            $this->answer('e', 'stale_number', $written, 3),
            $this->ask('worker', $this->statusRequest('e', 1, self::GRANT_E)),
            'A reading answers with the voter set a new command starts from',
        );
        self::assertEquals($this->answer('e', 'not_started', $written, 3), $this->ask('worker', $this->statusRequest('e', null, self::GRANT_E)));
        self::assertEquals(
            $this->refusal('Node e: stale_number (voter set 2: a, b, c, d; majority 3). The voter set has changed since this command was given.'),
            $this->ask('worker', $this->grantRequest('e', 1, self::GRANT_E)),
        );
        $this->assertSavedByAll($written);
    }

    public function testAVoterWithoutALinkAndAVoterWithANewFileAreRefusedForDifferentReasons(): void
    {
        $this->lead();
        $record = $this->state('a')->record;
        $this->running = ['a', 'b'];
        $this->network->restart('c');
        $this->network->run();

        self::assertEquals(
            $this->refusal('Node c: voter_unavailable (voter set 1: a, b, c; majority 2). It is in the voter set, but the leader has no working'
                . ' voter link to it. Check its role, link and log.'),
            $this->ask('worker', $this->grantRequest('c', 1, self::GRANT_E)),
        );
        self::assertEquals(
            $this->refusal('Node d: no_majority (voter set 1: a, b, c; majority 2). Too few voters of the new set are linked to the leader.'
                . ' Restore their links, or first remove the vote of a voter that is gone with cluster:vote:revoke.'),
            $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)),
            'With C away A and B would be too few for a set of four',
        );

        $former = $this->pairs('c');
        unlink($this->directory . '/c/' . VoterSetStore::FILE_NAME);
        $this->bringBack('c', 'a', 'b');
        $this->pass(0.5);
        self::assertNotEquals($former, $this->pairs('c'), 'Precondition: C has a new voter file');
        self::assertEquals(
            $this->refusal('Node c: voter_file_replaced (voter set 1: a, b, c; majority 2). Its vote belongs to its former voter file.'
                . ' Remove that vote first with cluster:vote:revoke, then repeat the command.'),
            $this->ask('worker', $this->grantRequest('c', 1, self::GRANT_E)),
        );
        self::assertEquals($record, $this->state('a')->record);
    }

    /** @return VoterSetRecord Accepted record that gives D its vote */
    private function giveVoteToD(): VoterSetRecord
    {
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        $this->pass(0.5);
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        self::assertEquals([$this->answer('d', 'accepted', $written, 3)], $read());
        return $written;
    }

    /** The process of A dies with its links, and nobody waits for its session any longer. */
    private function loseA(): void
    {
        $this->running = array_values(array_diff($this->running, ['a']));
        $this->network->restart('a');
        $this->network->run();
        $this->network->outlast('worker', 'a');
        $this->network->run();
    }

    /** @return list<int> Numbers of the records A, B, C and D have on disk */
    private function savedNumbers(): array
    {
        return array_map(fn (string $node): int => $this->state($node)->record->number, ['a', 'b', 'c', 'd']);
    }

    private function assertSavedByAll(VoterSetRecord $record): void
    {
        $this->assertSavedBy(['a', 'b', 'c', 'd'], $record);
    }
}

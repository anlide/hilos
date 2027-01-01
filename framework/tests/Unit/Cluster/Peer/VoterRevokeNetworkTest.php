<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\ClusterVoteRevokeCommand;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use PHPUnit\Framework\TestCase;

/**
 * An operator removes the vote of a master through the command port of any node (HIL-2793).
 *
 * Masters A, B and C vote and A leads in term 2. Real peer servers and voter files over scripted links; every
 * command enters through a real {@see CommandClient}, and its answer comes back over the link to the leader. In
 * the first case {@see ClusterVoteRevokeCommand} itself sends it.
 */
final class VoterRevokeNetworkTest extends TestCase
{
    use ScriptedVoterCommands;

    private const string REVOKE_A = 'a00000000000000a';
    private const string REVOKE_B = 'b00000000000000b';
    private const string REVOKE_C = 'c00000000000000c';
    private const string GRANT_C = 'c00000000000001c';
    private const string GRANT_D = 'd00000000000000d';

    protected function setUp(): void
    {
        $this->openNetwork();
    }

    protected function tearDown(): void
    {
        $this->closeCommandPorts();
        $this->closeNetwork();
    }

    public function testAMasterThatLosesItsVoteWhileItWaitsOnItsOwnPortIsToldTheVoterSetWithoutIt(): void
    {
        $this->lead();
        $before = $this->state('a')->record;
        $kept = $this->pairs('a', 'b');
        $exchanges = [];
        $command = $this->commandOn(ClusterVoteRevokeCommand::class, 'c', $exchanges);

        // The nodes log to the same output, so the result is looked for as a line of its own.
        $this->expectOutputRegex('/^Node c: vote removed\. Voter set 2: a, b \(majority 2\)$/m');
        self::assertSame(ExitCode::SUCCESS, $command->execute([], ['c']));

        $changeId = $exchanges[0][0]->payload['changeId'];
        $written = new VoterSetRecord(2, 2, $kept, $changeId);
        self::assertEquals([
            [$this->statusRequest('c', null, $changeId), $this->answer('c', 'not_started', $before, 2)],
            [$this->revokeRequest('c', 1, $changeId), $this->answer('c', 'accepted', $written, 2)],
        ], $exchanges);
        $this->assertSavedBy(self::INITIAL, $written);
        self::assertSame([true, true, false], array_map(fn (string $node): bool => $this->coordinator($node)->hasVote(), self::INITIAL));
        foreach (self::INITIAL as $node) {
            self::assertSame('a', $this->coordinator($node)->leaderId(), "Leader of {$node}");
            self::assertTrue($this->coordinator($node)->hasQuorum(), "Majority seen by {$node}");
        }
    }

    public function testTheLeaderAndTheLastVoterKeepTheirVotes(): void
    {
        $this->lead();
        $before = $this->state('a')->record;
        self::assertEquals(
            $this->refusal('Node a: acting_leader (voter set 1: a, b, c; majority 2). It leads the cluster now, and a leader does not remove its'
                . ' own vote. While the other voters have a majority without it, restart its daemon so that another master takes the lead,'
                . ' then repeat the command.'),
            $this->ask('worker', $this->revokeRequest('a', 1, self::REVOKE_A)),
        );
        $this->pass(0.5);
        $this->assertSavedBy(self::INITIAL, $before);

        $this->assertAccepted($this->revokeRequest('c', 1, self::REVOKE_C), new VoterSetRecord(2, 2, $this->pairs('a', 'b'), self::REVOKE_C), 2);
        $single = new VoterSetRecord(2, 3, $this->pairs('a'), self::REVOKE_B);
        $this->assertAccepted($this->revokeRequest('b', 2, self::REVOKE_B), $single, 1);
        self::assertEquals(
            $this->refusal('Node a: last_vote (voter set 3: a; majority 1). It is the only voter. Give a vote to another master first.'),
            $this->ask('worker', $this->revokeRequest('a', 3, self::REVOKE_A)),
        );
        $this->pass(0.5);
        $this->assertSavedBy(self::INITIAL, $single);
        self::assertTrue($this->coordinator('a')->amLeader());
    }

    public function testARepeatIsToldOfTheSameRemovalAndANewCommandFindsNoVoteToRemove(): void
    {
        $this->lead();
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b'), self::REVOKE_C);
        $this->assertAccepted($this->revokeRequest('c', 1, self::REVOKE_C), $written, 2);

        $accepted = $this->answer('c', 'accepted', $written, 2);
        self::assertEquals($accepted, $this->ask('worker', $this->revokeRequest('c', 1, self::REVOKE_C)), 'The same command again');
        self::assertEquals($accepted, $this->ask('b', $this->revokeRequest('c', 2, self::REVOKE_C)), 'The identifier is compared before the number');
        self::assertEquals($accepted, $this->ask('c', $this->statusRequest('c', 1, self::REVOKE_C)), 'The change read by its identifier');
        self::assertEquals(
            $this->answer('c', 'not_voter', $written, 2),
            $this->ask('worker', $this->revokeRequest('c', 2, self::REVOKE_B)),
            'A new command for a master that has no vote',
        );
        $this->pass(0.5);
        $this->assertSavedBy(self::INITIAL, $written);
    }

    public function testWithAVoterGoneOnlyItsOwnVoteCanBeRemovedAndThenANewMasterGetsOne(): void
    {
        $this->leadWithCandidate();
        $before = $this->state('a')->record;
        $this->running = ['a', 'b', 'd'];
        $this->network->restart('c');
        $this->network->run();

        self::assertEquals(
            $this->refusal('Node b: no_majority (voter set 1: a, b, c; majority 2). Too few voters of the new set are linked to the leader.'
                . ' Restore their links, or first remove the vote of a voter that is gone with cluster:vote:revoke.'),
            $this->ask('worker', $this->revokeRequest('b', 1, self::REVOKE_B)),
        );
        self::assertEquals(
            $this->refusal('Node d: candidate_not_linked (voter set 1: a, b, c; majority 2). It has no link to c. Restore these links.'
                . ' The vote of a voter that is gone has to be removed first with cluster:vote:revoke.'),
            $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)),
        );
        $this->pass(0.5);
        $this->assertSavedBy(['a', 'b', 'd'], $before);

        $without = new VoterSetRecord(2, 2, $this->pairs('a', 'b'), self::REVOKE_C);
        $this->assertAccepted($this->revokeRequest('c', 1, self::REVOKE_C), $without, 2);
        $with = new VoterSetRecord(2, 3, $this->pairs('a', 'b', 'd'), self::GRANT_D);
        $this->assertAccepted($this->grantRequest('d', 2, self::GRANT_D), $with, 2);
        $this->assertSavedBy(['a', 'b', 'd'], $with);
        self::assertTrue($this->coordinator('d')->hasVote());
    }

    public function testAMasterThatCameBackWithANewFileGetsItsVoteAfterTheFormerOneIsRemoved(): void
    {
        $this->lead();
        $kept = $this->pairs('a', 'b');
        $former = $this->pairs('c');
        $this->running = ['a', 'b'];
        $this->network->restart('c');
        unlink($this->directory . '/c/' . VoterSetStore::FILE_NAME);
        $this->bringBack('c', 'a', 'b');
        $this->pass(0.5);
        $replaced = $this->pairs('c');
        self::assertNotEquals($former, $replaced, 'Precondition: C has a new voter file');
        self::assertFalse($this->coordinator('c')->hasVote(), 'Precondition: the vote belongs to the former file');

        $this->assertAccepted($this->revokeRequest('c', 1, self::REVOKE_C), new VoterSetRecord(2, 2, $kept, self::REVOKE_C), 2);
        $written = new VoterSetRecord(2, 3, [...$kept, ...$replaced], self::GRANT_C);
        $this->assertAccepted($this->grantRequest('c', 2, self::GRANT_C), $written, 2);
        $this->assertSavedBy(self::INITIAL, $written);
        self::assertTrue($this->coordinator('c')->hasVote());
    }

    /**
     * @param CommandRequestDTO $request Change asked for on the worker, which has no vote of its own
     * @param VoterSetRecord $written Record the leader has to write for it
     * @param int $quorumSize Majority threshold of that record
     */
    private function assertAccepted(CommandRequestDTO $request, VoterSetRecord $written, int $quorumSize): void
    {
        $read = $this->send('worker', $request);
        $this->pass(0.5);
        self::assertEquals([$this->answer($request->payload['nodeId'], 'accepted', $written, $quorumSize)], $read());
        self::assertEquals($written, $this->state('a')->record);
    }
}

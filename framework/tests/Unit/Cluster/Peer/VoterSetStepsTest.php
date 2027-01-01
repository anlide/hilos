<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Consensus\VoterChangeRefusal;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * One fault after every step of two changes of the voter set, on the real peer servers of {@see VoterSetScenario},
 * which checks after every turn what the protocol promises. A stand cannot place a fault between a save and its answer.
 */
final class VoterSetStepsTest extends TestCase
{
    private const array JOURNEYS = ['3-4-3' => false, '3-2-3' => true];

    private ?VoterSetScenario $scenario = null;

    protected function tearDown(): void
    {
        $this->scenario?->close();
    }

    /**
     * @param bool $fileLost Journey: C gets its vote back with a new file, or D has a vote for a while
     * @param int $after Number of the step the fault follows
     * @param string $step What that step did when nothing failed
     * @param string $fault What happens after it
     */
    #[DataProvider('faults')]
    public function testOneFaultAfterAnyStepEndsWithOneLeaderAndOneRecord(bool $fileLost, int $after, string $step, string $fault): void
    {
        $this->open($fileLost)->play($after, $fault);
        self::assertSame($step, $this->scenario->points[$after]['step'], 'The fault followed the step it is named after');
        $this->assertBothChangesCarriedOutOnce();
    }

    /** @return iterable<string, array{bool, int, string, string}> Every step of a play without a fault, with every fault that can follow it */
    public static function faults(): iterable
    {
        foreach (self::JOURNEYS as $journey => $fileLost) {
            foreach (self::steps($fileLost) as $number => ['step' => $step, 'peers' => $peers, 'given' => $given]) {
                $faults = [
                    VoterSetScenario::LEADER_RESTARTS, VoterSetScenario::LEADER_IS_GONE,
                    ...array_map(static fn (string $peer): string => VoterSetScenario::LINK_IS_CUT . $peer, $peers),
                    ...($given ? [VoterSetScenario::COMMAND_IS_REPEATED] : []),
                ];
                foreach ($faults as $fault) {
                    yield "{$journey}, step {$number}, {$step}: {$fault}" => [$fileLost, $number, $step, $fault];
                }
            }
        }
    }

    /**
     * The steps come from a play, so this is what keeps them from running dry: every master saves both changes, each
     * one the leader asks to save a change hears the request and the leader hears its answer, and faults come before
     * the save of the leader, between the saves and the acceptance, and after the acceptance.
     *
     * @param bool $fileLost Journey
     * @param list<array{list<string>, list<string>}> $order For each change, who has saved it before it is accepted and who after, in order
     * @param list<array{list<string>, list<string>}> $asked For each change, who hears the request about its record and whose answer
     *     the leader hears until it writes the next one, in order
     */
    #[TestWith([false, [[['a', 'd', 'b'], ['c']], [['a', 'd', 'b'], ['c']]],
        [[['d', 'b', 'c'], ['d', 'b', 'c']], [['d', 'b', 'c'], ['d', 'b', 'c']]]], '3-4-3')]
    // C is asked about set 2 twice: to save it, and for its state before it gets its vote back. That last answer writes set 3.
    #[TestWith([true, [[['a', 'c', 'b'], []], [['a', 'c'], ['b']]],
        [[['c', 'b', 'c'], ['c', 'b']], [['c', 'b'], ['c', 'b']]]], '3-2-3')]
    public function testTheStepsStandOnBothSidesOfEverySaveAndEveryAcceptance(bool $fileLost, array $order, array $asked): void
    {
        $steps = self::steps($fileLost);
        $known = array_column($steps, 'accepted');
        $lines = array_column($steps, 'step');
        foreach ($order as $change => $expected) {
            $number = $change + 2;
            $saved = [[], []];
            $first = null;
            foreach ($steps as $at => $step) {
                if (str_contains($step['step'], " and saves set {$number} of term 2")) {
                    $first ??= $at;
                    $saved[$known[$at] - $change][] = $step['step'][0];
                }
            }
            self::assertSame($expected, $saved, "Saves of set {$number}");
            $next = array_find_key($lines, static fn (string $line): bool => str_contains($line, ' and saves set ' . ($number + 1) . ' of term 2'));
            $between = array_slice($lines, $first + 1, $next === null ? null : $next - $first - 1);
            self::assertSame($asked[$change], [
                array_values(preg_filter('/^(.) hears the request to save the record from a.*/', '$1', $between)),
                array_values(preg_filter('/^a hears the answer about the record from (.).*/', '$1', $between)),
            ], "Requests and answers about set {$number}");
            self::assertSame($change, $known[$first - 1], 'A step before the leader has saved');
            self::assertContains($change + 1, $known, 'A step after the acceptance');
        }
        if (!$fileLost) {
            $texts = implode("\n", $lines);
            foreach (['a hears the answer to the poll from b and saves set 1 of term 1 and its vote for a in term 2',
                'b hears the request for a vote from a and saves set 1 of term 1 and its vote for a in term 2',
                'a hears the vote from b and saves set 1 of term 2'] as $election) {
                self::assertStringContainsString($election, $texts);
            }
        }
    }

    public function testALateAnswerAboutTheFirstChangeDoesNotAcceptTheSecond(): void
    {
        $scenario = $this->open(false);
        $scenario->begin();
        $scenario->delay('c', 'a');
        $scenario->give();
        $scenario->settle();
        self::assertSame(1, $scenario->accepted, 'A, B and D have saved the vote of D');

        $scenario->delay('b', 'a');
        $scenario->delay('d', 'a');
        $scenario->give();
        $scenario->settle();
        $a = $scenario->masters()['a'];
        self::assertSame(3, $a->voterRecord()->number);
        self::assertSame(['a'], $a->confirmedVoterIds());
        $late = $this->hear('c', 'a', PeerRequestOutcomeDTO::MESSAGE_TYPE);
        self::assertSame(2, $late->reply->recordNumber, 'C answers about the change before');
        self::assertSame(['a'], $a->confirmedVoterIds());
        self::assertSame(1, $scenario->accepted);

        $scenario->finish();
        $this->assertBothChangesCarriedOutOnce();
    }

    /** @param bool $changed Whether the voter set has changed since that vote, or only the term */
    #[TestWith([true], 'after another voter set')]
    #[TestWith([false], 'on the same record')]
    public function testALateVoteIsNotCountedInALaterCampaign(bool $changed): void
    {
        $scenario = $this->open(false);
        $scenario->assemble();
        $b = $scenario->masters()['b'];
        $scenario->delay('b', 'a');
        $scenario->pass(1.0);
        $scenario->turn('b');
        $scenario->settle(static fn (): bool => $b->consensusRole() === ConsensusRole::Candidate);
        $scenario->delay('c', 'b');
        $scenario->settle();
        self::assertSame('b', $scenario->saved('c')->votedFor->nodeId, 'C has voted for B, and the vote is on its way');
        self::assertSame(2, $b->term());

        if ($changed) {
            // A hears from C of term 2, wins the next one and gives D a vote. Then it starts anew, and only B knows that at once.
            $scenario->turn('a');
            $scenario->settle();
            $scenario->pass(1.0);
            $scenario->turn('a');
            $scenario->settle();
            self::assertSame(['a'], $scenario->leading());
            $scenario->give();
            $scenario->settle();
            self::assertSame(1, $scenario->accepted);
            self::assertSame(2, $b->voterRecord()->number);
            $scenario->delay('a', 'c', 'd');
            $scenario->restart('a');
            $scenario->join('a');
        } else {
            // What B asked of A is lost with their link, so B finds no majority and asks again.
            $scenario->cut('a', 'b');
            $scenario->connect('a', 'b');
            $scenario->hearAgain('b', 'a');
            $scenario->settle();
            $scenario->pass(1.0);
            $scenario->turn('b');
        }
        $scenario->hearAgain('b', 'a');
        $term = $b->term();
        $scenario->settle(static fn (): bool => $b->consensusRole() === ConsensusRole::Candidate && $b->term() > $term);
        self::assertSame(ConsensusRole::Candidate, $b->consensusRole());
        // Nothing more arrives from A, and what D can give makes no majority.
        $scenario->delay('a', 'b');
        $scenario->settle();

        $late = $this->hear('c', 'b', PeerVoteReplyDTO::MESSAGE_TYPE);
        self::assertEquals([true, VoteStage::Election, 2], [$late->voteGranted, $late->stage, $late->askedTerm]);
        self::assertSame(ConsensusRole::Candidate, $b->consensusRole(), 'With the old vote B would have a majority');
        self::assertSame([], $scenario->leading());

        $scenario->finish();
        $this->assertBothChangesCarriedOutOnce();
    }

    public function testOfTwoCandidatesOfOneTermTheLoserGivesUpAtTheFirstRecordOfTheWinner(): void
    {
        $scenario = $this->open(false);
        $scenario->assemble();
        ['a' => $a, 'b' => $b] = $scenario->masters();
        // D would tell each of the term of the other.
        $scenario->delay('a', 'b', 'c', 'd');
        $scenario->delay('b', 'a', 'c', 'd');
        $scenario->pass(1.0);
        foreach (['a', 'b'] as $node) {
            $scenario->turn($node);
            $this->hear($node, 'c', PeerRequestVoteDTO::MESSAGE_TYPE);
        }
        $scenario->settle();
        foreach ([$a, $b] as $candidate) {
            self::assertSame([ConsensusRole::Candidate, 2], [$candidate->consensusRole(), $candidate->term()]);
        }

        foreach (['a', 'b'] as $node) {
            $request = $this->hear($node, 'c', PeerRequestVoteDTO::MESSAGE_TYPE);
            self::assertEquals([$node, VoteStage::Election, 2], [$request->candidateId, $request->stage, $request->term]);
            self::assertSame('a', $scenario->saved('c')->votedFor->nodeId, 'C has one vote in the term');
        }
        $scenario->settle();
        self::assertTrue($a->amLeader());
        self::assertSame(ConsensusRole::Candidate, $b->consensusRole());

        while ($b->voterRecord()->term < 2) {
            self::assertNotNull($scenario->deliver('a', 'b'));
        }
        self::assertSame([ConsensusRole::Follower, 2], [$b->consensusRole(), $b->term()], 'B has not heard a heartbeat of A yet');
        self::assertSame('b', $scenario->saved('b')->votedFor->nodeId, 'The vote B gave itself stays spent');
        self::assertNull($b->leaderId());

        $scenario->finish();
        self::assertSame(['a'], $scenario->leading());
        self::assertSame(2, $a->term());
        $this->assertBothChangesCarriedOutOnce();
    }

    public function testAMasterThatMissedAnAcceptedChangeWinsNoVoteEvenWhenTheAnswersOvertakeTheRecord(): void
    {
        $scenario = $this->open(false);
        $scenario->begin();
        foreach (['a', 'b', 'd'] as $node) {
            $scenario->delay($node, 'c');
        }
        $scenario->give();
        $scenario->settle();
        self::assertSame(1, $scenario->accepted);
        $c = $scenario->masters()['c'];
        self::assertSame(1, $c->voterRecord()->number, 'C still lives by the voter set of three');

        $scenario->loseA();
        $scenario->pass(1.0);
        $scenario->turn('c');
        $scenario->settle();
        $answer = $scenario->deliver('b', 'c', PeerVoteReplyDTO::MESSAGE_TYPE);
        self::assertEquals([VoteStage::Poll, false], [PeerDTO::fromWire($answer)->stage, PeerDTO::fromWire($answer)->voteGranted]);
        self::assertSame([2, ConsensusRole::Follower], [$c->term(), $c->consensusRole()]);

        $scenario->finish();
        $this->assertBothChangesCarriedOutOnce();
    }

    public function testALeaderNobodyHeardForAWhileAcceptsNothingAndIsFollowedByNobody(): void
    {
        $scenario = $this->open(false);
        $scenario->begin();
        $a = $scenario->masters()['a'];
        foreach (['b', 'c', 'd'] as $node) {
            $scenario->delay('a', $node);
            $scenario->delay($node, 'a');
        }
        $scenario->give();
        $scenario->hearAgain('a', 'd');
        $scenario->hearAgain('d', 'a');
        $scenario->settle(static fn (): bool => $a->voterRecord()->number === 2);
        $scenario->delay('a', 'd');
        $scenario->delay('d', 'a');
        $scenario->settle();
        self::assertSame(1, $scenario->saved('d')->record->number, 'Only A has saved the change');

        foreach (['b', 'c', 'd'] as $node) {
            $scenario->turn($node);
        }
        $scenario->pass(1.0);
        foreach (['c', 'd', 'b'] as $node) {
            $scenario->turn($node);
        }
        $scenario->settle();
        self::assertEqualsCanonicalizing(['a', $scenario->leader()], $scenario->leading(), 'A still sees every link and has heard no later term');
        self::assertNotSame('a', $scenario->leader());
        self::assertSame(3, $scenario->masters()[$scenario->leader()]->term());

        foreach (['b', 'c', 'd'] as $node) {
            $scenario->hearAgain('a', $node);
        }
        $scenario->settle();
        foreach (['b', 'c', 'd'] as $node) {
            self::assertSame($scenario->leader(), $scenario->masters()[$node]->leaderId(), 'The heartbeats and the request of A change nothing');
            self::assertSame([3, 1], [$scenario->saved($node)->record->term, $scenario->saved($node)->record->number]);
        }
        self::assertSame(['a'], $a->confirmedVoterIds());

        $scenario->finish();
        $this->assertBothChangesCarriedOutOnce();
    }

    private function open(bool $fileLost): VoterSetScenario
    {
        return $this->scenario = new VoterSetScenario($fileLost);
    }

    /**
     * Delivers the delayed frames of one direction up to the first of this type.
     *
     * @return PeerDTO That frame, already handled by its receiver
     */
    private function hear(string $from, string $to, string $type): PeerDTO
    {
        do {
            $line = $this->scenario->deliver($from, $to);
            self::assertNotNull($line, "No {$type} on its way from {$from} to {$to}");
        } while (ScriptedPeerTransport::frameType($line) !== $type);
        return PeerDTO::fromWire($line);
    }

    /** One master leads, all follow it and keep its record, and both commands given again start nothing. */
    private function assertBothChangesCarriedOutOnce(): void
    {
        $leading = $this->scenario->leading();
        self::assertCount(1, $leading);
        $masters = $this->scenario->masters();
        $term = $masters[$leading[0]]->term();
        $record = $masters[$leading[0]]->voterRecord();
        self::assertSame(3, $record->number, 'Each of the two changes has moved the number by one');
        self::assertEquals($this->scenario->expected, $record->voters);
        foreach ($masters as $node => $master) {
            self::assertSame($leading[0], $master->leaderId(), "Leader of {$node}");
            self::assertSame($term, $master->term(), "Term of {$node}");
            self::assertEquals($record, $this->scenario->saved($node)->record, "Record of {$node}");
            self::assertSame(2, $master->quorumSize(), "Threshold of {$node}");
        }

        $last = $this->scenario->repeat(1);
        self::assertSame(VoterChangeResult::Accepted, $last->result);
        self::assertEquals($record, $last->record);
        $first = $this->scenario->repeat(0);
        self::assertSame([VoterChangeResult::Refused, VoterChangeRefusal::StaleNumber], [$first->result, $first->refusal]);
        self::assertEquals($record, $first->record);
        self::assertEquals($record, $masters[$leading[0]]->voterRecord());
    }

    /** @return list<array{step: string, peers: list<string>, given: bool, accepted: int}> Steps of a play without a fault */
    private static function steps(bool $fileLost): array
    {
        $scenario = new VoterSetScenario($fileLost);
        try {
            $scenario->play();
            return $scenario->points;
        } finally {
            $scenario->close();
        }
    }
}

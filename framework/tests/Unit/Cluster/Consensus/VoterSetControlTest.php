<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Consensus;

use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusRole;
use Hilos\Cluster\Consensus\LocalVoterSet;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeRefusal;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterRecordConfirmation;
use Hilos\Cluster\Consensus\VoterSetControl;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\LogicException;
use Hilos\HilosException;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestVoting;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionProperty;

/**
 * The leader's command that changes the voter set by one vote (HIL-2784).
 *
 * Master A is driven with an injected clock over a fake mesh: the election timeout is exactly 1.0s, a
 * heartbeat is due every 0.1s, and the answers of the other masters are given by hand. D is a master
 * without a vote. No listener, socket or real wait is involved.
 */
final class VoterSetControlTest extends TestCase
{
    /** @var list<string> Voter set the leader starts from: its majority is 2 */
    private const array VOTERS = ['a', 'b', 'c'];

    /** @var list<string> The voters and D, a master without a vote, all linked to A */
    private const array LINKED = ['a', 'b', 'c', 'd'];

    private string $logFile = '';

    private FakeConsensusMesh $mesh;

    private ClusterCoordinator $coordinator;

    private VoterSetControl $control;

    /** @var list<string> Other masters A holds a live pair with */
    private array $linked = [];

    /** @var list<VoterChangeOutcome> Answers told to the callers, in order */
    private array $told = [];

    /** @var list<HilosException> Failed saves that asked the node to stop */
    private array $stops = [];

    protected function setUp(): void
    {
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-voter-change-log');
        Logger::setLogFile($this->logFile);
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }

        parent::tearDown();
    }

    public function testAMasterThatDoesNotLeadRefusesAndNamesNoVoterSet(): void
    {
        $this->start();

        $this->control->grant('d', 1, 'grant d', $this->caller());
        $this->control->revoke('c', 1, 'drop c', $this->caller());

        $notLeader = new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader);
        $this->assertEquals([$notLeader, $notLeader], $this->told);
        $this->assertEquals($notLeader, $this->control->read('grant d', 1));
        $this->assertSame([], $this->mesh->recordRequests);
    }

    public function testALeaderWhoseOwnRecordIsNotConfirmedRefusesEvenTheChangeThatRecordCarries(): void
    {
        $this->start(savedTerm: 1);
        $carried = new VoterSetRecord(1, 2, $this->coordinator->voterRecord()->voters, 'grant c');
        $this->coordinator->persistVoterSet(1, null, $carried);
        $this->elect(2, 0.0);
        $record = $this->coordinator->voterRecord();
        $this->assertSame('grant c', $record->changeId, 'Precondition: the winner kept the change of its record');

        $this->control->grant('c', 1, 'grant c', $this->caller());
        $this->control->revoke('b', 2, 'drop b', $this->caller());
        $unconfirmed = new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::LeaderUnconfirmed, $record, 2);
        $this->assertEquals([$unconfirmed, $unconfirmed], $this->told);
        $this->assertEquals($unconfirmed, $this->control->read('grant c', 1));
        $this->assertSame($record, $this->coordinator->voterRecord());

        $this->told = [];
        $this->confirm(1.5);
        $this->control->grant('c', 1, 'grant c', $this->caller());
        $accepted = new VoterChangeOutcome(VoterChangeResult::Accepted, null, $record, 2);
        $this->assertEquals([$accepted], $this->told, 'The repeat is told how its change stands, whatever number it names');
        $this->assertEquals($accepted, $this->control->read('grant c', 1));
    }

    /**
     * @param list<string> $voters Voter set A leads
     * @param list<string> $online Masters linked to A, itself included
     * @param bool $grants Whether the command gives a vote
     * @param string $nodeId Master the command names
     * @param int $baseNumber Number the command starts from
     * @param VoterChangeRefusal $refusal Refusal the caller is told
     * @param int $quorum Majority of the voter set that stays
     */
    #[DataProvider('refusedCommands')]
    public function testACommandThatMayNotStartIsRefusedInsideTheCallAndLeavesTheVoterSet(
        array $voters, array $online, bool $grants, string $nodeId, int $baseNumber, VoterChangeRefusal $refusal, int $quorum,
    ): void {
        $this->lead($voters, $online);
        $record = $this->coordinator->voterRecord();
        $asked = count($this->mesh->recordRequests);

        $grants
            ? $this->control->grant($nodeId, $baseNumber, 'change', $this->caller())
            : $this->control->revoke($nodeId, $baseNumber, 'change', $this->caller());

        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Refused, $refusal, $record, $quorum)], $this->told);
        $this->assertSame($record, $this->coordinator->voterRecord());
        $this->assertCount($asked, $this->mesh->recordRequests, 'Nobody is asked anything');
        $this->coordinator->tick(2.0);
        $this->assertCount(1, $this->told, 'A refusal is the whole answer');
    }

    /** @return iterable<string, array{list<string>, list<string>, bool, string, int, VoterChangeRefusal, int}> */
    public static function refusedCommands(): iterable
    {
        yield 'a vote from another number than the current one' => [self::VOTERS, self::LINKED, true, 'd', 2, VoterChangeRefusal::StaleNumber, 2];
        yield 'the number is checked before the name' => [self::VOTERS, self::LINKED, true, 'b', 2, VoterChangeRefusal::StaleNumber, 2];
        yield 'the only vote' => [['a'], ['a'], false, 'a', 1, VoterChangeRefusal::LastVote, 1];
        yield 'the vote of the leader itself' => [self::VOTERS, self::LINKED, false, 'a', 1, VoterChangeRefusal::ActingLeader, 2];
        yield 'a vote for a name the set holds' => [self::VOTERS, self::LINKED, true, 'b', 1, VoterChangeRefusal::AlreadyVoter, 2];
        yield 'the vote of a name the set does not hold' => [self::VOTERS, self::LINKED, false, 'd', 1, VoterChangeRefusal::NotVoter, 2];
        yield 'a name outside a set of one has no vote to lose' => [['a'], ['a'], false, 'b', 1, VoterChangeRefusal::NotVoter, 1];
        yield 'a removal that leaves no linked majority' => [self::VOTERS, ['a', 'b', 'd'], false, 'b', 1, VoterChangeRefusal::NoMajority, 2];
        yield 'a vote that leaves no linked majority' => [self::VOTERS, ['a', 'b'], true, 'd', 1, VoterChangeRefusal::NoMajority, 2];
        yield 'a candidate without a link' => [self::VOTERS, self::VOTERS, true, 'd', 1, VoterChangeRefusal::CandidateNotReady, 2];
    }

    public function testAVoteForANameWhoseFormerFileStillHoldsThePairIsRefused(): void
    {
        $this->lead();
        $this->mesh->fileIds['c'] = PeerTestVoting::fileId('new disk of c');

        $this->control->grant('c', 1, 'grant c', $this->caller());

        $this->assertSame(VoterChangeRefusal::VoterFileReplaced, $this->told[0]->refusal, 'The former pair is removed first');
    }

    public function testAVoteForAVoterTheLeaderHasNoWorkingLinkToIsRefusedAsUnavailable(): void
    {
        $this->lead(online: ['a', 'b', 'd']);
        $record = $this->coordinator->voterRecord();

        $this->control->grant('c', 1, 'grant c', $this->caller());

        $this->assertEquals(
            [new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::VoterUnavailable, $record, 2)],
            $this->told,
            'The leader cannot tell whether this master still has the file its vote belongs to',
        );
        $this->assertSame($record, $this->coordinator->voterRecord());
    }

    public function testAReadingWithoutANumberIsToldTheCurrentOneOnceTheRecordIsAccepted(): void
    {
        $this->start();
        $this->assertSame(VoterChangeRefusal::NotLeader, $this->control->read('drop c', null)->refusal);
        $this->lead();
        $base = $this->coordinator->voterRecord();
        $this->assertEquals(new VoterChangeOutcome(VoterChangeResult::NotStarted, null, $base, 2), $this->control->read('drop c', null));

        $this->control->grant('d', 1, 'grant d', $this->caller());
        $this->assertEquals(
            new VoterChangeOutcome(VoterChangeResult::NotStarted, null, $base, 2),
            $this->control->read('drop c', null),
            'The accepted record stands while the candidate of another change is being asked',
        );
        $this->answer('d', $this->saved('d', $base, self::VOTERS));
        $written = $this->coordinator->voterRecord();
        $changeInFlight = new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::ChangeInFlight, $written, 3);
        $this->assertEquals($changeInFlight, $this->control->read('drop c', null));

        $this->coordinator->tick(2.0);
        $this->answer('b');
        $this->answer('c');
        $this->assertEquals(new VoterChangeOutcome(VoterChangeResult::NotStarted, null, $written, 3), $this->control->read('drop c', null));
        $this->assertEquals(
            new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::StaleNumber, $written, 3),
            $this->control->read('drop c', 1),
            'The refusal names the voter set a new command starts from',
        );
        $this->assertSame($written, $this->coordinator->voterRecord(), 'Reading started nothing');
    }

    public function testAVoteIsGivenOnceTheCandidateAnsweredWithItsStateAndAMajorityOfTheNewSetSavedTheRecord(): void
    {
        $this->lead();
        $base = $this->coordinator->voterRecord();
        $asked = count($this->mesh->recordRequests);

        $this->control->grant('d', 1, 'grant d', $this->caller());
        $this->assertSame(['d'], array_slice($this->mesh->askedForRecord(), $asked));
        $this->assertSame($base, $this->mesh->recordRequests[$asked][1], 'The candidate is asked with the current record');
        $this->coordinator->tick(2.0);
        $this->assertSame($base, $this->coordinator->voterRecord(), 'Nothing is written before the candidate answers');
        $this->assertSame([], $this->told);

        $published = [];
        $this->mesh->onVotingPublication = function () use (&$published): void {
            $published[] = $this->savedState()['record']['number'];
        };
        $this->answer('d', $this->saved('d', $base, self::VOTERS));
        $written = new VoterSetRecord(1, 2, [...$base->voters, new VoterPair('d', PeerTestVoting::fileId('d'))], 'grant d');
        $this->assertEquals($written, $this->coordinator->voterRecord());
        $this->assertSame($written->toArray(), $this->savedState()['record']);
        $this->assertSame([2], $published, 'The voting fact is announced once the record is on disk');
        $this->assertSame(4, $this->coordinator->onlineMasterCount(), 'The linked pairs are counted anew by the new record');
        $this->assertSame('a', $this->savedState()['votedFor']['nodeId'], 'The vote of the term outlives the change');
        $this->assertSame(3, $this->coordinator->quorumSize(), 'The author lives by the record as soon as it is saved');
        $this->assertSame(['a'], $this->coordinator->confirmedVoterIds(), 'Its own save is counted at once');
        $this->assertTrue($this->coordinator->amLeader());
        $this->assertSame([], $this->told);

        $asked = count($this->mesh->recordRequests);
        $this->coordinator->tick(2.05);
        $this->assertSame(
            ['b', 'c', 'd'], array_slice($this->mesh->askedForRecord(), $asked), 'The former and the new voters are asked before a heartbeat is due',
        );
        $this->answer('b');
        $this->assertSame([], $this->told, 'Two of the four are no majority');
        $this->answer('d');

        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Accepted, null, $written, 3)], $this->told);
        $this->assertSame($this->coordinator->voterRecord(), $this->told[0]->record);
        $this->answer('c');
        $this->coordinator->tick(2.2);
        $this->assertCount(1, $this->told, 'The terminal answer comes once');
    }

    public function testTheCallerMaySendItsNextCommandFromInsideTheAnswer(): void
    {
        $this->lead();
        $next = [];
        $this->control->grant('d', 1, 'grant d', function (VoterChangeOutcome $outcome) use (&$next): void {
            $this->told[] = $outcome;
            $this->control->revoke('d', 2, 'drop d', static function (VoterChangeOutcome $outcome) use (&$next): void {
                $next[] = $outcome;
            });
        });
        $this->answer('d', $this->saved('d', $this->coordinator->voterRecord(), self::VOTERS));
        $this->coordinator->tick(2.0);
        $this->answer('b');
        $this->answer('c');

        $this->assertSame(VoterChangeResult::Accepted, $this->told[0]->result);
        $this->assertSame([], $next, 'The accepted change is the confirmed record the next one starts from');
        $this->assertSame([3, 'drop d'], [$this->coordinator->voterRecord()->number, $this->coordinator->voterRecord()->changeId]);
        $this->assertSame(self::VOTERS, array_column($this->coordinator->voterRecord()->voters, 'nodeId'));
    }

    public function testARepeatedCommandIsToldHowItsChangeStandsAndAnotherOneWaitsForItsTurn(): void
    {
        $this->lead();
        $base = $this->coordinator->voterRecord();
        $this->control->grant('d', 1, 'grant d', $this->caller());
        $first = [];
        $repeat = static function (VoterChangeOutcome $outcome) use (&$first): void {
            $first[] = $outcome;
        };

        // The candidate is being asked.
        $this->control->grant('d', 1, 'grant d', $repeat);
        $this->control->revoke('c', 1, 'drop c', $repeat);
        $this->control->revoke('c', 7, 'drop c', $repeat);
        $changeInFlight = new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::ChangeInFlight, $base, 2);
        $this->assertEquals(
            [new VoterChangeOutcome(VoterChangeResult::InFlight, null, $base, 2), $changeInFlight, $changeInFlight],
            $first,
            'Another change on its way is named before a number that is not the current one',
        );
        $this->assertEquals(new VoterChangeOutcome(VoterChangeResult::InFlight, null, $base, 2), $this->control->read('grant d', 1));
        $this->assertEquals(new VoterChangeOutcome(VoterChangeResult::NotStarted, null, $base, 2), $this->control->read('drop c', 1));

        // The record is written and a majority has yet to save it.
        $this->answer('d', $this->saved('d', $base, self::VOTERS));
        $written = $this->coordinator->voterRecord();
        $inFlight = new VoterChangeOutcome(VoterChangeResult::InFlight, null, $written, 3);
        $first = [];
        $this->control->revoke('b', 7, 'grant d', $repeat);
        $this->control->revoke('c', 2, 'drop c', $repeat);
        $this->assertEquals([
            $inFlight,
            new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::ChangeInFlight, $written, 3),
        ], $first, 'The identifier is compared before the number');
        $this->assertEquals($inFlight, $this->control->read('grant d', 1));
        $changeInFlight = new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::ChangeInFlight, $written, 3);
        $this->assertEquals($changeInFlight, $this->control->read('drop c', 1), 'The next leader could still cancel this voter set');
        $this->assertEquals($changeInFlight, $this->control->read('drop c', 2));
        $this->assertSame([], $this->told, 'The first caller still waits for its own answer');

        // A majority of the new voter set has saved it.
        $this->coordinator->tick(2.0);
        $this->answer('b');
        $this->answer('c');
        $accepted = new VoterChangeOutcome(VoterChangeResult::Accepted, null, $written, 3);
        $first = [];
        $this->control->grant('d', 1, 'grant d', $repeat);
        $this->control->grant('e', 1, 'grant e', $repeat);
        $this->assertEquals(
            [$accepted, new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::StaleNumber, $written, 3)],
            $first,
            'A change is applied at most once: its number has moved on',
        );
        $this->assertEquals($accepted, $this->control->read('grant d', 1));
        $this->assertEquals([$accepted], $this->told);
        $this->assertSame($written, $this->coordinator->voterRecord(), 'Reading and repeating started nothing');
    }

    /**
     * @param Closure(FakeConsensusMesh, VoterSetRecord): PeerRequestOutcome $answer What comes back, after what happened to the links
     * @param VoterChangeRefusal $refusal Refusal the caller is told
     */
    #[DataProvider('unprovenCandidates')]
    public function testACandidateThatDoesNotProveItsSavedStateGetsNoVote(Closure $answer, VoterChangeRefusal $refusal): void
    {
        $this->lead();
        $base = $this->coordinator->voterRecord();
        $this->control->grant('d', 1, 'grant d', $this->caller());

        $this->answer('d', $answer($this->mesh, $base));

        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Refused, $refusal, $base, 2)], $this->told);
        $this->assertSame($base, $this->coordinator->voterRecord());
        $this->control->revoke('e', 1, 'drop e', $this->caller());
        $this->assertSame(VoterChangeRefusal::NotVoter, $this->told[1]->refusal, 'The refused change holds no place');
    }

    /** @return iterable<string, array{Closure(FakeConsensusMesh, VoterSetRecord): PeerRequestOutcome, VoterChangeRefusal}> */
    public static function unprovenCandidates(): iterable
    {
        $file = PeerTestVoting::fileId('d');
        $state = static fn (string $fileId, int $term, int $recordTerm, int $recordNumber): PeerRequestOutcome => new PeerRequestOutcome(
            DeliveryOutcome::Done, reply: new PeerVoterRecordStatusDTO($fileId, $term, $recordTerm, $recordNumber, self::VOTERS),
        );
        $plain = static fn (PeerRequestOutcome $outcome): array => [
            static fn (): PeerRequestOutcome => $outcome, VoterChangeRefusal::CandidateNotReady,
        ];
        yield 'the request was refused' => $plain(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader));
        yield 'the request was not delivered' => $plain(new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        yield 'the request expired' => $plain(new PeerRequestOutcome(DeliveryOutcome::Expired));
        yield 'the end of the request is unknown' => $plain(new PeerRequestOutcome(DeliveryOutcome::Unknown));
        yield 'done without a state' => $plain(new PeerRequestOutcome(DeliveryOutcome::Done));
        yield 'nothing saved' => $plain($state($file, 1, 0, 0));
        yield 'still before the term of the record' => $plain($state($file, 0, 0, 1));
        yield 'another record saved' => $plain($state($file, 1, 1, 2));
        yield 'saved in a file it is no longer linked with' => [
            static function (FakeConsensusMesh $mesh) use ($state, $file): PeerRequestOutcome {
                $mesh->fileIds['d'] = PeerTestVoting::fileId('new disk of d');
                return $state($file, 1, 1, 1);
            },
            VoterChangeRefusal::CandidateNotReady,
        ];
        yield 'brings the file of a voter' => [
            static function (FakeConsensusMesh $mesh) use ($state): PeerRequestOutcome {
                $mesh->fileIds['d'] = PeerTestVoting::fileId('b');
                return $state(PeerTestVoting::fileId('b'), 1, 1, 1);
            },
            VoterChangeRefusal::CandidateNotReady,
        ];
        yield 'lost its link while it was asked' => [
            static function (FakeConsensusMesh $mesh) use ($state, $file): PeerRequestOutcome {
                $mesh->online = self::VOTERS;
                return $state($file, 1, 1, 1);
            },
            VoterChangeRefusal::CandidateNotReady,
        ];
        yield 'a voter lost its link while it was asked' => [
            static function (FakeConsensusMesh $mesh) use ($state, $file): PeerRequestOutcome {
                $mesh->online = ['a', 'b'];
                return $state($file, 1, 1, 1);
            },
            VoterChangeRefusal::NoMajority,
        ];
    }

    /**
     * @param list<string> $online Masters linked to A, itself included
     * @param list<string> $linkedToCandidate Masters D says it holds a live pair with
     * @param list<string> $unlinked Masters the refusal names
     */
    #[TestWith([['a', 'b', 'c', 'd', 'e'], ['a', 'b', 'c'], ['e']], 'a master without a vote that the leader is linked to')]
    #[TestWith([['a', 'b', 'c', 'd', 'e'], ['b', 'c', 'e'], ['a']], 'the leader itself')]
    #[TestWith([['a', 'aa', 'b', 'c', 'd'], ['z'], ['a', 'aa', 'b', 'c']], 'everybody, in ascending order')]
    #[TestWith([['a', 'b', 'd'], ['a', 'b'], ['c']], 'a voter that is not linked to the leader either')]
    public function testACandidateMustBeLinkedToEveryVoterAndToEveryMasterTheLeaderIsLinkedTo(
        array $online, array $linkedToCandidate, array $unlinked,
    ): void {
        $this->lead(online: $online);
        $base = $this->coordinator->voterRecord();
        $this->control->grant('d', 1, 'grant d', $this->caller());

        $this->answer('d', $this->saved('d', $base, $linkedToCandidate));

        $this->assertEquals(
            [new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::CandidateNotLinked, $base, 2, $unlinked)],
            $this->told,
        );
        $this->assertSame($base, $this->coordinator->voterRecord());
    }

    public function testALaterTermInTheAnswerOfTheCandidateEndsTheLeadershipAndTheChange(): void
    {
        $this->lead();
        $base = $this->coordinator->voterRecord();
        $this->control->grant('d', 1, 'grant d', $this->caller());

        $this->answer('d', new PeerRequestOutcome(
            DeliveryOutcome::Done, reply: new PeerVoterRecordStatusDTO(PeerTestVoting::fileId('d'), 5, 1, 1, self::VOTERS),
        ));

        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader)], $this->told);
        $this->assertSame(5, $this->coordinator->term());
        $this->assertSame(ConsensusRole::Follower, $this->coordinator->consensusRole());
        $this->assertSame($base, $this->coordinator->voterRecord());
        $this->coordinator->tick(2.0);
        $this->assertCount(1, $this->told);
    }

    public function testALeadershipLostWhileTheCandidateIsAskedEndsTheChangeAsNotLeaderOnTheNextRolePortion(): void
    {
        $this->lead();
        $base = $this->coordinator->voterRecord();
        $this->control->grant('d', 1, 'grant d', $this->caller());

        $this->loseMajority();
        $this->assertSame([], $this->told, 'Nothing is told from inside the role transition');
        $this->coordinator->tick(2.0);
        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader)], $this->told);

        $this->mesh->online = self::LINKED;
        $this->answer('d', $this->saved('d', $base, self::VOTERS));
        $this->coordinator->tick(2.1);
        $this->assertCount(1, $this->told, 'A late answer changes nothing');
        $this->assertSame($base, $this->coordinator->voterRecord());
    }

    public function testAQuestionOfAFormerLeadershipHoldsNoPlaceAndWritesNothingOnceTheRoleIsWonAgain(): void
    {
        $this->lead();
        $this->control->grant('d', 1, 'grant d', $this->caller());
        $question = array_key_last($this->mesh->recordRequests);
        $this->mesh->online = ['a'];
        $this->coordinator->tick(2.0);
        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader)], $this->told);
        $this->mesh->online = self::LINKED;
        $this->elect(2, 3.0);
        $this->confirm(4.5);
        $record = $this->coordinator->voterRecord();

        $this->mesh->answerRecordRequest($question, $this->saved('d', $record, self::VOTERS));
        $this->assertSame($record, $this->coordinator->voterRecord(), 'The answer to the former question writes no record');
        $this->assertCount(1, $this->told);

        $asked = count($this->mesh->recordRequests);
        $this->control->grant('d', 1, 'grant d', $this->caller());
        $this->assertSame(['d'], array_slice($this->mesh->askedForRecord(), $asked), 'The same command starts anew under this leadership');
        $this->assertCount(1, $this->told);
    }

    #[TestWith([false], 'the linked majority is lost')]
    #[TestWith([true], 'a master answers from a later term')]
    public function testALeadershipLostAfterTheRecordIsWrittenLeavesTheOutcomeUnknown(bool $byLaterTerm): void
    {
        $this->lead();
        $this->control->revoke('c', 1, 'drop c', $this->caller());
        $written = $this->coordinator->voterRecord();
        $this->assertSame([2, 'drop c'], [$written->number, $written->changeId]);
        $this->coordinator->tick(2.0);
        $this->answer('c');

        if ($byLaterTerm) {
            $this->answer('b', new PeerRequestOutcome(
                DeliveryOutcome::Done, reply: new PeerVoterRecordStatusDTO(PeerTestVoting::fileId('b'), 7, 1, 1, []),
            ));
        } else {
            $this->answer('b', new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            $this->loseMajority();
        }
        $this->assertSame(ConsensusRole::Follower, $this->coordinator->consensusRole());
        $this->assertSame([], $this->told, 'Nothing is told from inside the role transition');

        $this->coordinator->tick(2.1);
        $this->assertEquals(
            [new VoterChangeOutcome(VoterChangeResult::Unknown)], $this->told, 'Every request has ended, and the caller is told all the same',
        );
        $this->assertSame($written, $this->coordinator->voterRecord(), 'The next leader completes or cancels the record');
        $this->assertEquals(
            new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader),
            $this->control->read('drop c', 1),
        );
        $this->coordinator->tick(2.2);
        $this->assertCount(1, $this->told);
    }

    public function testAVoteIsTakenByThePairOfTheRecordEvenWhenItsFileIsLost(): void
    {
        $this->lead();
        $base = $this->coordinator->voterRecord();
        $this->mesh->fileIds['c'] = PeerTestVoting::fileId('new disk of c');
        $this->coordinator->attachEventLoop(new EventLoop());
        $this->coordinator->tick(1.6);
        $this->assertFalse($this->coordinator->hasReadyWork(), 'Precondition: the leader waits for its next heartbeat');

        $this->control->revoke('c', 1, 'drop c', $this->caller());
        $written = new VoterSetRecord(1, 2, [$base->voters[0], $base->voters[1]], 'drop c');
        $this->assertEquals($written, $this->coordinator->voterRecord());
        $this->assertSame([], $this->told, 'The answer comes on a later turn');
        $this->assertTrue($this->coordinator->hasReadyWork(), 'The requests leave on the next turn, though the linked pairs are as many as before');

        $asked = count($this->mesh->recordRequests);
        $this->coordinator->tick(2.0);
        $this->assertSame(
            ['b', 'c'], array_slice($this->mesh->askedForRecord(), $asked), 'The master that lost its vote is asked to save the record too',
        );
        $this->answer('c');
        $this->assertSame([], $this->told, 'A master the new voter set does not name is counted nowhere');
        $this->answer('b');
        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Accepted, null, $written, 2)], $this->told);
    }

    public function testTheSaveOfTheAuthorAcceptsAChangeThatLeavesItTheOnlyVoter(): void
    {
        $this->lead(['a', 'b'], ['a', 'b']);
        $base = $this->coordinator->voterRecord();

        $this->control->revoke('b', 1, 'drop b', $this->caller());
        $this->assertSame([], $this->told, 'The answer comes on a later turn');
        $asked = count($this->mesh->recordRequests);
        $this->coordinator->tick(2.0);

        $written = new VoterSetRecord(1, 2, [$base->voters[0]], 'drop b');
        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Accepted, null, $written, 1)], $this->told);
        $this->assertCount($asked, $this->mesh->recordRequests, 'No answer is needed, and catch-up brings the record to B');
        $this->assertTrue($this->coordinator->amLeader());
    }

    public function testOnlyASaveOfExactlyTheChangedRecordInItsTermAndInAFileItNamesIsCounted(): void
    {
        $this->lead(savedTerm: 1);
        $base = $this->coordinator->voterRecord();
        $this->assertSame(2, $base->term, 'Precondition: A leads in term 2');
        $this->control->grant('d', 1, 'grant d', $this->caller());
        $this->answer('d', $this->saved('d', $base, self::VOTERS));
        $written = $this->coordinator->voterRecord();
        $this->coordinator->tick(2.0);
        $state = static fn (string $file, int $term, int $recordTerm, int $recordNumber): PeerRequestOutcome => new PeerRequestOutcome(
            DeliveryOutcome::Done, reply: new PeerVoterRecordStatusDTO(PeerTestVoting::fileId($file), $term, $recordTerm, $recordNumber, []),
        );

        $this->answer('b', $state('b', 1, 1, 2));
        $this->answer('c', $state('c', 2, 2, 1));
        $this->answer('d', $state('former d', 2, 2, 2));
        $this->assertSame(['a'], $this->coordinator->confirmedVoterIds(), 'Another term, the record before the change and a file it does not name');
        $this->assertSame([], $this->told);

        $this->coordinator->tick(2.5);
        $this->answer('b');
        $this->answer('c');
        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Accepted, null, $written, 3)], $this->told);
    }

    public function testACommandWithoutAnIdentifierIsAnErrorOfTheCallAndStartsNothing(): void
    {
        $this->lead();
        $asked = count($this->mesh->recordRequests);
        foreach (['grant', 'revoke'] as $command) {
            try {
                $this->control->{$command}('d', 1, '', $this->caller());
                $this->fail('An empty identifier must not start a change');
            } catch (LogicException $failure) {
                $this->assertSame('A change of the voter set needs the identifier of its command', $failure->getMessage());
            }
        }
        $this->assertSame([], $this->told);
        $this->assertCount($asked, $this->mesh->recordRequests);
    }

    public function testAQuestionThatCouldNotBeSentHoldsNoPlace(): void
    {
        $this->lead();
        $refused = new RandomException('no entropy');
        $this->mesh->onRecordRequest = static fn (): never => throw $refused;
        try {
            $this->control->grant('d', 1, 'grant d', $this->caller());
            $this->fail('The entropy refusal reaches the caller');
        } catch (RandomException $failure) {
            $this->assertSame($refused, $failure);
        }
        $this->mesh->onRecordRequest = null;

        $asked = count($this->mesh->recordRequests);
        $this->control->grant('d', 1, 'grant d', $this->caller());
        $this->assertSame([], $this->told, 'The repeat is no change in flight: its candidate is asked anew');
        $this->assertCount($asked + 1, $this->mesh->recordRequests);
    }

    public function testAFailedSaveStopsTheNodeAndAnswersNobody(): void
    {
        $this->lead();
        $local = new ReflectionProperty(ClusterCoordinator::class, 'localVoterSet')->getValue($this->coordinator);
        new ReflectionProperty(LocalVoterSet::class, 'store')->setValue($local, new VoterSetStore($this->logFile . '.gone'));

        $this->control->revoke('c', 1, 'drop c', $this->caller());
        $this->assertTrue($this->coordinator->voterSetFailed());
        $this->assertCount(1, $this->stops);
        $this->coordinator->tick(2.0);
        $this->assertSame([], $this->told);
        $this->assertSame([], $this->changeLines(), 'A change that was never saved did not start');

        $this->control->revoke('b', 1, 'drop b', $this->caller());
        $this->assertEquals(
            [new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader)],
            $this->told,
            'Only the later caller is answered, and the stopped node names no voter set',
        );
    }

    public function testTheCallerOfAnEndedChangeIsAnsweredBeforeTheNextCommand(): void
    {
        $this->lead();
        $this->control->revoke('c', 1, 'drop c', $this->caller());
        $this->loseMajority();
        $this->assertSame([], $this->told);

        $next = [];
        $this->control->grant('d', 2, 'grant d', static function (VoterChangeOutcome $outcome) use (&$next): void {
            $next[] = $outcome;
        });

        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Unknown)], $this->told);
        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader)], $next);
        $this->coordinator->tick(2.0);
        $this->assertCount(1, $this->told);
    }

    public function testALeaderThatNoLongerSeesItsMajorityRefusesBeforeItsRoleIsRetired(): void
    {
        $this->lead();
        $this->mesh->online = ['a'];
        $this->coordinator->noteWorkingLinkClosing();
        $this->assertSame(ConsensusRole::Leader, $this->coordinator->consensusRole(), 'Precondition: the role portion has not run yet');

        $this->control->grant('d', 1, 'grant d', $this->caller());

        $notLeader = new VoterChangeOutcome(VoterChangeResult::Refused, VoterChangeRefusal::NotLeader);
        $this->assertEquals([$notLeader], $this->told);
        $this->assertEquals($notLeader, $this->control->read('grant d', 1));
    }

    public function testAPublicationThatEndsTheLeadershipLeavesTheWrittenChangeUnknown(): void
    {
        $this->lead();
        $this->mesh->onVotingPublication = function (): void {
            $this->mesh->online = ['a'];
        };

        $this->control->revoke('c', 1, 'drop c', $this->caller());

        $this->assertSame(ConsensusRole::Follower, $this->coordinator->consensusRole(), 'The pairs are counted again after the publication');
        $this->assertSame(2, $this->coordinator->voterRecord()->number, 'The record is on disk all the same');
        $this->assertSame([], $this->told);
        $this->coordinator->tick(2.0);
        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Unknown)], $this->told);
        $this->assertSame([
            "Voter set: change 'drop c' started: set 2 takes the vote from node 'c' (quorum 2)",
            'Consensus: lost leadership held in term 1: quorum lost',
            "Voter set: change 'drop c' interrupted: set 2 (quorum 2) is left to the next leader",
        ], $this->logLines('Voter set: change', 'Consensus: lost leadership'), 'The change starts while the node still leads');
    }

    public function testAPublicationThatFailsAfterTheSaveLeavesTheChangeStartedAndItsAnswerToCome(): void
    {
        $this->lead();
        $broken = new ClusterException('The voting fact could not be published');
        $this->mesh->onVotingPublication = static fn (): never => throw $broken;
        try {
            $this->control->revoke('c', 1, 'drop c', $this->caller());
            $this->fail('The failure of the publication reaches the caller');
        } catch (ClusterException $failure) {
            $this->assertSame($broken, $failure);
        }
        $this->assertSame([2, 'drop c'], [$this->coordinator->voterRecord()->number, $this->coordinator->voterRecord()->changeId]);
        $this->assertSame(
            [2, 2],
            [$this->coordinator->onlineMasterCount(), $this->coordinator->masterSetSize()],
            'The live voters are counted by the saved record, so there are never more of them than voters',
        );
        $this->assertSame([], $this->told);

        $this->coordinator->tick(2.0);
        $this->answer('b');
        $this->assertEquals([new VoterChangeOutcome(VoterChangeResult::Accepted, null, $this->coordinator->voterRecord(), 2)], $this->told);
        $this->assertSame([
            "Voter set: change 'drop c' started: set 2 takes the vote from node 'c' (quorum 2)",
            "Voter set: change 'drop c' accepted: set 2 (quorum 2)",
        ], $this->changeLines());
    }

    #[TestWith([false, 0], 'a master that does not lead')]
    #[TestWith([true, 1], 'a record of another term than the current one')]
    public function testOnlyTheLeaderOfTheCurrentTermAuthorsAChangedRecord(bool $leads, int $term): void
    {
        $leads ? $this->lead(savedTerm: 1) : $this->start();
        $kept = $this->coordinator->voterRecord();
        $changed = new VoterRecordConfirmation(new VoterSetRecord($term, 1, $kept->voters, null), self::VOTERS);

        try {
            $this->coordinator->authorVoterRecord($changed, fn () => $this->fail('A record that is not saved must not be told of'));
            $this->fail('The record must not be written');
        } catch (LogicException $failure) {
            $this->assertSame('Only the leader of the current term changes its voter record', $failure->getMessage());
        }
        $this->assertSame($kept, $this->coordinator->voterRecord());
    }

    public function testTheAuthorOfARecordThatDoesNotNameItsPairCountsNoSaveOfItsOwn(): void
    {
        $this->lead();
        $voters = $this->coordinator->voterRecord()->voters;
        $withoutAuthor = new VoterRecordConfirmation(new VoterSetRecord(1, 2, [$voters[1], $voters[2]], 'drop a'), self::VOTERS);

        $this->coordinator->authorVoterRecord($withoutAuthor, static function (): void {
        });

        $this->assertSame([], $withoutAuthor->savedVoterIds());
        $this->assertSame(ConsensusRole::Follower, $this->coordinator->consensusRole(), 'A master without a vote does not lead');
        $this->assertNull($this->coordinator->recordConfirmation(), 'The count ends with the leadership');
    }

    public function testTheStartTheAcceptanceAndTheInterruptionOfAChangeAreWrittenWithTheSetNumberAndTheThreshold(): void
    {
        $this->lead();
        $this->control->grant('d', 1, 'grant d', $this->caller());
        $this->assertSame([], $this->changeLines(), 'Asking the candidate starts no change');
        $this->answer('d', $this->saved('d', $this->coordinator->voterRecord(), self::VOTERS));
        $this->coordinator->tick(2.0);
        $this->answer('b');
        $this->answer('c');
        $this->control->revoke('d', 2, 'drop d', $this->caller());
        $this->loseMajority();
        $this->coordinator->tick(2.1);

        $this->assertSame([
            "Voter set: change 'grant d' started: set 2 gives a vote to node 'd' (quorum 3)",
            "Voter set: change 'grant d' accepted: set 2 (quorum 3)",
            "Voter set: change 'drop d' started: set 3 takes the vote from node 'd' (quorum 2)",
            "Voter set: change 'drop d' interrupted: set 3 (quorum 2) is left to the next leader",
        ], $this->changeLines());
    }

    /**
     * Builds master A over a saved record, its control and its links, without an election.
     *
     * @param list<string> $voters Voter set of the saved record
     * @param list<string> $online Masters linked to A, itself included
     * @param int $savedTerm Term of the saved record, 0 before the first election
     */
    private function start(array $voters = self::VOTERS, array $online = self::LINKED, int $savedTerm = 0): void
    {
        $this->mesh = new FakeConsensusMesh();
        $this->mesh->online = $online;
        $this->linked = array_values(array_diff($online, ['a']));
        $this->coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('a', $voters, VoterSetRecord::majorityOf(count($voters)), 1000, 1000, 100),
            $this->mesh,
            new RecordingLeadershipObserver(),
            function (HilosException $failure): void {
                $this->stops[] = $failure;
            },
            $savedTerm,
        );
        $this->control = new VoterSetControl('a', $this->coordinator, $this->mesh, fn (): array => $this->linked);
    }

    /**
     * Makes A the leader whose own record a majority has saved: the state a change starts from.
     *
     * @param list<string> $voters Voter set of the saved record
     * @param list<string> $online Masters linked to A, itself included
     * @param int $savedTerm Term of the saved record; A wins the next one
     */
    private function lead(array $voters = self::VOTERS, array $online = self::LINKED, int $savedTerm = 0): void
    {
        $this->start($voters, $online, $savedTerm);
        $this->elect($savedTerm + 1, 0.0);
        $this->confirm(1.5);
    }

    /**
     * @param int $term Term A is expected to win
     * @param float $now Process-clock seconds of the turn that arms the election timer
     */
    private function elect(int $term, float $now): void
    {
        $this->coordinator->tick($now);
        $this->coordinator->tick($now + 1.0);
        $voters = array_column($this->coordinator->voterRecord()->voters, 'nodeId');
        PeerTestVoting::elect($this->coordinator, $term, ...array_values(array_diff(array_intersect($voters, $this->mesh->online), ['a'])));
        $this->assertTrue($this->coordinator->amLeader(), 'Precondition: A leads');
        $this->assertSame($term, $this->coordinator->term());
    }

    /** @param float $now Process-clock seconds of the heartbeat that carries the requests of the new leader */
    private function confirm(float $now): void
    {
        $asked = count($this->mesh->recordRequests);
        $this->coordinator->tick($now);
        foreach (array_slice($this->mesh->askedForRecord(), $asked) as $nodeId) {
            $this->answer($nodeId);
        }
        $this->assertGreaterThanOrEqual(
            $this->coordinator->quorumSize(),
            count($this->coordinator->confirmedVoterIds()),
            'Precondition: a majority has saved the record of the leader',
        );
    }

    /** A loses the links to every other master, and with them the majority it leads by. */
    private function loseMajority(): void
    {
        $this->mesh->online = ['a'];
        $this->coordinator->noteMembershipChanged();
        $this->assertSame(ConsensusRole::Follower, $this->coordinator->consensusRole(), 'Precondition: the leadership is over');
    }

    /**
     * @param string $nodeId Master whose latest request ends
     * @param ?PeerRequestOutcome $outcome How it ends, or null when the master has saved the record it was asked for
     */
    private function answer(string $nodeId, ?PeerRequestOutcome $outcome = null): void
    {
        $request = array_find_key(
            array_reverse($this->mesh->recordRequests, true),
            static fn (array $sent): bool => $sent[0] === $nodeId,
        );
        $this->assertNotNull($request, "Precondition: {$nodeId} was asked");
        $this->mesh->answerRecordRequest($request, $outcome ?? $this->saved($nodeId, $this->mesh->recordRequests[$request][1]));
    }

    /**
     * @param string $nodeId Master that answers from the file it is linked with
     * @param VoterSetRecord $record Record it has on disk, in the term that wrote it
     * @param list<string> $linked Masters it says it holds a live pair with
     * @return PeerRequestOutcome Answer of a master that saved the record
     */
    private function saved(string $nodeId, VoterSetRecord $record, array $linked = []): PeerRequestOutcome
    {
        return new PeerRequestOutcome(
            DeliveryOutcome::Done,
            reply: PeerVoterRecordStatusDTO::of($this->mesh->liveMasterFileId($nodeId), $record->term, $record, $linked),
        );
    }

    /** @return Closure(VoterChangeOutcome): void Caller of a command that keeps every answer it is told */
    private function caller(): Closure
    {
        return function (VoterChangeOutcome $outcome): void {
            $this->told[] = $outcome;
        };
    }

    /** @return array<string, mixed> Term, vote and record in the file of A */
    private function savedState(): array
    {
        $local = new ReflectionProperty(ClusterCoordinator::class, 'localVoterSet')->getValue($this->coordinator);
        return new ReflectionProperty(LocalVoterSet::class, 'store')->getValue($local)->load()->toArray();
    }

    /** @return list<string> Lines the control wrote about its changes, without their timestamps */
    private function changeLines(): array
    {
        return $this->logLines('Voter set: change');
    }

    /**
     * @param string ...$starts Beginnings of the lines to read
     * @return list<string> Lines of the log that begin with any of them, in order and without their timestamps
     */
    private function logLines(string ...$starts): array
    {
        $lines = [];
        foreach (explode("\n", (string)file_get_contents($this->logFile)) as $line) {
            $line = (string)preg_replace('/^\[[^\]]+\] /', '', $line);
            if (array_any($starts, static fn (string $start): bool => str_starts_with($line, $start))) {
                $lines[] = $line;
            }
        }
        return $lines;
    }
}

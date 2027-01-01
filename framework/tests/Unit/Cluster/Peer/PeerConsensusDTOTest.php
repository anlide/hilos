<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\PeerProtocol;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the consensus frames and the protocol bump (HIL-339).
 */
final class PeerConsensusDTOTest extends TestCase
{
    public function testProtocolVersionBumpedForConsensusFrames(): void
    {
        // The consensus frames extended the peer channel to version 2; later frame
        // additions (e.g. placement, HIL-179) move it further, so it is at least 2.
        $this->assertGreaterThanOrEqual(2, PeerProtocol::VERSION);
    }

    /**
     * @param VoteStage $stage What the candidate asks for
     * @param int $recordTerm Author term of its record, 0 until somebody wins the first election
     */
    #[TestWith([VoteStage::Poll, 0], 'poll of the first election')]
    #[TestWith([VoteStage::Election, 6], 'ordinary campaign')]
    #[TestWith([VoteStage::Handover, 6], 'campaign of a named successor')]
    public function testRequestVoteRoundTripsThroughTheWire(VoteStage $stage, int $recordTerm): void
    {
        $frame = new PeerRequestVoteDTO(7, 'node-a', $stage, $this->record($recordTerm));

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerRequestVoteDTO::class, $parsed);
        $this->assertSame(7, $parsed->term);
        $this->assertSame('node-a', $parsed->candidateId);
        $this->assertSame($stage, $parsed->stage);
        $this->assertEquals($this->record($recordTerm), $parsed->record);
    }

    public function testVoteReplyRoundTripsThroughTheWire(): void
    {
        $frame = new PeerVoteReplyDTO(6, true, 'node-b', VoteStage::Poll, 7, 5, 3);

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerVoteReplyDTO::class, $parsed);
        $this->assertSame(6, $parsed->term);
        $this->assertTrue($parsed->voteGranted);
        $this->assertSame('node-b', $parsed->voterId);
        $this->assertSame(VoteStage::Poll, $parsed->stage);
        $this->assertSame(7, $parsed->askedTerm);
        $this->assertSame(5, $parsed->recordTerm);
        $this->assertSame(3, $parsed->recordNumber);
    }

    public function testVoteReplyAnswersOnlyTheAttemptItRepeats(): void
    {
        $asked = new PeerRequestVoteDTO(7, 'node-a', VoteStage::Election, $this->record(6));
        $reply = PeerVoteReplyDTO::to($asked, 7, true, 'node-b');

        $this->assertEquals(new PeerVoteReplyDTO(7, true, 'node-b', VoteStage::Election, 7, 6, 1), $reply);
        $this->assertTrue($reply->answers($asked));
        $this->assertFalse($reply->answers(new PeerRequestVoteDTO(7, 'node-a', VoteStage::Poll, $this->record(6))));
        $this->assertFalse($reply->answers(new PeerRequestVoteDTO(8, 'node-a', VoteStage::Election, $this->record(6))));
        $this->assertFalse($reply->answers(new PeerRequestVoteDTO(7, 'node-a', VoteStage::Election, $this->record(5))));
        $changed = new VoterSetRecord(6, 2, $this->record(6)->voters, 'change');
        $this->assertFalse($reply->answers(new PeerRequestVoteDTO(7, 'node-a', VoteStage::Election, $changed)));
    }

    public function testVoteReplyPreservesADeniedVote(): void
    {
        $parsed = PeerDTO::fromWire(new PeerVoteReplyDTO(3, false, 'node-c', VoteStage::Election, 3, 1, 1)->toJson());

        $this->assertInstanceOf(PeerVoteReplyDTO::class, $parsed);
        $this->assertFalse($parsed->voteGranted);
    }

    public function testHeartbeatRoundTripsThroughTheWire(): void
    {
        $frame = new PeerHeartbeatDTO(9, 'node-a', true);

        $parsed = PeerDTO::fromWire($frame->toJson());

        $this->assertInstanceOf(PeerHeartbeatDTO::class, $parsed);
        $this->assertSame(9, $parsed->term);
        $this->assertSame('node-a', $parsed->leaderId);
        $this->assertTrue($parsed->webSocketOpen);
    }

    /** @param string $field Required field the sender left out */
    #[TestWith(['term'])]
    #[TestWith(['candidateId'])]
    #[TestWith(['stage'])]
    #[TestWith(['record'])]
    public function testRequestVoteRejectsAFrameWithoutARequiredField(string $field): void
    {
        $data = new PeerRequestVoteDTO(1, 'node-a', VoteStage::Election, $this->record(0))->toArray();
        unset($data[$field]);
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire(json_encode($data));
    }

    /** @param string $field Required field the sender left out */
    #[TestWith(['term'])]
    #[TestWith(['voteGranted'], 'a missing grant must not be counted as a withheld one')]
    #[TestWith(['voterId'])]
    #[TestWith(['stage'])]
    #[TestWith(['askedTerm'])]
    #[TestWith(['recordTerm'])]
    #[TestWith(['recordNumber'])]
    public function testVoteReplyRejectsAFrameWithoutARequiredField(string $field): void
    {
        $data = new PeerVoteReplyDTO(1, true, 'node-a', VoteStage::Election, 1, 0, 1)->toArray();
        unset($data[$field]);
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire(json_encode($data));
    }

    public function testVotingFramesRejectAStageThisProtocolDoesNotKnow(): void
    {
        $request = new PeerRequestVoteDTO(1, 'node-a', VoteStage::Poll, $this->record(0))->toArray();
        $reply = new PeerVoteReplyDTO(1, true, 'node-a', VoteStage::Poll, 1, 0, 1)->toArray();
        foreach ([$request, $reply] as $data) {
            $data['stage'] = 'rehearsal';
            try {
                PeerDTO::fromWire(json_encode($data));
                $this->fail('A frame of an unknown stage was read');
            } catch (PeerTransportException $failure) {
                $this->assertStringContainsString('unknown stage', $failure->getMessage());
            }
        }
    }

    public function testRequestVoteRejectsARecordWithoutVoters(): void
    {
        $data = new PeerRequestVoteDTO(1, 'node-a', VoteStage::Election, $this->record(0))->toArray();
        $data['record']['voters'] = [];
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire(json_encode($data));
    }

    public function testVoteReplyRejectsARecordVersionThatCannotExist(): void
    {
        $data = new PeerVoteReplyDTO(1, true, 'node-a', VoteStage::Election, 1, 0, 1)->toArray();
        $data['recordNumber'] = 0;
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire(json_encode($data));
    }

    public function testHeartbeatRejectsMissingLeaderId(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire('{"type":"peer_heartbeat","term":1}');
    }

    public function testHeartbeatRejectsAFrameWithoutItsTerm(): void
    {
        // Term 0 is the term before any election: read into a missing field, it
        // asserts a leader of a term no node in the set is in.
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire('{"type":"peer_heartbeat","leaderId":"node-a"}');
    }

    public function testHeartbeatRejectsAFrameWithoutWebSocketReadiness(): void
    {
        $this->expectException(PeerTransportException::class);

        PeerDTO::fromWire('{"type":"peer_heartbeat","term":1,"leaderId":"node-a"}');
    }

    /**
     * @param int $term Author term of the record
     * @return VoterSetRecord First voter set of two masters
     */
    private function record(int $term): VoterSetRecord
    {
        return new VoterSetRecord($term, 1, [
            new VoterPair('node-a', PeerTestVoting::fileId('node-a')), new VoterPair('node-b', PeerTestVoting::fileId('node-b')),
        ], null);
    }
}

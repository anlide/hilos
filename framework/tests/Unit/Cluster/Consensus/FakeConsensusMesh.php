<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Consensus;

use Closure;
use Hilos\Cluster\Consensus\ConsensusMesh;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestVoting;

/**
 * Fake mesh capturing what the coordinator sends and reporting a settable liveness.
 */
final class FakeConsensusMesh implements ConsensusMesh
{
    /** @var list<string> Online master node ids returned to the coordinator */
    public array $online = [];

    /** @var list<PeerDTO> Frames broadcast to the master set */
    public array $broadcasts = [];

    /** @var list<array{nodeId: string, frame: PeerDTO}> Frames unicast to a single master */
    public array $unicasts = [];

    /** @var list<array{string, VoterSetRecord, Closure(PeerRequestOutcome): void}> Masters asked to save a record */
    public array $recordRequests = [];

    /** @var array<string, string> Files that replaced the fixture's own, by master */
    public array $fileIds = [];

    /** @var ?Closure(string): void Reacts to the sending of a record request to a master */
    public ?Closure $onRecordRequest = null;

    /** @var ?Closure(): void Observes the publication of a voting fact */
    public ?Closure $onVotingPublication = null;

    /** @var ?Closure(int, bool): void Records or reacts to the local leadership claim */
    public ?Closure $onPublication = null;

    /** @var ?Closure(PeerDTO): void Observes the exact outgoing frame at admission */
    public ?Closure $onSend = null;

    public function liveMasterFileId(string $nodeId): ?string
    {
        return in_array($nodeId, $this->online, true) ? ($this->fileIds[$nodeId] ?? PeerTestVoting::fileId($nodeId)) : null;
    }

    public function publishLocalVoting(): void
    {
        $this->onVotingPublication?->__invoke();
    }

    /**
     * @param int $term Term passed to the test's publication callback
     * @param bool $leads Local claim at this epoch
     */
    public function publishLeadership(int $term, bool $leads): void
    {
        $this->onPublication?->__invoke($term, $leads);
    }

    public function broadcastToMasters(PeerDTO $frame): void
    {
        $this->onSend?->__invoke($frame);
        $this->broadcasts[] = $frame;
    }

    public function sendToMaster(string $nodeId, PeerDTO $frame): void
    {
        $this->onSend?->__invoke($frame);
        $this->unicasts[] = ['nodeId' => $nodeId, 'frame' => $frame];
    }

    public function sendVoterRecord(string $nodeId, VoterSetRecord $record, Closure $onOutcome): void
    {
        $this->recordRequests[] = [$nodeId, $record, $onOutcome];
        $this->onRecordRequest?->__invoke($nodeId);
    }

    /** @return list<string> Masters asked to save a record, in the order of the requests */
    public function askedForRecord(): array
    {
        return array_column($this->recordRequests, 0);
    }

    /**
     * @param int $request Position of the request in the order they were sent
     * @param PeerRequestOutcome $outcome How it ended
     */
    public function answerRecordRequest(int $request, PeerRequestOutcome $outcome): void
    {
        ($this->recordRequests[$request][2])($outcome);
    }

    /**
     * @return list<PeerRequestVoteDTO> Request-vote frames broadcast so far
     */
    public function requestVotes(): array
    {
        return array_values(array_filter(
            $this->broadcasts,
            static fn(PeerDTO $frame): bool => $frame instanceof PeerRequestVoteDTO,
        ));
    }

    /**
     * @return list<PeerHeartbeatDTO> Heartbeat frames broadcast so far
     */
    public function heartbeats(): array
    {
        return array_values(array_filter(
            $this->broadcasts,
            static fn(PeerDTO $frame): bool => $frame instanceof PeerHeartbeatDTO,
        ));
    }

    /**
     * @return PeerVoteReplyDTO The most recent vote-reply unicast
     */
    public function lastVoteReply(): PeerVoteReplyDTO
    {
        $frame = $this->unicasts[array_key_last($this->unicasts)]['frame'];
        assert($frame instanceof PeerVoteReplyDTO);

        return $frame;
    }

    /**
     * @return string Node id targeted by the most recent unicast
     */
    public function lastUnicastNodeId(): string
    {
        return $this->unicasts[array_key_last($this->unicasts)]['nodeId'];
    }
}

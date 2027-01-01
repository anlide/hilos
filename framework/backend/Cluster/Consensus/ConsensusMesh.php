<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Closure;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Random\RandomException;

/**
 * Outbound port the coordinator uses to reach the master peers and read liveness.
 *
 * This is the seam between the pure consensus state machine and the peer
 * transport: the coordinator never touches sockets or the registry directly, it
 * asks the mesh who is online and hands it frames to deliver. The peer server
 * implements it over its peer transport and the membership registry; a test supplies a
 * fake so the state machine can be driven in isolation with an injected clock.
 */
interface ConsensusMesh
{
    /**
     * @param string $nodeId Remote master to look up
     * @return ?string File ID from a reconciled, current direct link with no membership gap
     */
    public function liveMasterFileId(string $nodeId): ?string;

    /**
     * Announces this master's voting fact after the term or the record behind it reaches disk.
     *
     * @throws ClusterException When the voting fact cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishLocalVoting(): void;

    /**
     * @param int $term Current term of the local coordinator
     * @param bool $leads Whether this node leads in that term
     * @throws ClusterException When the local leadership claim cannot be published
     * @throws RandomException When a membership recipient's session end encounters an entropy refusal
     */
    public function publishLeadership(int $term, bool $leads): void;

    /**
     * Delivers a consensus frame to every connected master peer.
     *
     * @param PeerDTO $frame Consensus frame to broadcast
     * @throws ClusterException When sending after a pending voting publication fails
     * @throws RandomException When a recipient cannot obtain entropy during admission or writer cleanup
     */
    public function broadcastToMasters(PeerDTO $frame): void;

    /**
     * Sends to the addressed master. Its session can hold numbered control between connections.
     *
     * @param string $nodeId Target master node id
     * @param PeerDTO $frame Consensus frame to send
     * @throws ClusterException When sending after a pending voting publication fails
     * @throws RandomException When peer admission or writer cleanup cannot obtain entropy
     */
    public function sendToMaster(string $nodeId, PeerDTO $frame): void;

    /**
     * Asks one master to save the record this leader wrote in its term. A done outcome carries what
     * the master has on disk as a {@see PeerVoterRecordStatusDTO}. The request is withdrawn before it
     * is sent once this node no longer leads with that record.
     *
     * @param string $nodeId Target master node id, a voter of the record or not
     * @param VoterSetRecord $record Record to save
     * @param Closure(PeerRequestOutcome): void $onOutcome Told once, never inside this call, and not at all by a node that prepares to stop
     * @throws RandomException When peer request admission or writer cleanup cannot obtain entropy
     */
    public function sendVoterRecord(string $nodeId, VoterSetRecord $record, Closure $onOutcome): void;
}

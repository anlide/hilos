<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Socket\Transport\BrowserSignalJsonShape;

/**
 * Thin envelope base for every framed message on the peer channel.
 *
 * Each frame type declares its delivery according to docs/agents/architecture/transport.md.
 * The peer link uses the class and lane to choose numbered control frames. Separate lane
 * scheduling belongs to HIL-2382 and the after-write mark and order groups to HIL-2383.
 *
 * A peer frame is newline-delimited JSON tagged with a `type`; this base uses that tag to
 * dispatch a raw frame to the right concrete DTO. The handshake frames share a payload shape via {@see PeerHandshakeDTO};
 * the membership-gossip frames ({@see PeerRosterDTO}, {@see PeerAnnounceDTO})
 * carry node entries; the consensus frames ({@see PeerRequestVoteDTO},
 * {@see PeerVoteReplyDTO}, {@see PeerHeartbeatDTO}) carry election terms; the
 * graceful-leave frame ({@see PeerNodeLeavingDTO}) announces a planned departure;
 * the placement frames ({@see PeerPlaceAgentDTO}, {@see PeerStopAgentDTO},
 * {@see PeerAgentStatusDTO}, {@see PeerPlacementQueryDTO}, {@see PeerPlacementReportDTO},
 * {@see PeerPlacementViewDTO}) launch, stop, and track agents placed on a named node, the last
 * of them handing the leader's whole picture back down so any node can tell where an agent
 * runs, and the request frame ({@see PeerPlacementRequestDTO}) travels the other way, a node
 * asking the leader to place an agent somebody just addressed, and the verdict frame
 * ({@see PeerPlacementVerdictDTO}) is the leader's answer to that ask, and the release frame
 * ({@see PeerPlacementReleaseDTO}) is a former leader telling the nodes that answered to it that
 * it leads no more; the signal-forward frame
 * ({@see PeerSignalDTO}) carries one resolved signal to an agent on another node; the
 * RT replication frame ({@see PeerRtSyncStreamDTO}) carries one RT sync fact, and the snapshot of
 * a collection to a node that just joined, from the node that owns it to the other nodes'
 * read-only copies, and the snapshot request ({@see PeerRtSnapshotRequestDTO}) asks the owner for
 * another snapshot once a copy lost its base; the connection-index frames
 * ({@see PeerConnectionsSnapshotDTO}, {@see PeerConnectionsDeltaDTO}) tell the mesh which
 * browser connections each node holds, so a signal can be addressed to the node a browser is
 * attached to, and the client-forward frame ({@see PeerClientSignalDTO}) is what that
 * addressing then sends; the fan-out frame ({@see PeerClientFanoutDTO}) is what the same
 * index cannot help with, since which browsers a fan-out reaches is answered by each node's
 * own subscription registry rather than by an address; the sibling-drop frame
 * ({@see PeerConnectionDropDTO}) asks every master to close rotated-session sockets
 * it holds, the page access re-decision frame ({@see PeerPageAccessReassessDTO})
 * carries an announcement to every node's workers, and the group leave-all frame
 * ({@see PeerGroupLeaveAllDTO}) drops every group membership of connections whose person
 * changed on every node; the reply frames
 * ({@see PeerHttpReplyDTO}, {@see PeerCommandReplyDTO}) return agent answers directly to the
 * node holding a parked connection; the claim frames
 * ({@see PeerRtClaimsDTO}, {@see PeerRtClaimsQueryDTO}, {@see PeerRtClaimRefusedDTO}) carry the
 * other half of the same subject the RT replication frames carry — not what a node wrote, but
 * the right it holds to write it, reported to the leader and answered only when two nodes claim
 * the same rows; the ask-for-a-copy frames ({@see PeerRtSnapshotQueryDTO},
 * {@see PeerRtReplicaOfferDTO}) run the same replication the other way round — a node holding
 * none of a collection asks for it, and any holder answers with rows to top up rather than
 * rows to replace, which is the one opening through which a non-owner hands RT state out; the
 * protected-mode frames ({@see PeerProtectedModeEnableDTO}, {@see PeerProtectedModeReadyDTO},
 * {@see PeerProtectedModeDisableDTO}) carry the initiator↔leader freeze hand-off that the
 * agent-signal fabric cannot deliver to a leader daemon, and their cluster-wide mirror
 * ({@see PeerProtectedModeQuiesceDTO}, {@see PeerProtectedModeWindowDTO}, {@see PeerProtectedModeQuiescedDTO},
 * {@see PeerProtectedModeSettledDTO}, {@see PeerProtectedModeLiftDTO}) carries the
 * leader↔follower freeze the leader drives, and the verification frames
 * ({@see PeerProtectedModeVerifyDTO}, {@see PeerProtectedModePassDTO},
 * {@see PeerProtectedModeCircleDTO}) travel both ways — the initiator's node to the leader, the
 * leader to every follower — so each node holds the same window, the same passes and the same
 * photographed circle, while the close back out of that window ({@see PeerProtectedModeRefreezeDTO})
 * travels from the initiator's node to the leader only (HIL-1128); the liveness frames
 * ({@see PeerPingDTO}, {@see PeerPongDTO}) keep a quiet link proven alive.
 * All extend this base directly.
 */
abstract class PeerDTO extends BaseDTO
{
    /** @var string Envelope key naming the message type */
    public const string TYPE = 'type';

    /**
     * Returns the wire message type of this frame.
     *
     * @return string Message type
     */
    abstract public function getType(): string;

    /**
     * @return PeerFrameDelivery Delivery declared for the frame type
     */
    abstract public static function delivery(): PeerFrameDelivery;

    /** @return PeerFrameDelivery Delivery of this individual frame */
    public function frameDelivery(): PeerFrameDelivery
    {
        return static::delivery();
    }

    /**
     * Parses a newline-delimited JSON peer frame into its concrete DTO, preserving
     * route parameter maps in addressed Service keys rows.
     *
     * @param string $json One JSON frame from the peer channel
     * @return self Parsed frame
     * @throws PeerTransportException When the frame is malformed or carries an unknown type
     */
    public static function fromWire(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new PeerTransportException('Peer frame is not a JSON object');
        }

        return self::fromWireData($data, $json);
    }

    /**
     * @param array<string, mixed> $data Associatively decoded peer frame
     * @param string $json Original JSON of the same frame, used to recover object/list shapes
     * @return self Parsed frame
     * @throws PeerTransportException When the type is unknown or its payload is malformed
     */
    public static function fromWireData(array $data, string $json): self
    {
        $typeValue = $data[self::TYPE] ?? null;
        $type = is_string($typeValue) ? $typeValue : null;

        if ($type === PeerClientSignalDTO::MESSAGE_TYPE) {
            $data = BrowserSignalJsonShape::restore($data, $json, PeerClientSignalDTO::FIELD_SIGNAL);
        }

        return match ($type) {
            PeerHelloDTO::MESSAGE_TYPE => PeerHelloDTO::fromArray($data),
            PeerWelcomeDTO::MESSAGE_TYPE => PeerWelcomeDTO::fromArray($data),
            PeerReadyDTO::MESSAGE_TYPE => PeerReadyDTO::fromArray($data),
            PeerReadyAckDTO::MESSAGE_TYPE => PeerReadyAckDTO::fromArray($data),
            PeerDrainDTO::MESSAGE_TYPE => PeerDrainDTO::fromArray($data),
            PeerSessionAckDTO::MESSAGE_TYPE => PeerSessionAckDTO::fromArray($data),
            PeerRosterDTO::MESSAGE_TYPE => PeerRosterDTO::fromArray($data),
            PeerAnnounceDTO::MESSAGE_TYPE => PeerAnnounceDTO::fromArray($data),
            PeerRequestVoteDTO::MESSAGE_TYPE => PeerRequestVoteDTO::fromArray($data),
            PeerVoteReplyDTO::MESSAGE_TYPE => PeerVoteReplyDTO::fromArray($data),
            PeerHeartbeatDTO::MESSAGE_TYPE => PeerHeartbeatDTO::fromArray($data),
            PeerNodeLeavingDTO::MESSAGE_TYPE => PeerNodeLeavingDTO::fromArray($data),
            PeerPlaceAgentDTO::MESSAGE_TYPE => PeerPlaceAgentDTO::fromArray($data),
            PeerStopAgentDTO::MESSAGE_TYPE => PeerStopAgentDTO::fromArray($data),
            PeerAgentStatusDTO::MESSAGE_TYPE => PeerAgentStatusDTO::fromArray($data),
            PeerPlacementQueryDTO::MESSAGE_TYPE => PeerPlacementQueryDTO::fromArray($data),
            PeerPlacementReleaseDTO::MESSAGE_TYPE => PeerPlacementReleaseDTO::fromArray($data),
            PeerPlacementReportDTO::MESSAGE_TYPE => PeerPlacementReportDTO::fromArray($data),
            PeerPlacementViewDTO::MESSAGE_TYPE => PeerPlacementViewDTO::fromArray($data),
            PeerPlacementRequestDTO::MESSAGE_TYPE => PeerPlacementRequestDTO::fromArray($data),
            PeerAgentRestartDTO::MESSAGE_TYPE => PeerAgentRestartDTO::fromArray($data),
            PeerPlacementVerdictDTO::MESSAGE_TYPE => PeerPlacementVerdictDTO::fromArray($data),
            PeerRequestOutcomeDTO::MESSAGE_TYPE => PeerRequestOutcomeDTO::fromArray($data, $json),
            PeerSignalDTO::MESSAGE_TYPE => PeerSignalDTO::fromArray($data),
            PeerUploadReserveDTO::MESSAGE_TYPE => PeerUploadReserveDTO::fromArray($data),
            PeerUploadGrantedDTO::MESSAGE_TYPE => PeerUploadGrantedDTO::fromArray($data),
            PeerUploadAcceptedDTO::MESSAGE_TYPE => PeerUploadAcceptedDTO::fromArray($data),
            PeerUploadReleaseDTO::MESSAGE_TYPE => PeerUploadReleaseDTO::fromArray($data),
            PeerRtSyncStreamDTO::MESSAGE_TYPE => PeerRtSyncStreamDTO::fromArray($data),
            PeerDbSyncDTO::MESSAGE_TYPE => PeerDbSyncDTO::fromArray($data),
            PeerSourceInterestDTO::MESSAGE_TYPE => PeerSourceInterestDTO::fromArray($data),
            PeerSourceInterestAnsweredDTO::MESSAGE_TYPE => PeerSourceInterestAnsweredDTO::fromArray($data),
            PeerRtClaimsDTO::MESSAGE_TYPE => PeerRtClaimsDTO::fromArray($data),
            PeerRtClaimsQueryDTO::MESSAGE_TYPE => PeerRtClaimsQueryDTO::fromArray($data),
            PeerRtClaimRefusedDTO::MESSAGE_TYPE => PeerRtClaimRefusedDTO::fromArray($data),
            PeerRtSnapshotQueryDTO::MESSAGE_TYPE => PeerRtSnapshotQueryDTO::fromArray($data),
            PeerRtSnapshotRequestDTO::MESSAGE_TYPE => PeerRtSnapshotRequestDTO::fromArray($data),
            PeerRtReplicaOfferDTO::MESSAGE_TYPE => PeerRtReplicaOfferDTO::fromArray($data),
            PeerClientSignalDTO::MESSAGE_TYPE => PeerClientSignalDTO::fromArray($data),
            PeerClientFanoutDTO::MESSAGE_TYPE => PeerClientFanoutDTO::fromArray($data),
            PeerConnectionDropDTO::MESSAGE_TYPE => PeerConnectionDropDTO::fromArray($data),
            PeerPageAccessReassessDTO::MESSAGE_TYPE => PeerPageAccessReassessDTO::fromArray($data),
            PeerGroupLeaveAllDTO::MESSAGE_TYPE => PeerGroupLeaveAllDTO::fromArray($data),
            PeerHttpReplyDTO::MESSAGE_TYPE => PeerHttpReplyDTO::fromArray($data),
            PeerCommandReplyDTO::MESSAGE_TYPE => PeerCommandReplyDTO::fromArray($data),
            PeerConnectionsSnapshotDTO::MESSAGE_TYPE => PeerConnectionsSnapshotDTO::fromArray($data),
            PeerConnectionsDeltaDTO::MESSAGE_TYPE => PeerConnectionsDeltaDTO::fromArray($data),
            PeerProtectedModeEnableDTO::MESSAGE_TYPE => PeerProtectedModeEnableDTO::fromArray($data),
            PeerProtectedModeReadyDTO::MESSAGE_TYPE => PeerProtectedModeReadyDTO::fromArray($data),
            PeerProtectedModeRefusedDTO::MESSAGE_TYPE => PeerProtectedModeRefusedDTO::fromArray($data),
            PeerProtectedModeDisableDTO::MESSAGE_TYPE => PeerProtectedModeDisableDTO::fromArray($data),
            PeerProtectedModeQuiesceDTO::MESSAGE_TYPE => PeerProtectedModeQuiesceDTO::fromArray($data),
            PeerProtectedModeWindowDTO::MESSAGE_TYPE => PeerProtectedModeWindowDTO::fromArray($data),
            PeerProtectedModeSyncDTO::MESSAGE_TYPE => PeerProtectedModeSyncDTO::fromArray($data),
            PeerProtectedModeSyncedDTO::MESSAGE_TYPE => PeerProtectedModeSyncedDTO::fromArray($data),
            PeerProtectedModeQuiescedDTO::MESSAGE_TYPE => PeerProtectedModeQuiescedDTO::fromArray($data),
            PeerProtectedModeSettledDTO::MESSAGE_TYPE => PeerProtectedModeSettledDTO::fromArray($data),
            PeerProtectedModeNodeReportDTO::MESSAGE_TYPE => PeerProtectedModeNodeReportDTO::fromArray($data),
            PeerDbReHydrateDTO::MESSAGE_TYPE => PeerDbReHydrateDTO::fromArray($data),
            PeerDbReHydratedDTO::MESSAGE_TYPE => PeerDbReHydratedDTO::fromArray($data),
            PeerProtectedModeLiftDTO::MESSAGE_TYPE => PeerProtectedModeLiftDTO::fromArray($data),
            PeerProtectedModeVerifyDTO::MESSAGE_TYPE => PeerProtectedModeVerifyDTO::fromArray($data),
            PeerProtectedModeProgressDTO::MESSAGE_TYPE => PeerProtectedModeProgressDTO::fromArray($data),
            PeerProtectedModePassDTO::MESSAGE_TYPE => PeerProtectedModePassDTO::fromArray($data),
            PeerProtectedModeAdmitDTO::MESSAGE_TYPE => PeerProtectedModeAdmitDTO::fromArray($data),
            PeerProtectedModeCircleDTO::MESSAGE_TYPE => PeerProtectedModeCircleDTO::fromArray($data),
            PeerProtectedModeRefreezeDTO::MESSAGE_TYPE => PeerProtectedModeRefreezeDTO::fromArray($data),
            PeerPingDTO::MESSAGE_TYPE => PeerPingDTO::fromArray($data),
            PeerPongDTO::MESSAGE_TYPE => PeerPongDTO::fromArray($data),
            PeerClockProbeDTO::MESSAGE_TYPE => PeerClockProbeDTO::fromArray($data),
            PeerClockReplyDTO::MESSAGE_TYPE => PeerClockReplyDTO::fromArray($data),
            default => throw new PeerTransportException(
                "Unknown peer frame type: '" . ($type ?? get_debug_type($typeValue)) . "'",
            ),
        };
    }

    /**
     * @param array<string, mixed> $data Frame payload
     * @return int Authority term carried by the frame
     * @throws PeerTransportException When the term is missing or malformed
     */
    protected static function readAuthorityTerm(array $data): int
    {
        $term = $data[PeerPlacementQueryDTO::FIELD_AUTHORITY_TERM] ?? null;
        if (!is_int($term) || $term < 0) {
            throw new PeerTransportException('Peer frame has an invalid authority term');
        }

        return $term;
    }

    /**
     * @param array<string, mixed> $data Frame payload
     * @param string $field Correlation field owned by the frame
     * @return string Exact correlation id carried by the frame
     * @throws PeerTransportException When the id is missing or malformed
     */
    protected static function readCorrelationId(array $data, string $field): string
    {
        $id = $data[$field] ?? null;
        if (!is_string($id) || trim($id) === '') {
            throw new PeerTransportException("Peer frame has an invalid {$field}");
        }

        return $id;
    }

    /**
     * Reads one accept-key list out of a connection-index frame.
     *
     * Shared by {@see PeerConnectionsSnapshotDTO} and {@see PeerConnectionsDeltaDTO}, the
     * latter carrying two such lists. Strict where {@see normalizeCapabilities()} is lenient,
     * and for a reason: a capability tag nobody understands is noise, but an accept key is the
     * address a signal is delivered to, so a blank or non-string entry would index a
     * connection nothing can ever reach. Such a frame is refused whole rather than thinned.
     *
     * @param array<string, mixed> $data Frame payload
     * @param string $field Payload key holding the list
     * @param string $frameName How the frame names itself in the failure message
     * @return list<string> Accept keys as read from the wire
     * @throws PeerTransportException When the field is absent or holds anything but accept keys
     */
    public static function readAcceptKeys(array $data, string $field, string $frameName): array
    {
        $raw = $data[$field] ?? null;
        if (!is_array($raw)) {
            throw new PeerTransportException("Peer connections {$frameName} is missing the '{$field}' list");
        }

        $acceptKeys = [];
        foreach ($raw as $acceptKey) {
            if (!is_string($acceptKey) || $acceptKey === '') {
                throw new PeerTransportException("Peer connections {$frameName} carries a malformed accept key");
            }

            $acceptKeys[] = $acceptKey;
        }

        return $acceptKeys;
    }

    /**
     * Reads the list of placement-gate refusals a placement frame carries (HIL-447).
     *
     * Shared by {@see PeerAgentStatusDTO} and {@see PeerPlacementVerdictDTO}. The key is always
     * written, so an absent one is a malformed frame rather than an empty list, and one bad
     * refusal refuses the whole frame: the list is the reason a placement failed, and a thinned
     * one would name a different reason.
     *
     * @param array<string, mixed> $data Frame payload
     * @param string $field Payload key holding the list
     * @param string $frameName How the frame names itself in the failure message
     * @return list<PlacementRefusal> Refusals as read from the wire
     * @throws PeerTransportException When the field is absent, is not a list, or holds a malformed refusal
     */
    public static function readPlacementRefusals(array $data, string $field, string $frameName): array
    {
        $raw = $data[$field] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new PeerTransportException("Peer {$frameName} frame is missing the '{$field}' list");
        }

        $refusals = [];
        foreach ($raw as $refusal) {
            if (!is_array($refusal)) {
                throw new PeerTransportException("Peer {$frameName} frame carries a refusal that is not an object");
            }

            $refusals[] = PlacementRefusal::fromArray($refusal);
        }

        return $refusals;
    }

    /**
     * Normalizes a wire capabilities value into a clean list of string tags.
     *
     * Shared by every frame that carries a node's capabilities, so blank and
     * non-string entries are dropped consistently.
     *
     * @param mixed $raw Raw capabilities value from the wire
     * @return list<string> Capability tags
     */
    public static function normalizeCapabilities(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $tags = [];
        foreach ($raw as $tag) {
            if (is_string($tag) && $tag !== '') {
                $tags[] = $tag;
            }
        }

        return $tags;
    }
}

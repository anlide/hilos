<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Placement\PlacementRefusal;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Transport\BrowserSignalJsonShape;

/**
 * Thin envelope base for every framed message on the peer channel.
 *
 * Each frame type declares its delivery according to docs/agents/architecture/transport.md.
 * The peer link uses the instance declaration to number guaranteed control and schedule each frame on its declared lane.
 * The receiving session applies the after-write mark and order groups.
 *
 * A peer frame is newline-delimited JSON tagged with a `type`; this base uses that tag to
 * dispatch a raw frame to the right concrete DTO. The handshake frames share a payload shape via {@see PeerHandshakeDTO};
 * the topic frames ({@see PeerTopicSnapshotDTO}, {@see PeerTopicChangeDTO})
 * carry membership entries, leadership, planned departure, the owner's placement mode and the browser
 * connection index; the consensus frames ({@see PeerRequestVoteDTO},
 * {@see PeerVoteReplyDTO}, {@see PeerHeartbeatDTO}) carry election terms, and
 * {@see PeerVoterRecordDTO} asks a master to save its leader's voter record, with
 * {@see PeerVoterRecordStatusDTO} as its nested reply; the
 * placement requests ({@see PeerPlaceAgentDTO}, {@see PeerStopAgentDTO}) launch and stop exact
 * orders. Their outcomes can carry {@see PeerAgentStatusDTO} as a nested reply. The hosted-agents
 * and placement-view topics publish each node's facts and the leader's routing picture.
 * {@see PeerPlacementModeDTO} orders a node to open or block itself for new placed work, and
 * {@see PeerPlacementModeStatusDTO} is the nested reply naming the mode the node is in.
 * {@see PeerLeaderCommandDTO} carries an operator's cordon, uncordon, join or vote request to the leader, with
 * {@see PeerLeaderCommandResultDTO} as its nested reply.
 * {@see PeerPlacementRequestDTO} asks the leader to place an agent somebody just addressed, and the verdict
 * frame
 * ({@see PeerPlacementVerdictDTO}) is the leader's answer to that ask; the signal-forward frame
 * ({@see PeerSignalDTO}) carries one resolved signal to an agent on another node; the
 * RT replication frame ({@see PeerRtSyncStreamDTO}) carries one RT sync fact, and the snapshot of
 * a collection to a node that just joined, from the node that owns it to the other nodes'
 * read-only copies, and the snapshot request ({@see PeerRtSnapshotRequestDTO}) asks the owner for
 * another snapshot once a copy lost its base; the browser connections topic tells the mesh which
 * browser connections each node holds, so a signal can be addressed to the node a browser is
 * attached to, and the client-forward frame ({@see PeerClientSignalDTO}) is what that
 * addressing then sends; the fan-out frame ({@see PeerClientFanoutDTO}) is what the same
 * index cannot help with, since which browsers a fan-out reaches is answered by each node's
 * own subscription registry. The browser connections topic also carries orders to close
 * rotated-session sockets, remove group memberships, and reassess page access, along with
 * applied records from their recipients. The reply frames
 * ({@see PeerHttpReplyDTO}, {@see PeerCommandReplyDTO}) return agent answers directly to the
 * node holding a parked connection; the RT claims topic publishes each node's right to make
 * RT writes. Only the leader judges overlapping claims and publishes the addressed refusals topic
 * to their losing node. The ask-for-a-copy frames ({@see PeerRtSnapshotQueryDTO},
 * {@see PeerRtReplicaOfferDTO}) run the same replication the other way round — a node holding
 * none of a collection asks for it, and any holder answers with rows to top up rather than
 * rows to replace, which is the one opening through which a non-owner hands RT state out; the
 * protected-mode frames ({@see PeerProtectedModeEnableDTO}, {@see PeerProtectedModeReadyDTO},
 * {@see PeerProtectedModeDisableDTO}) carry the initiator↔leader freeze hand-off that the
 * agent-signal fabric cannot deliver to a leader daemon. The freeze topic in
 * {@see PeerFreezePartDTO} supplies the leader's target, including its accepted window, and each
 * participant's local effects and accumulated window input.
 * Existing verification actions carry passes, admissions and the verifier circle alongside it. The liveness frames
 * ({@see PeerPingDTO}, {@see PeerPongDTO}) keep a quiet link proven alive.
 * All extend this base directly.
 */
abstract class PeerDTO extends BaseDTO
{
    /** @var string Envelope key naming the message type */
    public const string TYPE = 'type';

    /** @var string Shared key naming the authority term of a placement operation */
    public const string FIELD_AUTHORITY_TERM = 'authorityTerm';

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
     * route parameter maps in addressed Service keys rows and release maps in freeze topics.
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
     * @param bool $deferConnectionsIndex Whether the native session will check the reassessment index
     * @return self Parsed frame
     * @throws PeerTransportException When the type is unknown or its payload is malformed
     */
    public static function fromWireData(array $data, string $json, bool $deferConnectionsIndex = false): self
    {
        $typeValue = $data[self::TYPE] ?? null;
        $type = is_string($typeValue) ? $typeValue : null;

        if ($type === PeerClientSignalDTO::MESSAGE_TYPE) {
            $data = BrowserSignalJsonShape::restore($data, $json, PeerClientSignalDTO::FIELD_SIGNAL);
        } elseif ($type === PeerSignalDTO::MESSAGE_TYPE) {
            $data = HttpRequestDTO::restoreSignalJsonHeaders($data, $json, PeerSignalDTO::FIELD_SIGNAL);
        }

        return match ($type) {
            PeerHelloDTO::MESSAGE_TYPE => PeerHelloDTO::fromArray($data),
            PeerWelcomeDTO::MESSAGE_TYPE => PeerWelcomeDTO::fromArray($data),
            PeerResumeConfirmDTO::MESSAGE_TYPE => PeerResumeConfirmDTO::fromArray($data),
            PeerResumeDecisionDTO::MESSAGE_TYPE => PeerResumeDecisionDTO::fromArray($data),
            PeerSessionAckDTO::MESSAGE_TYPE => PeerSessionAckDTO::fromArray($data),
            PeerTopicSnapshotDTO::MESSAGE_TYPE => PeerTopicSnapshotDTO::fromArray($data, $json, deferConnectionsIndex: $deferConnectionsIndex),
            PeerTopicChangeDTO::MESSAGE_TYPE => PeerTopicChangeDTO::fromArray($data, $json),
            PeerFreezePartDTO::MESSAGE_TYPE => PeerFreezePartDTO::fromArray($data),
            PeerTopicResyncDTO::MESSAGE_TYPE => PeerTopicResyncDTO::fromArray($data),
            PeerRequestVoteDTO::MESSAGE_TYPE => PeerRequestVoteDTO::fromArray($data),
            PeerVoteReplyDTO::MESSAGE_TYPE => PeerVoteReplyDTO::fromArray($data),
            PeerVoterRecordDTO::MESSAGE_TYPE => PeerVoterRecordDTO::fromArray($data),
            PeerVoterRecordStatusDTO::MESSAGE_TYPE => PeerVoterRecordStatusDTO::fromArray($data),
            PeerHeartbeatDTO::MESSAGE_TYPE => PeerHeartbeatDTO::fromArray($data),
            PeerPlaceAgentDTO::MESSAGE_TYPE => PeerPlaceAgentDTO::fromArray($data),
            PeerStopAgentDTO::MESSAGE_TYPE => PeerStopAgentDTO::fromArray($data),
            PeerPlacementModeDTO::MESSAGE_TYPE => PeerPlacementModeDTO::fromArray($data),
            PeerPlacementModeStatusDTO::MESSAGE_TYPE => PeerPlacementModeStatusDTO::fromArray($data),
            PeerNodeDrainDTO::MESSAGE_TYPE => PeerNodeDrainDTO::fromArray($data),
            PeerNodeDrainStatusDTO::MESSAGE_TYPE => PeerNodeDrainStatusDTO::fromArray($data, $json),
            PeerPlacementRequestDTO::MESSAGE_TYPE => PeerPlacementRequestDTO::fromArray($data),
            PeerLeaderCommandDTO::MESSAGE_TYPE => PeerLeaderCommandDTO::fromArray($data),
            PeerLeaderCommandResultDTO::MESSAGE_TYPE => PeerLeaderCommandResultDTO::fromArray($data),
            PeerVisitClaimDTO::MESSAGE_TYPE => PeerVisitClaimDTO::fromArray($data),
            PeerAgentRestartDTO::MESSAGE_TYPE => PeerAgentRestartDTO::fromArray($data),
            PeerPlacementVerdictDTO::MESSAGE_TYPE => PeerPlacementVerdictDTO::fromArray($data),
            PeerRequestOutcomeDTO::MESSAGE_TYPE => PeerRequestOutcomeDTO::fromArray($data, $json),
            PeerRequestWorkingDTO::MESSAGE_TYPE => PeerRequestWorkingDTO::fromArray($data),
            PeerSignalDTO::MESSAGE_TYPE => PeerSignalDTO::fromArray($data),
            PeerUploadReserveDTO::MESSAGE_TYPE => PeerUploadReserveDTO::fromArray($data),
            PeerUploadGrantedDTO::MESSAGE_TYPE => PeerUploadGrantedDTO::fromArray($data),
            PeerUploadAcceptedDTO::MESSAGE_TYPE => PeerUploadAcceptedDTO::fromArray($data),
            PeerUploadReleaseDTO::MESSAGE_TYPE => PeerUploadReleaseDTO::fromArray($data),
            PeerRtSyncStreamDTO::MESSAGE_TYPE => PeerRtSyncStreamDTO::fromArray($data),
            PeerDbSyncDTO::MESSAGE_TYPE => PeerDbSyncDTO::fromArray($data),
            PeerSourceInterestAnsweredDTO::MESSAGE_TYPE => PeerSourceInterestAnsweredDTO::fromArray($data),
            PeerRtSnapshotQueryDTO::MESSAGE_TYPE => PeerRtSnapshotQueryDTO::fromArray($data),
            PeerRtSnapshotRequestDTO::MESSAGE_TYPE => PeerRtSnapshotRequestDTO::fromArray($data),
            PeerRtReplicaOfferDTO::MESSAGE_TYPE => PeerRtReplicaOfferDTO::fromArray($data),
            PeerClientSignalDTO::MESSAGE_TYPE => PeerClientSignalDTO::fromArray($data),
            PeerClientFanoutDTO::MESSAGE_TYPE => PeerClientFanoutDTO::fromArray($data),
            PeerHttpReplyDTO::MESSAGE_TYPE => PeerHttpReplyDTO::fromArray($data),
            PeerCommandReplyDTO::MESSAGE_TYPE => PeerCommandReplyDTO::fromArray($data),
            PeerProtectedModeEnableDTO::MESSAGE_TYPE => PeerProtectedModeEnableDTO::fromArray($data),
            PeerProtectedModeDisableDTO::MESSAGE_TYPE => PeerProtectedModeDisableDTO::fromArray($data),
            PeerProtectedModeNodeReportDTO::MESSAGE_TYPE => PeerProtectedModeNodeReportDTO::fromArray($data),
            PeerDbReHydrateDTO::MESSAGE_TYPE => PeerDbReHydrateDTO::fromArray($data),
            PeerDbReHydratedDTO::MESSAGE_TYPE => PeerDbReHydratedDTO::fromArray($data),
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
     * @internal Shared by peer frames and the RT claim refusal value.
     * @param array<string, mixed> $data Peer payload carrying a leadership term
     * @return int Authority term carried by the payload
     * @throws PeerTransportException When the term is missing or malformed
     */
    public static function readAuthorityTerm(array $data): int
    {
        $term = $data[self::FIELD_AUTHORITY_TERM] ?? null;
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
     * Reads an accept-key list from a browser connections topic body.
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

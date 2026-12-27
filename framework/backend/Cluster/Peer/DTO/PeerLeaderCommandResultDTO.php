<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Admission\NodeAdmissionOutcome;
use Hilos\Cluster\Admission\NodeAdmissionRefusal;
use Hilos\Cluster\Admission\NodeAdmissionResult;
use Hilos\Cluster\Admission\NodeWorkReadiness;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Constants\CliCommands;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use ValueError;

/** Leader's result carried in the reply of a completed peer request. */
final class PeerLeaderCommandResultDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_leader_command_result';
    public const string FIELD_COMMAND = PeerLeaderCommandDTO::FIELD_COMMAND;
    public const string FIELD_NODE_ID = PeerLeaderCommandDTO::FIELD_NODE_ID;
    public const string FIELD_AUTHORITY_TERM = PeerLeaderCommandDTO::FIELD_AUTHORITY_TERM;
    public const string FIELD_RESULT = ClusterCommandConstants::FIELD_RESULT;
    public const string FIELD_REFUSAL = 'refusal';
    public const string FIELD_MODE = ClusterCommandConstants::FIELD_MODE;
    public const string FIELD_REVISION = ClusterCommandConstants::FIELD_REVISION;
    public const string FIELD_CONFIRMED = ClusterCommandConstants::FIELD_CONFIRMED;
    public const string FIELD_REFUSAL_DETAIL = ClusterCommandConstants::FIELD_REFUSAL_DETAIL;
    public const string FIELD_NODE_NAME = ClusterCommandConstants::FIELD_NODE_NAME;
    public const string FIELD_NODE_ROLE = ClusterCommandConstants::FIELD_NODE_ROLE;
    public const string FIELD_ACCEPTED_START = ClusterCommandConstants::FIELD_ACCEPTED_START;
    public const string FIELD_HAS_VOTE = ClusterCommandConstants::FIELD_HAS_VOTE;
    public const string FIELD_WORK_READINESS = ClusterCommandConstants::FIELD_WORK_READINESS;

    /**
     * @param PeerLeaderCommandDTO $request Command identity echoed by the reply
     * @param NodePlacementModeOutcome|NodeAdmissionOutcome $outcome Leader's decision for that command
     * @throws PeerTransportException When the decision is inconsistent or belongs to another command or node
     */
    public function __construct(
        public readonly PeerLeaderCommandDTO $request,
        public readonly NodePlacementModeOutcome|NodeAdmissionOutcome $outcome,
    ) {
        if (($request->command === CliCommands::CLUSTER_JOIN) !== ($outcome instanceof NodeAdmissionOutcome)) {
            throw new PeerTransportException('Peer leader command and result disagree');
        }
        if ($outcome instanceof NodeAdmissionOutcome) {
            self::validateAdmission($request, $outcome);
            return;
        }
        if (($outcome->result === NodePlacementModeResult::Refused) !== ($outcome->refusal !== null)) {
            throw new PeerTransportException('A refusal reason belongs to a refused leader command');
        }
        if ($outcome->revision !== null && $outcome->revision < 0) {
            throw new PeerTransportException('Peer leader command result requires a nonnegative revision');
        }
        if ($outcome->confirmed && ($outcome->mode === null || $outcome->revision === null)) {
            throw new PeerTransportException('Confirmed placement mode requires both mode and revision');
        }
    }

    /** @return string Message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return PeerFrameDelivery Ordering inherited by the request outcome */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::Request, PeerLane::Control, afterWrites: false, orderGroups: [PeerOrderGroup::Placement]);
    }

    /**
     * @param PeerLeaderCommandDTO $request Command sent by the caller
     * @return bool Whether the reply echoes the command, exact node id and term
     */
    public function matchesRequest(PeerLeaderCommandDTO $request): bool
    {
        return $this->request->command === $request->command
            && $this->request->nodeId === $request->nodeId
            && $this->request->authorityTerm === $request->authorityTerm;
    }

    /** @return array<string, mixed> Command identity and result carried in the nested reply */
    public function toArray(): array
    {
        $fields = [self::TYPE => self::MESSAGE_TYPE] + $this->request->toArray() + [
            self::FIELD_RESULT => $this->outcome->result->value,
            self::FIELD_REFUSAL => $this->outcome->refusal?->value,
        ];
        if ($this->outcome instanceof NodeAdmissionOutcome) {
            return $fields + [
                self::FIELD_REFUSAL_DETAIL => $this->outcome->refusalDetail,
                self::FIELD_NODE_NAME => $this->outcome->nodeName,
                self::FIELD_NODE_ROLE => $this->outcome->role?->value,
                self::FIELD_ACCEPTED_START => $this->outcome->acceptedStart,
                self::FIELD_HAS_VOTE => $this->outcome->hasVote,
                self::FIELD_WORK_READINESS => $this->outcome->workReadiness?->value,
            ];
        }
        return $fields + [
            self::FIELD_MODE => $this->outcome->mode?->value,
            self::FIELD_REVISION => $this->outcome->revision,
            self::FIELD_CONFIRMED => $this->outcome->confirmed,
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded nested reply
     * @return static Restored result
     * @throws PeerTransportException When a reply field is missing, malformed or inconsistent
     */
    public static function fromArray(array $data): static
    {
        $request = PeerLeaderCommandDTO::fromArray($data);
        try {
            $result = self::requireString($data, self::FIELD_RESULT);
            $refusal = self::requireNullableString($data, self::FIELD_REFUSAL);
            if ($request->command === CliCommands::CLUSTER_JOIN) {
                $role = self::requireNullableString($data, self::FIELD_NODE_ROLE);
                $readiness = self::requireNullableString($data, self::FIELD_WORK_READINESS);
                $outcome = new NodeAdmissionOutcome(
                    $request->nodeId,
                    NodeAdmissionResult::from($result),
                    $refusal === null ? null : NodeAdmissionRefusal::from($refusal),
                    self::requireNullableString($data, self::FIELD_REFUSAL_DETAIL),
                    self::requireNullableString($data, self::FIELD_NODE_NAME),
                    $role === null ? null : NodeRole::from($role),
                    self::requireNullableString($data, self::FIELD_ACCEPTED_START),
                    self::requireBool($data, self::FIELD_HAS_VOTE),
                    $readiness === null ? null : NodeWorkReadiness::from($readiness),
                );
            } else {
                $mode = self::requireNullableString($data, self::FIELD_MODE);
                $outcome = new NodePlacementModeOutcome(
                    NodePlacementModeResult::from($result),
                    $refusal === null ? null : NodePlacementModeRefusal::from($refusal),
                    $mode === null ? null : NodePlacementMode::from($mode),
                    self::requireNullableInt($data, self::FIELD_REVISION),
                    self::requireBool($data, self::FIELD_CONFIRMED),
                );
            }
        } catch (InvalidFormatException | ValueError $exception) {
            throw new PeerTransportException('Peer leader command result is malformed', previous: $exception);
        }

        $reply = new static($request, $outcome);
        if (array_diff_key($data, $reply->toArray()) !== []) {
            throw new PeerTransportException('Unexpected fields for ' . $request->command . ' result');
        }
        return $reply;
    }

    /**
     * @param PeerLeaderCommandDTO $request Join request echoed by the reply
     * @param NodeAdmissionOutcome $outcome Leader's view of the requested node
     * @throws PeerTransportException When the admission fields contradict the request or decision
     */
    private static function validateAdmission(PeerLeaderCommandDTO $request, NodeAdmissionOutcome $outcome): void
    {
        if ($outcome->nodeId !== $request->nodeId) {
            throw new PeerTransportException('Admission result names another node');
        }
        if (($outcome->nodeName === null) !== ($outcome->role === null)
            || ($outcome->nodeName !== null && trim($outcome->nodeName) === '')) {
            throw new PeerTransportException('A known node requires both name and role');
        }
        if ($outcome->isAccepted()) {
            if ($outcome->nodeName === null || $outcome->acceptedStart === null || trim($outcome->acceptedStart) === ''
                || $outcome->workReadiness === null) {
                throw new PeerTransportException('Acceptance requires a known node, its start and work readiness');
            }
        } elseif ($outcome->acceptedStart !== null || $outcome->workReadiness !== null) {
            throw new PeerTransportException('Only an accepted node has an accepted start and work readiness');
        }
        if (($outcome->result === NodeAdmissionResult::Refused) !== ($outcome->refusal !== null)) {
            throw new PeerTransportException('An admission refusal requires a reason and only a refusal carries one');
        }
        if ($outcome->refusal === NodeAdmissionRefusal::HandshakeRefused) {
            if ($outcome->refusalDetail === null || trim($outcome->refusalDetail) === '') {
                throw new PeerTransportException('A refused handshake requires its reason');
            }
        } elseif ($outcome->refusalDetail !== null) {
            throw new PeerTransportException('Only a refused handshake carries a refusal detail');
        }
    }
}

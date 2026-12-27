<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerOrderGroup;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeOutcome;
use Hilos\Cluster\Placement\NodePlacementModeRefusal;
use Hilos\Cluster\Placement\NodePlacementModeResult;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;

/** Leader's result carried in the reply of a completed peer request. */
final class PeerLeaderCommandResultDTO extends PeerDTO
{
    public const string MESSAGE_TYPE = 'peer_leader_command_result';
    public const string FIELD_COMMAND = PeerLeaderCommandDTO::FIELD_COMMAND;
    public const string FIELD_NODE_ID = PeerLeaderCommandDTO::FIELD_NODE_ID;
    public const string FIELD_AUTHORITY_TERM = PeerLeaderCommandDTO::FIELD_AUTHORITY_TERM;
    public const string FIELD_RESULT = 'result';
    public const string FIELD_REFUSAL = 'refusal';
    public const string FIELD_MODE = 'mode';
    public const string FIELD_REVISION = 'revision';
    public const string FIELD_CONFIRMED = 'confirmed';

    /**
     * @param PeerLeaderCommandDTO $request Command identity echoed by the reply
     * @param NodePlacementModeOutcome $outcome Command result and the leader's placement view of the node
     * @throws PeerTransportException When the command result or placement view is inconsistent
     */
    public function __construct(public readonly PeerLeaderCommandDTO $request, public readonly NodePlacementModeOutcome $outcome)
    {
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
     * @return bool Whether the reply echoes the cordon command's exact node and term
     */
    public function matchesRequest(PeerLeaderCommandDTO $request): bool
    {
        return $this->request->nodeId === $request->nodeId && $this->request->authorityTerm === $request->authorityTerm;
    }

    /** @return array<string, mixed> Command identity and result carried in the nested reply */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE] + $this->request->toArray() + [
            self::FIELD_RESULT => $this->outcome->result->value,
            self::FIELD_REFUSAL => $this->outcome->refusal?->value,
            self::FIELD_MODE => $this->outcome->mode?->value,
            self::FIELD_REVISION => $this->outcome->revision,
            self::FIELD_CONFIRMED => $this->outcome->confirmed,
        ];
    }

    /**
     * @param array<string, mixed> Decoded nested reply
     * @return static Restored result
     * @throws PeerTransportException When a reply field is missing, malformed or inconsistent
     */
    public static function fromArray(array $data): static
    {
        $request = PeerLeaderCommandDTO::fromArray($data);
        foreach ([self::FIELD_REFUSAL, self::FIELD_MODE, self::FIELD_REVISION] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new PeerTransportException('Peer leader command result is missing ' . $field);
            }
        }

        try {
            $result = NodePlacementModeResult::tryFrom(self::requireString($data, self::FIELD_RESULT))
                ?? throw new PeerTransportException('Unknown peer leader command result');
            $refusal = self::optionalString($data, self::FIELD_REFUSAL);
            $mode = self::optionalString($data, self::FIELD_MODE);
            $revision = self::optionalInt($data, self::FIELD_REVISION);
            $confirmed = self::requireBool($data, self::FIELD_CONFIRMED);
        } catch (InvalidFormatException $exception) {
            throw new PeerTransportException('Peer leader command result is malformed', previous: $exception);
        }

        return new static($request, new NodePlacementModeOutcome(
            $result,
            $refusal === null ? null : (NodePlacementModeRefusal::tryFrom($refusal)
                ?? throw new PeerTransportException('Unknown peer leader command refusal')),
            $mode === null ? null : (NodePlacementMode::tryFrom($mode)
                ?? throw new PeerTransportException('Unknown peer leader command placement mode')),
            $revision,
            $confirmed,
        ));
    }
}

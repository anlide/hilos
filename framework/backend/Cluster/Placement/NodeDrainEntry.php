<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Constants\AgentConstants;
use InvalidArgumentException;

/** One POLICY address and the source's latest evidence about its drain. */
final readonly class NodeDrainEntry
{
    public const string FIELD_AGENT_TYPE = 'agentType';
    public const string FIELD_AGENT_INDEX = 'agentIndex';
    public const string FIELD_PLACEMENT_ID = 'placementId';
    public const string FIELD_STATE = 'state';
    public const string FIELD_NODE_ID = 'nodeId';
    public const string FIELD_REASON = 'reason';
    public const string FIELD_BUSY_UNTIL_MS = 'busyUntilMs';

    public const string PENDING = 'pending';
    public const string MOVING = 'moving';
    public const string REMAINING = 'remaining';
    public const string MOVED = 'moved';
    public const string WITHDRAWN = 'withdrawn';

    public const string PINNED = 'pinned';
    public const string BUSY = 'busy';
    public const string STATE_UNKNOWN = 'state_unknown';
    public const string NO_DESTINATION = 'no_destination';
    public const string RETURNED = 'returned';
    public const string WAITING = 'waiting';
    public const string INTERRUPTED = 'interrupted';
    public const string REFUSED = 'refused';
    public const string CANCELED = 'canceled';

    /**
     * @param string $agentType Non-blank agent type
     * @param ?string $agentIndex Index within that type, or null for a singleton
     * @param ?PlacementId $placementId Known order, required for a move in flight
     * @param string $state Drain state of the address
     * @param ?string $nodeId Confirmed holder, or null when none is confirmed
     * @param ?string $reason Obstacle or confirmed cancellation
     * @param ?int $busyUntilMs Host's estimate in UTC epoch milliseconds, never proof of release
     * @throws InvalidArgumentException When the address, state or its evidence is invalid
     */
    public function __construct(
        public string $agentType,
        public ?string $agentIndex,
        public ?PlacementId $placementId,
        public string $state,
        public ?string $nodeId,
        public ?string $reason = null,
        public ?int $busyUntilMs = null,
    ) {
        $validReason = match ($state) {
            self::PENDING, self::MOVING, self::MOVED => $reason === null,
            self::REMAINING => in_array($reason, [
                self::PINNED, self::BUSY, self::STATE_UNKNOWN, self::NO_DESTINATION, self::RETURNED, self::WAITING,
                self::INTERRUPTED, self::REFUSED,
            ], true),
            self::WITHDRAWN => $reason === self::CANCELED,
            default => false,
        };
        if (trim($agentType) === '' || !$validReason
            || ($state === self::MOVING && ($placementId === null || $nodeId === null))
            || ($busyUntilMs !== null && $reason !== self::BUSY)) {
            throw new InvalidArgumentException('Invalid address, state or evidence in a drain entry');
        }
    }

    /** @return string Address in the placement registry */
    public function agentId(): string
    {
        return $this->agentIndex === null ? $this->agentType : $this->agentType . AgentConstants::ID_SEPARATOR . $this->agentIndex;
    }

    /** @return array<string, mixed> The same address and evidence for put and read */
    public function toArray(): array
    {
        return [
            self::FIELD_AGENT_TYPE => $this->agentType,
            self::FIELD_AGENT_INDEX => $this->agentIndex,
            self::FIELD_PLACEMENT_ID => $this->placementId?->toArray(),
            self::FIELD_STATE => $this->state,
            self::FIELD_NODE_ID => $this->nodeId,
            self::FIELD_REASON => $this->reason,
            self::FIELD_BUSY_UNTIL_MS => $this->busyUntilMs,
        ];
    }
}

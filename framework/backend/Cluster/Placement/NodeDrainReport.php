<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use InvalidArgumentException;

/** The outcome of a drain request or read, with the placement mode that the source can confirm. */
final readonly class NodeDrainReport
{
    public const string NONE = 'none';
    public const string IN_PROGRESS = 'in_progress';
    public const string PARTIAL = 'partial';
    public const string COMPLETE = 'complete';
    public const string REFUSED = 'refused';
    public const string UNKNOWN = 'unknown';

    public const string NOT_LEADER = 'not_leader';
    public const string NO_QUORUM = 'no_quorum';
    public const string UNKNOWN_NODE = 'unknown_node';
    public const string MODE_UNCONFIRMED = 'mode_unconfirmed';
    public const string BUSY = 'busy';
    public const string NODE_REFUSED = 'node_refused';

    /**
     * @param string $nodeId Requested source node
     * @param ?string $start Known start of the source process
     * @param ?string $mode Known placement mode (open or blocked)
     * @param ?int $revision Known placement mode revision
     * @param bool $confirmed Whether the placement mode is confirmed
     * @param ?int $version Version for the requested drain, 0 for known absence
     * @param string $status Drain status
     * @param ?string $reason Refusal before beginning a drain
     * @param ?int $total Number of POLICY addresses, null while an active drain has no collected entries
     * @param ?int $moved Number of confirmed moves, when known
     * @param ?list<NodeDrainEntry> $remaining Outstanding POLICY addresses, when known
     * @param ?list<NodeDrainEntry> $withdrawn Confirmed cancellations, when known
     * @param ?list<string> $nodeDuties Per-node agent types, when known
     * @param ?list<string> $leaderDuties Leader-hosted types if the source leads, when known
     */
    public function __construct(
        public string $nodeId,
        public ?string $start,
        public ?string $mode,
        public ?int $revision,
        public bool $confirmed,
        public ?int $version,
        public string $status,
        public ?string $reason,
        public ?int $total,
        public ?int $moved,
        public ?array $remaining,
        public ?array $withdrawn,
        public ?array $nodeDuties,
        public ?array $leaderDuties,
    ) {
    }

    /**
     * @param string $nodeId Requested source node
     * @param ?string $start Confirmed start if available
     * @param ?NodePlacementModeState $mode Confirmed placement mode if available
     * @return self Unknown drain preserving confirmed source facts
     */
    public static function unknown(string $nodeId, ?string $start = null, ?NodePlacementModeState $mode = null): self
    {
        return new self($nodeId, $start, $mode?->mode->value, $mode?->revision, $mode !== null,
            null, self::UNKNOWN, null, null, null, null, null, null, null);
    }

    /**
     * An admission refusal is independent of any drain already held by the source.
     *
     * @param string $nodeId Requested source node
     * @param string $reason Why this request was refused before admission
     * @param ?string $start Confirmed start if available
     * @param ?NodePlacementModeState $mode Confirmed placement mode if available
     * @return self Refusal carrying the available source facts
     * @throws InvalidArgumentException When the reason is outside the admission vocabulary
     */
    public static function refused(
        string $nodeId,
        string $reason,
        ?string $start = null,
        ?NodePlacementModeState $mode = null,
    ): self {
        if (!in_array($reason, [self::NOT_LEADER, self::NO_QUORUM, self::UNKNOWN_NODE, self::MODE_UNCONFIRMED,
            self::BUSY, self::NODE_REFUSED], true)) {
            throw new InvalidArgumentException('Invalid drain admission refusal');
        }

        return new self($nodeId, $start, $mode?->mode->value, $mode?->revision, $mode !== null,
            null, self::REFUSED, $reason, null, null, null, null, null, null);
    }
}

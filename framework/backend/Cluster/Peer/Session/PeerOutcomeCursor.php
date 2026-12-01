<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

use Hilos\Core\Exception\LogicException;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Logger;

/** One generation's frozen metadata, consumed left to right without retaining exhausted subtrees. */
final class PeerOutcomeCursor
{
    /** @var list<PeerFrameIndex> Unvisited subtrees in reverse visit order */
    private array $pending = [];
    private ?PeerFrameIndex $leaf = null;
    private int $offset = 0;
    /** @var array<string, array<string, int>> Counts by outcome and packed type */
    private array $counts = [];
    private readonly int $count;

    /**
     * @param PeerSessionEnd $end Context shared by all callbacks for this cursor
     * @param int $sequence Next unacknowledged position
     * @param int $writtenThrough Highest position ever handed to any writer
     * @param ?PeerFrameIndex $index Metadata covering exactly the unread suffix
     * @param ?string $leaderId Leader at session end, shared by every restart refusal in this suffix
     */
    public function __construct(
        public readonly PeerSessionEnd $end,
        private int $sequence,
        private readonly int $writtenThrough,
        ?PeerFrameIndex $index,
        public readonly ?string $leaderId,
    ) {
        $this->count = $index?->frames ?? 0;
        if ($this->count > 0) {
            $this->pending[] = $index;
        }
    }

    /** @return bool Whether a position still awaits its outcome */
    public function hasNext(): bool
    {
        return $this->leaf !== null || $this->pending !== [];
    }

    /**
     * @param ?PeerFrameReply $reply Receives the compact reply information of exactly this position, when present
     * @return PeerFrameOutcome Next position after the last peer receipt
     * @throws LogicException If a numbered peer frame reached the server without a recorded type
     */
    public function take(?PeerFrameReply &$reply = null): PeerFrameOutcome
    {
        if ($this->leaf === null) {
            $node = array_pop($this->pending);
            while ($node->left !== null) {
                $this->pending[] = $node->right;
                $node = $node->left;
            }
            $this->leaf = $node;
            $this->offset = 0;
        }
        $slot = $this->leaf->slot($this->offset) ?? throw new LogicException('Missing type for a numbered peer frame');
        $reply = $slot instanceof PeerFrameReply ? $slot : null;
        $type = $reply?->frameType ?? $slot;
        if (++$this->offset === $this->leaf->frames) {
            $this->leaf = null;
        }
        $outcome = $this->sequence <= $this->writtenThrough ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered;
        $this->counts[$outcome->value][$type] = ($this->counts[$outcome->value][$type] ?? 0) + 1;
        return new PeerFrameOutcome($this->sequence++, $type, $outcome);
    }

    /** Report the original suffix once its final position has been consumed. */
    public function report(): void
    {
        $summary = "Peer session to {$this->end->nodeId} ended: {$this->end->reason->value}, {$this->count} frames unacknowledged";
        foreach (DeliveryOutcome::cases() as $outcome) {
            if (isset($this->counts[$outcome->value])) {
                $types = [];
                foreach ($this->counts[$outcome->value] as $type => $count) {
                    $types[] = "{$type}×{$count}";
                }
                $summary .= "; {$outcome->value}: " . implode(', ', $types);
            }
        }
        Logger::warning($summary);
    }
}

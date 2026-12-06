<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\BaseDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerPlacementPrefix;
use Hilos\Cluster\Peer\Session\PeerPayloadBlocks;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;

/** One host's eligible Stop orders, in the insertion order of the leader's obligations. */
final class PlacementStopIndex
{
    private ?PeerPayloadSpan $orders = null;
    /** Original ordinals at the corresponding dense payload positions. */
    private ?PeerPayloadSpan $ordinals = null;
    private int $invalid = 0;
    /** @var array<int, ?string> Latest unpublished edit at each ordinal */
    private array $pending = [];

    /** @param PeerCleanup $cleanup Master that owns retired snapshots */
    public function __construct(private readonly PeerCleanup $cleanup)
    {
    }

    /**
     * The handshake already selects the exact orders when an index edit has yet to run.
     * A restored obligation may have moved in the host map while keeping its ordinal.
     * Use the same ordinal order as the working index so point withdrawals can find it.
     *
     * @param PeerCleanup $cleanup Master that owns retired snapshots
     * @param list<PlacementStop> $stops Selected obligations in their current map order
     * @return self Ready snapshot of the selected obligations
     */
    public static function fromStops(PeerCleanup $cleanup, array $stops): self
    {
        usort($stops, static fn (PlacementStop $first, PlacementStop $second): int => $first->ordinal <=> $second->ordinal);
        $snapshot = new self($cleanup);
        $orders = new PeerPayloadBlocks();
        $ordinals = new PeerPayloadBlocks();
        foreach ($stops as $stop) {
            $orders->append($stop->packedOrder, PeerStopAgentDTO::MESSAGE_TYPE);
            $ordinals->append((string)$stop->ordinal, null);
            $snapshot->invalid += (int)($stop->packedOrder === BaseDTO::JSON_ENCODING_FAILURE);
        }
        $snapshot->orders = $orders->freeze();
        $snapshot->ordinals = $ordinals->freeze();
        return $snapshot;
    }

    /**
     * @param int $ordinal Stable order of this obligation in placement
     * @param ?string $order Eligible packed Stop, or null when the obligation no longer qualifies
     * @return bool Whether this host needs a new cleanup ticket
     */
    public function update(int $ordinal, ?string $order): bool
    {
        $wake = $this->pending === [];
        $this->pending[$ordinal] = $order;
        return $wake;
    }

    /** @return bool Whether this snapshot covers every change to this host */
    public function isCurrent(): bool
    {
        return $this->pending === [];
    }

    /** Reconcile exactly one ordinal, keeping the previous version available to its readers. */
    public function advance(): void
    {
        $ordinal = array_key_last($this->pending);
        $order = array_pop($this->pending);
        $this->apply($ordinal, $order);
    }

    /** @param int $ordinal Captured Stop no longer eligible for this unnumbered snapshot */
    public function withdraw(int $ordinal): void
    {
        $this->apply($ordinal, null);
    }

    /**
     * @param int $ordinal Original position in placement order
     * @param ?string $order Packed replacement or removal of this position
     */
    private function apply(int $ordinal, ?string $order): void
    {
        $low = 0;
        $high = $this->ordinals?->frames ?? 0;
        while ($low < $high) {
            $middle = $low + intdiv($high - $low, 2);
            if ((int)$this->ordinals->payload($middle) < $ordinal) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $present = $low < ($this->ordinals?->frames ?? 0) && (int)$this->ordinals->payload($low) === $ordinal;
        $previous = $present ? $this->orders->payload($low) : null;
        if ($previous === $order) {
            return;
        }
        $this->invalid += (int)($order === BaseDTO::JSON_ENCODING_FAILURE) - (int)($previous === BaseDTO::JSON_ENCODING_FAILURE);
        $this->orders = self::replace($this->orders, $low, $present, $order, PeerStopAgentDTO::MESSAGE_TYPE);
        if (!$present || $order === null) {
            $this->ordinals = self::replace($this->ordinals, $low, $present, $order === null ? null : (string)$ordinal);
        }
    }

    /**
     * @param ?PeerPayloadSpan $span Positions before the edit
     * @param int $index Insertion or replacement position
     * @param bool $present Whether to remove the previous slot
     * @param ?string $value Replacement slot, absent for a removal
     * @param ?string $frameType Known type of a Stop slot, absent for an ordinal
     * @return ?PeerPayloadSpan Updated sequence sharing untouched subtrees with older snapshots
     */
    private static function replace(?PeerPayloadSpan $span, int $index, bool $present, ?string $value, ?string $frameType = null): ?PeerPayloadSpan
    {
        [$before, $after] = $span?->split($index) ?? [null, null];
        if ($present) {
            [, $after] = $after->split(1);
        }
        if ($value !== null) {
            $before = PeerPayloadSpan::join($before, PeerPayloadSpan::single($value, $frameType));
        }
        return PeerPayloadSpan::join($before, $after);
    }

    /** @return bool Whether the host has any eligible orders */
    public function isEmpty(): bool
    {
        return $this->orders === null;
    }

    /** @param PeerPlacementPrefix $prefix Authority announcement to precede this snapshot */
    public function appendTo(PeerPlacementPrefix $prefix): void
    {
        if ($this->orders !== null) {
            $prefix->appendSpan($this->orders, $this->invalid === 0);
        }
    }

    /** Leadership can retire all obligations before the next ready turn. */
    public function __destruct()
    {
        $this->cleanup->retire($this->orders);
        $this->cleanup->retire($this->ordinals);
        if ($this->pending !== []) {
            $pending = $this->pending;
            $this->pending = [];
            $this->cleanup->discard(static function () use (&$pending): bool {
                array_pop($pending);
                return $pending !== [];
            });
        }
    }
}

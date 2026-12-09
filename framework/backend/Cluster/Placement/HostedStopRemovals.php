<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\Topic\HostedAgentsCover;
use SplQueue;

/** Unspent removals and accepted covers of one host session and leave generation. */
final class HostedStopRemovals
{
    /** @var SplQueue<array{int, HostedAgentsCover}> Accepted covers in receive order */
    private readonly SplQueue $covers;

    private int $coverSequence = 0;

    /** @var array<string, array{PlacementStop, int}> Proofs still to check against the first cover */
    private array $unchecked = [];

    /** @var array<string, array{PlacementStop, int}> Proofs checked against the first cover or received after it */
    private array $removals = [];

    /** Starts with no accepted removals or covers. */
    public function __construct()
    {
        $this->covers = new SplQueue();
    }

    /**
     * @param string $agentId Address whose exact removal was accepted
     * @param PlacementStop $stop Exact duty named by the removal
     */
    public function record(string $agentId, PlacementStop $stop): void
    {
        unset($this->unchecked[$agentId]);
        $this->removals[$agentId] = [$stop, $this->coverSequence];
    }

    /** @param HostedAgentsCover $cover Immutable index of the accepted picture */
    public function cover(HostedAgentsCover $cover): void
    {
        if (!$this->hasPendingChecks()) {
            $this->unchecked = $this->removals;
            $this->removals = [];
        }
        $this->covers->enqueue([++$this->coverSequence, $cover]);
    }

    /** @return bool Whether a cover must be checked before its proofs can be spent */
    public function hasPendingChecks(): bool
    {
        return !$this->covers->isEmpty();
    }

    /**
     * @param string $agentId Address whose exact proof might still be contradicted
     * @return bool Whether only this address must wait for more checks
     */
    public function awaitsCover(string $agentId): bool
    {
        $proof = $this->unchecked[$agentId] ?? $this->removals[$agentId] ?? null;
        return $proof !== null && $this->hasPendingChecks() && $proof[1] < $this->coverSequence;
    }

    /**
     * Checks one pending address, retaining the inputs of superseded covers until their checks run.
     *
     * @return ?string Address released from waiting by a contradicting cover
     */
    public function checkNext(): ?string
    {
        $contradicted = null;
        $agentId = array_key_last($this->unchecked);
        if ($agentId !== null) {
            [$stop, $acceptedAfter] = $this->unchecked[$agentId];
            unset($this->unchecked[$agentId]);
            [$sequence, $cover] = $this->covers->bottom();
            if ($acceptedAfter >= $sequence || !$stop->order->placementId->equals($cover->order((string)$agentId))) {
                $this->removals[$agentId] = [$stop, $acceptedAfter];
            } else {
                $contradicted = (string)$agentId;
            }
        }
        if ($this->isEmpty()) {
            $this->discardCovers();
        } elseif ($this->unchecked === []) {
            $this->covers->dequeue()[1]->discard();
            if ($this->hasPendingChecks()) {
                $this->unchecked = $this->removals;
                $this->removals = [];
            }
        }
        return $contradicted;
    }

    /** @return bool Whether any unspent removal remains */
    public function isEmpty(): bool
    {
        return $this->unchecked === [] && $this->removals === [];
    }

    /**
     * @param string $agentId Address whose exact Stop was retired or contradicted
     * @param PlacementStop $stop Duty whose proof is no longer applicable
     */
    public function forget(string $agentId, PlacementStop $stop): void
    {
        if (($this->unchecked[$agentId][0] ?? null) === $stop) {
            unset($this->unchecked[$agentId]);
        }
        if (($this->removals[$agentId][0] ?? null) === $stop) {
            unset($this->removals[$agentId]);
        }
        if ($this->isEmpty()) {
            $this->discardCovers();
        }
    }

    /** Retires the proofs and all covers when their source or authority changes. */
    public function clear(): void
    {
        $this->unchecked = $this->removals = [];
        $this->discardCovers();
    }

    /** Hands the already bounded queue of covers to the physical release owner. */
    private function discardCovers(): void
    {
        while ($this->hasPendingChecks()) {
            $this->covers->dequeue()[1]->discard();
        }
    }

    /** @return ?string Address still owed an addressed step after checking all covers */
    public function nextAddress(): ?string
    {
        $agentId = array_key_first($this->removals);
        return $agentId === null ? null : (string)$agentId;
    }

    /**
     * @param string $agentId Address whose exact removal can now be checked
     * @param ?PeerPlacedAgentEntry $entry Current addressed fact in the usable copy
     * @return ?PlacementStop Duty proved by the removal and still absent from the source
     */
    public function take(string $agentId, ?PeerPlacedAgentEntry $entry): ?PlacementStop
    {
        $stop = $this->unchecked[$agentId][0] ?? $this->removals[$agentId][0] ?? null;
        unset($this->unchecked[$agentId], $this->removals[$agentId]);
        if ($this->isEmpty()) {
            $this->discardCovers();
        }
        return $stop !== null && !$stop->order->placementId->equals($entry?->placementId) ? $stop : null;
    }
}

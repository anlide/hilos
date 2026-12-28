<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;

/** Proof private to a single planned move. A second pick may have tried the very same node. */
final class NodeDrainMove
{
    /** Local end of a definitely unadmitted Stop whose destination must be rechecked. */
    public const string DESTINATION_CHANGED = 'the destination decision changed before stop admission';

    public ?PlacementId $confirmed = null;
    public ?PlacementRecord $cleanup = null;
    public bool $waiting = false;

    /** Last capacity release the retry pass had consumed when the narrow return began. */
    public ?int $returnCapacityRevision = null;

    /** @var array<int, PlacementRecord> Exact destination orders in this term, indexed by sequence */
    private array $orders = [];

    /** @var array<int, PeerRequestOutcome> Terminal transport evidence for these orders */
    private array $answers = [];

    /**
     * @param NodeDrainEntry $source Recorded order this move may stop
     * @param NodeDrainStopCondition $stopCondition Source coordinates returned by the moving write
     * @param Closure(bool): bool $mayStop Authority and current source coordinates, with optional worker confirmation
     * @param Closure(): bool $mayContinue Authority of the term and quorum that issued the Stop
     * @param array<string, true> $excluded Destinations already tried before the one additional move
     * @param ?DrainPlacementFit $fit Audited first destination of a built-in selection
     * @param ?Closure(): bool $destinationCurrent Whether the paid destination decision still holds
     * @param ?Closure(): bool $cleanupCurrent Whether the bounded check still excludes old cleanup duties
     */
    public function __construct(
        public readonly NodeDrainEntry $source,
        public readonly NodeDrainStopCondition $stopCondition,
        private readonly Closure $mayStop,
        private readonly Closure $mayContinue,
        public readonly array $excluded = [],
        public readonly ?DrainPlacementFit $fit = null,
        private readonly ?Closure $destinationCurrent = null,
        public readonly ?Closure $cleanupCurrent = null,
    ) {
    }

    /**
     * @param bool $checkWorker Whether to read worker confirmation before the local Stop installs its own hold
     * @return bool Whether the leader may still issue the planned Stop
     */
    public function mayStop(bool $checkWorker = true): bool
    {
        return ($this->mayStop)($checkWorker) && $this->destinationIsCurrent();
    }

    /** @return bool Whether a paid destination still permits sending its Stop */
    public function destinationIsCurrent(): bool
    {
        return ($this->destinationCurrent === null || ($this->destinationCurrent)())
            && ($this->cleanupCurrent === null || ($this->cleanupCurrent)());
    }

    /** @return bool Whether ordinary placement may continue after the Stop proved completion */
    public function mayContinue(): bool
    {
        return ($this->mayContinue)();
    }

    /** @param PlacementRecord $order Non-return assignment of this intent */
    public function offered(PlacementRecord $order): void
    {
        $this->orders[$order->placementId->sequence] = $order;
    }

    /** @param PlacementRecord $order Provisional order withdrawn before its transport admission */
    public function withdrawn(PlacementRecord $order): void
    {
        $sequence = $order->placementId->sequence;
        if (($this->orders[$sequence] ?? null) === $order) {
            unset($this->orders[$sequence], $this->answers[$sequence]);
        }
    }

    /**
     * @param PlacementRecord $order Submission still owned by the sender
     * @param PeerRequestOutcome $answer Its exact request outcome
     */
    public function answered(PlacementRecord $order, PeerRequestOutcome $answer): void
    {
        $sequence = $order->placementId->sequence;
        if (($this->orders[$sequence] ?? null) === $order) {
            $this->answers[$sequence] = $answer;
        }
    }

    /** @return array<string, true> Tried nodes for a single retry after a confirmed return, empty without both proofs */
    public function declinedTargets(): array
    {
        if ($this->excluded !== [] || count($this->orders) !== 2 || $this->confirmed === null) {
            return [];
        }
        $targets = [];
        foreach ($this->orders as $sequence => $order) {
            $answer = $this->answers[$sequence] ?? null;
            if ($answer === null || !match ($answer->outcome) {
                DeliveryOutcome::NotDelivered, DeliveryOutcome::Expired => true,
                DeliveryOutcome::Refused => $answer->reason === DeliveryRefusalReason::NotLeader,
                DeliveryOutcome::Done, DeliveryOutcome::Unknown => false,
            }) {
                return [];
            }
            $targets[$order->nodeId] = true;
        }
        return $targets;
    }
}

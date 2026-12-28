<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Closure;

/** The registry basis and the facts written by one synchronous placement selection. */
final class PlacementSelection
{
    /** The order installed by this call, if it reached issuance. */
    public ?PlacementRecord $issued = null;

    /** The diagnosis written by this call, if it recorded a refusal. */
    public ?PlacementRefusalSnapshot $diagnosis = null;

    /** Whether the diagnosis depends on an exact Retry slot, including intentional removal. */
    public bool $checksRetry = false;

    /** Logical registration serving the accepted diagnosis. */
    public ?PlacementTimer $retry = null;

    /** Exact last registration retired after exhausting its native arms. */
    public ?PlacementTimer $retiredRetry = null;

    /** Whether this diagnosis reached a local delivery port on the issuing stack. */
    public bool $answeredLocally = false;

    /** Whether recovery replaced this diagnosis before the local port could take it. */
    public bool $continuedDuringRecovery = false;

    /** @var ?Closure(): bool Exact Stop and target slots observed before the next port */
    public ?Closure $continuation = null;

    /** Latest known order before installing an unsubmitted reservation. */
    public ?PlacementId $previousHostedOrder = null;

    /** Registry basis to restore if the hosted admission check holds a peer order. */
    public ?PlacementRecord $previousHostedRecord = null;

    /** @var ?Closure(): bool Live demand that must still own the next Place */
    public ?Closure $hostedDemand = null;

    /** @var ?Closure(): void Re-enters placement at the demand's guarded entry point */
    public ?Closure $resumeHostedPlacement = null;

    /** Holder evidence retained by this exact built-in drain assignment. */
    public ?DrainHostedProof $drainHostedProof = null;
    public ?string $drainHostedTarget = null;

    /** Operator move that owns the named and fallback selections. */
    public ?PlacementRestartIntent $restart = null;

    /** Grace already accepted for this continuation, if it began at a node's isolation boundary. */
    public ?PlacementFailover $failover = null;

    /** @var ?Closure(PlacementSelection, PlacementDeparture): void Restores the exact source of an unissued replacement */
    public ?Closure $restoreFailover = null;

    /** Whether the next grace period took over this continuation. */
    public bool $transferredFailover = false;

    /** Whether the operator's named placement has already declined. */
    public bool $restartFallback = false;

    /**
     * @param string $agentId Address being placed
     * @param int $authority Authority before reading project ports
     * @param int $binding Event-loop binding before reading project ports
     * @param ?int $attempt Expected attempt at this address
     * @param ?PlacementRecord $record Expected registry entry at this address
     * @param ?PlacementRefusalSnapshot $refusal Expected last refusal at this address
     */
    public function __construct(
        public readonly string $agentId,
        public readonly int $authority,
        public int $binding,
        public ?int $attempt,
        public ?PlacementRecord $record,
        public ?PlacementRefusalSnapshot $refusal,
    ) {
    }

    /**
     * @param PlacementRecord $order Order selected and installed by this call
     * @param int $attempt Attempt that issued it
     */
    public function noteOrder(PlacementRecord $order, int $attempt): void
    {
        $this->issued = $this->record = $order;
        $this->attempt = $attempt;
    }

    /**
     * @param PlacementRefusalSnapshot $refusal Diagnosis accepted for the selection's current record
     */
    public function noteRefusal(PlacementRefusalSnapshot $refusal): void
    {
        $this->refusal = $this->diagnosis = $refusal;
    }
}

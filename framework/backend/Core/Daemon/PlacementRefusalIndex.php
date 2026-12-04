<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Generator;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Placement\PlacementProofMap;
use Throwable;

/** Accepted refusals for one address on one master binding. Each effect owns its receipt. */
final class PlacementRefusalIndex
{
    public private(set) int $lastAdmission = 0;

    private readonly PlacementProofMap $receipts;

    /** Opens the admission order for one address on one placement binding. */
    public function __construct()
    {
        $this->receipts = new PlacementProofMap();
    }

    /**
     * @param int $through Last hold admitted before the verdict
     * @param Closure(): bool $current Ordinary placement proof
     * @param ?Closure(): bool $signalCurrent Separate proof for an IPC recovery verdict
     * @return PlacementRefusalReceipt Exact registration owned by the refusal walk
     */
    public function accept(int $through, Closure $current, ?Closure $signalCurrent): PlacementRefusalReceipt
    {
        $sequence = ++$this->lastAdmission;
        $this->receipts->set(pack('J', $sequence), new PlacementRefusalCoverage($through, $current, $signalCurrent));
        return new PlacementRefusalReceipt($this, $sequence);
    }

    /** @param int $sequence Finished or canceled admission on this binding */
    public function remove(int $sequence): void
    {
        $this->receipts->set(pack('J', $sequence), null);
    }

    /** @return bool Whether all accepted refusals have left this address */
    public function isEmpty(): bool
    {
        return $this->receipts->isEmpty();
    }

    /**
     * @param int $sequence Original acceptance order
     * @return ?PlacementRefusalCoverage Live coverage, absent once its effect ends
     */
    public function get(int $sequence): ?PlacementRefusalCoverage
    {
        return $this->receipts->get(pack('J', $sequence));
    }

    /**
     * @param int $through Last relevant receipt at the start of this check
     * @return Generator<int, int> Live admission numbers in the original prefix
     */
    public function candidates(int $through): Generator
    {
        $cursor = pack('J', 0);
        $tail = pack('J', $through);
        while (($cursor = $this->receipts->successor($cursor)) !== null && strcmp($cursor, $tail) <= 0) {
            yield unpack('J', $cursor)[1];
        }
    }

    /** @param PeerCleanup $cleanup Owner that releases detached coverage one node per step */
    public function retire(PeerCleanup $cleanup): void
    {
        if ($this->receipts->isEmpty()) {
            return;
        }
        // Keep the original map addressable. Cancellation can still drop its own guard ahead of cleanup.
        $cleanup->discard(function () use ($cleanup): bool {
            $first = $this->receipts->successor(pack('J', 0));
            if ($first !== null) {
                try {
                    $this->receipts->set($first, null);
                } catch (Throwable $failure) {
                    $this->retire($cleanup);
                    throw $failure;
                }
            }
            return !$this->receipts->isEmpty();
        });
    }
}

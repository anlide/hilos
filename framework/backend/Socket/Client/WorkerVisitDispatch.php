<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Socket\Worker\DTO\WorkerVisitClaimDTO;

/** The one visits execution linked to this IPC. No copy of the live browser roster is retained. */
final class WorkerVisitDispatch
{
    public const float INSTALL_SECONDS = 5.0;

    public bool $reported = false;
    public ?WorkerVisitClaimDTO $request = null;
    public ?int $claimEpoch = null;
    public ?float $settleBy = null;

    /** The first report or expiry fixes the result even while the order lacks confirmation. */
    public ?bool $installed = null;
    public bool $placementReady = false;

    /**
     * @param AgentDaemonInterface $execution Exact daemon entry linked at dispatch
     * @param string $masterStart Launch at this node
     * @param int $startSequence Number within that launch
     * @param ?PlacementId $placementId Order in cluster mode
     * @param ?VisitRestore $restore Exact round captured before the stop walk
     */
    public function __construct(
        public readonly AgentDaemonInterface $execution,
        public readonly string $masterStart,
        public readonly int $startSequence,
        public readonly ?PlacementId $placementId,
        public readonly ?VisitRestore $restore,
    ) {
    }

    /** @return bool Whether the first byte of done has committed this dispatch to one claim */
    public function hasGrant(): bool
    {
        return $this->settleBy !== null || $this->installed !== null;
    }
}

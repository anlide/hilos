<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Cluster\Placement\PageMirrorProof;
use Hilos\Cluster\Placement\PlacementId;

/** One process's delivery obligation to a selected agent; absent after completion or cancellation. */
final class PendingPageDelivery
{
    /** Normalized original request, including the table windows checked on a relay. */
    public ?WebSocketPageSubscribeSignalDTO $handoffRequest = null;

    /** Direct session used for the relayed worker's latest question and its reply. */
    public ?PeerNodeSession $probeSession = null;

    /** Latest question, retained through admission of its reply to IPC. */
    public ?string $workerChallenge = null;

    /** Whether the latest question can still accept an answer. */
    public bool $workerProbePending = false;

    /** Start observed on the selected route, retained for legacy returns and obsolete deliveries. */
    public ?PageMirrorProof $mirrorProof = null;

    /** Socket registration whose FULL is being delivered. */
    public ?PageSubscriptionContext $mirrorRegistration = null;

    /** Socket master's original remote admission for this FULL. */
    public ?PageReturnAdmission $mirrorReturn = null;

    /** Serving master's execution that took the FULL at its IPC writer. */
    public ?WorkerPageMirrorExecution $mirrorExecution = null;

    /** A terminal handoff refusal waits for the selected address to become available again. */
    public bool $awaitsRecovery = false;

    /** @var ?Closure(): void Transfers the original peer refusal to the socket owner after relay admission */
    public ?Closure $releasePeerRefusal = null;

    /** The correlated refusal is the only remaining effect of this Maintenance subscribe. */
    public private(set) bool $maintenanceSubscribeRefused = false;

    /** @var array<string, mixed> Original subscription parameters while recovery remains possible */
    public private(set) array $params;

    /** Shared decision for actions waiting behind this serving attempt. */
    private ?ActionPageDelivery $actionPageDelivery = null;

    /**
     * @param string $acceptKey Browser connection, local or addressed over the mesh
     * @param string $page Requested page
     * @param string $deliveryId Token minted by the socket master
     * @param array<string, mixed> $params Original subscription params, retained for recovery
     * @param string $agentId Selected serving agent
     * @param ?string $nodeId Selected remote node, or null for this master's worker path
     * @param bool $handoff Whether the worker needs socket admission for this identity-routed subscription
     * @param ?PageHandoffIdentity $identity Expected connection row certified by the request
     * @param ?PlacementId $placementOrder Order stamped on a local send or proven by a relay
     * @param ?PeerPageAdmission $pageAdmission Original socket authority of this local serving registration
     * @param ?PeerPageOpening $peerOpening Exact peer attempt while its first handoff is pending
     */
    public function __construct(
        public readonly string $acceptKey,
        public readonly string $page,
        public readonly string $deliveryId,
        array $params,
        public readonly string $agentId,
        public readonly ?string $nodeId,
        public readonly bool $handoff = false,
        public readonly ?PageHandoffIdentity $identity = null,
        public ?PlacementId $placementOrder = null,
        public readonly ?PeerPageAdmission $pageAdmission = null,
        public readonly ?PeerPageOpening $peerOpening = null,
    ) {
        $this->params = $params;
    }

    /** @return ActionPageDelivery Same compact decision before and after the request leaves the pending index */
    public function actionPageDelivery(): ActionPageDelivery
    {
        return $this->actionPageDelivery ??= new ActionPageDelivery($this->page, $this->deliveryId);
    }

    /** @param PendingPageDelivery $original Prior admission of this exact attempt at the same address */
    public function retainActionPageDelivery(PendingPageDelivery $original): void
    {
        $this->actionPageDelivery = $original->actionPageDelivery;
    }

    /** Keep only the address needed to return the terminal refusal. */
    public function refuseMaintenanceSubscribe(): void
    {
        $this->discardMaintenanceSubscribeParams();
        $this->maintenanceSubscribeRefused = true;
    }

    /** Releases obsolete parameters before the pending ledger's physical cleanup. */
    public function discardMaintenanceSubscribeParams(): void
    {
        $this->params = [];
    }
}

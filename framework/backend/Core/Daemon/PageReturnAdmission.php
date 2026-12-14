<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\WebSocket\Delivery\PageOpeningRecoveryBasis;
use WeakReference;

/** The socket master's original page return authority, independent of request completion. */
final class PageReturnAdmission
{
    /** @var int Entropy in the opaque peer page admission */
    public const int ID_BYTES = 16;

    /** A tracked refusal binds its ordinary completion to the same serving session. */
    public bool $refusalReceived = false;

    public bool $refusalPending = false;

    /** Exact request completion that arrived while its refusal still owed socket admission. */
    public ?SignalDTO $completionAfterRefusal = null;

    /** Original UPDATE address and action decision retained after POLICY settles the request. */
    public ?PageOpeningRecoveryBasis $policySettlement = null;

    /** @var ?Closure(): void Cancels the original Maintenance subscribe before peer numbering */
    private ?Closure $withdrawWindowSubscribe = null;

    /**
     * @param PeerPageAdmission $peer Original peer transport admission
     * @param string $page Original open page
     * @param string $agentId Exact addressed agent at the selected peer
     * @param ?string $deliveryId Original request token, absent for a synthetic subscribe
     * @param array<string, mixed> $params Original request parameters
     * @param PageConnectionIdentity $identity Connection identity observed when the effect was addressed
     * @param WeakReference<WebSocketClient> $socket Physical connection from that opening
     * @param Closure(bool=, bool=): bool $current Original address checked under the requested placement evidence
     * @param ?RtRowFreshness $freshness Local witness of continuous RT confirmation, when there is a source row
     * @param ?PlacementId $placementOrder Placement that confirmed the original remote worker
     */
    public function __construct(
        public readonly PeerPageAdmission $peer,
        public readonly string $page,
        public readonly string $agentId,
        public readonly ?string $deliveryId,
        public readonly array $params,
        private readonly PageConnectionIdentity $identity,
        private readonly WeakReference $socket,
        public readonly Closure $current,
        private readonly ?RtRowFreshness $freshness,
        public readonly ?PlacementId $placementOrder = null,
    ) {
    }

    /**
     * @param string $acceptKey Socket at which the original effect is being admitted
     * @return bool Whether both sources still confirm the original identity
     */
    public function matchesIdentity(string $acceptKey): bool
    {
        $socket = $this->socket->get();
        return $socket?->acceptKey === $acceptKey && $this->identity->browser?->pending !== true
            && ($this->freshness?->isCurrent() ?? true) && $this->identity === $socket->pageConnectionIdentity();
    }

    /**
     * @param bool $pendingOrdinary Whether the return belongs to an unfinished ordinary request
     * @param bool $openingOnly Whether placement was already established separately and only the opening must be checked
     * @return bool Whether the original socket address has the requested placement evidence
     */
    public function admitsRecovery(bool $pendingOrdinary, bool $openingOnly = false): bool
    {
        $socket = $this->socket->get();
        return $this->deliveryId !== null && $socket !== null && $socket->pageReturnAdmission($this->deliveryId) === $this
            && ($this->current)($pendingOrdinary, $openingOnly);
    }

    /** @return bool Whether the socket still stores this exact return address */
    public function ownsWindowSubscribeReturn(): bool
    {
        return $this->deliveryId !== null && $this->socket->get()?->pageReturnAdmission($this->deliveryId) === $this;
    }

    /** @param Closure(): void $withdraw Removes the unnumbered send without issuing a reply */
    public function watchWindowSubscribe(Closure $withdraw): void
    {
        $this->withdrawWindowSubscribe();
        $this->withdrawWindowSubscribe = $withdraw;
        $this->socket->get()?->watchWindowSubscribe($this);
    }

    /** Release the old address before a replacement is installed. */
    public function withdrawWindowSubscribe(): void
    {
        $withdraw = $this->withdrawWindowSubscribe;
        $this->withdrawWindowSubscribe = null;
        $withdraw?->__invoke();
    }
}

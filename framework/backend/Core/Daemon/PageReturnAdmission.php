<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Closure;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\Client\WebSocketClient;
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

    /**
     * @param PeerPageAdmission $peer Original peer transport admission
     * @param string $page Original open page
     * @param string $agentId Exact addressed agent at the selected peer
     * @param ?string $deliveryId Original request token, absent for a synthetic subscribe
     * @param array<string, mixed> $params Original request parameters
     * @param PageConnectionIdentity $identity Connection identity observed when the effect was addressed
     * @param WeakReference<WebSocketClient> $socket Physical connection from that opening
     * @param Closure(): bool $current Original serving registration and certified identity
     * @param ?RtRowFreshness $freshness Local witness of continuous RT confirmation, when there is a source row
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
}

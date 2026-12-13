<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;

/** Master-local provenance of a browser action received over the mesh. */
final class PeerActionRequestSource extends ActionRequestSource
{
    /**
     * @param SignalSourceInterface $source Application source carried by the frame
     * @param ?PeerNodeSession $origin Original session validated for a refusal, absent for other peer actions
     * @param bool $refusalAllowed Original route's permission carried in the peer envelope
     * @param ?PeerNodeSession $pageSession Ingress session of the original socket, independent of reply authority
     * @param ?string $actionPageDeliveryId Original page token, absent on older senders and relays
     */
    public function __construct(
        SignalSourceInterface $source,
        public readonly ?PeerNodeSession $origin,
        bool $refusalAllowed,
        public readonly ?PeerNodeSession $pageSession = null,
        public readonly ?string $actionPageDeliveryId = null,
    ) {
        parent::__construct($source, $refusalAllowed);
    }

    /**
     * @param ?PendingPageDelivery $attempt Candidate for the original page request
     * @param WebSocketActionSignalDTO $action Original browser action
     * @param string $agentId Address on this hop
     */
    public function bindMatchingPage(?PendingPageDelivery $attempt, WebSocketActionSignalDTO $action, string $agentId): void
    {
        if ($this->pageSession !== null && $attempt?->pageAdmission?->session === $this->pageSession
            && !$attempt->handoff && $attempt->nodeId === null && $attempt->agentId === $agentId
            && $attempt->acceptKey === $action->acceptKey && $attempt->page === Hilos::$sr->pageOwningAction($action->action)) {
            $this->bindPageDelivery($attempt->actionPageDelivery());
        }
    }
}

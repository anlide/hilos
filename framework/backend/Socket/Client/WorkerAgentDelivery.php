<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Cluster\Peer\Request\PeerRequestReply;

/** Master-local identity of one worker delivery. */
final readonly class WorkerAgentDelivery
{
    /**
     * @param int $deliveryId Identifier assigned before the IPC handover
     * @param string $signalName Name used in the worker loss log
     * @param string $agentId Original local addressee
     * @param ?string $senderAgentId Originating agent when the signal was sent on this node
     * @param ?PeerRequestReply $peerReply Original peer answer retained after the first IPC byte
     * @param ?LocalAgentSignalSend $localSend Local return address retained after the first IPC byte
     */
    public function __construct(
        public int $deliveryId,
        public string $signalName,
        public string $agentId,
        public ?string $senderAgentId,
        public ?PeerRequestReply $peerReply = null,
        public ?LocalAgentSignalSend $localSend = null,
    ) {
    }
}

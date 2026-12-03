<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

/** Master-local identity of one worker delivery. */
final readonly class WorkerAgentDelivery
{
    /**
     * @param int $deliveryId Identifier assigned before the IPC handover
     * @param string $signalName Name used in the worker loss log
     * @param string $agentId Original local addressee
     * @param ?string $senderAgentId Originating agent when the signal was sent on this node
     */
    public function __construct(
        public int $deliveryId,
        public string $signalName,
        public string $agentId,
        public ?string $senderAgentId,
    ) {
    }
}

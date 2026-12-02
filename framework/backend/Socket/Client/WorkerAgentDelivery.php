<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

/** Identity retained by the master once the transport has taken the first byte. */
final readonly class WorkerAgentDelivery
{
    /** The worker took bytes but its connection ended without a complete report. */
    public const string OUTCOME_UNKNOWN = 'unknown';

    /** No transport accepted a byte before the original delivery lost its recovery path. */
    public const string OUTCOME_NOT_DELIVERED = 'not_delivered';

    /**
     * @param int $deliveryId Identifier assigned before the IPC handover
     * @param string $signalName Name used in the worker loss log
     * @param string $agentId Original local addressee
     */
    public function __construct(public int $deliveryId, public string $signalName, public string $agentId)
    {
    }
}

<?php

declare(strict_types=1);

namespace Hilos\DaemonSection;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;

/** The agent and deadline of a worker's declared operation as seen by other nodes. */
final readonly class DaemonWorkerBusy
{
    /**
     * @param string $agentId Agent that declared the operation
     * @param string $what Operator-facing label of 1 to 120 characters
     * @param int $untilMs End of the allowance in epoch milliseconds
     * @throws InvalidFormatException When the agent id or label is invalid
     */
    public function __construct(public string $agentId, public string $what, public int $untilMs)
    {
        if ($agentId === '' || $what === '' || mb_strlen($what, 'UTF-8') > WorkerLongOperationDTO::MAX_LABEL_LENGTH) {
            throw new InvalidFormatException('Daemon worker busy declaration carries an invalid agent id or label');
        }
    }
}

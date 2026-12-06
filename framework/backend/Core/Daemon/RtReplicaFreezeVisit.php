<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtWorkerThawWrite;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\WorkerRtStalenessMessageDTO;

/** A freeze still owed to its original physical worker transport. */
final class RtReplicaFreezeVisit
{
    public bool $waitsForTurn = false;
    public bool $delivered = false;
    public ?int $heldSnapshot = null;

    /** @var array<string, RtWorkerThawWrite> Next physical thaw of each row as of this visit's refusal */
    public array $refusedThaws = [];

    /**
     * @param WorkerServer $server Original roster owning the connection
     * @param int $slot Transport position captured from that roster
     * @param WorkerClient $client Worker link whose snapshot cuts could still be queued
     * @param ?RtSyncStreamChannel $channel Exact stream, absent for an unaddressed legacy freeze
     * @param WorkerRtStalenessMessageDTO $mark Rows with the same effective freeze moment at loss
     * @param string $frame Packed notice, shared among links when no subset is needed
     */
    public function __construct(
        public readonly WorkerServer $server,
        public readonly int $slot,
        public readonly WorkerClient $client,
        public readonly ?RtSyncStreamChannel $channel,
        public readonly WorkerRtStalenessMessageDTO $mark,
        public readonly string $frame,
    ) {
    }
}

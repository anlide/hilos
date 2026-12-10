<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Peer\Topic\FreezeCircle;

/** Completed IPC photograph and the local window it was taken for. */
final readonly class WorkerCirclePhoto
{
    /**
     * @param string $initiatorAgentType Agent that asked for the freeze
     * @param ?int $initiatorAgentIndex Instance of the agent, if any
     * @param ?string $freezeId Generation from the original ready reply
     * @param FreezeCircle $circle Photograph already checked by the part reader
     */
    public function __construct(
        public string $initiatorAgentType,
        public ?int $initiatorAgentIndex,
        public ?string $freezeId,
        public FreezeCircle $circle,
    ) {
    }
}

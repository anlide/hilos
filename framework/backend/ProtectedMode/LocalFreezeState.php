<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Peer\Topic\FreezeWindowSnapshot;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;

/** Occupied freeze state ready to write at the phase earned by this node. */
final readonly class LocalFreezeState
{
    /**
     * @param ProtectedModeQuiesceData $descriptor Operation, initiator and freeze generation
     * @param string $entryMode Full freeze or direct window
     * @param string $phase Phase earned by the local effects
     * @param FreezeWindowSnapshot $window Existing hashed rights to import
     */
    public function __construct(
        public ProtectedModeQuiesceData $descriptor,
        public string $entryMode,
        public string $phase,
        public FreezeWindowSnapshot $window,
    ) {
    }
}

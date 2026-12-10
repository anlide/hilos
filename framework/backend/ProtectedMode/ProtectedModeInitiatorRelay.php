<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

/**
 * Observer for direct local switch calls made without a numbered transport request.
 *
 * The worker IPC uses the originating connection's outcome instead. Direct
 * callers can supply this observer when they run the switch outside that path.
 */
interface ProtectedModeInitiatorRelay
{
    /**
     * Relays the ready to the initiator agent's worker; a no-op when the agent is not hosted here.
     *
     * @param string $agentType Initiator agent type
     * @param ?string $agentIndex Initiator agent index, or null for a singleton agent
     * @param ?string $freezeId Generation certified by the ready barrier
     */
    public function deliverProtectedModeReady(string $agentType, ?string $agentIndex, ?string $freezeId): void;

    /**
     * Relays the refusal to the initiator agent's worker; a no-op when the agent is not hosted here.
     *
     * @param string $agentType Initiator agent type
     * @param ?string $agentIndex Initiator agent index, or null for a singleton agent
     * @param string $reason Human-readable operator-facing refusal message
     */
    public function deliverProtectedModeRefused(string $agentType, ?string $agentIndex, string $reason): void;
}

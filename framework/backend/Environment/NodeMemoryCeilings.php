<?php

declare(strict_types=1);

namespace Hilos\Environment;

use Hilos\Constants\EnvConstants;
use Hilos\Environment\Exception\EnvException;

/**
 * Memory ceilings checked together at node startup.
 *
 * @internal
 */
final readonly class NodeMemoryCeilings
{
    /**
     * @param int $jsonFrameMaxBytes Maximum unread JSON frame bytes
     * @param int $webSocketWriteBufferMaxBytes Maximum browser write buffer bytes
     * @param int $agentSignalHoldMaxPerAgent Maximum held signals per addressed agent
     * @param ?ClusterMemoryCeilings $cluster Peer ceilings when cluster mode is enabled
     */
    public function __construct(
        public int $jsonFrameMaxBytes,
        public int $webSocketWriteBufferMaxBytes,
        public int $agentSignalHoldMaxPerAgent,
        public ?ClusterMemoryCeilings $cluster,
    ) {
    }

    /**
     * @return ClusterMemoryCeilings The ceilings checked for the peer transport
     * @throws EnvException When the process started with cluster mode disabled
     */
    public function requireCluster(): ClusterMemoryCeilings
    {
        return $this->cluster ?? throw new EnvException('Cluster memory ceilings are unavailable when CLUSTER_ENABLED is false');
    }

    /**
     * @param self $startup Ceilings in force for the running process
     * @return list<string> Names of changed ceilings applicable to both configurations
     */
    public function changedKeysComparedTo(self $startup): array
    {
        $startupValues = $startup->valuesByKey();
        $keys = [];
        foreach ($this->valuesByKey() as $key => $value) {
            if (isset($startupValues[$key]) && $value !== $startupValues[$key]) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** @return array<string, int> Effective ceilings in startup validation order */
    private function valuesByKey(): array
    {
        $values = [
            EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name => $this->jsonFrameMaxBytes,
            EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES->name => $this->webSocketWriteBufferMaxBytes,
            EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT->name => $this->agentSignalHoldMaxPerAgent,
        ];
        if ($this->cluster !== null) {
            $values += [
                EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name => $this->cluster->linkWriteBufferMaxBytes,
                EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name => $this->cluster->sessionResendWindowBytes,
                EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name => $this->cluster->sessionAfterHoldMaxBytes,
            ];
        }

        return $values;
    }
}

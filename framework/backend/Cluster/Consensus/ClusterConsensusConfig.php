<?php

declare(strict_types=1);

namespace Hilos\Cluster\Consensus;

use Hilos\Cluster\Exception\ClusterConfigurationException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Constants\EnvConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\Utils\Logger;

/**
 * Immutable snapshot of the consensus configuration for the local master node.
 *
 * The initial master list and its majority describe first assembly. Election
 * and heartbeat timings continue to apply after assembly.
 */
final class ClusterConsensusConfig
{
    /**
     * @param string $selfNodeId Local master node ID
     * @param list<string> $masterSet Master node IDs required for first assembly
     * @param int $quorumSize Majority of the initial master list: floor(n/2)+1
     * @param int $electionTimeoutMinMs Lower bound of the randomized election timeout, within which a heard leader counts as alive
     * @param int $electionTimeoutMaxMs Upper bound of the randomized election timeout
     * @param int $heartbeatIntervalMs Leader heartbeat interval; must be below the election minimum
     */
    public function __construct(
        public readonly string $selfNodeId,
        public readonly array $masterSet,
        public readonly int $quorumSize,
        public readonly int $electionTimeoutMinMs,
        public readonly int $electionTimeoutMaxMs,
        public readonly int $heartbeatIntervalMs,
    ) {
    }

    /**
     * Builds the consensus configuration for the local master node from env.
     *
     * A clustered master needs an initial list. Small lists are allowed, with a
     * warning about fault tolerance during first assembly.
     *
     * @param NodeIdentity $identity Local node identity (supplies the self node id)
     * @return self Resolved consensus configuration
     * @throws ClusterConfigurationException When the master set or timings are missing or invalid
     * @throws EnvException When a consensus env value cannot be read
     */
    public static function fromEnv(NodeIdentity $identity): self
    {
        $masterSet = self::initialVoters();
        if (count($masterSet) < 3) {
            Logger::warning(sprintf(
                'CLUSTER_MASTER_SET has %d nodes; at least 3 are needed for real fault tolerance',
                count($masterSet),
            ));
        }

        $minMs = Hilos::$env[EnvConstants::CLUSTER_ELECTION_TIMEOUT_MIN_MS]->int();
        $maxMs = Hilos::$env[EnvConstants::CLUSTER_ELECTION_TIMEOUT_MAX_MS]->int();
        $heartbeatMs = Hilos::$env[EnvConstants::CLUSTER_HEARTBEAT_INTERVAL_MS]->int();
        self::validateTimings($minMs, $maxMs, $heartbeatMs);

        return new self(
            selfNodeId: $identity->nodeId,
            masterSet: $masterSet,
            quorumSize: intdiv(count($masterSet), 2) + 1,
            electionTimeoutMinMs: $minMs,
            electionTimeoutMaxMs: $maxMs,
            heartbeatIntervalMs: $heartbeatMs,
        );
    }

    /**
     * @return list<string> Configured names used for first assembly
     * @throws EnvException When the setting cannot be read
     * @throws ClusterConfigurationException When the list is empty
     */
    public static function initialVoters(): array
    {
        $voters = self::parseNodeList(Hilos::$env[EnvConstants::CLUSTER_MASTER_SET]->string());
        if ($voters === []) {
            throw ClusterConfigurationException::missingField(EnvConstants::CLUSTER_MASTER_SET->name);
        }
        return $voters;
    }

    /**
     * @param ?string $nodeId Node id to look up, null for the local node
     * @return bool Whether the initial list names the node
     */
    public function isInitialVoter(?string $nodeId = null): bool
    {
        return in_array($nodeId ?? $this->selfNodeId, $this->masterSet, true);
    }

    /**
     * Rejects timings that could not elect and hold a stable leader.
     *
     * The heartbeat must be shorter than the shortest election timeout, or a
     * healthy leader would be declared lost between heartbeats; the election window
     * must be a positive, non-inverted range so the randomized timeout is well
     * defined.
     *
     * @param int $minMs Election timeout lower bound
     * @param int $maxMs Election timeout upper bound
     * @param int $heartbeatMs Leader heartbeat interval
     * @throws ClusterConfigurationException When the timings cannot elect a stable leader
     */
    private static function validateTimings(int $minMs, int $maxMs, int $heartbeatMs): void
    {
        if ($minMs <= 0 || $heartbeatMs <= 0) {
            throw ClusterConfigurationException::invalidTiming('election and heartbeat timings must be positive');
        }

        if ($minMs > $maxMs) {
            throw ClusterConfigurationException::invalidTiming("election minimum {$minMs}ms exceeds maximum {$maxMs}ms");
        }

        if ($heartbeatMs >= $minMs) {
            throw ClusterConfigurationException::invalidTiming(
                "heartbeat {$heartbeatMs}ms must be below the election minimum {$minMs}ms",
            );
        }
    }

    /**
     * Parses a comma-separated node-id list into a normalized, de-duplicated list.
     *
     * @param string $raw Raw comma-separated node-id configuration value
     * @return list<string> Normalized node ids
     */
    private static function parseNodeList(string $raw): array
    {
        $ids = [];
        foreach (explode(',', $raw) as $id) {
            $id = trim($id);
            if ($id !== '' && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}

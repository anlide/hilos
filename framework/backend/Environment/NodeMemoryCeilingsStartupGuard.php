<?php

declare(strict_types=1);

namespace Hilos\Environment;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Environment\Exception\EnvException;
use Hilos\Environment\Exception\EnvInvalidValueException;

/**
 * Checks a node's configured memory ceilings and their startup ratios.
 *
 * Non-cluster ceilings are always read so catalog bounds fail at startup. Cluster ceilings
 * are read and checked only when CLUSTER_ENABLED is true.
 */
final class NodeMemoryCeilingsStartupGuard
{
    private const int RESEND_WINDOW_MIN_BYTES = 16 * SocketConstants::MAX_AGENT_SIGNAL_BYTES;

    /**
     * Collects every violated ratio into one refusal naming the participating keys and read values.
     *
     * @param EnvAccessor $env Accessor carrying the startup or candidate configuration
     * @return NodeMemoryCeilings Checked ceilings from this configuration
     * @throws EnvException When a required key is absent from the catalog or has an incompatible type
     * @throws EnvInvalidValueException When a ceiling fails catalog validation or violates a ratio
     */
    public static function read(EnvAccessor $env): NodeMemoryCeilings
    {
        $jsonFrameMaxBytes = $env[EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES]->int();
        $webSocketWriteBufferMaxBytes = $env[EnvConstants::WEBSOCKET_WRITE_BUFFER_MAX_BYTES]->int();
        $agentSignalHoldMaxPerAgent = $env[EnvConstants::AGENT_SIGNAL_HOLD_MAX_PER_AGENT]->int();

        $violations = [];
        if ($jsonFrameMaxBytes < SocketConstants::MAX_AGENT_SIGNAL_BYTES) {
            $violations[] = self::singleCeilingViolation(
                EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES,
                SocketConstants::MAX_AGENT_SIGNAL_BYTES,
                $jsonFrameMaxBytes,
            );
        }

        $cluster = null;
        if ($env[EnvConstants::CLUSTER_ENABLED]->bool()) {
            $peerWriteBufferMaxBytes = $env[EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES]->int();
            $resendWindowBytes = $env[EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES]->int();
            $afterHoldMaxBytes = $env[EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES]->int();

            if ($peerWriteBufferMaxBytes < SocketConstants::MAX_AGENT_SIGNAL_BYTES) {
                $violations[] = self::singleCeilingViolation(
                    EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES,
                    SocketConstants::MAX_AGENT_SIGNAL_BYTES,
                    $peerWriteBufferMaxBytes,
                );
            }

            if ($resendWindowBytes < self::RESEND_WINDOW_MIN_BYTES) {
                $violations[] = self::singleCeilingViolation(
                    EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES,
                    self::RESEND_WINDOW_MIN_BYTES,
                    $resendWindowBytes,
                );
            }

            if ($jsonFrameMaxBytes < $resendWindowBytes
                || $jsonFrameMaxBytes - $resendWindowBytes < $peerWriteBufferMaxBytes
            ) {
                $violations[] = sprintf(
                    "Environment variables '%s' >= '%s' + '%s' must hold; got %d, %d and %d",
                    EnvConstants::SOCKET_JSON_FRAME_MAX_BYTES->name,
                    EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name,
                    EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name,
                    $jsonFrameMaxBytes,
                    $resendWindowBytes,
                    $peerWriteBufferMaxBytes,
                );
            }

            if ($afterHoldMaxBytes < $resendWindowBytes) {
                $violations[] = sprintf(
                    "Environment variables '%s' >= '%s' must hold; got %d and %d",
                    EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES->name,
                    EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES->name,
                    $afterHoldMaxBytes,
                    $resendWindowBytes,
                );
            }

            $cluster = new ClusterMemoryCeilings($peerWriteBufferMaxBytes, $resendWindowBytes, $afterHoldMaxBytes);
        }

        if ($violations !== []) {
            throw new EnvInvalidValueException(implode("\n", $violations));
        }

        return new NodeMemoryCeilings($jsonFrameMaxBytes, $webSocketWriteBufferMaxBytes, $agentSignalHoldMaxPerAgent, $cluster);
    }

    /**
     * @param EnvConstants $key Ceiling environment key
     * @param int $minimumBytes Required lower bound in bytes
     * @param int $actualBytes Read value in bytes
     * @return string Refusal line for the violated floor
     */
    private static function singleCeilingViolation(
        EnvConstants $key,
        int $minimumBytes,
        int $actualBytes,
    ): string {
        return sprintf(
            "Environment variable '%s' >= %d must hold; got %d",
            $key->name,
            $minimumBytes,
            $actualBytes,
        );
    }
}

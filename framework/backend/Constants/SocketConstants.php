<?php

declare(strict_types=1);

namespace Hilos\Constants;

use Hilos\Environment\NodeMemoryCeilingsStartupGuard;

/**
 * SocketConstants - Socket-related constants.
 *
 * Defines limits and constraints for socket operations.
 */
final class SocketConstants
{
    /**
     * Maximum worker agent signal line in bytes, including LF.
     *
     * Startup ratios between this contractual ceiling and per-node socket and cluster
     * memory ceilings are enforced by {@see NodeMemoryCeilingsStartupGuard}.
     */
    public const int MAX_AGENT_SIGNAL_BYTES = 4_194_304;

    /** @var int Maximum JSON nesting depth */
    public const int MAX_JSON_DEPTH = 100;

    /** @var int Default socket_listen backlog (typical Linux SOMAXCONN) */
    public const int DEFAULT_LISTEN_BACKLOG = 128;
}

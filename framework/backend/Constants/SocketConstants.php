<?php

declare(strict_types=1);

namespace Hilos\Constants;

use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\Session\PeerSession;

/**
 * SocketConstants - Socket-related constants.
 *
 * Defines limits and constraints for socket operations.
 */
final class SocketConstants
{
    /** @var int Maximum read buffer size in bytes (1GB) */
    public const int MAX_READ_BUFFER_SIZE = 1073741824;

    /**
     * Maximum worker agent signal line in bytes, including LF. One sixteenth of {@see PeerSession::RESEND_LIMIT_BYTES}
     * fits within a connection's {@see PeerLink::MAX_WRITE_BUFFER_BYTES}.
     */
    public const int MAX_AGENT_SIGNAL_BYTES = 4_194_304;

    /** @var int Maximum JSON nesting depth */
    public const int MAX_JSON_DEPTH = 100;

    /** @var int Default socket_listen backlog (typical Linux SOMAXCONN) */
    public const int DEFAULT_LISTEN_BACKLOG = 128;
}

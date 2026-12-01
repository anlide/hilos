<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** The cause reported to the owner when a peer session ends. */
enum PeerSessionEndReason: string
{
    case ResendBufferFull = 'resend_buffer_full';
    case Silence = 'silence';
    case NewStart = 'new_start';
    case PeerEnded = 'peer_ended';
}

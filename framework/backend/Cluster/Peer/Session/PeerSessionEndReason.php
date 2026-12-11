<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** The cause reported to the owner when a peer session ends. */
enum PeerSessionEndReason: string
{
    case ResendBufferFull = 'resend_buffer_full';
    case AfterHoldFull = 'after_hold_full';
    case TopicAdmissionRefused = 'topic_admission_refused';
    case RtStreamGap = 'rt_stream_gap';
    case Silence = 'silence';
    case NewStart = 'new_start';
    case PeerEnded = 'peer_ended';
    /** The node announced its own departure, and its link closed or its session timed out. */
    case Left = 'left';
}

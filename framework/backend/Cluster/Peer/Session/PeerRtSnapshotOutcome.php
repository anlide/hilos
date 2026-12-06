<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Session;

/** Terminal result of one local attempt to obtain a peer's RT snapshot answer. */
enum PeerRtSnapshotOutcome: string
{
    case Answered = 'answered';
    case ProducerRefused = 'producer refused';
    case AdmissionRefused = 'local admission refused';
    case TimedOut = 'timed out';
    case SessionEnded = 'session ended';
    case Superseded = 'superseded';
    case InterestRemoved = 'interest removed';
    case TimerUnavailable = 'timer unavailable';
}

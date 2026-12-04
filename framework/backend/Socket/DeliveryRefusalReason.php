<?php

declare(strict_types=1);

namespace Hilos\Socket;

/** The shared vocabulary for refused deliveries. */
enum DeliveryRefusalReason: string
{
    case HandlerFailed = 'handler_failed';
    case NotLeader = 'not_leader';
    case NoAgent = 'no_agent';
    case AgentStopped = 'agent_stopped';
    case StartRefused = 'start_refused';
    case HoldFull = 'hold_full';
    case Busy = 'busy';
    case PageConnectionClosed = 'page_connection_closed';
    case TooLarge = 'too_large';
}

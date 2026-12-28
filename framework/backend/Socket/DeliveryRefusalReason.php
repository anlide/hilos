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
    case DrainMismatch = 'drain_mismatch';
    case PageConnectionClosed = 'page_connection_closed';
    case TooLarge = 'too_large';
    case FreezeConflict = 'freeze_conflict';
    case FreezeMismatch = 'freeze_mismatch';
    case FreezeUnavailable = 'freeze_unavailable';
    case FreezeCanceledByDisable = 'freeze_canceled_by_disable';
    case FreezeCanceledByVerify = 'freeze_canceled_by_verify';
    case FreezeCanceledByRefreeze = 'freeze_canceled_by_refreeze';
    case FreezeInitiatorMoved = 'freeze_initiator_moved';
    case FreezeRequestReplaced = 'freeze_request_replaced';
}

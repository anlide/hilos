<?php

declare(strict_types=1);

namespace Hilos\Socket;

/** The outcome a sender receives exactly once. */
enum DeliveryOutcome: string
{
    case Done = 'done';
    case Refused = 'refused';
    case Expired = 'expired';
    case NotDelivered = 'not_delivered';
    case Unknown = 'unknown';
}

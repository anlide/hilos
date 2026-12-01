<?php

declare(strict_types=1);

namespace Hilos\Socket;

/** What the transport knows about an unacknowledged frame when its session ends. */
enum DeliveryOutcome: string
{
    case NotDelivered = 'not_delivered';
    case Unknown = 'unknown';
}

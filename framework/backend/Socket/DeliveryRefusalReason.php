<?php

declare(strict_types=1);

namespace Hilos\Socket;

/** The recipient's reason for refusing a request. */
enum DeliveryRefusalReason: string
{
    case HandlerFailed = 'handler_failed';
    case NotLeader = 'not_leader';
}

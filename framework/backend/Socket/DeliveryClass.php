<?php

declare(strict_types=1);

namespace Hilos\Socket;

/**
 * Delivery vocabulary shared by peer frames and master-worker messages in docs/agents/architecture/transport.md.
 *
 * The transport does not read this declaration yet. HIL-2353 and HIL-2354 use the class to decide
 * which peer frames the session numbers and which can be lost with a link.
 */
enum DeliveryClass: string
{
    case Unguaranteed = 'unguaranteed';
    case Reliable = 'reliable';
    case Request = 'request';
    case State = 'state';
}

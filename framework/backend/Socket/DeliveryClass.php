<?php

declare(strict_types=1);

namespace Hilos\Socket;

/**
 * Delivery vocabulary shared by peer frames and master-worker messages in docs/agents/architecture/transport.md.
 *
 * The peer link numbers a control-lane frame of any class but Unguaranteed in its node session;
 * an Unguaranteed frame can be lost with its link. The master-worker channel does not read the
 * declaration yet.
 */
enum DeliveryClass: string
{
    case Unguaranteed = 'unguaranteed';
    case Reliable = 'reliable';
    case Request = 'request';
    case State = 'state';
}

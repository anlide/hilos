<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

/** Result of one attempt to transfer a prepared frame to its exact browser socket. */
enum BrowserDeliveryAdmission
{
    case Accepted;
    case AcceptedNeedsWake;
    case Ended;
}

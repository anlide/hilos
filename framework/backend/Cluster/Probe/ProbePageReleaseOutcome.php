<?php

declare(strict_types=1);

namespace Hilos\Cluster\Probe;

/** Result of continuing the original held page send. */
enum ProbePageReleaseOutcome
{
    case Transferred;
    case Refused;
    case Retired;
}

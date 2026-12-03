<?php

declare(strict_types=1);

namespace Hilos\Socket\Server;

/** What a local delivery to a stopped agent can wait for before requesting a start. */
enum LocalSignalWait
{
    case ProtectedResume;
    case Placement;
}

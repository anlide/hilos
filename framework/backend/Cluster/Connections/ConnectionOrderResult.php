<?php

declare(strict_types=1);

namespace Hilos\Cluster\Connections;

/** Local outcome of a browser connection order. */
enum ConnectionOrderResult
{
    case Closed;
    case Applied;
    case Absent;
    case Deferred;
}

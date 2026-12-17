<?php

declare(strict_types=1);

namespace Hilos\Cluster\Connections;

/** Local outcome of a browser connection order. */
enum ConnectionOrderResult: string
{
    case Closed = 'closed';
    case Applied = 'applied';
    case Same = 'same';
    case Different = 'different';
    case Empty = 'empty';
    case Absent = 'absent';
    case Stale = 'stale';
    case Deferred = 'deferred';

    /** @return bool Whether the result can be carried by a group receipt */
    public function isGroupResult(): bool
    {
        return $this !== self::Closed && $this !== self::Deferred;
    }
}

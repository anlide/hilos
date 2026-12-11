<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

/** Operations an owner can address to a browser connections topic recipient. */
enum ConnectionsOrderKind: string
{
    case Close = 'close';
    case LeaveGroups = 'leaveGroups';
    case ReassessConnection = 'reassessConnection';
    case ReassessUser = 'reassessUser';

    /** @return bool Whether the operation reads the result of earlier RT writes */
    public function requiresAfterWrites(): bool
    {
        return $this === self::ReassessConnection || $this === self::ReassessUser;
    }
}

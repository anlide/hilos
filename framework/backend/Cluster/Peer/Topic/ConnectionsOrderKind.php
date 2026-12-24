<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Connections\ConnectionOrderResult;

/** Operations an owner can address to a browser connections topic recipient. */
enum ConnectionsOrderKind: string
{
    case Close = 'close';
    case LeaveGroups = 'leaveGroups';
    case JoinGroup = 'joinGroup';
    case RevokeGroupJoin = 'revokeGroupJoin';
    case CancelGroupAdmission = 'cancelGroupAdmission';
    case UpdateGroup = 'updateGroup';
    case LeaveGroupFamily = 'leaveGroupFamily';
    case CompareGroupFamily = 'compareGroupFamily';
    case ReassessConnection = 'reassessConnection';
    case ReassessUser = 'reassessUser';
    case ReleasePage = 'releasePage';

    /** @return bool Whether the operation reads the result of earlier RT writes */
    public function requiresAfterWrites(): bool
    {
        return $this === self::ReassessConnection || $this === self::ReassessUser;
    }

    /** @return bool Whether this order requires a typed group receipt */
    public function requiresGroupResult(): bool
    {
        return match ($this) {
            self::JoinGroup, self::RevokeGroupJoin, self::CancelGroupAdmission,
            self::UpdateGroup, self::LeaveGroupFamily, self::CompareGroupFamily => true,
            default => false,
        };
    }

    /**
     * @param ?ConnectionOrderResult $result Typed result carried by the receipt, if any
     * @return bool Whether this kind can have produced the result
     */
    public function acceptsGroupResult(?ConnectionOrderResult $result): bool
    {
        if (!$this->requiresGroupResult()) {
            return $result === null;
        }
        return match ($result) {
            ConnectionOrderResult::Absent, ConnectionOrderResult::Stale => true,
            ConnectionOrderResult::Same, ConnectionOrderResult::Different, ConnectionOrderResult::Empty => $this === self::CompareGroupFamily,
            ConnectionOrderResult::Applied => $this !== self::CompareGroupFamily,
            default => false,
        };
    }
}

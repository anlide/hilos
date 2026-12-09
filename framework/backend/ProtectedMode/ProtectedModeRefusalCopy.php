<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;

/**
 * Human-readable operator-facing refusal messages for protected-mode requests.
 *
 * These reasons are delivered to the initiator agent when an enable or re-entry request
 * cannot be granted, and from there reach RestoreRuntime::$failureReason and the operator UI.
 */
final class ProtectedModeRefusalCopy
{
    public const string ANOTHER_OPERATION = 'Another operation is already running on this node; wait for it to finish';
    public const string FOREIGN_FREEZE = 'The freeze on this node belongs to another operation';
    public const string NO_LEADER = 'The cluster has no leader right now; try again in a moment';
    public const string NOT_DELIVERED = 'The protected-mode request did not reach the cluster leader';
    public const string UNKNOWN = 'The protected-mode request may have taken effect. Check the current maintenance state';
    public const string NO_RUNTIME_ROW = 'This node cannot enter protected mode';
    public const string ENABLE_FREEZE_MISMATCH = 'The requested freeze generation is no longer closed for this initiator';
    public const string ENABLE_CANCELED_BY_DISABLE = 'Protected mode was disabled before this request became ready';
    public const string ENABLE_CANCELED_BY_VERIFY = 'The verification window opened before this request became ready';
    public const string ENABLE_CANCELED_BY_REFREEZE = 'Protected mode started another freeze before this request became ready';
    public const string ENABLE_CANCELED_BY_PLACEMENT = 'The initiating agent no longer runs on the requesting node';
    public const string ENABLE_CANCELED_BY_REPLACEMENT = 'Another host took over the request to enter protected mode';

    private function __construct()
    {
    }

    /**
     * @param PeerRequestOutcome|ProtectedModeRequestOutcome $outcome Unsuccessful protected-mode request
     * @param bool $enable Whether the request was an enable
     * @return string Operator-facing explanation for the outcome
     */
    public static function forOutcome(PeerRequestOutcome|ProtectedModeRequestOutcome $outcome, bool $enable = false): string
    {
        $reason = $outcome instanceof PeerRequestOutcome ? $outcome->reason : $outcome->refusal?->reason;
        return match ($outcome->outcome) {
            DeliveryOutcome::NotDelivered => self::NOT_DELIVERED,
            DeliveryOutcome::Expired => 'The protected-mode request expired before the leader could act',
            DeliveryOutcome::Unknown => self::UNKNOWN,
            default => $enable && $reason === DeliveryRefusalReason::FreezeMismatch ? self::ENABLE_FREEZE_MISMATCH : self::forReason($reason),
        };
    }

    /**
     * @param ?DeliveryRefusalReason $reason Framework refusal from the request owner
     * @return string Operator-facing explanation for the refusal
     */
    public static function forReason(?DeliveryRefusalReason $reason): string
    {
        return match ($reason) {
            DeliveryRefusalReason::NotLeader => self::NO_LEADER,
            DeliveryRefusalReason::FreezeConflict => self::ANOTHER_OPERATION,
            DeliveryRefusalReason::FreezeMismatch => 'The freeze owner, attempt or generation no longer matches the requested release',
            DeliveryRefusalReason::FreezeUnavailable => self::NO_RUNTIME_ROW,
            DeliveryRefusalReason::FreezeCanceledByDisable => self::ENABLE_CANCELED_BY_DISABLE,
            DeliveryRefusalReason::FreezeCanceledByVerify => self::ENABLE_CANCELED_BY_VERIFY,
            DeliveryRefusalReason::FreezeCanceledByRefreeze => self::ENABLE_CANCELED_BY_REFREEZE,
            DeliveryRefusalReason::FreezeInitiatorMoved => self::ENABLE_CANCELED_BY_PLACEMENT,
            DeliveryRefusalReason::FreezeRequestReplaced => self::ENABLE_CANCELED_BY_REPLACEMENT,
            default => 'The cluster could not finish handling the protected-mode request',
        };
    }
}

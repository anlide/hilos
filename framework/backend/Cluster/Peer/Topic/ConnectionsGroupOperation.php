<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Group\GroupNameMatch;
use Hilos\Core\Router\DTO\SignalDTO;

/** Arguments of a group order, flattened into its addressed topic record. */
final readonly class ConnectionsGroupOperation
{
    public const string FIELD_GROUP = 'group';
    public const string FIELD_PARAMS = 'params';
    public const string FIELD_MEMBERSHIP_GENERATION = 'membershipGeneration';
    public const string FIELD_FAMILY = 'family';
    public const string FIELD_GROUP_OPERATION_ID = 'groupOperationId';

    /**
     * @param ConnectionsOrderKind $kind Group operation carried by the containing order
     * @param int $membershipGeneration Identity generation admitted for the operation
     * @param ?string $group Full membership name, absent when comparing with an empty target
     * @param ?array<string, string> $params Join or update parameters
     * @param ?string $family Declared family selected for replacement, removal or comparison
     * @param ?string $groupOperationId Exact update prepared by the socket master
     * @param ?string $groupJoinAttemptId Original browser join prepared by the socket master
     * @throws PeerTransportException When the kind and its arguments are inconsistent
     */
    public function __construct(
        public ConnectionsOrderKind $kind,
        public int $membershipGeneration,
        public ?string $group = null,
        public ?array $params = null,
        public ?string $family = null,
        public ?string $groupOperationId = null,
        public ?string $groupJoinAttemptId = null,
    ) {
        $valid = match ($kind) {
            ConnectionsOrderKind::JoinGroup => $group !== null && $params !== null && $groupOperationId === null,
            ConnectionsOrderKind::RevokeGroupJoin, ConnectionsOrderKind::CancelGroupAdmission =>
                ($group !== null) === ($kind === ConnectionsOrderKind::RevokeGroupJoin) && $params === null && $family === null
                && $groupOperationId === null && $groupJoinAttemptId !== null,
            ConnectionsOrderKind::UpdateGroup => $group !== null && $params !== null && $family === null && $groupOperationId !== null,
            ConnectionsOrderKind::LeaveGroupFamily => $family !== null && $group === null && $params === null && $groupOperationId === null,
            ConnectionsOrderKind::CompareGroupFamily => $family !== null && $params === null && $groupOperationId === null,
            default => false,
        };
        if (!$valid || $membershipGeneration < 0 || $group === '' || $family === '' || $groupOperationId === ''
            || ($groupJoinAttemptId !== null && ($groupJoinAttemptId === '' || $family !== null
                || ($kind !== ConnectionsOrderKind::JoinGroup && $kind !== ConnectionsOrderKind::RevokeGroupJoin
                    && $kind !== ConnectionsOrderKind::CancelGroupAdmission)))
            || ($family !== null && $group !== null && !GroupNameMatch::belongsToFamily($group, $family))) {
            throw new PeerTransportException("Invalid group arguments for connections order {$kind->value}");
        }
        foreach ($params ?? [] as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new PeerTransportException('Connections group params must map names to strings');
            }
        }
    }

    /** @return int Useful bytes carried by the operation's arguments */
    public function usefulBytes(): int
    {
        $bytes = strlen((string)$this->membershipGeneration) + strlen((string)$this->group)
            + strlen((string)$this->family) + strlen((string)$this->groupOperationId) + strlen((string)$this->groupJoinAttemptId);
        foreach ($this->params ?? [] as $name => $value) {
            $bytes += strlen($name) + strlen($value);
        }
        return $bytes;
    }

    /** @return array<string, mixed> Flat group fields of an addressed order */
    public function toArray(): array
    {
        $fields = [self::FIELD_MEMBERSHIP_GENERATION => $this->membershipGeneration];
        foreach ([
            self::FIELD_GROUP => $this->group,
            self::FIELD_PARAMS => $this->params,
            self::FIELD_FAMILY => $this->family,
            self::FIELD_GROUP_OPERATION_ID => $this->groupOperationId,
            SignalDTO::GROUP_JOIN_ATTEMPT_ID => $this->groupJoinAttemptId,
        ] as $field => $value) {
            if ($value !== null) {
                $fields[$field] = $value;
            }
        }
        return $fields;
    }
}

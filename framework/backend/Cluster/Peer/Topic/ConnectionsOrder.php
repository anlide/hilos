<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\BaseDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use ValueError;

/** One order addressed to one recipient's process start, numbered by the topic owner. */
final class ConnectionsOrder extends BaseDTO
{
    public const string FIELD_ID = 'id';
    public const string FIELD_TO = 'to';
    public const string FIELD_TO_START = 'toStart';
    public const string FIELD_KIND = 'kind';
    public const string FIELD_ACCEPT_KEY = 'acceptKey';
    public const string FIELD_USER_ID = 'userId';
    public const string FIELD_THROUGH_MEMBERSHIP_GENERATION = 'throughMembershipGeneration';

    /**
     * @param int $id Positive order number in the publisher's process
     * @param string $to Recipient node id
     * @param string $toStart Recipient process start
     * @param ConnectionsOrderKind $kind Operation to carry out
     * @param ?string $acceptKey Connection named by a connection-scoped order
     * @param ?int $userId User named by a user-scoped reassessment
     * @param ?int $throughMembershipGeneration Largest generation removed by leaveGroups
     * @param ?ConnectionsGroupOperation $groupOperation Arguments of a group order with a typed result
     * @param ?ConnectionsPageRelease $pageRelease Exact page opening named by a release order
     * @throws PeerTransportException When the address or operation arguments are invalid
     */
    public function __construct(
        public readonly int $id,
        public readonly string $to,
        public readonly string $toStart,
        public readonly ConnectionsOrderKind $kind,
        public readonly ?string $acceptKey = null,
        public readonly ?int $userId = null,
        public readonly ?int $throughMembershipGeneration = null,
        public readonly ?ConnectionsGroupOperation $groupOperation = null,
        public readonly ?ConnectionsPageRelease $pageRelease = null,
    ) {
        if ($id <= 0 || $to === '' || $toStart === '') {
            throw new PeerTransportException('A connections order requires a positive id and a complete recipient address');
        }

        $validTarget = $kind === ConnectionsOrderKind::ReassessUser
            ? $acceptKey === null && $userId !== null && $userId > 0
            : $userId === null && $acceptKey !== null && $acceptKey !== '';
        $validGeneration = $kind === ConnectionsOrderKind::LeaveGroups
            ? $throughMembershipGeneration !== null && $throughMembershipGeneration >= 0
            : $throughMembershipGeneration === null;
        $validGroup = $kind->requiresGroupResult() ? $groupOperation?->kind === $kind : $groupOperation === null;
        $validRelease = ($kind === ConnectionsOrderKind::ReleasePage) === ($pageRelease !== null);
        if (!$validTarget || !$validGeneration || !$validGroup || !$validRelease) {
            throw new PeerTransportException("Invalid target for connections order {$kind->value}");
        }
    }

    /** @return int Useful bytes considered when checking this order, without encoding its envelope */
    public function usefulBytes(): int
    {
        return strlen((string)$this->id) + strlen($this->to) + strlen($this->toStart) + strlen($this->kind->value)
            + strlen((string)($this->userId ?? $this->acceptKey)) + strlen((string)$this->throughMembershipGeneration)
            + ($this->groupOperation?->usefulBytes() ?? 0)
            + ($this->pageRelease?->usefulBytes() ?? 0);
    }

    /**
     * @param self $other An order carrying this publisher's number
     * @return bool Whether both objects carry identical wire fields
     */
    public function matches(self $other): bool
    {
        return $this === $other || ($this->id === $other->id && $this->to === $other->to && $this->toStart === $other->toStart
            && $this->kind === $other->kind && $this->acceptKey === $other->acceptKey && $this->userId === $other->userId
            && $this->throughMembershipGeneration === $other->throughMembershipGeneration
            && $this->groupOperation?->toArray() === $other->groupOperation?->toArray()
            && $this->pageRelease?->toArray() === $other->pageRelease?->toArray());
    }

    /** @return array<string, mixed> Order addressed to the recipient */
    public function toArray(): array
    {
        return [
            self::FIELD_ID => $this->id,
            self::FIELD_TO => $this->to,
            self::FIELD_TO_START => $this->toStart,
            self::FIELD_KIND => $this->kind->value,
        ] + ($this->kind === ConnectionsOrderKind::ReassessUser
            ? [self::FIELD_USER_ID => $this->userId]
            : [self::FIELD_ACCEPT_KEY => $this->acceptKey])
            + ($this->kind === ConnectionsOrderKind::LeaveGroups
                ? [self::FIELD_THROUGH_MEMBERSHIP_GENERATION => $this->throughMembershipGeneration] : [])
            + ($this->groupOperation?->toArray() ?? [])
            + ($this->pageRelease?->toArray() ?? []);
    }

    /**
     * @param array<string, mixed> $data Order fields from the owner
     * @return static Order with the argument its kind requires
     * @throws PeerTransportException When the order cannot be restored
     */
    public static function fromArray(array $data): static
    {
        try {
            $kind = ConnectionsOrderKind::from(self::requireString($data, self::FIELD_KIND));
            $order = new static(
                self::requireInt($data, self::FIELD_ID),
                self::requireString($data, self::FIELD_TO),
                self::requireString($data, self::FIELD_TO_START),
                $kind,
                acceptKey: $kind === ConnectionsOrderKind::ReassessUser ? null : self::requireString($data, self::FIELD_ACCEPT_KEY),
                userId: $kind === ConnectionsOrderKind::ReassessUser ? self::requireInt($data, self::FIELD_USER_ID) : null,
                throughMembershipGeneration: $kind === ConnectionsOrderKind::LeaveGroups
                    ? self::requireInt($data, self::FIELD_THROUGH_MEMBERSHIP_GENERATION) : null,
                groupOperation: $kind->requiresGroupResult() ? self::readGroupOperation($kind, $data) : null,
                pageRelease: $kind === ConnectionsOrderKind::ReleasePage ? new ConnectionsPageRelease(
                    self::requireString($data, ConnectionsPageRelease::FIELD_AGENT_ID),
                    self::requireString($data, ConnectionsPageRelease::FIELD_PAGE),
                    self::requireString($data, ConnectionsPageRelease::FIELD_DELIVERY_ID),
                ) : null,
            );
        } catch (InvalidFormatException | ValueError $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
        if (array_diff_key($data, $order->toArray()) !== []) {
            throw new PeerTransportException("Unexpected fields for connections order {$kind->value}");
        }

        return $order;
    }

    /**
     * @param ConnectionsOrderKind $kind Kind of the containing order
     * @param array<string, mixed> $data Flat order fields
     * @return ConnectionsGroupOperation Checked arguments for the group order
     * @throws InvalidFormatException When a field is missing or carries the wrong type
     * @throws PeerTransportException When the kind and its fields disagree
     */
    private static function readGroupOperation(ConnectionsOrderKind $kind, array $data): ConnectionsGroupOperation
    {
        $writesParams = $kind === ConnectionsOrderKind::JoinGroup || $kind === ConnectionsOrderKind::UpdateGroup;
        return new ConnectionsGroupOperation(
            $kind,
            self::requireInt($data, ConnectionsGroupOperation::FIELD_MEMBERSHIP_GENERATION),
            group: $writesParams ? self::requireString($data, ConnectionsGroupOperation::FIELD_GROUP)
                : self::optionalString($data, ConnectionsGroupOperation::FIELD_GROUP),
            params: $writesParams ? self::requireArray($data, ConnectionsGroupOperation::FIELD_PARAMS) : null,
            family: self::optionalString($data, ConnectionsGroupOperation::FIELD_FAMILY),
            groupOperationId: $kind === ConnectionsOrderKind::UpdateGroup
                ? self::requireString($data, ConnectionsGroupOperation::FIELD_GROUP_OPERATION_ID) : null,
            groupJoinAttemptId: self::optionalString($data, SignalDTO::GROUP_JOIN_ATTEMPT_ID),
        );
    }

    /**
     * @param list<self> $orders Orders from one publisher start
     * @param array<int, self> $known Orders already accepted from that start
     * @return array<int, self> Orders indexed by their number
     * @throws PeerTransportException When the same number carries different orders
     */
    public static function index(array $orders, array $known = []): array
    {
        foreach ($orders as $order) {
            $previous = $known[$order->id] ?? null;
            if ($previous !== null && !$previous->matches($order)) {
                throw new PeerTransportException("Connections order {$order->id} changed meaning");
            }
            $known[$order->id] = $order;
        }

        return $known;
    }
}

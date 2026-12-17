<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** Worker request to update, leave or compare a membership at the socket master. */
final class WorkerGroupOperationDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_GROUP_OPERATION;

    private const string FIELD_PAYLOAD = 'payload';
    private const string FIELD_KIND = 'kind';

    /**
     * @param string $requestId Identity of this IPC attempt
     * @param string $acceptKey Connection named by the operation
     * @param ConnectionsGroupOperation $operation Addressed operation and its arguments
     * @throws InvalidFormatException When the address or operation is outside this envelope's contract
     */
    public function __construct(
        public readonly string $requestId,
        public readonly string $acceptKey,
        public readonly ConnectionsGroupOperation $operation,
    ) {
        if ($requestId === '' || $acceptKey === '' || $operation->kind === ConnectionsOrderKind::JoinGroup
            || $operation->kind === ConnectionsOrderKind::RevokeGroupJoin || $operation->kind === ConnectionsOrderKind::CancelGroupAdmission) {
            throw new InvalidFormatException('Invalid worker group operation');
        }
    }

    /** @return DeliveryClass Reliable request on the original IPC connection */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string Worker message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Worker frame with flat operation arguments in its payload */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_PAYLOAD => [
                GroupJoinSignalData::requestId => $this->requestId,
                self::FIELD_KIND => $this->operation->kind->value,
                GroupJoinSignalData::acceptKey => $this->acceptKey,
            ] + $this->operation->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Worker frame
     * @return static Checked operation
     * @throws InvalidFormatException When the envelope or operation arguments are invalid
     */
    public static function fromArray(array $data): static
    {
        $payload = self::requireArray($data, self::FIELD_PAYLOAD);
        $kind = ConnectionsOrderKind::tryFrom(self::requireString($payload, self::FIELD_KIND));
        if ($kind === null || !$kind->requiresGroupResult() || $kind === ConnectionsOrderKind::JoinGroup
            || $kind === ConnectionsOrderKind::RevokeGroupJoin || $kind === ConnectionsOrderKind::CancelGroupAdmission) {
            throw new InvalidFormatException('Unknown worker group operation kind');
        }

        try {
            $operation = new ConnectionsGroupOperation(
                $kind,
                self::requireInt($payload, ConnectionsGroupOperation::FIELD_MEMBERSHIP_GENERATION),
                group: self::optionalString($payload, ConnectionsGroupOperation::FIELD_GROUP),
                params: self::optionalArray($payload, ConnectionsGroupOperation::FIELD_PARAMS),
                family: self::optionalString($payload, ConnectionsGroupOperation::FIELD_FAMILY),
                groupOperationId: self::optionalString($payload, ConnectionsGroupOperation::FIELD_GROUP_OPERATION_ID),
            );
        } catch (PeerTransportException $failure) {
            throw new InvalidFormatException($failure->getMessage(), previous: $failure);
        }

        $frame = new static(
            self::requireString($payload, GroupJoinSignalData::requestId),
            self::requireString($payload, GroupJoinSignalData::acceptKey),
            $operation,
        );
        if (array_diff_key($payload, $frame->toArray()[self::FIELD_PAYLOAD]) !== []) {
            throw new InvalidFormatException('Unexpected worker group operation arguments');
        }

        return $frame;
    }
}

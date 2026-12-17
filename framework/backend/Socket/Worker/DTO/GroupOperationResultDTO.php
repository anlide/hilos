<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** Terminal outcome returned by the master on the IPC that requested the operation. */
final class GroupOperationResultDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_GROUP_OPERATION_RESULT;

    private const string FIELD_PAYLOAD = 'payload';
    private const string FIELD_GROUP_RESULT = 'groupResult';
    private const string FAILED = 'failed';

    /**
     * @param string $requestId Original IPC attempt
     * @param ?ConnectionOrderResult $groupResult Terminal socket-master result, or null for a local failure before admission
     * @param ?string $groupOperationId Exact order that created the accepted membership, present for an applied join
     * @throws InvalidFormatException When the attempt, terminal result or membership identity is invalid
     */
    public function __construct(
        public readonly string $requestId,
        public readonly ?ConnectionOrderResult $groupResult,
        public readonly ?string $groupOperationId = null,
    ) {
        if ($requestId === '' || $groupResult?->isGroupResult() === false
            || ($groupOperationId !== null && ($groupOperationId === '' || $groupResult !== ConnectionOrderResult::Applied))) {
            throw new InvalidFormatException('Invalid worker group operation result');
        }
    }

    /** @return DeliveryClass Reliable outcome on the original IPC connection */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string Worker message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Worker frame carrying one terminal result */
    public function toArray(): array
    {
        $payload = [
            GroupJoinSignalData::requestId => $this->requestId,
            self::FIELD_GROUP_RESULT => $this->groupResult?->value ?? self::FAILED,
        ];
        if ($this->groupOperationId !== null) {
            $payload[SignalDTO::GROUP_OPERATION_ID] = $this->groupOperationId;
        }
        return [self::TYPE => self::MESSAGE_TYPE, self::FIELD_PAYLOAD => $payload];
    }

    /**
     * @param array<string, mixed> $data Worker frame
     * @return static Checked terminal outcome
     * @throws InvalidFormatException When the outcome is unknown or incomplete
     */
    public static function fromArray(array $data): static
    {
        $payload = self::requireArray($data, self::FIELD_PAYLOAD);
        $value = self::requireString($payload, self::FIELD_GROUP_RESULT);
        $result = ConnectionOrderResult::tryFrom($value);
        if ($result === null && $value !== self::FAILED) {
            throw new InvalidFormatException('Unknown worker group operation result');
        }

        return new static(
            self::requireString($payload, GroupJoinSignalData::requestId), $result, self::optionalString($payload, SignalDTO::GROUP_OPERATION_ID),
        );
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\DTO\GroupJoinSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** Ends an unfinished browser admission on the IPC that received it. */
final class DaemonGroupAdmissionCanceledDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_GROUP_ADMISSION_CANCELED;

    private const string FIELD_PAYLOAD = 'payload';

    /**
     * @param string $acceptKey Original browser connection
     * @param int $membershipGeneration Generation of the canceled admission
     * @param string $groupJoinAttemptId Id issued by the socket master before admission
     * @throws InvalidFormatException When the original admission address is incomplete
     */
    public function __construct(
        public readonly string $acceptKey,
        public readonly int $membershipGeneration,
        public readonly string $groupJoinAttemptId,
    ) {
        if ($acceptKey === '' || $membershipGeneration < 0 || $groupJoinAttemptId === '') {
            throw new InvalidFormatException('Incomplete browser group admission address');
        }
    }

    /** @return DeliveryClass Ordered delivery on the original IPC */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string Worker message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Worker frame carrying the original admission address */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_PAYLOAD => [
                GroupJoinSignalData::acceptKey => $this->acceptKey,
                ConnectionsGroupOperation::FIELD_MEMBERSHIP_GENERATION => $this->membershipGeneration,
                SignalDTO::GROUP_JOIN_ATTEMPT_ID => $this->groupJoinAttemptId,
            ],
        ];
    }

    /**
     * @param array<string, mixed> Worker frame
     * @return static Checked cancellation
     * @throws InvalidFormatException When the address or envelope is invalid
     */
    public static function fromArray(array $data): static
    {
        $payload = self::requireArray($data, self::FIELD_PAYLOAD);
        $frame = new static(
            self::requireString($payload, GroupJoinSignalData::acceptKey),
            self::requireInt($payload, ConnectionsGroupOperation::FIELD_MEMBERSHIP_GENERATION),
            self::requireString($payload, SignalDTO::GROUP_JOIN_ATTEMPT_ID),
        );
        if (array_diff_key($payload, $frame->toArray()[self::FIELD_PAYLOAD]) !== []) {
            throw new InvalidFormatException('Unexpected browser group admission arguments');
        }
        return $frame;
    }
}

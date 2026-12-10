<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Cluster\Peer\Topic\FreezePartData;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** One part of the photograph on its originating worker IPC. */
final class WorkerProtectedModeCircleDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_PROTECTED_MODE_CIRCLE;
    public const string REQUEST_ID = WorkerProtectedModeWindowRequestDTO::REQUEST_ID;
    public const string DEADLINE_AT_MS = WorkerProtectedModeWindowRequestDTO::DEADLINE_AT_MS;
    /** Base64 with escaped slashes, plus the fixed fields and correlation numbers. */
    public const int MAX_ENVELOPE_BYTES = FreezePartData::MAX_ENCODED_BYTES * 2 + 256;

    private const string FIELD_PART = 'part';
    private const string FIELD_LAST = 'last';
    private const string FIELD_DATA = 'data';

    /**
     * @param int $requestId Number of the logical request on this IPC
     * @param int $deadlineAtMs Original deadline in UTC epoch milliseconds
     * @param int $part Zero-based position in the photograph
     * @param bool $last Whether this slice closes the document
     * @param string $data Standard base64 for this part's bytes
     * @throws InvalidFormatException When the part envelope cannot describe a photograph
     */
    public function __construct(
        public readonly int $requestId,
        public readonly int $deadlineAtMs,
        public readonly int $part,
        public readonly bool $last,
        public readonly string $data,
    ) {
        if ($requestId <= 0 || $part < 0 || !FreezePartData::fits($data)) {
            throw new InvalidFormatException('Invalid worker circle part envelope');
        }
    }

    /**
     * @param array<string, mixed> $data Decoded part envelope
     * @return static Part queued for bounded payload decode
     * @throws InvalidFormatException When the envelope is malformed
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireInt($data, self::REQUEST_ID),
            self::requireInt($data, self::DEADLINE_AT_MS),
            self::requireInt($data, self::FIELD_PART),
            self::requireBool($data, self::FIELD_LAST),
            self::requireString($data, self::FIELD_DATA),
        );
    }

    /** @return DeliveryClass Request from the initiator's worker to its master */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Request;
    }

    /** @return string Worker-to-master message type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /** @return array<string, mixed> Correlation envelope and bounded part */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::REQUEST_ID => $this->requestId,
            self::DEADLINE_AT_MS => $this->deadlineAtMs,
            self::FIELD_PART => $this->part,
            self::FIELD_LAST => $this->last,
            self::FIELD_DATA => $this->data,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\WorkerConstants;
use Hilos\Core\Analytics\VisitClaimData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

final class WorkerVisitClaimDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_WORKER_VISIT_CLAIM;

    public const string REQUEST_ID = 'requestId';
    private const string DEADLINE_AT_MS = 'deadlineAtMs';

    /**
     * @param VisitClaimData $claim Dispatch without the worker's observation
     * @param int $requestId Request number on this IPC
     * @param int $deadlineAtMs Last boundary in UTC milliseconds
     * @throws InvalidFormatException When either request coordinate is invalid
     */
    public function __construct(public readonly VisitClaimData $claim, public readonly int $requestId, public readonly int $deadlineAtMs)
    {
        if ($requestId < 1 || $deadlineAtMs < 1) {
            throw new InvalidFormatException('Invalid visit request number or deadline');
        }
    }

    /** @return array<string, mixed> Addressed claim */
    public function toArray(): array
    {
        return [self::TYPE => self::MESSAGE_TYPE] + $this->claim->toArray() + [
            self::REQUEST_ID => $this->requestId,
            self::DEADLINE_AT_MS => $this->deadlineAtMs,
        ];
    }

    /**
     * @param array<string, mixed> $data Worker frame
     * @return static Numbered claim
     * @throws InvalidFormatException When the claim or its envelope is invalid
     */
    public static function fromArray(array $data): static
    {
        return new static(VisitClaimData::fromArray($data), self::requireInt($data, self::REQUEST_ID), self::requireInt($data, self::DEADLINE_AT_MS));
    }

    /** @return DeliveryClass Delivery on the original worker link */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Request;
    }

    /** @return string IPC type */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }
}

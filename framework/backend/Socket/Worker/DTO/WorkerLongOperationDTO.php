<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\WorkerDTO;

/** Silence allowance sent before the worker enters an agent's blocking operation. */
final class WorkerLongOperationDTO extends WorkerDTO
{
    public const string MESSAGE_TYPE = WorkerConstants::MESSAGE_WORKER_LONG_OPERATION;
    public const string AGENT_ID = 'agentId';
    public const string WHAT = 'what';
    public const string SECONDS = 'seconds';
    public const int MAX_LABEL_LENGTH = 120;

    /**
     * @param string $agentId Agent holding the worker
     * @param string $what Operator-facing description
     * @param float $seconds Declared duration including the agent's margin
     */
    public function __construct(
        public readonly string $agentId,
        public readonly string $what,
        public readonly float $seconds,
    ) {
    }

    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::AGENT_ID => $this->agentId,
            self::WHAT => $this->what,
            self::SECONDS => $this->seconds,
        ];
    }

    /** @throws InvalidFormatException When the declaration lacks an agent, a valid label or a finite positive duration */
    public static function fromArray(array $data): static
    {
        $agentId = self::requireString($data, self::AGENT_ID);
        $what = self::requireString($data, self::WHAT);
        $seconds = self::requireFloat($data, self::SECONDS);
        if ($agentId === '' || !self::acceptsOperation($what, $seconds)) {
            throw new InvalidFormatException('Invalid worker long operation declaration');
        }

        return new static($agentId, $what, $seconds);
    }

    /**
     * @param string $what Label shown as written
     * @param float $seconds Requested silence allowance
     * @return bool Whether an agent may declare this operation
     */
    public static function acceptsOperation(string $what, float $seconds): bool
    {
        return $what !== '' && mb_strlen($what, 'UTF-8') <= self::MAX_LABEL_LENGTH && is_finite($seconds) && $seconds > 0;
    }
}

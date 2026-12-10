<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker\DTO;

use Hilos\Constants\WorkerConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\WorkerDTO;

/** Terminal outcome of a window request on its originating IPC. */
final class ProtectedModeWindowOutcomeDTO extends WorkerDTO
{
    private const string OUTCOME = 'outcome';
    private const string REASON = 'reason';
    private const string UNTIL = 'until';

    /**
     * @param int $requestId Request number on this IPC
     * @param DeliveryOutcome $outcome Terminal outcome of the request
     * @param ?DeliveryRefusal $refusal Reason and, for busy, the end of the declaration
     * @throws InvalidFormatException When the correlation or refusal is inconsistent
     */
    public function __construct(
        public readonly int $requestId,
        public readonly DeliveryOutcome $outcome,
        public readonly ?DeliveryRefusal $refusal = null,
    ) {
        if ($requestId <= 0 || ($outcome === DeliveryOutcome::Refused) !== ($refusal !== null)) {
            throw new InvalidFormatException('Inconsistent protected-mode window outcome');
        }
    }

    /** @return DeliveryClass Reliable outcome on the original connection */
    public static function delivery(): DeliveryClass
    {
        return DeliveryClass::Reliable;
    }

    /** @return string Master-to-worker message type */
    public function getType(): string
    {
        return WorkerConstants::MESSAGE_PROTECTED_MODE_WINDOW_OUTCOME;
    }

    /** @return array<string, mixed> Correlation and terminal outcome */
    public function toArray(): array
    {
        $data = [
            self::TYPE => $this->getType(),
            WorkerProtectedModeWindowRequestDTO::REQUEST_ID => $this->requestId,
            self::OUTCOME => $this->outcome->value,
        ];
        if ($this->refusal !== null) {
            $data[self::REASON] = $this->refusal->reason->value;
        }
        if ($this->refusal?->until !== null) {
            $data[self::UNTIL] = $this->refusal->until;
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $data Incoming terminal outcome
     * @return static Parsed outcome
     * @throws InvalidFormatException When a field is missing, mistyped or inconsistent with the outcome
     */
    public static function fromArray(array $data): static
    {
        $outcome = DeliveryOutcome::tryFrom(self::requireString($data, self::OUTCOME))
            ?? throw new InvalidFormatException('Unknown protected-mode window outcome');
        $refusal = null;
        if ($outcome === DeliveryOutcome::Refused) {
            $reason = DeliveryRefusalReason::tryFrom(self::requireString($data, self::REASON))
                ?? throw new InvalidFormatException('Unknown protected-mode window refusal');
            $refusal = new DeliveryRefusal($reason, array_key_exists(self::UNTIL, $data) ? self::requireInt($data, self::UNTIL) : null);
        } elseif (array_key_exists(self::REASON, $data) || array_key_exists(self::UNTIL, $data)) {
            throw new InvalidFormatException('Only a refused window request carries refusal details');
        }
        return new static(self::requireInt($data, WorkerProtectedModeWindowRequestDTO::REQUEST_ID), $outcome, $refusal);
    }

    /** @return string Diagnostic for a request on its originating IPC */
    public function describe(): string
    {
        $request = "Protected-mode window request {$this->requestId}";
        return $this->refusal?->describe($request, null) ?? "{$request}: {$this->outcome->value}";
    }
}

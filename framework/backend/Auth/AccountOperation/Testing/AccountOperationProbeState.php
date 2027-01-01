<?php

declare(strict_types=1);

namespace Hilos\Auth\AccountOperation\Testing;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;

/** Immutable snapshot of the worker-local capture with an optional local profile subscription observation. */
final class AccountOperationProbeState extends BaseDTO
{
    public const string ARMED = 'armed';
    public const string MATCHED = 'matched';
    public const string HELD = 'held';
    public const string PROFILE_SUBSCRIBED = 'profileSubscribed';

    /**
     * @param bool $armed Whether the next matching frame will be held
     * @param int $matched Number of captures since clear
     * @param ?WorkerAgentMessageDTO $held Single complete held envelope
     * @param ?bool $profileSubscribed Local profile subscription result for inspect, or null when unobserved or indeterminate
     * @throws InvalidFormatException When the snapshot is inconsistent or carries a foreign envelope
     */
    public function __construct(
        public readonly bool $armed,
        public readonly int $matched,
        public readonly ?WorkerAgentMessageDTO $held,
        public readonly ?bool $profileSubscribed = null,
    ) {
        if ($matched < 0 || ($held !== null && ($armed || $matched === 0))) {
            throw new InvalidFormatException('Account operation probe state is inconsistent');
        }
        if ($held !== null) {
            AccountOperationProbeRequest::validateFrame($held);
        }
    }

    /** @return array<string, mixed> Capture fields and profileSubscribed when the observation is a boolean */
    public function toArray(): array
    {
        $state = [self::ARMED => $this->armed, self::MATCHED => $this->matched, self::HELD => $this->held?->toArray()];
        if ($this->profileSubscribed !== null) {
            $state[self::PROFILE_SUBSCRIBED] = $this->profileSubscribed;
        }

        return $state;
    }

    /**
     * @param array<string, mixed> $data Worker snapshot with an optional profileSubscribed field
     * @return static Strictly hydrated state
     * @throws InvalidFormatException When fields or the held envelope are invalid
     */
    public static function fromArray(array $data): static
    {
        if (array_diff(array_keys($data), [self::ARMED, self::MATCHED, self::HELD, self::PROFILE_SUBSCRIBED]) !== []) {
            throw new InvalidFormatException('Unknown account operation probe state field');
        }
        $held = self::requireNullableArray($data, self::HELD);
        return new static(
            self::requireBool($data, self::ARMED),
            self::requireInt($data, self::MATCHED),
            $held === null ? null : AccountOperationProbeRequest::restoreFrame($held),
            self::optionalBool($data, self::PROFILE_SUBSCRIBED),
        );
    }
}

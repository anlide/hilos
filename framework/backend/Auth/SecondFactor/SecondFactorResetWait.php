<?php

declare(strict_types=1);

namespace Hilos\Auth\SecondFactor;

use Hilos\Constants\TimeConstants;
use Hilos\Database\View\Item\SecondFactorSetting;
use Hilos\Hilos;
use Hilos\HilosException;

/**
 * How long a removal of a person's second factor waits, from their own choice and the bounds (HIL-494).
 *
 * The person's choice is kept in two parts ({@see SecondFactorSettings} per person): the wait
 * in force, and a shorter one parked until the moment the wait in force when it was asked for
 * runs out. Lengthening applies at once, shortening only after the current wait - otherwise a
 * stolen session would shorten the wait to a day and ask for the removal at once.
 *
 * Pure: every input is passed in, so the rule reads the same in the profile, in the request and
 * in a test.
 */
final readonly class SecondFactorResetWait
{
    /**
     * @param ?int $days The person's wait in force, or null for the administrator's default
     * @param ?int $pendingDays A shorter wait parked, or null when none is
     * @param ?int $pendingFrom Moment the parked wait takes over (epoch milliseconds), or null
     */
    public function __construct(
        public ?int $days,
        public ?int $pendingDays,
        public ?int $pendingFrom,
    ) {
    }

    /**
     * Reads a person's stored choice.
     *
     * @param int $userId Person
     * @return self The choice as stored, or the administrator's default when the person made none
     * @throws HilosException When the lookup fails
     */
    public static function of(int $userId): self
    {
        return self::fromSetting(Hilos::$db->secondFactorSettings[$userId] ?? null);
    }

    /**
     * Takes the choice from a settings row already read.
     *
     * @param ?SecondFactorSetting $setting The person's settings row, or null when they have none
     * @return self The choice as stored, or the administrator's default when there is no row
     */
    public static function fromSetting(?SecondFactorSetting $setting): self
    {
        return new self(
            $setting?->resetWaitDays,
            $setting?->pendingResetWaitDays,
            $setting?->pendingResetWaitFrom,
        );
    }

    /**
     * The wait in force now, in days, held within the administrator's bounds.
     *
     * @param SecondFactorPolicy $policy Administrator's bounds and default
     * @param int $nowMs Current moment (epoch milliseconds)
     * @return int Days a removal asked for now waits
     */
    public function effectiveDays(SecondFactorPolicy $policy, int $nowMs): int
    {
        $days = $this->pendingDays !== null && $this->pendingFrom !== null && $this->pendingFrom <= $nowMs
            ? $this->pendingDays
            : ($this->days ?? $policy->resetWaitDefaultDays);

        return max(
            SecondFactorSettings::RESET_WAIT_FLOOR_DAYS,
            min(max($days, $policy->resetWaitMinDays), $policy->resetWaitMaxDays),
        );
    }

    /**
     * The choice after the person asks for a new wait.
     *
     * Longer or equal applies at once and drops whatever was parked; shorter is parked until the
     * wait in force now would have run out.
     *
     * @param int $requestedDays Wait the person asked for, already within the bounds
     * @param SecondFactorPolicy $policy Administrator's bounds and default
     * @param int $nowMs Current moment (epoch milliseconds)
     * @return self The choice to store
     */
    public function withRequested(int $requestedDays, SecondFactorPolicy $policy, int $nowMs): self
    {
        $current = $this->effectiveDays($policy, $nowMs);
        if ($requestedDays >= $current) {
            return new self($requestedDays, null, null);
        }

        return new self(
            $current,
            $requestedDays,
            $nowMs + $current * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
    }
}

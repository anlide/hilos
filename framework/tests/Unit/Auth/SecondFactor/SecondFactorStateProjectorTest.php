<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\SecondFactor;

use Hilos\Auth\SecondFactor\DTO\SecondFactorStateSignalData;
use Hilos\Auth\SecondFactor\SecondFactorPolicy;
use Hilos\Auth\SecondFactor\SecondFactorResetWait;
use Hilos\Auth\SecondFactor\SecondFactorSettings;
use Hilos\Auth\SecondFactor\SecondFactorStateProjector;
use Hilos\Database\Entity\Item\SecondFactor as EntitySecondFactor;
use Hilos\Database\Entity\Item\SecondFactorBackupCode as EntitySecondFactorBackupCode;
use Hilos\Database\Entity\Item\SecondFactorReset as EntitySecondFactorReset;
use Hilos\Database\Entity\Item\SecondFactorSetting as EntitySecondFactorSetting;
use Hilos\Database\Object\Item\SecondFactor as ObjectSecondFactor;
use Hilos\Database\Object\Item\SecondFactorBackupCode as ObjectSecondFactorBackupCode;
use Hilos\Database\Object\Item\SecondFactorReset as ObjectSecondFactorReset;
use Hilos\Database\Object\Item\SecondFactorSetting as ObjectSecondFactorSetting;
use Hilos\Database\View\Item\SecondFactor;
use Hilos\Database\View\Item\SecondFactorBackupCode;
use Hilos\Database\View\Item\SecondFactorReset;
use Hilos\Database\View\Item\SecondFactorSetting;
use PHPUnit\Framework\TestCase;

/**
 * What the profile's second-factor section says for given facts, a given policy and a given moment.
 *
 * Everything is passed in. Nothing here reads storage or the clock.
 */
final class SecondFactorStateProjectorTest extends TestCase
{
    /** Person the sections are built for. */
    private const int USER_ID = 41;

    /** A moment the cases count from (epoch milliseconds), with a remainder a whole second would drop. */
    private const int NOW_MS = 1_800_000_000_123;

    /**
     * A shorter wait is named with its moment until that moment; on it and after, it is the wait in force and nothing is parked.
     */
    public function testAParkedWaitIsNamedUntilItsMomentAndIsInForceFromIt(): void
    {
        $wait = SecondFactorResetWait::fromSetting($this->setting(20, 5, self::NOW_MS));
        $policy = $this->policy(true, 8, 1, 30);
        $inForce = [
            SecondFactorStateSignalData::days => 5,
            SecondFactorStateSignalData::pendingDays => null,
            SecondFactorStateSignalData::pendingFrom => null,
            SecondFactorStateSignalData::defaultDays => 8,
            SecondFactorStateSignalData::minDays => 1,
            SecondFactorStateSignalData::maxDays => 30,
        ];

        self::assertSame(
            [
                SecondFactorStateSignalData::days => 20,
                SecondFactorStateSignalData::pendingDays => 5,
                SecondFactorStateSignalData::pendingFrom => self::NOW_MS,
                SecondFactorStateSignalData::defaultDays => 8,
                SecondFactorStateSignalData::minDays => 1,
                SecondFactorStateSignalData::maxDays => 30,
            ],
            SecondFactorStateProjector::fromFacts(self::USER_ID, [], [], $wait, [], $policy, self::NOW_MS - 1)->resetWait,
        );
        self::assertSame(
            $inForce,
            SecondFactorStateProjector::fromFacts(self::USER_ID, [], [], $wait, [], $policy, self::NOW_MS)->resetWait,
        );
        self::assertSame(
            $inForce,
            SecondFactorStateProjector::fromFacts(self::USER_ID, [], [], $wait, [], $policy, self::NOW_MS + 1)->resetWait,
        );
    }

    /**
     * The same facts follow the policy handed in: its default for a person who chose nothing, its bounds, and who must use
     * a factor. Turned off, it requires nobody, and the apps, the codes and the removal stay in the section.
     */
    public function testTheSameFactsFollowThePolicyHandedIn(): void
    {
        $factors = [
            $this->factor(1, 'Phone', self::NOW_MS - 900, null),
            $this->factor(2, 'Unfinished', null, null),
            $this->factor(3, 'Laptop', self::NOW_MS - 700, self::NOW_MS - 50),
        ];
        $codes = [$this->backupCode(1, null), $this->backupCode(2, self::NOW_MS - 40), $this->backupCode(3, null)];
        $resets = [
            $this->reset(10, self::NOW_MS - 600, self::NOW_MS + 600, null),
            $this->reset(11, self::NOW_MS - 500, self::NOW_MS - 1, null),
            $this->reset(12, self::NOW_MS - 400, self::NOW_MS + 400, self::NOW_MS - 300),
            $this->reset(9, self::NOW_MS - 800, self::NOW_MS + 800, null),
        ];
        $unset = SecondFactorResetWait::fromSetting(null);
        $chosen = SecondFactorResetWait::fromSetting($this->setting(25, null, null));
        $everyone = $this->policy(true, 8, 1, 30);
        $turnedOff = $this->policy(false, 14, 10, 20);

        $expected = [
            SecondFactorStateSignalData::enabled => true,
            SecondFactorStateSignalData::authenticators => [
                [
                    SecondFactorStateSignalData::id => 1,
                    SecondFactorStateSignalData::label => 'Phone',
                    SecondFactorStateSignalData::createdAt => self::NOW_MS - 1_000,
                    SecondFactorStateSignalData::lastUsedAt => null,
                ],
                [
                    SecondFactorStateSignalData::id => 3,
                    SecondFactorStateSignalData::label => 'Laptop',
                    SecondFactorStateSignalData::createdAt => self::NOW_MS - 1_000,
                    SecondFactorStateSignalData::lastUsedAt => self::NOW_MS - 50,
                ],
            ],
            SecondFactorStateSignalData::backupCodesLeft => 2,
            SecondFactorStateSignalData::backupCodesTotal => 3,
            SecondFactorStateSignalData::required => true,
            SecondFactorStateSignalData::resetWait => [
                SecondFactorStateSignalData::days => 8,
                SecondFactorStateSignalData::pendingDays => null,
                SecondFactorStateSignalData::pendingFrom => null,
                SecondFactorStateSignalData::defaultDays => 8,
                SecondFactorStateSignalData::minDays => 1,
                SecondFactorStateSignalData::maxDays => 30,
            ],
            SecondFactorStateSignalData::reset => [
                SecondFactorStateSignalData::requestedAt => self::NOW_MS - 500,
                SecondFactorStateSignalData::effectiveAt => self::NOW_MS - 1,
            ],
        ];

        self::assertSame(
            $expected,
            SecondFactorStateProjector::fromFacts(self::USER_ID, $factors, $codes, $unset, $resets, $everyone, self::NOW_MS)->toArray(),
        );
        self::assertSame(
            [
                ...$expected,
                SecondFactorStateSignalData::enabled => false,
                SecondFactorStateSignalData::required => false,
                SecondFactorStateSignalData::resetWait => [
                    SecondFactorStateSignalData::days => 14,
                    SecondFactorStateSignalData::pendingDays => null,
                    SecondFactorStateSignalData::pendingFrom => null,
                    SecondFactorStateSignalData::defaultDays => 14,
                    SecondFactorStateSignalData::minDays => 10,
                    SecondFactorStateSignalData::maxDays => 20,
                ],
            ],
            SecondFactorStateProjector::fromFacts(self::USER_ID, $factors, $codes, $unset, $resets, $turnedOff, self::NOW_MS)->toArray(),
        );
        self::assertSame(
            25,
            SecondFactorStateProjector::fromFacts(self::USER_ID, $factors, $codes, $chosen, $resets, $everyone, self::NOW_MS)
                ->resetWait[SecondFactorStateSignalData::days],
        );
        self::assertSame(
            20,
            SecondFactorStateProjector::fromFacts(self::USER_ID, $factors, $codes, $chosen, $resets, $turnedOff, self::NOW_MS)
                ->resetWait[SecondFactorStateSignalData::days],
        );
    }

    /**
     * @param bool $enabled Whether the second factor exists in the installation
     * @param int $defaultDays Removal wait a person starts on
     * @param int $minDays Shortest removal wait
     * @param int $maxDays Longest removal wait
     * @return SecondFactorPolicy Policy requiring everyone, which never reads storage
     */
    private function policy(bool $enabled, int $defaultDays, int $minDays, int $maxDays): SecondFactorPolicy
    {
        return new SecondFactorPolicy(
            enabled: $enabled,
            forgetTrustsOnDisable: false,
            required: SecondFactorSettings::REQUIRED_EVERYONE,
            trustDays: 0,
            backupCodes: 10,
            resetWaitDefaultDays: $defaultDays,
            resetWaitMinDays: $minDays,
            resetWaitMaxDays: $maxDays,
        );
    }

    /**
     * @param ?int $days Wait in force, or null
     * @param ?int $pendingDays Parked wait, or null
     * @param ?int $pendingFrom Moment the parked wait takes over (epoch milliseconds), or null
     * @return SecondFactorSetting Real View item
     */
    private function setting(?int $days, ?int $pendingDays, ?int $pendingFrom): SecondFactorSetting
    {
        $entity = new EntitySecondFactorSetting();
        $entity->user_id = self::USER_ID;
        $entity->reset_wait_days = $days;
        $entity->pending_reset_wait_days = $pendingDays;
        $entity->pending_reset_wait_from = $pendingFrom;
        $entity->updated_at = self::NOW_MS - 1_000;

        return new SecondFactorSetting(ObjectSecondFactorSetting::fromEntity($entity));
    }

    /**
     * @param int $id Primary key
     * @param string $label Name of the app
     * @param ?int $confirmedAt Moment the enrolment was confirmed (epoch milliseconds), or null while unfinished
     * @param ?int $lastUsedAt Moment of the last accepted code (epoch milliseconds), or null
     * @return SecondFactor Real View item
     */
    private function factor(int $id, string $label, ?int $confirmedAt, ?int $lastUsedAt): SecondFactor
    {
        $entity = new EntitySecondFactor();
        $entity->id = $id;
        $entity->user_id = self::USER_ID;
        $entity->label = $label;
        $entity->confirmed_at = $confirmedAt;
        $entity->last_used_at = $lastUsedAt;
        $entity->created_at = self::NOW_MS - 1_000;

        return new SecondFactor(ObjectSecondFactor::fromEntity($entity));
    }

    /**
     * @param int $id Primary key
     * @param ?int $usedAt Moment the code was spent (epoch milliseconds), or null
     * @return SecondFactorBackupCode Real View item
     */
    private function backupCode(int $id, ?int $usedAt): SecondFactorBackupCode
    {
        $entity = new EntitySecondFactorBackupCode();
        $entity->id = $id;
        $entity->user_id = self::USER_ID;
        $entity->used_at = $usedAt;
        $entity->created_at = self::NOW_MS - 1_000;

        return new SecondFactorBackupCode(ObjectSecondFactorBackupCode::fromEntity($entity));
    }

    /**
     * @param int $id Primary key
     * @param int $requestedAt Moment the removal was asked for (epoch milliseconds)
     * @param int $effectiveAt Moment the removal is carried out (epoch milliseconds)
     * @param ?int $canceledAt Moment the removal was canceled (epoch milliseconds), or null while it stands
     * @return SecondFactorReset Real View item
     */
    private function reset(int $id, int $requestedAt, int $effectiveAt, ?int $canceledAt): SecondFactorReset
    {
        $entity = new EntitySecondFactorReset();
        $entity->id = $id;
        $entity->user_id = self::USER_ID;
        $entity->requested_at = $requestedAt;
        $entity->effective_at = $effectiveAt;
        $entity->notified_at = $requestedAt;
        $entity->canceled_at = $canceledAt;

        return new SecondFactorReset(ObjectSecondFactorReset::fromEntity($entity));
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Auth\SecondFactor;

use Hilos\Auth\SecondFactor\DTO\SecondFactorStateSignalData;
use Hilos\Database\View\Item\SecondFactor;
use Hilos\Database\View\Item\SecondFactorBackupCode;
use Hilos\Database\View\Item\SecondFactorReset;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Users\Agent\UserProfileMemory;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * Builds the profile's second-factor section of one person (HIL-494).
 *
 * The one place the section is put together, so the security page's first render and every
 * change fanned to the person's group say the same thing: whether the second factor is turned
 * on for the installation, the confirmed apps, how many backup codes are left of the set,
 * whether the administrator requires a factor, the person's removal wait with the bounds around
 * it, and the removal that stands, if any. Turned off, the section carries the same - the
 * browser decides what to draw from the switch, the apps and the removal (HIL-1303).
 *
 * Reading and computing are apart: {@see stateFor()} reads the person's facts from the collections,
 * {@see fromProfile()} takes them from the memory of the person's own agent (HIL-2700), and
 * {@see fromFacts()} computes the section from the facts, the policy and the moment it is handed.
 * Nothing is kept between two builds.
 */
final class SecondFactorStateProjector
{
    /**
     * Builds the section from the person's stored facts, under the policy and at the moment of the call.
     *
     * @param int $userId Person whose section it is
     * @return SecondFactorStateSignalData The section
     * @throws HilosException When a lookup or a setting read fails
     */
    public static function stateFor(int $userId): SecondFactorStateSignalData
    {
        $reset = Hilos::$db->secondFactorResets->liveOf($userId);

        return self::fromFacts(
            $userId,
            Hilos::$db->secondFactors->listByUser($userId),
            Hilos::$db->secondFactorBackupCodes->listByUser($userId),
            SecondFactorResetWait::of($userId),
            $reset === null ? [] : [$reset],
            SecondFactorPolicy::current(),
            TimeHelper::nowMs(),
        );
    }

    /**
     * Builds the section from the facts the person's own agent retains, under the policy and at the moment of the call.
     *
     * @param UserProfileMemory $profile Memory naming the person and holding all of their facts
     * @return SecondFactorStateSignalData The section
     * @throws HilosException When a set not read yet cannot be read, or a setting read fails
     */
    public static function fromProfile(UserProfileMemory $profile): SecondFactorStateSignalData
    {
        return self::fromFacts(
            $profile->userId,
            $profile->secondFactors(),
            $profile->secondFactorBackupCodes(),
            SecondFactorResetWait::fromSetting($profile->secondFactorSettings()),
            $profile->secondFactorResets(),
            SecondFactorPolicy::current(),
            TimeHelper::nowMs(),
        );
    }

    /**
     * Computes the section from facts already read.
     *
     * The rows may be wider than the section: an unfinished enrolment is left out, and of the
     * removals the newest standing one counts, wherever it is in the list. A removal whose time
     * has come stands until it is carried out. A parked wait is named only while it is still ahead.
     *
     * @param int $userId Person whose section it is
     * @param list<SecondFactor> $factors The person's authenticators in enrolment order, unfinished ones allowed
     * @param list<SecondFactorBackupCode> $backupCodes Every row of the person's set of codes
     * @param SecondFactorResetWait $wait The person's choice of the removal wait
     * @param list<SecondFactorReset> $resets The person's removals, ended ones allowed, in any order
     * @param SecondFactorPolicy $policy Administrator's settings to judge by
     * @param int $nowMs Moment the section is built at (epoch milliseconds)
     * @return SecondFactorStateSignalData The section
     * @throws HilosException When the storage cannot say who the administrators are
     */
    public static function fromFacts(
        int $userId,
        array $factors,
        array $backupCodes,
        SecondFactorResetWait $wait,
        array $resets,
        SecondFactorPolicy $policy,
        int $nowMs,
    ): SecondFactorStateSignalData {
        $authenticators = [];
        foreach ($factors as $factor) {
            $id = $factor->id;
            if ($id === null || $factor->confirmedAt === null) {
                continue;
            }
            $authenticators[] = [
                SecondFactorStateSignalData::id => $id,
                SecondFactorStateSignalData::label => $factor->label,
                SecondFactorStateSignalData::createdAt => $factor->createdAt,
                SecondFactorStateSignalData::lastUsedAt => $factor->lastUsedAt,
            ];
        }

        $standing = null;
        foreach ($resets as $reset) {
            if ($reset->id !== null && $reset->isLive() && ($standing === null || $reset->id > $standing->id)) {
                $standing = $reset;
            }
        }

        $pendingActive = $wait->pendingDays !== null && $wait->pendingFrom !== null && $wait->pendingFrom > $nowMs;

        return new SecondFactorStateSignalData(
            $policy->enabled,
            $authenticators,
            count(array_filter($backupCodes, static fn (SecondFactorBackupCode $code): bool => $code->usedAt === null)),
            count($backupCodes),
            $policy->requiresFor($userId),
            [
                SecondFactorStateSignalData::days => $wait->effectiveDays($policy, $nowMs),
                SecondFactorStateSignalData::pendingDays => $pendingActive ? $wait->pendingDays : null,
                SecondFactorStateSignalData::pendingFrom => $pendingActive ? $wait->pendingFrom : null,
                SecondFactorStateSignalData::defaultDays => $policy->resetWaitDefaultDays,
                SecondFactorStateSignalData::minDays => $policy->resetWaitMinDays,
                SecondFactorStateSignalData::maxDays => $policy->resetWaitMaxDays,
            ],
            $standing === null ? null : [
                SecondFactorStateSignalData::requestedAt => $standing->requestedAt,
                SecondFactorStateSignalData::effectiveAt => $standing->effectiveAt,
            ],
        );
    }
}

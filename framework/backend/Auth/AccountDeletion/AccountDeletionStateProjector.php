<?php

declare(strict_types=1);

namespace Hilos\Auth\AccountDeletion;

use Hilos\Auth\AccountDeletion\DTO\AccountDeletionStateSignalData;
use Hilos\Database\View\Item\AccountDeletion;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Users\Agent\UserProfileMemory;

/**
 * Builds one person's account deletion state (HIL-302).
 *
 * The one place the state is put together, so the profile page's first render and every
 * start and cancel fanned to the person's group say the same thing: the deletion that
 * stands, with the moment it was asked for and the moment it runs, or nothing.
 *
 * Reading and choosing are apart: {@see stateFor()} looks the standing request up in the collection,
 * {@see fromProfile()} takes the person's requests from the memory of the person's own agent
 * (HIL-2701), and {@see fromDeletions()} chooses the one that stands. Nothing is kept between two builds.
 */
final class AccountDeletionStateProjector
{
    /** Page-data section slot carrying the state, on every profile page that draws the zone. */
    public const string SECTION = 'accountDeletion';

    /**
     * Builds the state from the person's stored requests.
     *
     * @param int $userId Person whose state it is
     * @return AccountDeletionStateSignalData The state
     * @throws HilosException When the lookup fails
     */
    public static function stateFor(int $userId): AccountDeletionStateSignalData
    {
        $deletion = Hilos::$db->accountDeletions->liveOf($userId);

        return self::fromDeletions($deletion === null ? [] : [$deletion]);
    }

    /**
     * Builds the state from the requests the person's own agent retains.
     *
     * @param UserProfileMemory $profile Memory holding every deletion request of the person
     * @return AccountDeletionStateSignalData The state
     * @throws HilosException When the requests are not read yet and cannot be read
     */
    public static function fromProfile(UserProfileMemory $profile): AccountDeletionStateSignalData
    {
        return self::fromDeletions($profile->accountDeletions());
    }

    /**
     * Chooses the standing request among requests already read.
     *
     * The list may be wider than the state: canceled and completed requests are left out, and of
     * those that stand the one with the highest id counts, wherever it is in the list. The
     * collection's own lookup of the standing request makes the same choice.
     *
     * @param list<AccountDeletion> $deletions The person's requests, closed ones allowed, in any order
     * @return AccountDeletionStateSignalData The state
     */
    public static function fromDeletions(array $deletions): AccountDeletionStateSignalData
    {
        $standing = null;
        foreach ($deletions as $deletion) {
            if ($deletion->id !== null && $deletion->isLive() && ($standing === null || $deletion->id > $standing->id)) {
                $standing = $deletion;
            }
        }

        return new AccountDeletionStateSignalData($standing === null ? null : [
            AccountDeletionStateSignalData::requestedAt => $standing->requestedAt,
            AccountDeletionStateSignalData::effectiveAt => $standing->effectiveAt,
        ]);
    }
}

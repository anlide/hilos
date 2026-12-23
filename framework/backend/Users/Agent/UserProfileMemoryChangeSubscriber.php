<?php

declare(strict_types=1);

namespace Hilos\Users\Agent;

use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Source\SourceMirrorSubscriberInterface;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use WeakReference;

/**
 * Tells the profile memories living in this process about the rows this process wrote or applied (HIL-2698).
 *
 * A mirror, because the agent that reads its profile may be the one still inside the writing
 * transaction: the memory hears the write at once, and a rollback as a fact of its own. The bus
 * says nothing about a row another process wrote and this one holds no copy of; such facts reach
 * the memory through the DB sync handlers of its agent.
 *
 * The book below is an address list and holds no data. It belongs to one process, nobody outside
 * reads it, and a restart loses nothing, since the memories die with it. It is not a runtime
 * collection for that reason: a runtime row is replicated to every worker and node and cannot
 * carry a reference to an object. The references are weak, so an agent that stops takes its
 * memory along.
 */
final class UserProfileMemoryChangeSubscriber implements SourceMirrorSubscriberInterface
{
    /** @var list<string> The ten sets of a profile, and the two collections that decide who may be read at all */
    private const array SOURCES = [
        HilosDbContext::users,
        HilosDbContext::userMerges,
        HilosDbContext::identities,
        HilosDbContext::passkeyCredentials,
        HilosDbContext::secondFactors,
        HilosDbContext::secondFactorBackupCodes,
        HilosDbContext::secondFactorSettings,
        HilosDbContext::secondFactorResets,
        HilosDbContext::accountDeletions,
        HilosDbContext::notificationPreferences,
        HilosDbContext::pushSubscriptions,
        HilosDbContext::legalAcceptances,
    ];

    /** @var array<int, array<int, WeakReference<UserProfileMemory>>> Memories built in this process, by person */
    private static array $memories = [];

    /**
     * Enters a memory just built, dropping the person's memories that are gone.
     *
     * @param UserProfileMemory $memory Memory to tell about later changes, for as long as its agent keeps it
     */
    public static function watch(UserProfileMemory $memory): void
    {
        $alive = array_filter(
            self::$memories[$memory->userId] ?? [],
            static fn (WeakReference $reference): bool => $reference->get() !== null,
        );
        self::$memories[$memory->userId] = [...array_values($alive), WeakReference::create($memory)];
    }

    /**
     * @param SourceChange $change Source fact, including collection clears
     * @param SourceChangeProvenance $provenance Origin of the fact; a local write and a mirrored one are told alike
     */
    public function onSourceChange(SourceChange $change, SourceChangeProvenance $provenance): void
    {
        if ($change->isRt() || !in_array($change->sourceKey, self::SOURCES, true)) {
            return;
        }

        foreach ($this->addressees($change) ?? array_keys(self::$memories) as $userId) {
            foreach (self::$memories[$userId] ?? [] as $slot => $reference) {
                $memory = $reference->get();
                if ($memory === null) {
                    unset(self::$memories[$userId][$slot]);

                    continue;
                }
                $memory->noteChange($change->sourceKey, $change->sourceId, $change->mutationType, $change->row, $change->previous);
            }
            if ((self::$memories[$userId] ?? null) === []) {
                unset(self::$memories[$userId]);
            }
        }
    }

    /**
     * @param SourceChange $change Fact about one of the followed collections
     * @return ?list<int> People whose memories the fact concerns, or null when it does not say and all of them must hear it
     */
    private function addressees(SourceChange $change): ?array
    {
        if ($change->mutationType === TableMutationType::Clear) {
            return null;
        }
        if ($change->sourceKey === HilosDbContext::users) {
            return [(int)$change->sourceId];
        }
        // An update that moves the row without its previous owner hides whose set loses it.
        if ($change->mutationType === TableMutationType::Update
            && array_key_exists(UserProfileMemory::PERSON_COLUMN, $change->row)
            && !array_key_exists(UserProfileMemory::PERSON_COLUMN, $change->previous)) {
            return null;
        }
        $people = UserProfileMemory::peopleNamed($change->row, $change->previous);

        return $people === [] ? null : $people;
    }
}

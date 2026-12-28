<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DatabaseSql;
use Hilos\Database\Entity\Item\AnalyticsVisitHead as EntityAnalyticsVisitHead;
use Hilos\Database\Exception\SqlRuntime\DeadlockDetectedException;
use Hilos\Database\Exception\SqlRuntime\DuplicateEntryException;
use Hilos\Database\Exception\SqlRuntime\GoneAwayException;
use Hilos\Database\Exception\SqlRuntime\LostConnectionException;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Helpers\RandomHelper;
use Throwable;

/** The visits agent keeps this right after its deferred start claim is confirmed. */
final class AnalyticsVisitAuthority
{
    /** A random instance label, independent of the installation's epoch counter. */
    private const int OWNER_KEY_BYTES = 16;

    private bool $installing = true;

    /**
     * @param ?PlacementId $placementId Cluster order, absent on a standalone node
     * @param string $masterStart Launch of the dispatching master
     * @param int $startSequence Dispatch number on the placing node
     * @param string $ownerKey Label of this agent instance
     * @param int $ownerEpoch Epoch following the observed predecessor
     * @param ?VisitRestore $acceptedRestore New or retained round installed with this owner
     */
    private function __construct(
        public readonly ?PlacementId $placementId,
        public readonly string $masterStart,
        public readonly int $startSequence,
        public readonly string $ownerKey,
        public readonly int $ownerEpoch,
        public readonly ?VisitRestore $acceptedRestore,
    ) {
    }

    /**
     * @param AnalyticsVisitStart $start Binding holding the worker's pending claim
     * @param AnalyticsVisitAdmission $admission Confirmation of that request
     * @return self Right issued by the committed transaction
     * @throws WriteNotAllowedException When the admission, predecessor or installation is no longer valid
     * @throws Throwable When the dispatch, storage or commit fails
     */
    public static function acquire(AnalyticsVisitStart $start, AnalyticsVisitAdmission $admission): self
    {
        $claim = $start->consumeClaim($admission);
        $owner = new self(
            $claim->placementId,
            $claim->masterStart,
            $claim->startSequence,
            RandomHelper::secureHex(self::OWNER_KEY_BYTES),
            ($claim->previousEpoch ?? 0) + 1,
            $claim->restoreToCheck ?? $claim->previousRestore,
        );

        try {
            Database::transaction(DatabaseNames::PRIMARY, static function () use ($claim, $owner): void {
                if ($claim->previousEpoch === null) {
                    // The primary key arbitrates first creation without a lock on the empty range.
                    Hilos::$db->analyticsVisitHeads->actions->initialize($owner);
                    return;
                }

                $head = Hilos::$db->analyticsVisitHeads->lockForUpdate();
                if ($head === null || $head->ownerEpoch !== $claim->previousEpoch || $head->ownerKey !== $claim->previousKey
                    || !$head->matchesRestore($claim->previousRestore)) {
                    throw new WriteNotAllowedException('The visit owner or accepted restore changed while the claim was pending.');
                }
                $head->actions->transferTo($owner);
            });
        } catch (DuplicateEntryException | DeadlockDetectedException $failure) {
            throw new WriteNotAllowedException('The visit claim lost the installation race.', previous: $failure);
        } catch (GoneAwayException | LostConnectionException $failure) {
            if ($failure->getQuery() !== DatabaseSql::COMMIT || !$owner->isInstalled()) {
                throw $failure;
            }
        }

        return $owner;
    }

    /**
     * @internal The ORM action consumes the installation before writing. An issued right cannot install itself again.
     * @throws WriteNotAllowedException When this instance has already used its installation
     */
    public function consumeInstallation(): void
    {
        if (!$this->installing) {
            throw new WriteNotAllowedException('The visit owner has already been installed.');
        }
        $this->installing = false;
    }

    /**
     * Decide a new attempt from the locked state. Work already planned must use lockForBuild().
     *
     * @return AnalyticsVisitHead Current head held until the caller ends its PRIMARY transaction
     * @throws WriteNotAllowedException When this instance no longer owns the result
     * @throws HilosException When the locking read fails
     */
    public function lockForNewAttempt(): AnalyticsVisitHead
    {
        $head = Hilos::$db->analyticsVisitHeads->lockForUpdate();
        if ($head === null || $head->ownerKey !== $this->ownerKey || $head->ownerEpoch !== $this->ownerEpoch) {
            throw new WriteNotAllowedException('The visit writer no longer owns the result.');
        }
        return $head;
    }

    /**
     * @param int $attempt Attempt captured before calculating the portion
     * @param int $buildGeneration Generation captured with the attempt
     * @return AnalyticsVisitHead Fresh head for the caller's write in the same PRIMARY transaction
     * @throws WriteNotAllowedException When ownership or either build coordinate has changed
     * @throws HilosException When the locking read fails
     */
    public function lockForBuild(int $attempt, int $buildGeneration): AnalyticsVisitHead
    {
        $head = $this->lockForNewAttempt();
        if ($head->attempt !== $attempt || $head->buildGeneration !== $buildGeneration) {
            throw new WriteNotAllowedException('The visit build has been superseded.');
        }
        return $head;
    }

    /**
     * A lost commit reply permits a fresh read of the owner and accepted round, never another write.
     *
     * @return bool Whether PRIMARY still names this exact installation
     * @throws HilosException When the installation cannot be read back
     */
    private function isInstalled(): bool
    {
        $head = Hilos::$db->analyticsVisitHeads[EntityAnalyticsVisitHead::ROW_ID] ?? null;
        return $head !== null && $head->ownerKey === $this->ownerKey && $head->ownerEpoch === $this->ownerEpoch
            && $head->matchesRestore($this->acceptedRestore);
    }
}

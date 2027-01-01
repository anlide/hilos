<?php

declare(strict_types=1);

namespace Hilos\Database;

use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Sync\DTO\DbSyncClearedSignalData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Exception\LogicException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Object\Collection\I18nCatalogUpdates as ObjectI18nCatalogUpdates;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Utils\Logger;

/**
 * Applies DB sync signals (created, updated, deleted) to Hilos::$db.
 *
 * Used by DaemonManager and WorkerManager to sync in-memory collections
 * when receiving DB_SYNC signals from other processes.
 */
final class DbSyncApplicator
{
    /**
     * The write is marked as applied-remote, so the announcement the mirror makes repairs the
     * local views and stops there instead of being handed back to whoever sent it.
     *
     * A row created on ANOTHER NODE is the one fact this process may decline (HIL-670). It takes
     * it only if its own copy of the collection claims to hold the whole set
     * ({@see Objects::isAllLoaded()}): such a copy is what a list is drawn from, and leaving the
     * new row out would make that list lie. A lazy copy holds the rows somebody asked for, and a
     * row nobody has asked for is exactly what it is entitled not to hold - taking it would put
     * every row created anywhere in the cluster into every process's memory, which is the cost
     * lazy loading exists to avoid. Nothing is lost either way: the row is in the database, and
     * a later read fetches it.
     *
     * For ordinary caches, a row created by another worker on this node is admitted on a miss.
     * Cacheless stores announce an incoming creation from either node without retaining its row.
     * Catalog history refreshes held keys and admits new keys only to complete caches.
     * The primary supplies their current membership for creations from either origin.
     *
     * @param DbSyncCreatedSignalData $data Full created row payload from another process
     * @param bool $skipSelfBroadcastCheck When true, ignores echoes of this process's own sync write
     * @param ?string $originNodeId Node the write happened on, or null when it was this one
     * @return DbSyncApplyResult Accepted fact and whether held memory changed
     * @throws HilosException Whatever the applied write raises
     */
    public static function applyCreated(
        DbSyncCreatedSignalData $data,
        bool $skipSelfBroadcastCheck = true,
        ?string $originNodeId = null,
    ): DbSyncApplyResult {
        if (
            !self::shouldApplyDbSyncRow(
                $data->collectionKey,
                $data->idString,
                $data->row,
                $data->emitter,
                $skipSelfBroadcastCheck,
            )
        ) {
            return new DbSyncApplyResult(false);
        }

        $admission = DbSyncAdmission::check($data);
        if (!$admission->accepted) {
            return $admission;
        }
        if ($data->admission !== null) {
            return self::applyStamped($data, $admission, $originNodeId);
        }

        $collection = Hilos::$db->mountedObjectCollection($data->collectionKey);
        if (!$collection instanceof Objects) {
            return new DbSyncApplyResult(true);
        }

        if ($data->collectionKey === HilosDbContext::i18nCatalogUpdates && $collection instanceof ObjectI18nCatalogUpdates) {
            return self::applyHistory($collection, $data->idString, $collection->isAllLoaded());
        }
        if ($collection->cachesRows() && $originNodeId !== null && !$collection->isAllLoaded()) {
            return new DbSyncApplyResult(true);
        }

        $objectClass = $collection::OBJECT_CLASS;
        if (!is_subclass_of($objectClass, Object_::class)) {
            return new DbSyncApplyResult(false);
        }

        /** @var class-string<Entity> $entityClass */
        $entityClass = $objectClass::ENTITY_CLASS;
        if (!is_subclass_of($entityClass, Entity::class)) {
            return new DbSyncApplyResult(false);
        }

        if (isset($collection[$data->idString])) {
            return new DbSyncApplyResult(true);
        }

        $entity = $entityClass::fromRow($data->row);
        $object = $objectClass::fromEntity($entity);
        SourceChangeBus::whileApplyingRemote(static function () use ($collection, $data, $object): void {
            $collection[$data->idString] = $object;
        });

        return new DbSyncApplyResult(true, $collection->cachesRows());
    }

    /**
     * Row keys are entity column names (same as DB_SYNC_CREATED / fromRow).
     *
     * The origin is taken and not used, and that is the point rather than an oversight: a change
     * lands on a row this process is already holding, and one it is not holding it ignores - so
     * where the change was made makes no difference to what happens here (HIL-670). The
     * parameter is present so the four arms read alike and a caller cannot pass the origin to
     * some of them and forget the rest.
     *
     * An empty row says the row changed outside its ORM-mapped columns (a secret written by a
     * targeted query, {@see Object_::announceUnmappedUpdate()}): nothing to apply, so the held
     * object is only told to forget what it derived from that column
     * ({@see Object_::applyDbSyncUnmappedUpdate()}, HIL-1080). A row this process does not hold
     * is left alone, and not read in to be told. A cacheless store announces the fact directly,
     * including an unmapped update, without fetching a row or changing snapshots already handed out.
     * A held catalog history row is refreshed from the primary because the diff can arrive late.
     *
     * @param DbSyncUpdatedSignalData $data Diff payload from another process
     * @param bool $skipSelfBroadcastCheck When true, ignores echoes of this process's own sync write
     * @param ?string $originNodeId Node the write happened on, or null when it was this one
     * @return DbSyncApplyResult Accepted fact and whether held memory changed
     * @throws HilosException Whatever the applied write raises
     * @throws ObjectGetIdStringNotImplementedException When the updated row's primary key is null
     */
    public static function applyUpdated(
        DbSyncUpdatedSignalData $data,
        bool $skipSelfBroadcastCheck = true,
        ?string $originNodeId = null,
    ): DbSyncApplyResult {
        if (!self::shouldApplyDbSync($data->collectionKey, $data->idString, $data->emitter, $skipSelfBroadcastCheck)) {
            return new DbSyncApplyResult(false);
        }

        $admission = DbSyncAdmission::check($data);
        if (!$admission->accepted) {
            return $admission;
        }
        if ($data->admission !== null) {
            return self::applyStamped($data, $admission, $originNodeId);
        }

        $collection = Hilos::$db->mountedObjectCollection($data->collectionKey);
        if (!$collection instanceof Objects) {
            return new DbSyncApplyResult(true);
        }

        if ($data->collectionKey === HilosDbContext::i18nCatalogUpdates && $collection instanceof ObjectI18nCatalogUpdates) {
            return self::applyHistory($collection, $data->idString, false);
        }
        if (!$collection->cachesRows()) {
            SourceChangeBus::whileApplyingRemote(static function () use ($collection, $data): void {
                SourceChangeBus::publish(SourceChange::dbUpdated(
                    $data->collectionKey,
                    $data->idString,
                    $data->row,
                    $data->origin,
                    $data->originRequestId,
                    $data->previous,
                ), connectionIndex: $collection->getDatabase()?->connectionIndex);
            });

            return new DbSyncApplyResult(true);
        }

        $object = $collection[$data->idString] ?? null;
        if (!$object instanceof Object_) {
            return new DbSyncApplyResult(true);
        }

        if ($data->row === []) {
            $object->applyDbSyncUnmappedUpdate();
        } else {
            $object->applyDbSyncEntityUpdate($data->row);
        }

        return new DbSyncApplyResult(true, true);
    }

    /**
     * Applied-remote for the same reason as {@see self::applyCreated()}: the removal repairs the
     * local views without being announced back to the process that sent it.
     *
     * The origin is taken and not used, for the reason given on {@see self::applyUpdated()}: a
     * removal reaches a row this process holds or none at all.
     *
     * @param DbSyncDeletedSignalData $data Deleted row identity from another process
     * @param bool $skipSelfBroadcastCheck When true, ignores echoes of this process's own sync write
     * @param ?string $originNodeId Node the write happened on, or null when it was this one
     * @return DbSyncApplyResult Accepted fact and whether held memory changed
     * @throws HilosException Whatever the applied write raises
     */
    public static function applyDeleted(
        DbSyncDeletedSignalData $data,
        bool $skipSelfBroadcastCheck = true,
        ?string $originNodeId = null,
    ): DbSyncApplyResult {
        if (!self::shouldApplyDbSync($data->collectionKey, $data->idString, $data->emitter, $skipSelfBroadcastCheck)) {
            return new DbSyncApplyResult(false);
        }

        $admission = DbSyncAdmission::check($data);
        if (!$admission->accepted) {
            return $admission;
        }
        if ($data->admission !== null) {
            return self::applyStamped($data, $admission, $originNodeId);
        }

        $collection = Hilos::$db->mountedObjectCollection($data->collectionKey);
        if (!$collection instanceof Objects) {
            return new DbSyncApplyResult(true);
        }

        if ($data->collectionKey === HilosDbContext::i18nCatalogUpdates && $collection instanceof ObjectI18nCatalogUpdates) {
            return new DbSyncApplyResult(true, $collection->applyHistoryDeletion($data->idString) !== null);
        }
        if (!$collection->cachesRows()) {
            SourceChangeBus::whileApplyingRemote(static function () use ($collection, $data): void {
                SourceChangeBus::publish(SourceChange::dbDeleted(
                    $data->collectionKey,
                    $data->idString,
                    $data->row,
                    $data->origin,
                    $data->originRequestId,
                ), connectionIndex: $collection->getDatabase()?->connectionIndex);
            });

            return new DbSyncApplyResult(true);
        }

        $changed = isset($collection[$data->idString]);
        if ($changed) {
            SourceChangeBus::whileApplyingRemote(static function () use ($collection, $data): void {
                unset($collection[$data->idString]);
            });
        }

        return new DbSyncApplyResult(true, $changed);
    }

    /**
     * @param ObjectI18nCatalogUpdates $collection Worker history cache
     * @param string $id History key of the accepted frame
     * @param bool $admitNew Whether this creation should enter an empty slot
     * @return DbSyncApplyResult The original fact remains available to browser and agent consumers
     * @throws HilosException When the fresh read or mirror repair fails
     */
    private static function applyHistory(ObjectI18nCatalogUpdates $collection, string $id, bool $admitNew): DbSyncApplyResult
    {
        if (!$admitNew && !isset($collection[$id])) {
            return new DbSyncApplyResult(true);
        }
        return new DbSyncApplyResult(true, $collection->applyHistorySync($id) !== null);
    }

    /**
     * Uses only the admitted mapped snapshot and held business membership; never reads a business row.
     *
     * @param DbSyncSignalDataInterface $data Freshly admitted fact
     * @param DbSyncApplyResult $admission Verdict with the process-local progress carrier
     * @param ?string $originNodeId Origin node for ordinary lazy-create policy
     * @return DbSyncApplyResult Accepted application with exact memory-change information
     * @throws HilosException When hydration or a source subscriber refuses the accepted fact
     */
    private static function applyStamped(DbSyncSignalDataInterface $data, DbSyncApplyResult $admission, ?string $originNodeId): DbSyncApplyResult
    {
        $collection = Hilos::$db->mountedObjectCollection($data->collectionKey);
        if (!$collection instanceof Objects) {
            return new DbSyncApplyResult(false);
        }
        $held = isset($collection[$data->idString]);
        $sourceChange = null;
        if ($data instanceof DbSyncUpdatedSignalData) {
            $previous = $data->previous;
            if ($held) {
                $previous = [];
                foreach (array_keys($data->admission->snapshot) as $column) {
                    $previous[$column] = $collection[$data->idString]->valueForColumn($column);
                }
            }
            $sourceChange = SourceChange::dbUpdated($data->collectionKey, $data->idString, $data->admission->snapshot,
                $data->origin, $data->originRequestId, $previous);
        }
        $changed = false;
        SourceChangeBus::whileApplyingRemote(static function () use ($collection, $data, $held, $originNodeId, &$changed): void {
            if ($data instanceof DbSyncDeletedSignalData) {
                if (!$collection->cachesRows()) {
                    SourceChangeBus::publish(SourceChange::dbDeleted($data->collectionKey, $data->idString, $data->row,
                        $data->origin, $data->originRequestId), connectionIndex: $collection->getDatabase()?->connectionIndex);
                } elseif ($held) {
                    unset($collection[$data->idString]);
                    $changed = true;
                }
                return;
            }
            $snapshot = $data->admission->snapshot;
            if ($held) {
                $object = $collection[$data->idString];
                $object->applyDbSyncEntityUpdate($snapshot, invalidateUnmapped: true);
                $changed = true;
                return;
            }
            if (!$collection->cachesRows() && $data instanceof DbSyncUpdatedSignalData) {
                SourceChangeBus::publish(SourceChange::dbUpdated($data->collectionKey, $data->idString, $snapshot,
                    $data->origin, $data->originRequestId, $data->previous), connectionIndex: $collection->getDatabase()?->connectionIndex);
                return;
            }
            if ($collection->cachesRows() && !$collection->isAllLoaded()
                && ($originNodeId !== null || $data instanceof DbSyncUpdatedSignalData)) {
                return;
            }
            $objectClass = $collection::OBJECT_CLASS;
            $entityClass = $objectClass::ENTITY_CLASS;
            $object = $objectClass::fromEntity($entityClass::fromRow($snapshot));
            $object->applyDbSyncUnmappedUpdate();
            $collection[$data->idString] = $object;
            $changed = $collection->cachesRows();
        });
        $admission->fence->markApplied($data->admission->revision);

        return new DbSyncApplyResult(true, $changed, sourceChange: $sourceChange);
    }

    /**
     * Applies a whole-collection clear (truncate) from another process.
     *
     * Re-reads the collection instead of blanking it: the physical DELETE already ran
     * in the originating process, so after a legitimate clear the re-read is empty and
     * equivalent, while a clear applied twice converges on the current table instead of
     * pinning an empty mirror over rows written since. Echoes of this process's own
     * clear are recognized by the emitter identity in the payload.
     *
     * A failed re-read is logged rather than propagated: this runs inside the worker
     * message loop and the daemon signal loop, neither of which catches, so a database
     * hiccup during someone else's truncate would take the process down together with
     * its agents and connections. The collection is left marked for re-read, so the next
     * access retries the load instead of trusting an empty mirror.
     *
     * The origin is taken and not used, for the reason given on {@see self::applyUpdated()}: a
     * clear names no row, and re-reading the collection is right wherever the truncate ran.
     *
     * @param DbSyncClearedSignalData $data Cleared collection identity from another process
     * @param bool $skipSelfBroadcastCheck When true, ignores echoes of this process's own clear
     * @param ?string $originNodeId Node the clear happened on, or null when it was this one
     */
    public static function applyCleared(
        DbSyncClearedSignalData $data,
        bool $skipSelfBroadcastCheck = true,
        ?string $originNodeId = null,
    ): void {
        if ($data->collectionKey === '' || $data->collectionKey === HilosDbContext::accountMergeFences) {
            return;
        }

        if ($skipSelfBroadcastCheck && Hilos::$sr !== null && Hilos::$sr->shouldSkipDbSyncApply($data->emitter)) {
            return;
        }

        try {
            Hilos::$db->reHydrateCollection($data->collectionKey);
        } catch (DatabaseException | LogicException $e) {
            Logger::error('DB clear apply could not re-read the collection', [
                'collectionKey' => $data->collectionKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Re-hydrates all DB-backed collections after the DB was replaced under the live
     * process (restore fires this signal once it swapped the DB). Whole-context event
     * with no per-row payload: every collection is reset to the fresh DB so stale
     * pre-replacement rows no longer collide with freshly-minted ids.
     *
     * @throws LogicException When a represented collection entity class is not configured (eager reload)
     * @throws DatabaseException If reloading an eager collection from the fresh DB fails
     * @throws HilosException When the concrete collection refuses to be loaded directly
     */
    public static function applyReHydrate(): void
    {
        Hilos::$db?->reHydrateDbBackedCollections();
    }

    /**
     * @param string $collectionKey DB collection key from sync payload
     * @param string $idString Target object id from sync payload
     * @param array<string, mixed> $row Full row or diff row
     * @param ?string $emitter Emitter identity from sync payload, null when unstamped
     * @param bool $skipSelfBroadcastCheck When true, applies self-broadcast guard from Hilos::$sr
     * @return bool Whether sync row should be applied
     */
    private static function shouldApplyDbSyncRow(
        string $collectionKey,
        string $idString,
        array $row,
        ?string $emitter,
        bool $skipSelfBroadcastCheck,
    ): bool {
        if ($collectionKey === '' || $idString === '' || $row === []) {
            return false;
        }

        return self::shouldApplyDbSync($collectionKey, $idString, $emitter, $skipSelfBroadcastCheck);
    }

    /**
     * The emitter stamp travels down here because it is the whole verdict: a frame carrying
     * this process's own stamp is its echo, and any other frame, a foreign writer's change to
     * the same row included, is applied.
     *
     * @param string $collectionKey DB collection key from sync payload
     * @param string $idString Target object id from sync payload
     * @param ?string $emitter Emitter identity from sync payload, null when unstamped
     * @param bool $skipSelfBroadcastCheck When true, applies self-broadcast guard from Hilos::$sr
     * @return bool Whether sync should be applied
     */
    private static function shouldApplyDbSync(
        string $collectionKey,
        string $idString,
        ?string $emitter,
        bool $skipSelfBroadcastCheck,
    ): bool {
        if ($collectionKey === '' || $idString === '') {
            return false;
        }

        if (
            $skipSelfBroadcastCheck
            && Hilos::$sr !== null
            && Hilos::$sr->shouldSkipDbSyncApply($emitter)
        ) {
            return false;
        }

        return true;
    }
}

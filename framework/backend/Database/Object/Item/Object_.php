<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Closure;
use Hilos\Auth\AccountOperation\AccountMergeTransfer;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Source\Exception\SourceChangeSubscriberException;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Sync\DTO\DbSyncAdmissionData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\CustomTriggerFiredSignalData;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\AccountMergeFenceSnapshot;
use Hilos\Database\AccountMergeRowWrite;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Exception\DbCollectionNotReadableException;
use Hilos\Database\Exception\InvalidMountedCollectionException;
use Hilos\Database\Exception\NamedDatabaseException;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Exception\ObjectGetIdStringNotImplementedException;
use Hilos\Database\Object\Objects;
use Hilos\Database\Schema\SetTree;
use Hilos\Hilos;
use Hilos\HilosException;

/**
 * Base Object class.
 *
 * Manages two Entity instances: current state and synced state.
 * Enables precise change tracking and saves only modified columns.
 *
 * Child classes must declare ENTITY_CLASS constant.
 *
 * @template TEntity of Entity
 *
 * @property TEntity $entity Current entity state
 * @property TEntity $entitySync Synced entity state (from database)
 */
abstract class Object_
{
    /**
     * Entity class for this Object. Child classes must define:
     *   public const string ENTITY_CLASS = EntityXxx::class;
     *
     * @var class-string<Entity>
     */
    public const string ENTITY_CLASS = '';

    /** @var class-string<Objects>|'' Collection that owns this object row */
    public const string OBJECT_COLLECTION_CLASS = '';

    /** @var TEntity current entity state */
    protected Entity $entity;

    /** @var TEntity synced entity state (from database) */
    protected Entity $entitySync;

    /**
     * Prevents cloning of Object instances.
     */
    final protected function __clone(): void
    {
    }

    /**
     * Prevents direct instantiation. Use create() or fromEntity() instead.
     */
    final protected function __construct()
    {
    }

    /**
     * Create new empty object.
     *
     * @return static Object instance
     * @throws DatabaseException If ENTITY_CLASS not defined
     */
    public static function create(): static
    {
        $entityClass = static::ENTITY_CLASS;
        if ($entityClass === '') {
            throw new DatabaseException(static::class . ' must define ENTITY_CLASS constant');
        }
        $obj = new static();
        $obj->entity = $entityClass::getEmpty();
        $obj->entitySync = clone $obj->entity;
        return $obj;
    }

    /**
     * Create object from entity.
     *
     * @param TEntity $entity Entity to wrap
     * @return static Object instance
     */
    public static function fromEntity(Entity $entity): static
    {
        $obj = new static();
        $obj->entity = $entity;
        $obj->entitySync = clone $entity;
        return $obj;
    }

    /**
     * Apply partial entity update from another process (DB_SYNC_UPDATED).
     * Wire format: keys are Entity::_columns, same as created row / fromRow.
     *
     * Announced on the source bus like a local update, so a reader of one row hears about an edit
     * whichever process made it. The announcement is wrapped as an applied write, exactly as the
     * applicator wraps a removal it applies: without the wrapping the provenance would claim this
     * process authored the change, and whoever rebroadcasts local writes would echo it back.
     *
     * A collection with no key announces nothing, the same skip the local write makes: there is
     * no name to announce the change under.
     *
     * @param array<string, mixed> $row Column name => value (diff or admitted full snapshot)
     * @param bool $invalidateUnmapped Whether the snapshot also invalidates values derived from unmapped fields
     * @throws HilosException Whatever the applied write of the update raises
     * @throws ObjectGetIdStringNotImplementedException If getIdString() is not implemented or primary key is null
     */
    public function applyDbSyncEntityUpdate(array $row, bool $invalidateUnmapped = false): void
    {
        $before = $this->entitySync->toArray();
        Database::onRollback(function () use ($before, $row, $invalidateUnmapped): void {
            $this->restoreSaved($before, related: true);
            if ($invalidateUnmapped) {
                $this->applyDbSyncUnmappedUpdate();
            }
            $this->announceUndoneUpdate($row, array_intersect_key($before, $row));
        }, index: $this->entity::getDatabase()->connectionIndex);
        $this->entity->applySyncPartialRow($row);
        $this->syncRelated();
        if ($invalidateUnmapped) {
            $this->applyDbSyncUnmappedUpdate();
        }

        $collectionKey = static::getCollectionKey();
        if ($collectionKey === '' || $row === []) {
            return;
        }

        $idString = $this->getIdString();
        SourceChangeBus::whileApplyingRemote(function () use ($collectionKey, $idString, $row, $before, $invalidateUnmapped): void {
            SourceChangeBus::publish(SourceChange::dbUpdated(
                $collectionKey,
                $idString,
                $row,
                ExecutionContext::currentAcceptKey(),
                ExecutionContext::currentRequestId(),
                previous: $invalidateUnmapped ? $before : [],
            ), connectionIndex: $this->entity::getDatabase()->connectionIndex);
        });
    }

    /**
     * Apply an update from another process made outside ORM-mapped columns (DB_SYNC_UPDATED with an empty row).
     *
     * The other half of {@see announceUnmappedUpdate()}: no column moved, so there is nothing to
     * apply, but an object that derived something from the unmapped column forgets it here and
     * reads it again when next asked (HIL-1080). By default there is nothing to forget.
     *
     * Announces nothing on the bus: windows and agents of this process hear of the change from
     * the worker, as they did before this hook existed.
     */
    public function applyDbSyncUnmappedUpdate(): void
    {
    }

    /**
     * Debug info for var_dump/print_r.
     *
     * @return array<string, mixed> Entity data as array
     * @throws DatabaseException When an override cannot refresh a stored snapshot
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /**
     * Sync changes to database.
     *
     * Saves only changed columns by comparing entity with entitySync.
     *
     * An edit of a row the table already holds that fails - the database refused it, or the write
     * guard did - puts the object back to what the table holds, the way {@see revert()} does, and
     * the failure goes on to the caller. Memory follows the database: a value the table did not
     * take is not left for every reader of this process to see, nor carried in the next diff. A
     * failed insert puts nothing back: the object is new, and its values are the caller's. Inside
     * a transaction "what the table holds" is what it holds within that transaction.
     *
     * Under an open transaction a successful write also leaves a step for the rollback: an edit
     * goes back to the values saved before it, the tie to the row kept, and the mirrors hear the
     * update undone; an insert goes back to the object it was before, new and without a key the
     * table gave it. Putting the object out of its collection again is the collection's own step.
     *
     * @throws DatabaseException If database operation fails
     * @throws SourceChangeSubscriberException Whatever a subscriber to the update announcement raises
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws ObjectGetIdStringNotImplementedException If getIdString() is not implemented or primary key is null
     * @throws CreateNotAllowedException When no truth source in this process may add a row here
     * @throws WriteNotAllowedException When no truth source in this process may write that row
     */
    public function sync(): void
    {
        try {
            AccountMergeRowWrite::run($this, false, function (?AccountMergeFenceSnapshot $fence): void {
                $this->save(fn () => $this->guardWrite(!$this->entity->isRelated()), $fence);
            });
        } catch (HilosException $failure) {
            if ($this->isRelated() && $this->hasChanges()) {
                $this->revert();
            }
            throw $failure;
        }
    }

    /**
     * Saves one selected source row through the scoped merge right and the ordinary save journal.
     *
     * @param AccountMergeTransfer $transfer Active give capability for this exact Object
     * @throws HilosException When the right, mounted row, database or announcement refuses the save
     */
    public function syncForMerge(AccountMergeTransfer $transfer): void
    {
        try {
            AccountMergeRowWrite::transfer($this, $transfer, function (AccountMergeFenceSnapshot $fence) use ($transfer): void {
                $this->save(fn () => DbWriteGuard::guardMergeTransfer(static::getCollectionKey(), $this, $transfer), $fence, transfer: true);
            });
        } catch (HilosException $failure) {
            if ($this->isRelated() && $this->hasChanges()) {
                $this->revert();
            }
            throw $failure;
        }
    }

    /**
     * Record the same saved values for the Entity and Object after an external write.
     *
     * Trigger read-back can register an Entity undo before the Object registers its own undo.
     * Both must restore the same values when the transaction rolls back.
     */
    public function syncRelated(): void
    {
        $this->entity->flushRelated();
        $this->entitySync = clone $this->entity;
    }

    /**
     * Delete entity from database and broadcast a delete sync with previous row data.
     *
     * Delete consumers may need fields that disappear after the row is removed
     * (for example a settings key or any derived frontend/table lookup key).
     *
     * Under an open transaction the delete leaves a step for the rollback: the object is tied to
     * the row again and holds its stored values. Putting it back into its collection is the
     * collection's own step.
     *
     * @throws DatabaseException If database operation fails
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws WriteNotAllowedException When no truth source in this process may write that row
     */
    public function delete(): void
    {
        AccountMergeRowWrite::run($this, true, function (?AccountMergeFenceSnapshot $fence): void {
            Database::assertCanWrite($this->entity::getDatabase()->connectionIndex);
            $stored = $this->entitySync->toArray();
            $collectionKey = static::getCollectionKey();
            if ($collectionKey === '') {
                $this->entity->delete();
                Database::onRollback(function () use ($stored): void {
                    $this->restoreSaved($stored, related: true);
                }, index: $this->entity::getDatabase()->connectionIndex);

                return;
            }

            $idString = $this->getIdString();

            DbWriteGuard::guardItemWrite($collectionKey, $idString, $this->touchedSetKeys(...), TruthSourceOperation::Remove, $this);

            // Keep a tombstone row for DB_SYNC_DELETED consumers; it is no longer
            // available from the object collection after the physical delete.
            $row = $idString !== '' ? ($fence === null ? $this->toArray() : $stored) : [];

            $this->entity->delete();
            Database::onRollback(function () use ($stored): void {
                $this->restoreSaved($stored, related: true);
            }, index: $this->entity::getDatabase()->connectionIndex);

            if ($idString !== '') {
                $admission = AccountMergeRowWrite::complete($this, $fence, delete: true);
                $this->queueDbSyncDeleted($collectionKey, $idString, $row, $admission);
                $this->queueCustomTriggerFired(CustomTriggerFiredSignalData::DELETE);
            }
        });
    }

    /**
     * Check if there are unsaved changes.
     *
     * @return bool True if entity has unsaved changes
     */
    public function hasChanges(): bool
    {
        if (!$this->entity->isRelated()) {
            return true; // New entity not yet saved
        }

        return $this->entity->toArray() !== $this->entitySync->toArray();
    }

    /**
     * Get changed column names.
     *
     * @return list<string> List of changed column names
     */
    public function getChangedColumns(): array
    {
        if (!$this->entity->isRelated()) {
            return []; // New entity, all columns are "new"
        }

        $changed = [];
        $currentData = $this->entity->toArray();
        $syncedData = $this->entitySync->toArray();

        foreach ($currentData as $column => $value) {
            if ($value !== ($syncedData[$column] ?? null)) {
                $changed[] = $column;
            }
        }

        return $changed;
    }

    /**
     * Revert changes: the object holds what was last saved again.
     *
     * The saved values go back into the same entity instance, so its tie to the row stays and the
     * next sync() writes the difference as an UPDATE. A clone of the saved state would not do: a
     * clone of an entity is a new row by {@see Entity::__clone()}, and the next sync() would insert
     * it under a key the table already holds. An object that was never saved has nothing to go
     * back to, and stays as it is.
     */
    public function revert(): void
    {
        if (!$this->entity->isRelated()) {
            return;
        }

        $this->entity->restoreStored($this->entitySync->toArray(), related: true);
    }

    /**
     * Reconciles the held object and its saved snapshot with a fresh row without writing to storage.
     *
     * @param TEntity $stored Freshly read row for this object's key
     * @param bool $announce Whether to publish the change and queue DB sync
     * @param bool $receiptFree Whether the announcement is a read-back rather than this agent's write
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws ObjectGetIdStringNotImplementedException When the stored row has no primary key
     */
    public function acceptStoredRow(Entity $stored, bool $announce = true, bool $receiptFree = true): void
    {
        $before = $this->entitySync->toArray();
        $after = $stored->toArray();
        $diff = [];
        $previous = [];
        foreach ($after as $column => $value) {
            if ($value !== $before[$column]) {
                $diff[$column] = $value;
                $previous[$column] = $before[$column];
            }
        }
        if ($diff === []) {
            return;
        }

        Database::onRollback(function () use ($before, $diff, $previous, $announce): void {
            $this->restoreSaved($before, related: true);
            if ($announce) {
                $this->announceUndoneUpdate($diff, $previous);
            }
        }, index: $stored::getDatabase()->connectionIndex);
        $this->restoreSaved($after, related: true);
        if ($announce) {
            if ($receiptFree) {
                $this->announceDbSync(false, $diff, $previous, receiptFree: true);
            } else {
                $this->broadcastDbSyncAfterSync(false, $diff, $previous);
            }
        }
    }

    /**
     * Queues a creation read back from storage. The collection announces local membership.
     *
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws ObjectGetIdStringNotImplementedException When the stored row has no primary key
     */
    public function announceStoredCreation(): void
    {
        $this->announceDbSync(true, $this->entitySync->toArray(), [], receiptFree: true);
    }

    /**
     * Queues a confirmed storage deletion, including when the collection had no held snapshot.
     *
     * @param string $idString Key of the deleted row
     * @param array<string, mixed> $row Saved snapshot, empty if the owner did not hold it
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     */
    public static function announceStoredDeletion(string $idString, array $row): void
    {
        $collectionKey = static::getCollectionKey();
        if ($collectionKey === '' || Hilos::$sr === null) {
            return;
        }

        self::enqueueDbSyncDeleted($collectionKey, $idString, $row, (static::ENTITY_CLASS)::getDatabase()->connectionIndex, null, null);
    }

    /**
     * Queues a stored update the owner read back, without a receipt or a writer, and publishes it locally.
     *
     * @param string $idString Key of the stored row
     * @param array<string, mixed> $row Fresh mapped values to send to readers; an empty row announces nothing
     * @param array<string, mixed> $previous Previous mapped values known by this owner
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException When a local mirror or reaction fails
     */
    public static function announceStoredUpdate(string $idString, array $row, array $previous = []): void
    {
        $collectionKey = static::getCollectionKey();
        if ($collectionKey === '' || $row === []) {
            return;
        }

        $connectionIndex = (static::ENTITY_CLASS)::getDatabase()->connectionIndex;
        $update = new DbSyncUpdatedSignalData(
            $collectionKey,
            $idString,
            $row,
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
            previous: $previous,
        );
        Hilos::$sr?->queueDbSyncSignal(SignalConstants::DB_SYNC_UPDATED, $update, connectionIndex: $connectionIndex);
        SourceChangeBus::publish(SourceChange::dbUpdated(
            $collectionKey,
            $idString,
            $row,
            $update->origin,
            $update->originRequestId,
            previous: $previous,
        ), connectionIndex: $connectionIndex);
    }

    /**
     * Collection key for DB sync, read from the row's declared object collection.
     *
     * Empty when the row declares no collection (OBJECT_COLLECTION_CLASS is ''): such a row is not
     * broadcast.
     *
     * @return string Collection key or empty string
     */
    final protected static function getCollectionKey(): string
    {
        $collectionClass = static::OBJECT_COLLECTION_CLASS;
        if ($collectionClass === '') {
            return '';
        }

        return $collectionClass::COLLECTION_KEY;
    }

    /**
     * Announces an update of the row made outside ORM-mapped columns.
     *
     * A write to a column omitted from the entity's mapped column set does not move any ORM
     * column, so the normal update announcement never fires and open screens would never redraw.
     * Queues a DB-sync updated signal with an empty diff (row: []) to other processes and publishes
     * the same empty diff on the local SourceChangeBus. An empty diff means the row changed, but no
     * column held by a reader moved. The skip of empty results in ordinary ORM updates remains:
     * there an empty diff means nothing changed at all.
     *
     * @param ?DbSyncAdmissionData $admission Successful scoped write coordinates, or null for legacy rows
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws ObjectGetIdStringNotImplementedException If getIdString() is not implemented or primary key is null
     */
    protected function announceUnmappedUpdate(?DbSyncAdmissionData $admission = null): void
    {
        $collectionKey = static::getCollectionKey();
        if ($collectionKey === '') {
            return;
        }

        $idString = $this->getIdString();
        $this->queueDbSyncUpdated($collectionKey, $idString, [], [], $admission);
        SourceChangeBus::publish(SourceChange::dbUpdated(
            $collectionKey,
            $idString,
            [],
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
            previous: [],
        ), connectionIndex: $this->entity::getDatabase()->connectionIndex);
    }

    /**
     * @param array<string, mixed> $before Saved mapped row before the targeted SQL
     * @param ?AccountMergeFenceSnapshot $fence Fresh coordinates obtained before that SQL
     * @param bool $announceLegacy Whether an unfenced write has a legacy announcement
     * @throws DatabaseException When the row connection or metadata cannot complete the write
     * @throws WriteNotAllowedException When the fence refuses this writer
     * @throws SourceChangeSubscriberException When a source subscriber refuses the announcement
     * @throws InvalidArgumentException When the sync signal cannot be named
     * @throws ObjectGetIdStringNotImplementedException When the row has no primary key
     */
    protected function completeRawWrite(array $before, ?AccountMergeFenceSnapshot $fence, bool $announceLegacy = true): void
    {
        if (Database::affectedRows($this->entity::getDatabase()->connectionIndex) !== 1) {
            return;
        }
        $diff = array_intersect_key($this->entity->toArray(), array_flip($this->getChangedColumns()));
        $previous = array_intersect_key($before, $diff);
        $announce = $announceLegacy || $fence !== null;
        Database::onRollback(function () use ($before, $diff, $previous, $announce): void {
            $this->restoreSaved($before, related: true);
            if ($announce) {
                $this->announceUndoneUpdate($diff, $previous);
            }
        }, index: $this->entity::getDatabase()->connectionIndex);
        $this->syncRelated();
        $this->applyDbSyncUnmappedUpdate();
        $admission = AccountMergeRowWrite::complete($this, $fence);
        if (!$announce) {
            return;
        }
        if ($diff === []) {
            $this->announceUnmappedUpdate($admission);
        } else {
            $this->broadcastDbSyncAfterSync(false, $diff, $previous, $admission);
        }
    }

    /**
     * Puts a saved state back into this object: the entity in place, and the synced copy beside it.
     *
     * @param array<string, mixed> $row Column name => value of the state to put back
     * @param bool $related Whether that state is a row the table holds
     */
    protected function restoreSaved(array $row, bool $related): void
    {
        $this->entity->restoreStored($row, $related);
        $this->entitySync = clone $this->entity;
    }

    /**
     * Tells the mirrors an update a rollback took back is undone: the changed columns hold their previous values again.
     *
     * The mirrors alone: they heard the update at the write and may have built memory on it.
     * A reaction and the other processes never heard it, so there is nothing to take back there.
     *
     * @param array<string, mixed> $diff Values the update wrote, which the columns no longer hold
     * @param array<string, mixed> $previous Values the columns hold again
     * @throws SourceChangeSubscriberException Whatever a mirror raises
     * @throws ObjectGetIdStringNotImplementedException If getIdString() is not implemented or primary key is null
     */
    private function announceUndoneUpdate(array $diff, array $previous): void
    {
        $collectionKey = static::getCollectionKey();
        if ($collectionKey === '' || $diff === []) {
            return;
        }

        SourceChangeBus::publishToMirrors(SourceChange::dbUpdated(
            $collectionKey,
            $this->getIdString(),
            $previous,
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
            previous: $diff,
        ));
    }

    /**
     * Asks the write guard before a row is saved, naming creation and editing apart.
     *
     * The id is read only for an edit: a row that does not exist yet has none. A creation is asked
     * with the set keys the row lands in, read off the row itself, so a door that named another set
     * is caught here before the insert. A collection with no key has no owner to ask at all - the
     * same skip delete() makes.
     *
     * @param bool $isCreate True when the row does not exist in the table yet
     */
    private function guardWrite(bool $isCreate): void
    {
        $collectionKey = static::getCollectionKey();
        if ($collectionKey === '') {
            return;
        }

        if ($isCreate) {
            DbWriteGuard::guardCreate($collectionKey, $this->touchedSetKeys(...));

            return;
        }

        DbWriteGuard::guardItemWrite(
            $collectionKey,
            $this->getIdString(),
            $this->touchedSetKeys(...),
            TruthSourceOperation::Update,
            $this,
        );
    }

    /**
     * Broadcast DB sync after sync (created or updated).
     *
     * An update is also announced on the source bus, beside the signal that carries it to the
     * other processes. The two are not the same errand: the signal leaves this process, while the
     * announcement is what lets something inside it react to a row it cares about - a settings
     * row naming the log write level, say - without polling for the change. A create is not
     * announced here because the store announces it: putting the object into its collection is
     * the membership change, and {@see Objects::offsetSet()} publishes that.
     *
     * @param bool $isCreate True if this was a create (new row)
     * @param array<string, mixed> $result Full row for create, diff for update
     * @param array<string, mixed> $previous Previous values of updated columns
     * @param ?DbSyncAdmissionData $admission Successful scoped write coordinates, or null for legacy rows
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws ObjectGetIdStringNotImplementedException If getIdString() is not implemented or primary key is null
     */
    protected function broadcastDbSyncAfterSync(bool $isCreate, array $result, array $previous, ?DbSyncAdmissionData $admission = null): void
    {
        $this->announceDbSync($isCreate, $result, $previous, $admission);
    }

    /**
     * @param bool $isCreate True for a new row
     * @param array<string, mixed> $result Full row for create, diff for update
     * @param array<string, mixed> $previous Previous values of updated columns
     * @param ?DbSyncAdmissionData $admission Successful scoped write coordinates, or null for legacy rows
     * @param bool $receiptFree Whether this process read back a change made by storage
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     * @throws SourceChangeSubscriberException Whatever a subscriber to the announcement raises
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     * @throws ObjectGetIdStringNotImplementedException When the row has no primary key
     */
    private function announceDbSync(
        bool $isCreate,
        array $result,
        array $previous,
        ?DbSyncAdmissionData $admission = null,
        bool $receiptFree = false,
    ): void {
        $collectionKey = static::getCollectionKey();
        if ($collectionKey === '' || $result === []) {
            return;
        }

        $idString = $this->getIdString();
        if ($isCreate) {
            $this->queueDbSyncCreated($collectionKey, $idString, $result, $admission, $receiptFree);

            return;
        }

        $this->queueDbSyncUpdated($collectionKey, $idString, $result, $previous, $admission, $receiptFree);
        $change = SourceChange::dbUpdated(
            $collectionKey,
            $idString,
            $result,
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
            previous: $previous,
        );
        $index = $this->entity::getDatabase()->connectionIndex;
        Database::catalogCapture($collectionKey, $index)?->mark($this, $change, creating: false);
        SourceChangeBus::publish($change, connectionIndex: $index);
    }

    /**
     * Queue DB sync created signal (no-op if broadcast disabled).
     *
     * @param string $collectionKey Collection key for broadcast
     * @param string $idString Item ID as string
     * @param array<string, mixed> $row Full row data
     * @param ?DbSyncAdmissionData $admission Successful scoped write coordinates, or null for legacy rows
     * @param bool $receiptFree Whether this is a read-back announcement
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     */
    private function queueDbSyncCreated(
        string $collectionKey,
        string $idString,
        array $row,
        ?DbSyncAdmissionData $admission,
        bool $receiptFree,
    ): void {
        if (Hilos::$sr === null) {
            return;
        }
        $receiptId = $receiptFree ? null : JournalReceiptScope::currentId();
        $data = new DbSyncCreatedSignalData(
            $collectionKey,
            $idString,
            $row,
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
            receiptId: $receiptId,
            writerAgentId: $receiptId === null && $admission === null ? null : ExecutionContext::currentAgentId(),
            admission: $admission,
        );
        $index = $this->entity::getDatabase()->connectionIndex;
        Database::catalogCapture($collectionKey, $index)?->mark($this, $data, creating: true);
        Hilos::$sr->queueDbSyncSignal(SignalConstants::DB_SYNC_CREATED, $data, connectionIndex: $index);
    }

    /**
     * Queue DB sync updated signal (no-op if broadcast disabled).
     *
     * @param string $collectionKey Collection key for broadcast
     * @param string $idString Item ID as string
     * @param array<string, mixed> $row Diff row data
     * @param array<string, mixed> $previous Previous values of changed columns
     * @param ?DbSyncAdmissionData $admission Successful scoped write coordinates, or null for legacy rows
     * @param bool $receiptFree Whether this is a read-back announcement
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     */
    private function queueDbSyncUpdated(
        string $collectionKey,
        string $idString,
        array $row,
        array $previous,
        ?DbSyncAdmissionData $admission = null,
        bool $receiptFree = false,
    ): void {
        if (Hilos::$sr === null) {
            return;
        }
        $receiptId = $receiptFree ? null : JournalReceiptScope::currentId();
        $data = new DbSyncUpdatedSignalData(
            $collectionKey,
            $idString,
            $row,
            ExecutionContext::currentAcceptKey(),
            ExecutionContext::currentRequestId(),
            previous: $previous,
            receiptId: $receiptId,
            writerAgentId: $receiptId === null && $admission === null ? null : ExecutionContext::currentAgentId(),
            admission: $admission,
        );
        $index = $this->entity::getDatabase()->connectionIndex;
        Database::catalogCapture($collectionKey, $index)?->mark($this, $data, creating: false);
        Hilos::$sr->queueDbSyncSignal(SignalConstants::DB_SYNC_UPDATED, $data, connectionIndex: $index);
    }

    /**
     * Queue DB sync deleted signal (no-op if broadcast disabled).
     *
     * @param string $collectionKey Collection key for broadcast
     * @param string $idString Item ID as string
     * @param array<string, mixed> $row Previous row data
     * @param ?DbSyncAdmissionData $admission Successful scoped write coordinates, or null for legacy rows
     * @throws DatabaseException When the Entity's logical database cannot be resolved
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     */
    protected function queueDbSyncDeleted(string $collectionKey, string $idString, array $row, ?DbSyncAdmissionData $admission = null): void
    {
        if (Hilos::$sr === null) {
            return;
        }

        self::enqueueDbSyncDeleted(
            $collectionKey,
            $idString,
            $row,
            $this->entity::getDatabase()->connectionIndex,
            JournalReceiptScope::currentId(),
            $admission,
        );
    }

    /**
     * @param string $collectionKey Collection key for broadcast
     * @param string $idString Item ID as string
     * @param array<string, mixed> $row Previous row data
     * @param int $connectionIndex Connection that owns the transaction boundary
     * @param ?int $receiptId Receipt behind a write, null for a read-back
     * @param ?DbSyncAdmissionData $admission Successful scoped write coordinates, or null for legacy rows
     * @throws InvalidArgumentException When the queued DB-sync signal cannot be named
     */
    private static function enqueueDbSyncDeleted(
        string $collectionKey,
        string $idString,
        array $row,
        int $connectionIndex,
        ?int $receiptId,
        ?DbSyncAdmissionData $admission,
    ): void {
        Hilos::$sr?->queueDbSyncSignal(
            SignalConstants::DB_SYNC_DELETED,
            new DbSyncDeletedSignalData(
                $collectionKey,
                $idString,
                $row,
                ExecutionContext::currentAcceptKey(),
                ExecutionContext::currentRequestId(),
                receiptId: $receiptId,
                writerAgentId: $receiptId === null && $admission === null ? null : ExecutionContext::currentAgentId(),
                admission: $admission,
            ),
            connectionIndex: $connectionIndex,
        );
    }

    /**
     * Check if entity is related to database.
     *
     * @return bool True if entity has DB row
     */
    public function isRelated(): bool
    {
        return $this->entity->isRelated();
    }

    /**
     * @internal Settle a held snapshot before a collection returns or serializes it.
     * @return bool Whether the collection can still include this object
     * @throws DatabaseException When an override cannot refresh a stored snapshot
     */
    public function isAvailableForRead(): bool
    {
        return true;
    }

    /**
     * Convert to array. Override in child classes to customize output.
     *
     * @return array<string, mixed> Entity data
     * @throws DatabaseException When an override cannot refresh a stored snapshot
     */
    public function toArray(): array
    {
        return $this->entity->toArray();
    }

    /**
     * @internal Row for a membership mirror while the undo journal restores the local snapshot.
     * @return array<string, mixed> Object fields for the mirror
     * @throws DatabaseException When an override cannot refresh a stored snapshot
     */
    public function rollbackMirrorRow(): array
    {
        return $this->toArray();
    }

    /**
     * Reads current entity state without loading, serializing or announcing a change.
     *
     * @param string $column Actual Entity column name, without object-field aliases
     * @return mixed Scalar column value (int, float, bool or string), or null
     * @throws InvalidArgumentException When the declared Entity has no such column
     */
    public function valueForColumn(string $column): mixed
    {
        if (!in_array($column, (static::ENTITY_CLASS)::_columns, true)) {
            throw new InvalidArgumentException("Entity '" . static::ENTITY_CLASS . "' has no column '{$column}'");
        }

        return $this->entity->{$column};
    }

    /**
     * Get primary key column names as they appear in toArray() result.
     * Uses Entity::_primary. For simple keys matches array keys; for composite keys
     * child classes may override if Entity uses different naming (e.g. snake_case).
     *
     * @return list<string> Primary key column names
     */
    public function getPrimaryKeyArrayKeys(): array
    {
        return is_array($this->entity::_primary) ? $this->entity::_primary : [$this->entity::_primary];
    }

    /**
     * Set keys a write of this row touches: the key at the top of the table's set tree the row is
     * stored under, and the one an unsaved edit moves it to, each once.
     *
     * The row names its set by its pointer: the `_setShortPath` column when the Entity declares
     * one, which carries the top as it is, and the `_setVia` column otherwise, whose value is
     * climbed to the top by {@see SetTree::topOfSetKey()}. Empty when the table is cut by no set
     * column - it declares {@see Entity::SET_STANDALONE}, or declares no `_setVia` at all - when
     * either value is null, and when a value reaches no top because the parent it names is gone:
     * such a row is in nobody's set, and the write guard reads the empty list as belonging to no
     * claim over a set. A write that moves the row under another top names two keys, so only the
     * owner of the whole table may make it. A row that is not in the database yet is stored under
     * no set, and creating it writes into one: it names the key of its edited pointer alone.
     *
     * The write doors hand this method over uncalled ({@see DbWriteGuard::guardItemWrite()},
     * {@see DbWriteGuard::guardCreate()}): the climb reads the parent's table, and only a claim over
     * a set asks for it.
     *
     * @return list<string> Keys at the top of the set tree the write touches, empty for a row in nobody's set
     * @throws DbCollectionNotReadableException When this process does not read a table the climb passes through
     * @throws LogicException When the collection of a parent table has no entity collection configured
     * @throws DatabaseException When loading a parent row fails
     * @throws InvalidMountedCollectionException When a mounted parent collection has no valid class chain or table
     */
    public function touchedSetKeys(): array
    {
        $shortPath = SetTree::shortPathOf(static::ENTITY_CLASS);
        $column = $shortPath ?? SetTree::setColumnOf(static::ENTITY_CLASS);
        if ($column === null) {
            return [];
        }

        $edited = $this->entity->$column;
        $stored = $this->entity->isRelated() ? $this->entitySync->$column : $edited;
        if ($stored === null || $edited === null) {
            return [];
        }

        $values = array_values(array_unique([(string)$stored, (string)$edited]));
        if ($shortPath !== null) {
            return $values;
        }

        $tops = [];
        foreach ($values as $value) {
            $top = SetTree::topOfSetKey(static::ENTITY_CLASS, $value);
            if ($top === null) {
                return [];
            }
            $tops[] = $top;
        }

        return array_values(array_unique($tops));
    }

    /**
     * The key at the top of the set tree this row is stored under.
     *
     * Asked of a parent by the climb of its child ({@see SetTree::topOfSetKey()}), and read by the
     * pointer as the table holds it: the truth of a parent is the table, not an unsaved edit in
     * this process.
     *
     * @return ?string Key at the top of the set tree, null when the row is in nobody's set
     * @throws DbCollectionNotReadableException When this process does not read a table the climb passes through
     * @throws LogicException When the collection of a parent table has no entity collection configured
     * @throws DatabaseException When loading a parent row fails
     * @throws InvalidMountedCollectionException When a mounted parent collection has no valid class chain or table
     */
    public function storedSetTop(): ?string
    {
        $shortPath = SetTree::shortPathOf(static::ENTITY_CLASS);
        $column = $shortPath ?? SetTree::setColumnOf(static::ENTITY_CLASS);
        if ($column === null) {
            return null;
        }

        $stored = $this->entitySync->$column;
        if ($stored === null) {
            return null;
        }

        return $shortPath !== null ? (string)$stored : SetTree::topOfSetKey(static::ENTITY_CLASS, (string)$stored);
    }

    /**
     * Get ID as string (for use as array key)
     * Supports composite keys by returning string representation (joined with ':')
     * Uses Entity::_primary to determine primary key column(s)
     *
     * @return string ID as string (for simple keys) or composite key representation
     * @throws ObjectGetIdStringNotImplementedException If ENTITY_CLASS does not implement getIdString() or primary key is null
     */
    public function getIdString(): string
    {
        $primaryKeys = $this->getPrimaryKeyArrayKeys();
        $parts = [];
        foreach ($primaryKeys as $column) {
            $value = $this->entity->$column
                ?? throw new ObjectGetIdStringNotImplementedException("Cannot get ID string: " . static::class . " primary key is null");
            $parts[] = (string)$value;
        }
        return implode(':', $parts);
    }

    /**
     * Magic getter - must be overridden in child classes.
     *
     * @param string $property Property name
     * @return mixed Property value
     * @throws DatabaseException If the entity is misconfigured
     * @throws PropertyNotAccessibleException If property does not exist
     */
    public function __get(string $property): mixed
    {
        if ($property === 'entity' || $property === 'entitySync') {
            throw new DatabaseException('Final class wrongly configured - entity properties should not be accessed directly');
        }

        // A species of its own, not the general database failure: a reader that falls back on
        // a name an object does not carry must not fall back on a query or a wiring that broke.
        throw new PropertyNotAccessibleException("Property [{$property}] does not exist or is not accessible");
    }

    /**
     * Magic setter - must be overridden in child classes.
     *
     * @param string $property Property name
     * @param mixed $value Property value
     * @throws DatabaseException If property cannot be set or does not exist
     */
    public function __set(string $property, mixed $value): void
    {
        throw new DatabaseException("Property [{$property}] cannot be set or does not exist");
    }

    /**
     * Hands the committed write to its receipt frame on the source write's connection and captures its origin before commit.
     *
     * @param CustomTriggerFiredSignalData::INSERT|CustomTriggerFiredSignalData::UPDATE|CustomTriggerFiredSignalData::DELETE $event SQL event
     * @throws NamedDatabaseException When the source binding or its physical identity is invalid
     * @throws WriteNotAllowedException When the primary trigger catalog is unconfirmed
     */
    private function queueCustomTriggerFired(string $event): void
    {
        $receiptId = JournalReceiptScope::currentId();
        if ($receiptId === null || Hilos::$sr === null || static::getCollectionKey() === '') {
            return;
        }

        $binding = $this->entity::getDatabase();
        $catalog = CustomTriggerWriteColumnSource::forWrite($binding);
        if ($catalog === null || $catalog->touchedBy($binding, $this->entity::_table, $event) === []) {
            return;
        }

        $payload = new CustomTriggerFiredSignalData(
            static::getCollectionKey(),
            $event,
            $receiptId,
            ExecutionContext::currentAgentId(),
        );
        Database::afterCommit(static function () use ($payload): void {
            JournalReceiptScope::announceCustomTriggerFired($payload);
        }, index: $binding->connectionIndex);
    }

    /**
     * @param Closure(): void $guard Write door to judge inside the failure/revert boundary
     * @param ?AccountMergeFenceSnapshot $fence Current write coordinates
     * @param bool $transfer Whether the transfer already assigned this revision
     */
    private function save(Closure $guard, ?AccountMergeFenceSnapshot $fence = null, bool $transfer = false): void
    {
        $isCreate = !$this->entity->isRelated();
        $before = $isCreate ? $this->entity->snapshotInitializedColumns() : $this->entitySync->toArray();

        try {
            Database::assertCanWrite($this->entity::getDatabase()->connectionIndex);
            $guard();

            if ($isCreate) {
                $previous = [];
                $this->entity->save();
                $didWrite = true;
                $result = $this->entity->toArray();
            } else {
                // saveDiff can succeed without issuing SQL. Check the write intent before a trigger can change the stored values.
                $didWrite = JournalReceiptScope::currentId() !== null && $this->entity->toArray() !== $before;
                $this->entity->saveDiff($this->entitySync);
                $changedColumns = array_flip($this->getChangedColumns());
                $result = array_intersect_key($this->entity->toArray(), $changedColumns);
                $previous = array_intersect_key($before, $changedColumns);
            }
        } catch (HilosException $failure) {
            if (!$isCreate) {
                $this->revert();
            }

            throw $failure;
        }

        Database::onRollback(function () use ($isCreate, $before, $result, $previous): void {
            $this->restoreSaved($before, related: !$isCreate);
            if (!$isCreate) {
                $this->announceUndoneUpdate($result, $previous);
            }
        }, index: $this->entity::getDatabase()->connectionIndex);
        $this->entitySync = clone $this->entity;

        // Outside the failure path on purpose: the row stands in the table by now, and an
        // announcement that fails does not take the object back from it.
        $admission = $result === [] ? null : AccountMergeRowWrite::complete($this, $fence, transfer: $transfer);
        if ($didWrite) {
            $this->queueCustomTriggerFired($isCreate ? CustomTriggerFiredSignalData::INSERT : CustomTriggerFiredSignalData::UPDATE);
        }
        $this->broadcastDbSyncAfterSync($isCreate, $result, $previous, $admission);
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Collection;

use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\Entity\Collection\I18nCatalogUpdates as EntityI18nCatalogUpdates;
use Hilos\Database\Entity\Item\I18nCatalogUpdate as EntityI18nCatalogUpdate;
use Hilos\Database\Object\Item\I18nCatalogUpdate as ObjectI18nCatalogUpdate;
use Hilos\Database\Object\Objects;
use Hilos\Database\SqlSortDirection;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogUpdateKind;
use SplQueue;
use Throwable;

/**
 * Catalog update history, loaded by id or through a bounded read of the stored attempts.
 *
 * @extends Objects<ObjectI18nCatalogUpdate>
 * @method ObjectI18nCatalogUpdate|null first() First available Object among the held keys
 * @method ObjectI18nCatalogUpdate|null last() Last available Object among the held keys
 * @method ObjectI18nCatalogUpdate|null get(int|string|null $key)
 * @method ObjectI18nCatalogUpdate|null offsetGet(mixed $offset)
 */
class I18nCatalogUpdates extends Objects
{
    public const string OBJECT_CLASS = ObjectI18nCatalogUpdate::class;
    public const string ENTITY_COLLECTION_CLASS = EntityI18nCatalogUpdates::class;
    public const string COLLECTION_KEY = HilosDbContext::i18nCatalogUpdates;

    /** @var ?SplQueue<SourceChange> Repairs in application order during synchronous mirror delivery */
    private ?SplQueue $historyRepairs = null;

    /**
     * A late fact can predate an edit or deletion. Neither the frame nor the lazy cache can settle it.
     *
     * @internal For a confirmed commit or worker DB sync
     * @param string $id Stored history key
     * @return ?EntityI18nCatalogUpdate Current row or confirmed absence
     * @throws HilosException When the primary cannot give a fresh answer
     */
    public function freshHistory(string $id): ?EntityI18nCatalogUpdate
    {
        $entity = static::entityClass();
        $binding = $entity::getDatabase();
        if ($binding->name !== DatabaseNames::PRIMARY) {
            throw new DatabaseException('Catalog history reconciliation requires the primary database.');
        }
        Database::assertCanReadCatalogWitnesses($binding->connectionIndex);

        try {
            return Database::withoutReconnectRetries(static fn () => $entity::getById($id), $binding->connectionIndex);
        } catch (HilosException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new DatabaseException('Catalog history could not be reconciled.', previous: $failure);
        }
    }

    /**
     * @internal Apply an incoming creation or change, or retry a pending read.
     * @param string $id Key admitted by the worker
     * @param ?ObjectI18nCatalogUpdate $reader Object retrying a failed sync read
     * @return ?SourceChange Applied change for the worker's mirrors
     * @throws HilosException When the primary read or a mirror fails
     */
    public function applyHistorySync(string $id, ?ObjectI18nCatalogUpdate $reader = null): ?SourceChange
    {
        $held = $this->objects[$id] ?? null;
        if ($reader !== null && $reader !== $held) {
            $reader->reconcileHistory($this->freshHistory($id));
            return null;
        }
        $held?->awaitHistorySync($this);
        return $this->repairHistoryMirror($id, $this->freshHistory($id));
    }

    /**
     * @internal Apply the absence established by an incoming deletion.
     * @param string $id Key admitted by the worker
     * @return ?SourceChange Applied change for the worker's mirrors
     * @throws HilosException When the backing database or a mirror fails
     */
    public function applyHistoryDeletion(string $id): ?SourceChange
    {
        return $this->repairHistoryMirror($id, null);
    }

    /**
     * @param string $id Key admitted by the worker
     * @param ?EntityI18nCatalogUpdate $stored Current row or confirmed absence
     * @return ?SourceChange Applied change for the worker's mirrors
     * @throws HilosException When the backing database or a mirror fails
     */
    private function repairHistoryMirror(string $id, ?EntityI18nCatalogUpdate $stored): ?SourceChange
    {
        $change = $this->reconcileHistory($id, $stored);
        if ($change !== null) {
            $repairs = new SplQueue();
            $repairs->enqueue($change);
            $this->publishHistoryRepairs($repairs);
        }
        return $change;
    }

    /**
     * Append reentrant repairs behind changes already applied by this store.
     * A failed delivery discards the remaining notifications before propagating the error.
     *
     * @param SplQueue<SourceChange> $repairs Changes in the order they were applied
     * @throws HilosException When a mirror fails
     */
    private function publishHistoryRepairs(SplQueue $repairs): void
    {
        if ($this->historyRepairs !== null) {
            foreach ($repairs as $repair) {
                $this->historyRepairs->enqueue($repair);
            }
            return;
        }

        $this->historyRepairs = $repairs;
        try {
            SourceChangeBus::whileApplyingRemote(static function () use ($repairs): void {
                while (!$repairs->isEmpty()) {
                    SourceChangeBus::publishToMirrors($repairs->dequeue());
                }
            });
        } finally {
            $this->historyRepairs = null;
        }
    }

    /**
     * @internal Install a fresh answer without publishing the original write a second time.
     * @param string $id Key of the fresh read
     * @param ?EntityI18nCatalogUpdate $stored Current row or confirmed absence
     * @param ?ObjectI18nCatalogUpdate $original Object to keep at this key after transaction undo
     * @return ?SourceChange Repair owed to mirrors alone
     * @throws DatabaseException When the backing database cannot be resolved
     */
    public function reconcileHistory(string $id, ?EntityI18nCatalogUpdate $stored, ?ObjectI18nCatalogUpdate $original = null): ?SourceChange
    {
        $held = $this->objects[$id] ?? null;
        if ($original !== null && $original !== $held) {
            $original->reconcileHistory($stored);
        }
        if ($stored === null) {
            if ($held === null) {
                return null;
            }
            $mirrorRow = $held->rollbackMirrorRow();
            $held->reconcileHistory(null);
            $this->dropHydrated($id);
            return SourceChange::dbDeleted(static::COLLECTION_KEY, $id, $mirrorRow);
        }

        $change = $held?->reconcileHistory($stored);
        $object = $original ?? $held ?? static::OBJECT_CLASS::fromEntity($stored);
        if ($object === $held) {
            return $change;
        }
        $this->hydrate($id, $object);
        return SourceChange::dbCreated(static::COLLECTION_KEY, $id, $object->rollbackMirrorRow());
    }

    /**
     * A current primary row from this scan can settle a pending read for the held Object.
     * All selected rows are installed before mirror callbacks can apply later changes.
     *
     * @return static Objects selected by the open external attempt scan
     * @throws HilosException When the scan, hydration, or mirror repair fails
     */
    public function openAttempts(): static
    {
        $entityClass = static::entityClass();
        try {
            $binding = $entityClass::getDatabase();
            $fresh = $binding->name === DatabaseNames::PRIMARY && Database::canReadCatalogWitnesses($binding->connectionIndex);
            $entities = Database::withoutReconnectRetries(
                static fn () => $entityClass::get( // fresh-sql: a start or finish committed elsewhere may be absent from the local mirror.
                    '`kind` = ? AND `finished_at` IS NULL',
                    [CatalogUpdateKind::External->value],
                ),
                $binding->connectionIndex,
            );
        } catch (HilosException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new DatabaseException('Could not read open catalog update attempts.', previous: $failure);
        }
        $result = static::initEmpty();
        $repairs = new SplQueue();
        foreach ($entities as $entity) {
            $id = $entity->id ?? throw new DatabaseException('Stored catalog update has no id');
            $held = $this->objects[$id] ?? null;
            if ($fresh && $held?->awaitsHistorySync($this)) {
                $repair = $held->reconcileHistory($entity);
                if ($repair !== null) {
                    $repairs->enqueue($repair);
                }
                $result->hydrate($id, $held);
                continue;
            }
            $result->hydrate($id, $this->hold($entity));
        }
        $this->publishHistoryRepairs($repairs);

        return $result;
    }

    /**
     * @internal Looks up a stored attempt independently of commit resolution through witnesses.
     * @param string $runId Unique run identifier of the attempt
     * @return ?ObjectI18nCatalogUpdate Stored attempt, including one already closed
     * @throws HilosException When the query, lookup transaction, or hydration fails
     */
    public function attemptAfterOpenFailure(string $runId): ?ObjectI18nCatalogUpdate
    {
        $entityClass = static::entityClass();
        $database = $entityClass::getDatabase();
        $index = $database->connectionIndex;
        $table = $entityClass::getSqlTableName();
        $read = static function () use ($table, $runId, $index): ?array {
            // The current read refuses a conflicting lock on the unique index immediately.
            return Database::sql(
                "SELECT * FROM {$table} WHERE `run_id` = ? LOCK IN SHARE MODE NOWAIT",
                [$runId],
                index: $index,
            )->firstRow();
        };
        try {
            $row = Database::withoutReconnectRetries(
                static function () use ($index, $database, $read): ?array {
                    $level = Database::runtimeTransactionLevel($index);

                    return $level !== null && $level->testScope === null ? $read() : Database::transaction($database->name, $read);
                },
                $index,
            );
        } catch (HilosException $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw new DatabaseException('Could not read the previous catalog update attempt.', previous: $failure);
        }

        return $row === null ? null : $this->hold($entityClass::fromRow($row));
    }

    /**
     * @return ?ObjectI18nCatalogUpdate Latest finished external attempt, with id breaking ties, or null
     * @throws HilosException When the query or hydration fails
     */
    public function lastFinishedAttempt(): ?ObjectI18nCatalogUpdate
    {
        $entity = static::entityClass()::get( // fresh-sql: the key-loaded mirror cannot determine the latest persisted finish.
            '`kind` = ? AND `finished_at` IS NOT NULL',
            [CatalogUpdateKind::External->value],
            [EntityI18nCatalogUpdate::finished_at => SqlSortDirection::DESC, EntityI18nCatalogUpdate::id => SqlSortDirection::DESC],
            limit: 1,
        )->first();

        return $entity === null ? null : $this->hold($entity);
    }

    /**
     * Holds a history row from a query snapshot and preserves any pending worker read.
     *
     * @param EntityI18nCatalogUpdate $entity Stored history row from the query
     * @return ObjectI18nCatalogUpdate The current object with its stored values refreshed
     * @throws HilosException When the row lacks an id or the collection cannot reconcile it
     */
    private function hold(EntityI18nCatalogUpdate $entity): ObjectI18nCatalogUpdate
    {
        $id = $entity->id ?? throw new DatabaseException('Stored catalog update has no id');
        $held = $this->objects[$id] ?? null;
        if ($held !== null) {
            $held->refreshHistory($entity);
            return $held;
        }

        $object = static::OBJECT_CLASS::fromEntity($entity);
        $this->hydrate($id, $object);
        return $object;
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Closure;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\TruthSource\DbWriteGuard;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\DatabaseNames;
use Hilos\Database\DatabaseSql;
use Hilos\Database\Entity\Item\I18nCatalogUpdate as EntityI18nCatalogUpdate;
use Hilos\Database\Object\Collection\I18nCatalogWrites as ObjectI18nCatalogWrites;
use Hilos\Database\Object\Item\I18nCatalogUpdate as ObjectI18nCatalogUpdate;
use Hilos\Database\Transaction\CatalogHistoryCommit;
use Hilos\Database\Transaction\CatalogHistoryWrite;
use Hilos\Database\Transaction\TransactionLevel;
use Hilos\Database\View\Collection\I18nCatalogWrites as DbCollectionI18nCatalogWrites;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\Database\View\Item\I18nCatalogWrite;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateKind;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Throwable;

/**
 * @extends DbActions<I18nCatalogWrite, ObjectI18nCatalogWrites>
 * @property-read DbCollectionI18nCatalogWrites $collection
 * @property-read ObjectI18nCatalogWrites $objectCollection
 */
class I18nCatalogWritesActions extends DbActions
{
    /**
     * @internal Startup may follow writes by the same prior holder while its claim is pending.
     *
     * @param ?string $previousHolder Expected holder before this startup
     * @param string $newHolder ID minted by the starting agent instance
     * @return bool Whether the expected holder was still current and the claim was written, provisional in the caller's transaction
     * @throws Throwable When grants, the primary connection or the append fail
     */
    public function claim(?string $previousHolder, string $newHolder): bool
    {
        $write = new CatalogHistoryWrite(CatalogHistoryWrite::CLAIM);

        return $this->writeOnPrimary(function (TransactionLevel $level, int $index) use ($write, $previousHolder, $newHolder): bool {
            $this->admitWitness($index);
            DbWriteGuard::guardCollectionWrite(HilosDbContext::i18nCatalogUpdates, TruthSourceOperation::Update);
            $tail = $this->objectCollection->lockTail();
            if ($tail?->holder_id !== $previousHolder) {
                return false;
            }
            $write->follow($tail, $newHolder);
            $this->appendWitness($write, $index);
            $level->recordCatalogWrite($write);

            return true;
        });
    }

    /**
     * @internal A commit with no visible witnesses may contend for its first assigned position.
     *
     * @param CatalogHistoryCommit $commit Original transaction whose first position was empty
     * @throws Throwable When grants, the primary connection or the append fail
     */
    public function barrier(CatalogHistoryCommit $commit): void
    {
        $write = new CatalogHistoryWrite(CatalogHistoryWrite::BARRIER);
        $index = Database::getDatabase(DatabaseNames::PRIMARY)->connectionIndex;
        Database::assertCanReadCatalogWitnesses($index);

        $this->writeOnPrimary(function (TransactionLevel $level, int $index) use ($write, $commit): void {
            $this->admitWitness($index);
            foreach ($commit->writes as $original) {
                if ($original->kind === CatalogHistoryWrite::BUILT_IN) {
                    DbWriteGuard::guardCreate(HilosDbContext::i18nCatalogUpdates, $original->history->touchedSetKeys(...));
                } else {
                    $this->guardHistoryUpdate($original);
                }
            }

            $tail = $this->objectCollection->lockTail();
            if ($tail?->toArray() !== $commit->writes[0]->predecessor?->toArray()) {
                return;
            }
            $write->follow($tail);
            $this->appendWitness($write, $index);
            $level->recordCatalogWrite($write);
        });
    }

    /**
     * @internal The history collection admits the new Object and builds its View before commit.
     *
     * @param ObjectI18nCatalogUpdate $event Unsaved attempt or publication
     * @param Closure(): I18nCatalogUpdate $accept Installs that object in its history collection
     * @param ?string $holder Claim of the external writer
     * @return I18nCatalogUpdate Inserted event, provisional in an application transaction
     * @throws Throwable When the transaction, insert or its acceptance fails
     */
    public function insertHistory(ObjectI18nCatalogUpdate $event, Closure $accept, ?string $holder = null): I18nCatalogUpdate
    {
        $kind = match ($event->kind) {
            CatalogUpdateKind::External->value => CatalogHistoryWrite::OPEN,
            CatalogUpdateKind::BuiltIn->value => CatalogHistoryWrite::BUILT_IN,
            default => throw new DatabaseException('Unknown catalog history event.'),
        };

        return $this->write($event, $kind, $event->toArray(), $holder, $accept);
    }

    /**
     * @internal Paired write for a history item.
     *
     * @param ObjectI18nCatalogUpdate $attempt Held history object
     * @param CatalogSourceVersions $versions Currently known releases
     * @param ?string $holder Claim of the external writer
     * @return bool Whether the open attempt accepted the releases
     * @throws Throwable When the transaction or either write fails
     */
    public function recordSources(ObjectI18nCatalogUpdate $attempt, CatalogSourceVersions $versions, ?string $holder = null): bool
    {
        return $this->write($attempt, CatalogHistoryWrite::SOURCES, [
            EntityI18nCatalogUpdate::cldr_version => $versions->cldr,
            EntityI18nCatalogUpdate::flag_icons_version => $versions->flagIcons,
        ], $holder);
    }

    /**
     * @internal Paired write for a history item.
     *
     * @param ObjectI18nCatalogUpdate $attempt Held history object
     * @param CatalogUpdateOutcome $outcome Terminal outcome
     * @param int $exitCode Result of the update
     * @param int $finishedAt Completion moment in epoch milliseconds
     * @param ?string $holder Claim of the external writer
     * @return bool Whether this call closed the attempt
     * @throws Throwable When the transaction or either write fails
     */
    public function finish(
        ObjectI18nCatalogUpdate $attempt,
        CatalogUpdateOutcome $outcome,
        int $exitCode,
        int $finishedAt,
        ?string $holder = null,
    ): bool {
        return $this->write($attempt, CatalogHistoryWrite::FINISH, [
            EntityI18nCatalogUpdate::outcome => $outcome->value,
            EntityI18nCatalogUpdate::exit_code => $exitCode,
            EntityI18nCatalogUpdate::finished_at => $finishedAt,
        ], $holder);
    }

    /**
     * @param ObjectI18nCatalogUpdate $history History object to change
     * @param string $kind Exact operation
     * @param array<string, int|string|bool|null> $values Initial Object fields or Entity changes
     * @param ?string $holder Claim of the external writer
     * @param ?Closure(): I18nCatalogUpdate $accept Membership and View for an insert
     * @return I18nCatalogUpdate|bool Inserted event or conditional update result
     * @throws Throwable When the transaction or either write fails
     */
    private function write(
        ObjectI18nCatalogUpdate $history,
        string $kind,
        array $values,
        ?string $holder,
        ?Closure $accept = null,
    ): I18nCatalogUpdate|bool {
        $write = new CatalogHistoryWrite($kind, $history, $values, $holder);

        return $this->writeOnPrimary(fn (TransactionLevel $level, int $index): I18nCatalogUpdate|bool => $this->persist(
            $write,
            $level,
            $index,
            $accept,
        ));
    }

    /**
     * @template T
     * @param Closure(TransactionLevel, int): T $operation One catalog history or service write
     * @return T Result, provisional if the caller owns the transaction
     * @throws Throwable When the transaction or append fails
     */
    private function writeOnPrimary(Closure $operation): mixed
    {
        $index = Database::getDatabase(DatabaseNames::PRIMARY)->connectionIndex;
        $pair = static function () use ($index, $operation): mixed {
            $level = Database::runtimeTransactionLevel($index)
                ?? throw new DatabaseException('Catalog history requires an application transaction.');

            return $level->writeCatalogHistory(fn () => $operation($level, $index));
        };

        return Database::withoutReconnectRetries(static fn () => Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY)
            ? $pair()
            : Database::transaction(DatabaseNames::PRIMARY, $pair), $index);
    }

    /**
     * @param CatalogHistoryWrite $write Immutable intent created before the first SQL
     * @param TransactionLevel $level Application transaction that owns both writes
     * @param int $index Primary connection
     * @param ?Closure(): I18nCatalogUpdate $accept Installs an insertion in the history collection
     * @return I18nCatalogUpdate|bool Inserted event or conditional update result
     * @throws Throwable When the pair cannot be completed
     */
    private function persist(CatalogHistoryWrite $write, TransactionLevel $level, int $index, ?Closure $accept): I18nCatalogUpdate|bool
    {
        $this->admit($write, $index);
        $tail = $this->objectCollection->lockTail();
        if ($write->kind !== CatalogHistoryWrite::BUILT_IN
            && ($write->expectedHolder === null || $tail?->holder_id !== $write->expectedHolder)) {
            throw new WriteNotAllowedException('The external catalog writer has no claim on the current holder.');
        }
        $write->follow($tail);
        $level->captureCatalogWrite($write);

        if ($accept !== null) {
            $write->history->sync();
            $result = $accept();
        } else {
            $result = $this->updateWhileOpen($write, $index);
            if ($result !== true) {
                // Identical releases are accepted on an open attempt. Only a change gets a witness.
                return $result === null;
            }
        }

        $write->bind((int)$write->history->getIdString(), $result instanceof I18nCatalogUpdate ? $result : null);
        $this->appendWitness($write, $index);
        $write->facts->confirm($write->historyId);
        $level->recordCatalogWrite($write);

        return $result;
    }

    /**
     * @param CatalogHistoryWrite $write Intent before the first lock
     * @param int $index Primary connection
     * @throws Throwable When either grant, the current writer or the common binding is missing
     */
    private function admit(CatalogHistoryWrite $write, int $index): void
    {
        $history = $write->history;
        $database = ($history::ENTITY_CLASS)::getDatabase();
        if ($database->name !== DatabaseNames::PRIMARY || $database->connectionIndex !== $index) {
            throw new DatabaseException('Catalog history and its evidence must share the primary connection.');
        }
        $this->admitWitness($index);
        if ($write->kind !== CatalogHistoryWrite::BUILT_IN) {
            $this->guardHistoryUpdate($write);
        }
        if ($write->kind === CatalogHistoryWrite::OPEN || $write->kind === CatalogHistoryWrite::BUILT_IN) {
            if ($history->isRelated()) {
                throw new DatabaseException('A catalog history insert requires a new object.');
            }
            DbWriteGuard::guardCreate(HilosDbContext::i18nCatalogUpdates, $history->touchedSetKeys(...));
        }
    }

    /**
     * @param CatalogHistoryWrite $write Intent that requires a live Update grant
     * @throws Throwable When the current writer cannot update the history it addresses
     */
    private function guardHistoryUpdate(CatalogHistoryWrite $write): void
    {
        if ($write->kind === CatalogHistoryWrite::OPEN || $write->history === null) {
            DbWriteGuard::guardCollectionWrite(HilosDbContext::i18nCatalogUpdates, TruthSourceOperation::Update);
            return;
        }

        // A barrier checks the original item even if undo made its Object new again.
        DbWriteGuard::guardItemWrite(
            HilosDbContext::i18nCatalogUpdates,
            (string)($write->historyId ?? $write->history->getIdString()),
            $write->history->touchedSetKeys(...),
            TruthSourceOperation::Update,
            $write->history,
        );
    }

    /**
     * @param int $index Physical primary connection chosen for the pair
     * @throws Throwable When the witness mapping, active writer or Add grant is missing
     */
    private function admitWitness(int $index): void
    {
        $evidence = $this->objectCollection->getDatabase();
        if ($evidence?->name !== DatabaseNames::PRIMARY || $evidence->connectionIndex !== $index) {
            throw new DatabaseException('Catalog history and its evidence must share the primary connection.');
        }
        Database::assertCanWrite($index);
        if (ExecutionContext::currentAgentId() === null) {
            throw new WriteNotAllowedException('Catalog history requires an active writer.');
        }
        $this->ensureCanCreate();
    }

    /**
     * @param CatalogHistoryWrite $write Assigned operation with its original attempt identity
     * @param int $index Shared transaction connection
     * @return ?bool True for an actual update, null for identical releases, false for a missing or closed attempt
     * @throws Throwable When the row cannot be locked, written or accepted
     */
    private function updateWhileOpen(CatalogHistoryWrite $write, int $index): ?bool
    {
        $attempt = $write->history;
        $entity = $attempt::ENTITY_CLASS;
        $table = $entity::getSqlTableName();
        $id = $attempt->getIdString();
        $row = Database::sql("SELECT * FROM {$table} WHERE `id` = ? FOR UPDATE NOWAIT", [$id], index: $index)->firstRow();
        if ($row === null) {
            return false;
        }
        $stored = $entity::fromRow($row);
        if ($stored->kind !== CatalogUpdateKind::External->value || $stored->run_id !== $write->runId || $write->runId === null) {
            return false;
        }
        $attempt->refreshHistory($stored);
        if ($stored->finished_at !== null) {
            return false;
        }
        $values = $write->values;
        if ($write->kind === CatalogHistoryWrite::SOURCES && $stored->cldr_version === $values[$entity::cldr_version]
            && $stored->flag_icons_version === $values[$entity::flag_icons_version]) {
            return null;
        }

        $assignments = implode(', ', array_map(static fn (string $column): string => "`{$column}` = ?", array_keys($values)));
        Database::sql(
            "UPDATE {$table} SET {$assignments} WHERE `id` = ? AND `finished_at` IS NULL",
            [...array_values($values), $id],
            index: $index,
        );
        if (Database::affectedRows($index) !== 1) {
            throw new DatabaseException('The locked catalog update was not changed.');
        }

        $updated = Database::sql("SELECT * FROM {$table} WHERE `id` = ?", [$id], index: $index)->firstRow()
            ?? throw new DatabaseException('Updated catalog history row is missing.');
        $attempt->acceptStoredRow($entity::fromRow($updated), receiptFree: false);
        return true;
    }

    /**
     * The service row is append-only. An Entity insert emits no Object or collection announcement.
     *
     * @param CatalogHistoryWrite $write Accepted history mutation with both keys
     * @param int $index Connection used by history
     * @throws Throwable When the insert fails or the position was taken
     */
    private function appendWitness(CatalogHistoryWrite $write, int $index): void
    {
        $entity = ($this->objectCollection::OBJECT_CLASS)::ENTITY_CLASS;
        // An empty locking read does not exclude a concurrent insert into the first position.
        $insert = $write->id === 1 ? DatabaseSql::INSERT_NOWAIT : 'INSERT INTO ';
        Database::sql(
            $insert . $entity::getSqlTableName() . ' (`id`, `operation_id`, `kind`, `history_id`, `holder_id`) VALUES (?, ?, ?, ?, ?)',
            [$write->id, $write->operationId, $write->kind, $write->historyId, $write->holderId],
            index: $index,
        );
        if (Database::affectedRows($index) !== 1) {
            throw new DatabaseException('The catalog write witness was not inserted.');
        }
    }
}

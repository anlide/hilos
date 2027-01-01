<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Closure;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\I18nCatalogUpdate as EntityI18nCatalogUpdate;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\I18nCatalogUpdates as ObjectI18nCatalogUpdates;
use Hilos\Database\View\Item\I18nCatalogUpdate as CatalogUpdateView;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateKind;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Hilos\I18n\Update\CatalogUpdateRun;
use Throwable;

/**
 * Scalar fields of a catalog update history row.
 *
 * @extends Object_<EntityI18nCatalogUpdate>
 * @property-read ?int $id
 * @property-read string $kind
 * @property-read ?string $runId
 * @property-read ?string $trigger
 * @property-read ?bool $names
 * @property-read ?bool $countries
 * @property-read ?bool $flags
 * @property-read ?string $cldrVersion
 * @property-read ?string $flagIconsVersion
 * @property-read ?string $catalogFingerprint
 * @property-read int $startedAt
 * @property-read ?int $finishedAt
 * @property-read ?string $outcome
 * @property-read ?int $exitCode
 */
class I18nCatalogUpdate extends Object_
{
    public const string ENTITY_CLASS = EntityI18nCatalogUpdate::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectI18nCatalogUpdates::class;
    public const string id = 'id';
    public const string kind = 'kind';
    public const string runId = 'runId';
    public const string trigger = 'trigger';
    public const string names = 'names';
    public const string countries = 'countries';
    public const string flags = 'flags';
    public const string cldrVersion = 'cldrVersion';
    public const string flagIconsVersion = 'flagIconsVersion';
    public const string catalogFingerprint = 'catalogFingerprint';
    public const string startedAt = 'startedAt';
    public const string finishedAt = 'finishedAt';
    public const string outcome = 'outcome';
    public const string exitCode = 'exitCode';

    /** @internal Wrapper whose item action is making this write, including a lazy read inside the transaction. */
    public private(set) ?CatalogUpdateView $writingView = null;

    /** A transaction rolled back after this object read a different stored snapshot. */
    private bool $historyNeedsReload = false;

    /** A failed worker read leaves this object owing the same reconciliation on its next access. */
    private ?ObjectI18nCatalogUpdates $pendingSync = null;

    /** A worker deletion or a fresh read confirmed that the stored row is absent. */
    private bool $historyAbsent = false;

    /**
     * @param string $property Scalar property name
     * @return mixed Stored field value
     * @throws DatabaseException When the Entity is accessed directly or the history snapshot cannot be refreshed
     * @throws PropertyNotAccessibleException When the field is unknown
     */
    public function __get(string $property): mixed
    {
        $this->reloadHistoryIfNeeded();

        return match ($property) {
            self::id => $this->entity->id,
            self::kind => $this->entity->kind,
            self::runId => $this->entity->run_id,
            self::trigger => $this->entity->trigger,
            self::names => $this->entity->names,
            self::countries => $this->entity->countries,
            self::flags => $this->entity->flags,
            self::cldrVersion => $this->entity->cldr_version,
            self::flagIconsVersion => $this->entity->flag_icons_version,
            self::catalogFingerprint => $this->entity->catalog_fingerprint,
            self::startedAt => $this->entity->started_at,
            self::finishedAt => $this->entity->finished_at,
            self::outcome => $this->entity->outcome,
            self::exitCode => $this->entity->exit_code,
            default => parent::__get($property),
        };
    }

    /**
     * @return array<string, mixed> Stored fields with Object keys
     * @throws DatabaseException When the history snapshot could not be refreshed
     */
    public function toArray(): array
    {
        $this->reloadHistoryIfNeeded();

        return $this->rollbackMirrorRow();
    }

    /**
     * @internal The mirror needs the local snapshot without triggering a pending read.
     * @return array<string, mixed> Local history snapshot with Object keys
     */
    public function rollbackMirrorRow(): array
    {
        return [
            self::id => $this->entity->id,
            self::kind => $this->entity->kind,
            self::runId => $this->entity->run_id,
            self::trigger => $this->entity->trigger,
            self::names => $this->entity->names,
            self::countries => $this->entity->countries,
            self::flags => $this->entity->flags,
            self::cldrVersion => $this->entity->cldr_version,
            self::flagIconsVersion => $this->entity->flag_icons_version,
            self::catalogFingerprint => $this->entity->catalog_fingerprint,
            self::startedAt => $this->entity->started_at,
            self::finishedAt => $this->entity->finished_at,
            self::outcome => $this->entity->outcome,
            self::exitCode => $this->entity->exit_code,
        ];
    }

    /**
     * @param CatalogUpdateRun $run External attempt and its initial request
     * @param int $startedAt Acceptance moment in Unix epoch milliseconds
     * @return static New unsaved attempt
     * @throws DatabaseException When the Object has no Entity class
     */
    public static function newAttempt(CatalogUpdateRun $run, int $startedAt): static
    {
        $attempt = static::create();
        $attempt->entity->kind = CatalogUpdateKind::External->value;
        $attempt->entity->run_id = $run->runId;
        $attempt->entity->trigger = $run->request->trigger->value;
        $attempt->entity->names = $run->request->names;
        $attempt->entity->countries = $run->request->countries;
        $attempt->entity->flags = $run->request->flags;
        $attempt->entity->started_at = $startedAt;

        return $attempt;
    }

    /**
     * @param string $fingerprint Validated digest of the built-in catalog
     * @param int $committedAt Catalog publication moment in Unix epoch milliseconds
     * @return static New unsaved catalog event
     * @throws DatabaseException When the Object has no Entity class
     */
    public static function newBuiltInEvent(string $fingerprint, int $committedAt): static
    {
        $event = static::create();
        $event->entity->kind = CatalogUpdateKind::BuiltIn->value;
        $event->entity->catalog_fingerprint = $fingerprint;
        $event->entity->started_at = $committedAt;
        $event->entity->finished_at = $committedAt;
        $event->entity->outcome = CatalogUpdateOutcome::Succeeded->value;

        return $event;
    }

    /**
     * @internal Keep the calling View with the write even when its collection is a separate context.
     * @param CatalogUpdateView $view Wrapper whose action owns the object
     * @param Closure(): bool $action Conditional write through the ordinary Object method
     * @return bool Whether the attempt accepted the change
     * @throws Throwable When the write fails
     */
    public function throughHistoryView(CatalogUpdateView $view, Closure $action): bool
    {
        $previous = $this->writingView;
        $this->writingView = $view;
        try {
            return $action();
        } finally {
            $this->writingView = $previous;
        }
    }

    /**
     * @param CatalogSourceVersions $versions Currently known source releases
     * @param ?string $holder Claim of the external writer
     * @return bool Whether the open attempt accepted the snapshot
     * @throws HilosException When ownership, storage, or sync refuses the write
     * @throws Throwable When the transaction callback fails
     */
    public function recordSources(CatalogSourceVersions $versions, ?string $holder = null): bool
    {
        return Hilos::$db->i18nCatalogWrites->actions->recordSources($this, $versions, $holder);
    }

    /**
     * @param CatalogUpdateOutcome $outcome Terminal outcome of this attempt
     * @param int $exitCode Exit code for the specific result
     * @param int $finishedAt Completion moment in Unix epoch milliseconds
     * @param ?string $holder Claim of the external writer
     * @return bool Whether this call closed the attempt
     * @throws HilosException When ownership, storage, or sync refuses the write
     * @throws Throwable When the transaction callback fails
     */
    public function finish(CatalogUpdateOutcome $outcome, int $exitCode, int $finishedAt, ?string $holder = null): bool
    {
        return Hilos::$db->i18nCatalogWrites->actions->finish($this, $outcome, $exitCode, $finishedAt, $holder);
    }

    /**
     * Updates the held query snapshot without announcing a write or settling a pending sync.
     *
     * @internal Holds a query snapshot, recording the need to reload if that transaction rolls back.
     * @param EntityI18nCatalogUpdate $stored Row from the current query
     * @throws HilosException When the ORM cannot reconcile the row
     */
    public function refreshHistory(EntityI18nCatalogUpdate $stored): void
    {
        if ($this->historyNeedsReload || $stored->toArray() !== $this->entitySync->toArray()) {
            // The read can see an earlier commit or this transaction's own writes.
            // The old cache alone cannot tell which values will survive rollback.
            Database::onRollback(function (): void {
                $this->historyNeedsReload = true;
            }, index: $stored::getDatabase()->connectionIndex);
            $this->acceptStoredRow($stored, announce: false);
        }
        $this->historyNeedsReload = false;
    }

    /**
     * @internal A failed refresh must not make the old value look current.
     * @param ObjectI18nCatalogUpdates $collection Store awaiting the fresh answer
     */
    public function awaitHistorySync(ObjectI18nCatalogUpdates $collection): void
    {
        $this->pendingSync = $collection;
    }

    /**
     * @internal Check whether this store owns the pending sync read for the held Object.
     * @param ObjectI18nCatalogUpdates $collection Store offering the read result
     * @return bool Whether the Object is awaiting reconciliation by that store
     */
    public function awaitsHistorySync(ObjectI18nCatalogUpdates $collection): bool
    {
        return $this->pendingSync === $collection;
    }

    /**
     * @internal Install a current committed row or confirmed absence, including after an undone insert.
     * @param ?EntityI18nCatalogUpdate $stored Current row or confirmed absence
     * @return ?SourceChange Actual change to an existing mirror, independent of the original write
     */
    public function reconcileHistory(?EntityI18nCatalogUpdate $stored): ?SourceChange
    {
        $this->pendingSync = null;
        $this->historyNeedsReload = false;
        $this->historyAbsent = $stored === null;
        $before = $this->entitySync->toArray();
        if ($stored === null) {
            $this->restoreSaved($before, related: false);
            return null;
        }
        $after = $stored->toArray();
        $this->restoreSaved($after, related: true);
        $changed = [];
        foreach ($after as $column => $value) {
            if ($before[$column] !== $value) {
                $changed[$column] = $value;
            }
        }

        return $changed === [] ? null : SourceChange::dbUpdated(
            static::getCollectionKey(),
            (string)$stored->id,
            $changed,
            previous: array_intersect_key($before, $changed),
        );
    }

    /**
     * @internal Settle any DB sync read still pending when this item or its collection needs the row.
     * @return bool Whether the row is available for use
     * @throws DatabaseException When the current history row cannot be read or its local mirrors cannot be repaired
     */
    public function isAvailableForRead(): bool
    {
        if ($this->pendingSync !== null) {
            try {
                $this->pendingSync->applyHistorySync($this->getIdString(), $this);
            } catch (Throwable $failure) {
                throw new DatabaseException('Catalog update history could not be refreshed after DB sync.', previous: $failure);
            }
        }

        return !$this->historyAbsent;
    }

    /**
     * @throws DatabaseException When the current history row cannot be read or was confirmed absent
     */
    private function reloadHistoryIfNeeded(): void
    {
        if (!$this->isAvailableForRead()) {
            throw new DatabaseException('The synchronized catalog update no longer exists.');
        }
        if (!$this->historyNeedsReload || $this->entity->id === null) {
            return;
        }

        try {
            $table = $this->entity::getSqlTableName();
            $id = $this->getIdString();
            $index = $this->entity::getDatabase()->connectionIndex;
            // A read after rollback belongs to the reader's current snapshot. It sees earlier
            // commits visible to that snapshot and its own writes, without waiting on a row lock.
            $row = Database::withoutReconnectRetries(
                static fn () => Database::sql("SELECT * FROM {$table} WHERE `id` = ?", [$id], index: $index)->firstRow(),
                $index,
            );
            if ($row !== null) {
                $this->refreshHistory($this->entity::fromRow($row));
            } else {
                $this->historyNeedsReload = false;
            }
        } catch (Throwable $failure) {
            throw new DatabaseException('Catalog update history could not be refreshed after rollback.', previous: $failure);
        }
    }
}

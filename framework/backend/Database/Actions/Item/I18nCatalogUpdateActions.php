<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Item;

use Hilos\Database\Exception\CatalogHistoryCommitUnknownException;
use Hilos\Database\Object\Item\I18nCatalogUpdate as ObjectI18nCatalogUpdate;
use Hilos\Database\Transaction\CatalogHistoryWrite;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogSourceVersions;
use Hilos\I18n\Update\CatalogUpdateOutcome;
use Throwable;

/**
 * @extends DbActions<I18nCatalogUpdate, ObjectI18nCatalogUpdate>
 * @property-read ObjectI18nCatalogUpdate $object
 */
class I18nCatalogUpdateActions extends DbActions
{
    /**
     * @param CatalogSourceVersions $versions Currently known source releases
     * @param ?string $holder Claim of the external writer
     * @return bool Whether the open attempt accepted the snapshot
     * @throws CatalogHistoryCommitUnknownException When the physical commit needs verification
     * @throws HilosException When ownership, storage, or sync refuses the write
     * @throws Throwable When the transaction callback fails
     */
    public function recordSources(CatalogSourceVersions $versions, ?string $holder = null): bool
    {
        return CatalogHistoryWrite::attempt(function () use ($versions, $holder): bool {
            $this->ensureCanWrite();

            return $this->object->throughHistoryView($this->item, fn () => $this->object->recordSources($versions, $holder));
        });
    }

    /**
     * @param CatalogUpdateOutcome $outcome Terminal outcome of this attempt
     * @param int $exitCode Exit code for the specific result
     * @param int $finishedAt Completion moment in Unix epoch milliseconds
     * @param ?string $holder Claim of the external writer
     * @return bool Whether this call closed the attempt
     * @throws CatalogHistoryCommitUnknownException When the physical commit needs verification
     * @throws HilosException When ownership, storage, or sync refuses the write
     * @throws Throwable When the transaction callback fails
     */
    public function finish(CatalogUpdateOutcome $outcome, int $exitCode, int $finishedAt, ?string $holder = null): bool
    {
        return CatalogHistoryWrite::attempt(function () use ($outcome, $exitCode, $finishedAt, $holder): bool {
            $this->ensureCanWrite();

            return $this->object->throughHistoryView($this->item, fn () => $this->object->finish($outcome, $exitCode, $finishedAt, $holder));
        });
    }
}

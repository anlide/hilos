<?php

declare(strict_types=1);

namespace Hilos\Database\Actions\Collection;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\Exception\CatalogHistoryCommitUnknownException;
use Hilos\Database\Exception\CatalogUpdateOpenUnconfirmedException;
use Hilos\Database\Exception\Transaction\AnnouncementFailedException;
use Hilos\Database\Object\Collection\I18nCatalogUpdates as ObjectI18nCatalogUpdates;
use Hilos\Database\Object\Item\I18nCatalogUpdate as ObjectI18nCatalogUpdate;
use Hilos\Database\Transaction\CatalogHistoryWrite;
use Hilos\Database\View\Collection\I18nCatalogUpdates as DbCollectionI18nCatalogUpdates;
use Hilos\Database\View\Item\I18nCatalogUpdate;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\I18n\Update\CatalogUpdateRun;
use Throwable;

/**
 * @extends DbActions<I18nCatalogUpdate, ObjectI18nCatalogUpdates>
 * @property-read DbCollectionI18nCatalogUpdates $collection
 * @property-read ObjectI18nCatalogUpdates $objectCollection
 */
class I18nCatalogUpdatesActions extends DbActions
{
    private const string FINGERPRINT_PATTERN = '/\A[0-9a-f]{64}\z/';

    /**
     * @param CatalogUpdateRun $run Accepted external attempt and its requested groups
     * @param int $startedAt Acceptance moment in Unix epoch milliseconds
     * @param ?string $holder Claim of the external writer
     * @return I18nCatalogUpdate Stored open attempt
     * @throws CatalogUpdateOpenUnconfirmedException When a stored insert may need recovery
     * @throws CatalogHistoryCommitUnknownException When the physical commit needs verification
     * @throws HilosException When ownership or the ORM refuses the insert
     * @throws Throwable When the insert or its announcement fails
     */
    public function open(CatalogUpdateRun $run, int $startedAt, ?string $holder = null): I18nCatalogUpdate
    {
        try {
            return CatalogHistoryWrite::attempt(function () use ($run, $startedAt, $holder): I18nCatalogUpdate {
                $this->ensureCanCreate();
                $objectClass = $this->objectCollection::OBJECT_CLASS;
                return $this->insert($objectClass::newAttempt($run, $startedAt), $holder);
            });
        } catch (AnnouncementFailedException $failure) {
            throw new CatalogUpdateOpenUnconfirmedException('The stored attempt needs recovery.', previous: $failure);
        }
    }

    /**
     * Appends the event in the caller's transaction when one is open.
     *
     * @param string $fingerprint Lowercase 64-character digest of the built-in catalog
     * @param int $committedAt Catalog publication moment in Unix epoch milliseconds
     * @return I18nCatalogUpdate Stored built-in event
     * @throws ValidationException When the fingerprint has the wrong form
     * @throws CatalogHistoryCommitUnknownException When the physical commit needs verification
     * @throws HilosException When ownership or the ORM refuses the insert
     * @throws Throwable When the transaction or announcement fails
     */
    public function recordBuiltIn(string $fingerprint, int $committedAt): I18nCatalogUpdate
    {
        return CatalogHistoryWrite::attempt(function () use ($fingerprint, $committedAt): I18nCatalogUpdate {
            if (preg_match(self::FINGERPRINT_PATTERN, $fingerprint) !== 1) {
                throw new ValidationException('Catalog fingerprint must have 64 lowercase hexadecimal characters');
            }

            $this->ensureCanCreate();
            $objectClass = $this->objectCollection::OBJECT_CLASS;

            return $this->insert($objectClass::newBuiltInEvent($fingerprint, $committedAt));
        });
    }

    /**
     * @param ObjectI18nCatalogUpdate $event New history object with its initial values
     * @param ?string $holder Claim of the external writer
     * @return I18nCatalogUpdate View of the inserted row
     * @throws Throwable When the paired write fails
     */
    private function insert(ObjectI18nCatalogUpdate $event, ?string $holder = null): I18nCatalogUpdate
    {
        return Hilos::$db->i18nCatalogWrites->actions->insertHistory($event, function () use ($event): I18nCatalogUpdate {
            $this->addObjectToCollection($event);

            return $this->createDbItemFromObject($event);
        }, $holder);
    }
}

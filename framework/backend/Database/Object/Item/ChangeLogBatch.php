<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturnRefusal;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ChangeLogBatch as EntityChangeLogBatch;
use Hilos\Database\Object\Collection\ChangeLogBatches as ObjectChangeLogBatches;

/**
 * @extends Object_<EntityChangeLogBatch>
 *
 * @property-read string $month
 * @property-read string $state
 * @property-read bool $protected_from_night
 * @property-read int $entries
 * @property-read int $database_bytes
 * @property-read ?int $file_bytes
 * @property-read int $fileVersion
 * @property-read ?string $fileSha256
 * @property-read list<int> $openReceipts
 * @property-read ?string $returnRefusal
 * @property-read ?string $returnManifestSha256
 */
class ChangeLogBatch extends Object_
{
    public const string ENTITY_CLASS = EntityChangeLogBatch::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectChangeLogBatches::class;

    public const string month = EntityChangeLogBatch::month;
    public const string state = EntityChangeLogBatch::state;
    public const string protected_from_night = EntityChangeLogBatch::protected_from_night;
    public const string entries = EntityChangeLogBatch::entries;
    public const string database_bytes = EntityChangeLogBatch::database_bytes;
    public const string file_bytes = EntityChangeLogBatch::file_bytes;
    public const string fileVersion = 'fileVersion';
    public const string fileSha256 = 'fileSha256';
    public const string openReceipts = 'openReceipts';
    public const string returnRefusal = 'returnRefusal';
    public const string returnManifestSha256 = 'returnManifestSha256';

    /**
     * @param string $snapshot Stored JSON
     * @return list<int> Receipt numbers in snapshot order
     * @throws DatabaseException When the stored snapshot is not a JSON list of integers
     */
    public static function decodeOpenReceipts(string $snapshot): array
    {
        $receipts = json_decode($snapshot);
        if (!is_array($receipts)) {
            throw new DatabaseException('Batch open receipts must be a JSON list');
        }
        foreach ($receipts as $receipt) {
            if (!is_int($receipt)) {
                throw new DatabaseException('Batch open receipts must contain integer receipt numbers');
            }
        }
        return $receipts;
    }

    /**
     * @param string $property Property name
     * @return mixed Batch field value
     * @throws DatabaseException When the property cannot be read or the open receipt snapshot is malformed
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::month => $this->entity->month,
            self::state => $this->entity->state,
            self::protected_from_night => $this->entity->protected_from_night,
            self::entries => $this->entity->entries,
            self::database_bytes => $this->entity->database_bytes,
            self::file_bytes => $this->entity->file_bytes,
            self::fileVersion => $this->entity->file_version,
            self::fileSha256 => $this->entity->file_sha256,
            self::openReceipts => self::decodeOpenReceipts($this->entity->open_receipts),
            self::returnRefusal => $this->entity->return_refusal,
            self::returnManifestSha256 => $this->entity->return_manifest_sha256,
            default => parent::__get($property),
        };
    }

    /** @param ChangeLogMonth $month Key of a new batch */
    public function assignMonth(ChangeLogMonth $month): void
    {
        $this->entity->month = $month->toString();
    }

    /**
     * @param int $fileVersion Published file version
     * @param string $fileSha256 Digest of the compressed file
     * @param int $fileBytes Compressed bytes
     * @param int $entries Journal entries in the file
     * @param int $databaseBytes Estimated database weight
     * @param list<int> $openReceipts Receipt numbers held at the snapshot
     */
    public function stageTransfer(
        int $fileVersion,
        string $fileSha256,
        int $fileBytes,
        int $entries,
        int $databaseBytes,
        array $openReceipts,
    ): void {
        $this->entity->open_receipts = json_encode($openReceipts);
        $this->entity->state = ChangeLogBatchState::Transferring->value;
        $this->entity->protected_from_night = false;
        $this->entity->file_version = $fileVersion;
        $this->entity->file_sha256 = $fileSha256;
        $this->entity->file_bytes = $fileBytes;
        $this->entity->entries = $entries;
        $this->entity->database_bytes = $databaseBytes;
    }

    /**
     * @param self $stored Freshly read batch of the same month
     * @throws DatabaseException When the batch binding cannot be resolved
     */
    public function refreshTransferState(self $stored): void
    {
        $before = $this->entitySync->toArray();
        $row = $stored->entitySync->toArray();
        if ($before === $row) {
            return;
        }
        Database::onRollback(fn () => $this->restoreSaved($before, related: true), $this->entity::getDatabase()->connectionIndex);
        $this->restoreSaved($row, related: true);
    }

    /** Marks this batch complete once its deletion commits have finished. */
    public function setArchived(): void
    {
        $this->entity->state = ChangeLogBatchState::Archived->value;
    }

    /** Records an accepted return before file verification begins. */
    public function setReturning(): void
    {
        $this->entity->state = ChangeLogBatchState::Returning->value;
        $this->entity->return_manifest_sha256 = null;
        $this->entity->return_refusal = null;
    }

    /** @param string $manifestSha256 Digest of the complete return manifest */
    public function setReturnManifest(string $manifestSha256): void
    {
        $this->entity->return_manifest_sha256 = $manifestSha256;
    }

    public function setReturned(): void
    {
        $this->entity->state = ChangeLogBatchState::Returned->value;
        $this->entity->protected_from_night = true;
        $this->entity->return_manifest_sha256 = null;
    }

    /** @param ChangeLogBatchReturnRefusal $refusal Failed verification or fully undone replay */
    public function setReturnRefusal(ChangeLogBatchReturnRefusal $refusal): void
    {
        $this->entity->state = ChangeLogBatchState::Archived->value;
        $this->entity->return_manifest_sha256 = null;
        $this->entity->return_refusal = $refusal->value;
    }

    /** @param bool $protected Whether the nightly transfer must skip the returned batch */
    public function setNightProtection(bool $protected): void
    {
        $this->entity->protected_from_night = $protected;
    }
}

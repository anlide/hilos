<?php

declare(strict_types=1);

namespace Hilos\Runtime\View\Collection;

use Closure;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidStateException;
use Hilos\Files\ContentHash;
use Hilos\Files\Upload\DTO\UploadSnapshotData;
use Hilos\Files\Upload\UploadFrame;
use Hilos\Files\Upload\UploadPhase;
use Hilos\Files\Upload\UploadSnapshotCollection;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\Snapshot\RtPreparedIdentity;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Collection\RtCollectionActionsClassException;
use Hilos\Runtime\Exception\Collection\RtCollectionPropertyNotFoundException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Collection\HilosUploads as StateHilosUploads;
use Hilos\Runtime\State\Item\HilosUpload as StateHilosUpload;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosUploadsActions;
use Hilos\Runtime\View\Item\HilosUpload;
use LogicException as NativeLogicException;
use Throwable;

/**
 * Read-only wrapper around the files connections are sending or have sent (HIL-135).
 *
 * Framework-owned on both halves and mounted by the uploads feature in every process: any
 * consumer may read a received upload here, and only the uploads agent writes.
 *
 * @extends RtCollection<HilosUpload, HilosUploadsActions>
 * @property-read HilosUploadsActions $actions Actions for write operations
 */
final class HilosUploads extends RtCollection
{
    /**
     * @return StateHilosUploads Backing state collection
     * @throws RtActionsStateCollectionNullException When runtime state collection is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function getStateCollection(): StateHilosUploads
    {
        /** @var StateHilosUploads */
        return parent::getStateCollection();
    }

    /**
     * @param string $acceptKey Accept key of the connection
     * @param string $clientUploadId Id the client gave the upload
     * @return ?HilosUpload The upload, or null when the connection has none under that id
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function find(string $acceptKey, string $clientUploadId): ?HilosUpload
    {
        return $this[StateHilosUpload::keyFor($acceptKey, $clientUploadId)];
    }

    /**
     * @internal The peer reserve has no file key until its first signed portion arrives.
     * @return Closure(string): ?string Reads one temporary file identity as of this grant, throwing {@see LogicException} on a failed lookup
     * @throws RtActionsStateCollectionNullException When the upload collection is unavailable
     * @throws RtCollectionNotReadableException When the collection is unreadable
     * @throws LogicException When the committed version selector has closed (wraps {@see NativeLogicException})
     */
    public function captureDeclarations(): Closure
    {
        try {
            $cut = $this->getStateCollection()->versionCut();
        } catch (NativeLogicException $failure) {
            throw new LogicException('Cannot capture the upload declarations for a peer grant', 0, $failure);
        }
        return static function (string $file) use ($cut): ?string {
            if ($cut === null) {
                return null;
            }
            try {
                $identity = RtRowValues::completed(RtPreparedIdentity::prepare(RtRowValues::fromNative($file)));
                $row = RtRowValues::completed($cut->find($identity));
                return $row?->values()->field(StateHilosUpload::tmpIndex)?->toNative();
            } catch (Throwable $failure) {
                throw new LogicException('Cannot read the upload declaration held by a peer grant', 0, $failure);
            }
        };
    }

    /**
     * Captures complete, fresh upload identities in admission order. The caller checks target
     * and person against these same connection rows in the same admission handler.
     *
     * @param string $acceptKey Connection admitting the attachments
     * @param list<string> $clientUploadIds Distinct upload ids in attachment order
     * @return UploadSnapshotCollection Immutable byte identities without backing state or paths
     * @throws InvalidArgumentException When the ids are not a list of distinct valid upload ids
     * @throws InvalidStateException When an upload is absent, stale, incomplete or has no received file identity
     * @throws InvalidFormatException When a received file identity is malformed
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function snapshotForConnection(string $acceptKey, array $clientUploadIds): UploadSnapshotCollection
    {
        if (!array_is_list($clientUploadIds)) {
            throw new InvalidArgumentException('Snapshot upload ids must be a list.');
        }
        $seen = [];
        $snapshots = [];
        foreach ($clientUploadIds as $clientUploadId) {
            if (!is_string($clientUploadId) || !UploadFrame::isValidId($clientUploadId) || in_array($clientUploadId, $seen, true)) {
                throw new InvalidArgumentException('Snapshot upload ids must be distinct valid upload ids.');
            }
            $seen[] = $clientUploadId;
            $upload = $this->find($acceptKey, $clientUploadId);
            if (
                $upload === null || $upload->staleSince() !== null || $upload->phase !== UploadPhase::COMPLETE
                || $upload->tmpIndex === null || $upload->contentHash === null
            ) {
                throw new InvalidStateException('A snapshot requires a complete, fresh upload with a received file identity.');
            }
            $snapshots[] = new UploadSnapshotData($clientUploadId, $upload->tmpIndex, $upload->contentHash);
        }

        return new UploadSnapshotCollection(...$snapshots);
    }

    /**
     * @param string $acceptKey Accept key of the connection
     * @return list<HilosUpload> Every upload of the connection, in any phase
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     */
    public function forConnection(string $acceptKey): array
    {
        $uploads = [];
        foreach ($this as $upload) {
            if ($upload->acceptKey === $acceptKey) {
                $uploads[] = $upload;
            }
        }

        return $uploads;
    }

    /**
     * Counts the uploads of one connection that keep a temporary file on disk.
     *
     * Ready, uploading and complete hold a file; a failed upload deleted its own and does not
     * count against the connection.
     *
     * @param string $acceptKey Accept key of the connection
     * @return int Number of the connection's uploads holding a file
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     */
    public function countHoldingFiles(string $acceptKey): int
    {
        $count = 0;
        foreach ($this->forConnection($acceptKey) as $upload) {
            if ($upload->phase->holdsFile()) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Sums the declared sizes of every upload that holds a file, on every connection.
     *
     * What the uploads take of the storage limit: a declared upload has its place reserved
     * from the moment it is accepted, and a complete one keeps it until it is handed over.
     *
     * @return int Bytes declared by the uploads holding a file
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     */
    public function sumHoldingBytes(): int
    {
        $bytes = 0;
        foreach ($this as $upload) {
            if ($upload->phase->holdsFile()) {
                $bytes += $upload->declaredSize;
            }
        }

        return $bytes;
    }

    /**
     * Tells whether a person has another complete upload of this content.
     *
     * An upload whose connection is gone is not counted: it only waits for the sweep, and it can
     * never be published. After a dropped socket it is the very file the browser is sending again
     * on its new connection, and counting it would refuse that file as a copy of itself (HIL-144).
     *
     * @param int $userId Person whose uploads are looked at
     * @param string $contentHash Fingerprint of the content ({@see ContentHash})
     * @param string $exceptRowId Row id of the upload asking, which is not counted
     * @return bool Whether another complete upload of that person carries that fingerprint
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     */
    public function hasCompleteWithContent(int $userId, string $contentHash, string $exceptRowId): bool
    {
        $connections = Hilos::$rt?->connectionsSource();
        foreach ($this as $upload) {
            if ($upload->userId === $userId
                && $upload->phase === UploadPhase::COMPLETE
                && $upload->contentHash === $contentHash
                && $upload->getId() !== $exceptRowId
                && ($connections === null || $connections->get($upload->acceptKey) !== null)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param RtState $state StateHilosUpload instance
     * @return HilosUpload View item for this upload
     */
    protected function createRtItem(RtState $state): HilosUpload
    {
        /** @var StateHilosUpload $state */
        return new HilosUpload($state);
    }

    /**
     * @param mixed $offset Row id `acceptKey|clientUploadId`
     * @return ?HilosUpload Item or null
     * @throws RtActionsStateCollectionNullException When the runtime state collection is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function offsetGet(mixed $offset): ?HilosUpload
    {
        /** @var ?HilosUpload $item */
        $item = parent::offsetGet($offset);

        return $item;
    }

    /**
     * @return HilosUploadsActions Actions instance
     * @throws RtCollectionActionsClassException When actions class is missing or invalid
     */
    protected function getActions(): HilosUploadsActions
    {
        /** @var HilosUploadsActions $actions */
        $actions = parent::getActions();

        return $actions;
    }

    /**
     * @param string $name Property name
     * @return HilosUploadsActions Actions instance
     * @throws RtCollectionPropertyNotFoundException When $name is not a declared property
     * @throws RtCollectionActionsClassException When actions class is missing or invalid
     * @throws HilosException Whatever the inherited getter raises
     */
    public function __get(string $name): HilosUploadsActions
    {
        return match ($name) {
            self::actions => $this->getActions(),
            default => parent::__get($name),
        };
    }
}

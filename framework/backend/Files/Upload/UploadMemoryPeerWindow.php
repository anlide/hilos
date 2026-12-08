<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\UploadWorkerAssignment;
use Hilos\Core\Exception\LogicException;
use Hilos\Hilos;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\HilosUpload;

/** Receiver metadata; unused grant and received worker debt have separate lifetimes. */
final class UploadMemoryPeerWindow
{
    public ?UploadMemoryReservation $reservation = null;

    public int $receivedBytes = 0;

    public bool $canceled = false;

    private ?UploadWorkerAssignment $assignment = null;

    private bool $local = false;

    /** @var ?Closure(string): ?string Original declarations until the file key is known */
    private ?Closure $declarations = null;

    private ?string $file = null;

    private ?string $tmpIndex = null;

    /**
     * @param int $requestedBytes Original request, unchanged by duplicate messages
     * @param PeerNodeSession $session Exact generation admitting these portions
     */
    public function __construct(public readonly int $requestedBytes, public readonly PeerNodeSession $session)
    {
    }

    /**
     * The reserve names only a byte count. Pin the RT root until the first portion identifies its file.
     * @throws LogicException When the committed upload declarations cannot be read
     */
    public function observeGrant(): void
    {
        $placement = Hilos::$cluster?->placement();
        $this->assignment = $placement?->uploadWorkerAssignment();
        $this->local = $placement === null || $this->assignment?->local === true;
        try {
            if (Hilos::$rt?->hasSource(HilosUpload::RT_COLLECTION)) {
                $this->declarations = Hilos::$rt->hilosUploads->captureDeclarations();
            }
        } catch (RtActionsStateCollectionNullException|RtCollectionNotReadableException $failure) {
            throw new LogicException('Cannot capture the declarations for a peer upload grant', 0, $failure);
        }
    }

    /**
     * @param string $file Upload key supplied by the signed portion
     * @throws LogicException When portions of one window name different files
     */
    public function bindFile(string $file): void
    {
        if ($this->file !== null && $this->file !== $file) {
            throw new LogicException('A receiver window cannot carry two upload declarations');
        }
        $this->file = $file;
        if ($this->declarations !== null) {
            $this->tmpIndex = ($this->declarations)($file);
            $this->declarations = null;
        }
    }

    /**
     * @return bool Whether the original receiving worker and declaration still own the portion
     * @throws RtActionsStateCollectionNullException When the upload collection is unavailable
     * @throws RtCollectionNotReadableException When the upload collection is unreadable
     */
    public function isCurrent(): bool
    {
        if (!$this->local || $this->tmpIndex === null || $this->assignment !== Hilos::$cluster?->placement()?->uploadWorkerAssignment()) {
            return false;
        }
        $upload = Hilos::$rt?->hilosUploads[$this->file];
        return $this->tmpIndex === $upload?->tmpIndex && $upload->phase->isReceiving();
    }
}

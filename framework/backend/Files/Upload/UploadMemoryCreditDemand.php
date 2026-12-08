<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\UploadWorkerAssignment;
use Hilos\Files\Upload\DTO\UploadCreditRequestSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;

/** One deduplicated metadata wait, before or after its upload declaration arrives. */
final class UploadMemoryCreditDemand
{
    public bool $admitted = false;
    /** Highest cumulative boundary held while the replica is stale, using its original reservation. */
    public ?UploadMemoryReservation $deferredCredit = null;
    private readonly ?UploadOwnerCheck $check;

    public ?UploadWorkerAssignment $assignment = null;

    public ?string $tmpIndex = null;

    public ?PeerNodeSession $session = null;

    public bool $canceled = false;

    /**
     * @param UploadCreditRequestSignalData $request Socket-stamped full-size demand
     * @param UploadMemoryOpening $opening Socket-local declaration that requested this credit
     * @param bool $awaitingInit Whether the socket still needs to identify the declaration for the first request
     */
    public function __construct(
        public readonly UploadCreditRequestSignalData $request, public readonly UploadMemoryOpening $opening,
        public readonly bool $awaitingInit = false,
    ) {
        $this->check = $opening->ownerCheck;
    }

    /**
     * @return bool Whether a portion still belongs to this declaration and worker assignment
     * @throws RtActionsStateCollectionNullException When the mounted upload collection is unavailable
     * @throws RtCollectionNotReadableException When the runtime collection is unreadable
     */
    public function isCurrent(bool $requireFresh = false): bool
    {
        if ($this->canceled || $this->check !== $this->opening->ownerCheck || !$this->opening->ownerStillAccepts()
            || $this->assignment !== Hilos::$cluster?->placement()?->uploadWorkerAssignment() || $this->session?->acceptsUploads() === false) {
            return false;
        }
        $upload = Hilos::$rt?->hilosUploads->find($this->request->acceptKey, $this->request->clientUploadId);
        return $this->tmpIndex !== null && $this->tmpIndex === $upload?->tmpIndex && $upload->phase->isReceiving()
            && (!$requireFresh || $upload->staleSince() === null);
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Files\Upload\DTO\UploadCreditRequestSignalData;
use Hilos\Runtime\State\Item\HilosUpload as StateHilosUpload;
use Hilos\Runtime\View\Item\HilosUpload;
use WeakReference;

/** The evidence for one use of a file id on a live browser, including the wait before its first credit. */
final class UploadMemoryOpening
{
    /** Addressed success still in its accepted request slot while the pre-credit slots are full. */
    public ?SignalDTO $waitingReply = null;
    /** Another request took this file id while the action was still outstanding. */
    public ?UploadMemoryOpening $intervening = null;
    public ?UploadMemoryReady $confirmedReady = null;
    /** A delivered success still awaiting the owner’s read. Its request slot owns the wait. */
    public bool $awaitingOwner = false;
    /** An ambiguous Cancel expired the read of an installed file before its first credit. */
    public bool $recheckingInstalled = false;
    public bool $receivedCredit = false;
    public ?UploadOwnerCheck $ownerCheck = null;
    /** @var array<string, UploadOwnerCheck> Reads of exact sibling files still relevant to this group's terminal */
    public array $absentSiblings = [];
    public ?UploadCreditRequestSignalData $earlyCredit = null;
    /** An addressed Cancel succeeded. Init must identify the file seen before that action. */
    public bool $awaitingCancelIdentity = false;
    /** The socket's Cancel was confirmed for this exact opening. */
    public bool $cancelConfirmed = false;
    public bool $retired = false;
    public bool $reused = false;
    public bool $ready = false;
    public bool $readyQueued = false;
    /** Next unlabeled action waiting for an identifying Create on this socket. */
    public ?UploadMemoryOpening $untracked = null;
    public int $publishedBytes = 0;
    /** @var array<string, UploadMemoryReady> READY facts shared only by requests outstanding at receipt */
    public array $readyOffers = [];
    /** Size of this socket's tracked init, when its payload supplied an integer. */
    public ?int $declaredSize = null;
    public bool $claimed = false;
    public bool $hasIssuer = false;
    public bool $hasDestination = false;
    public ?string $terminal = null;

    /** @var ?WeakReference<PeerNodeSession> Peer that returned READY or the init result, absent for a local worker */
    private ?WeakReference $sender = null;

    /** @var ?WeakReference<StateHilosUpload> Previous RT membership, including a failed row with no temporary file */
    public ?WeakReference $previousRow = null;

    /** @var ?WeakReference<StateHilosUpload> Membership identified by its temporary file before a failure clears that field */
    private ?WeakReference $declarationRow = null;

    /** Fresh receiving membership seen before the addressed success, possibly already removed. */
    private ?string $observedTmpIndex = null;
    /** Competing membership whose removal preceded the original Create of this opening. */
    private ?WeakReference $successorAfter = null;
    private ?string $removedTmpIndex = null;

    private ?string $issuerNode = null;

    public ?string $previous = null;
    /** Temporary file named by the addressed success, possibly ahead of its first replica row. */
    public private(set) ?string $ownerTmpIndex = null;
    public ?string $declaration = null;

    /**
     * @param string $acceptKey Socket whose ledger holds this opening
     * @param string $file Browser's file id
     * @param bool $first Whether the socket has a complete history and has never seen this id before
     * @param ?string $requestId Browser action whose committed Create proves this declaration, absent for an untracked opening
     */
    public function __construct(
        public readonly string $acceptKey, public readonly string $file, public readonly bool $first, public readonly ?string $requestId = null,
    ) {
    }

    /** @param ?string $tmpIndex File in the committed Create bearing this opening's socket and request id */
    public function observeCreate(?string $tmpIndex): void
    {
        if ($tmpIndex !== null && $tmpIndex !== '' && ($this->ownerTmpIndex === null || $tmpIndex === $this->ownerTmpIndex)) {
            $this->declaration ??= $tmpIndex;
            if ($this->intervening?->lostFile()) {
                $this->successorAfter = WeakReference::create($this->intervening);
            }
        }
    }

    /** @return bool Whether a Create already ordered this file after its competitor */
    public function hasSuccessorCreate(): bool
    {
        return $this->declaration !== null && $this->intervening !== null && $this->successorAfter?->get() === $this->intervening;
    }

    /** @return bool Whether the owner confirmation, when required, still holds at delivery */
    public function ownerStillAccepts(): bool
    {
        if ($this->awaitingCancelIdentity || $this->cancelConfirmed) {
            return false;
        }
        if ($this->ownerCheck === null) {
            return !$this->awaitingOwner;
        }
        return !$this->ownerCheck->positiveExpired && $this->ownerCheck->accepting === true
            && !$this->retired && $this->terminal === null && !$this->lostFile() && $this->ownerCheck->isCurrent();
    }

    /**
     * @param string $tmpIndex File named by the owner in the addressed success
     * @param ?HilosUpload $upload Replica membership already visible at the socket master
     */
    public function observeSuccess(string $tmpIndex, ?HilosUpload $upload): void
    {
        $this->ownerTmpIndex = $tmpIndex;
        if ($this->declaration !== $tmpIndex) {
            $this->declaration = null;
        }
        if ($this->removedTmpIndex === $tmpIndex || ($upload?->phase === UploadPhase::FAILED && $upload->staleSince() === null
            && $this->observedTmpIndex === $tmpIndex && $this->declarationRow?->get() === $upload->getState())) {
            $this->declaration = $tmpIndex;
        }
        $this->observeRow($upload);
    }

    /**
     * @param ?string $tmpIndex Previous file in the committed removal or failure
     * @param ?HilosUpload $row Membership after applying the change
     */
    public function observeRemoval(?string $tmpIndex, ?HilosUpload $row): void
    {
        if ($tmpIndex !== null && ($tmpIndex === $this->observedTmpIndex || $tmpIndex === $this->declaration)) {
            $this->removedTmpIndex = $tmpIndex;
            $this->declarationRow = $row?->phase === UploadPhase::FAILED && $row->staleSince() === null
                ? WeakReference::create($row->getState()) : null;
        }
    }

    /**
     * @param ?HilosUpload $upload Current replicated declaration at the application of a change or at demand
     * @param bool $membership Whether a Create or snapshot published this membership, possibly reusing its PHP object
     */
    public function observeRow(?HilosUpload $upload, bool $membership = false): void
    {
        if ($membership && $upload?->tmpIndex !== $this->observedTmpIndex) {
            $this->declarationRow = null;
        }
        if ($upload?->tmpIndex === null || $upload->staleSince() !== null) {
            return;
        }
        if ($upload->phase->isReceiving()) {
            if ($membership && $this->observedTmpIndex !== null && $this->observedTmpIndex !== $upload->tmpIndex) {
                $this->removedTmpIndex = $this->observedTmpIndex;
            }
            $this->observedTmpIndex = $upload->tmpIndex;
            $this->declarationRow = WeakReference::create($upload->getState());
        }
        if ($this->requestId === null && $this->declaration === null && $upload->tmpIndex !== $this->previous
            && $upload->getState() !== $this->previousRow?->get()) {
            $this->declaration = $upload->tmpIndex;
        }
        if ($upload->tmpIndex === $this->ownerTmpIndex && $upload->phase->isReceiving()) {
            $this->declaration ??= $upload->tmpIndex;
        }
    }

    /** @return ?string File known or seen before Cancel, for comparison when Init identifies this declaration */
    public function fileBeforeCancel(): ?string
    {
        $observed = $this->observedTmpIndex;
        if ($observed === $this->previous || $observed === $this->intervening?->ownerTmpIndex || $observed === $this->intervening?->declaration) {
            $observed = null;
        }
        return $this->ownerTmpIndex ?? $this->declaration ?? $observed;
    }

    /** @return bool Whether the observed file of this opening has actually left its membership */
    public function lostFile(): bool
    {
        return $this->removedTmpIndex !== null && $this->removedTmpIndex === ($this->ownerTmpIndex ?? $this->declaration);
    }

    /**
     * @param ?UploadMemoryOpening $current Opening now visible at the socket
     * @return ?bool True for an active successor, false for a known old file, null while the execution order is unresolved
     */
    public function follows(?UploadMemoryOpening $current): ?bool
    {
        if ($this->retired) {
            return false;
        }
        if ($this->intervening === null || $current === $this) {
            return true;
        }
        $current ??= $this->intervening;
        if ($this->ownerTmpIndex === null || $this->lostFile() || $current->previous === $this->ownerTmpIndex) {
            return false;
        }
        if ($current->matchesSender($this->sender?->get()) && $current->lostFile() && $this->hasSuccessorCreate()) {
            return true;
        }
        return null;
    }

    /** @param HilosUpload $row Fresh failed row whose temporary file has already been removed */
    public function matchesFailedRow(HilosUpload $row): bool
    {
        if ($this->requestId !== null) {
            return $this->declaration !== null && $this->declaration === $this->observedTmpIndex
                && $this->declarationRow?->get() === $row->getState();
        }
        return $this->previousRow?->get() !== $row->getState() && ($this->previous === null || $this->declaration !== null);
    }

    /** @param ?PeerNodeSession $sender Exact destination bound by a grant before the first addressed status */
    public function noteDestination(?PeerNodeSession $sender): void
    {
        if (!$this->hasIssuer) {
            $this->issuerNode = $sender?->nodeId;
        }
        $this->hasDestination = true;
    }

    /** @param ?PeerNodeSession $sender Peer that delivered READY or the agent's result, absent on the worker path */
    public function noteIssuer(?PeerNodeSession $sender): void
    {
        $this->hasIssuer = true;
        $this->issuerNode = $sender?->nodeId;
        $this->sender = $sender === null ? null : WeakReference::create($sender);
    }

    /** @param ?PeerNodeSession $sender Live route whose terminal may be checked against this issuer's declaration */
    public function matchesIssuerNode(?PeerNodeSession $sender): bool
    {
        return $this->issuerNode === $sender?->nodeId;
    }

    /** @return bool Whether the addressed Init agrees with the READY already delivered for this candidate */
    public function matchesReady(UploadMemoryReady $ready): bool
    {
        $sender = $ready->sender?->get();
        return ($ready->tmpIndex === null || $ready->tmpIndex === $this->ownerTmpIndex)
            && ($ready->sender === null || $sender !== null) && $this->matchesSender($sender);
    }

    /** @param ?PeerNodeSession $sender Exact peer that delivered the terminal, absent on the worker path */
    public function matchesSender(?PeerNodeSession $sender): bool
    {
        return $this->sender === null ? $sender === null : $sender !== null && $this->sender->get() === $sender;
    }
}

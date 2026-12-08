<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Closure;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Core\Exception\LogicException;
use Hilos\Files\Upload\DTO\UploadStateSignalData;
use WeakMap;
use Hilos\Socket\WebSocket\Exception\InvalidFrameException;

/**
 * Metadata admission for one socket's incomplete and fragmented binary message.
 *
 * The WS parser retains the bytes; this object retains only their pool obligations. Once a
 * signature is known, the entire physical frame is admitted before waiting for its tail.
 * Cancel may then release unused permission without forgetting the input already in flight.
 * Hilos::$rt->hilosUploads is replicated progress, not this process-private parser state
 * (docs/agents/framework-first.md and docs/agents/runtime/rt-context.md).
 */
final class UploadMemoryInput
{
    /** @var array<string, UploadMemoryInputPermission> Granted uploads of this socket */
    private array $permissions = [];

    /** @var array<string, UploadMemoryOpening> Recent uses of file ids on this socket */
    private array $seenFiles = [];

    /** @var array<string, UploadMemoryOpening> Current file openings with an outstanding untracked successor */
    private array $awaitingUntracked = [];

    /** @var array<string, UploadMemoryOpening> Successful tracked declarations still owed their first credit request */
    private array $awaitingCredit = [];

    /** @var array<string, UploadMemoryOpening> Openings owned by the bounded set of current demands */
    private array $claimedFiles = [];

    /** @var array<string, UploadMemoryCancel> Outstanding Cancel evidence on this socket, bounded independently of Init */
    private array $cancels = [];

    private bool $forgotFileHistory = false;

    /** @var WeakMap<UploadStateSignalData, bool> Only local notifications still held in dispatch */
    private readonly WeakMap $terminalNotices;

    private ?UploadMemoryInputPermission $messagePermission = null;

    private ?string $messageUploadId = null;

    private int $messageRawBytes = 0;

    /** @var list<string> Pending physical-frame portions of the current logical message */
    private array $receiptIds = [];

    /**
     * @param UploadMemoryPool $pool The daemon's sole ledger, never a per-socket pool
     * @param string $acceptKey Identity of the real socket
     * @throws LogicException When the socket identity is empty
     */
    public function __construct(private readonly UploadMemoryPool $pool, private readonly string $acceptKey)
    {
        $this->terminalNotices = new WeakMap();
        if ($acceptKey === '') {
            throw new LogicException('Upload memory input needs a socket identity');
        }
    }

    /**
     * @param string $file Browser file id in an opening or a credit request
     * @param bool $demand Whether a new demand claims this declaration
     * @return UploadMemoryOpening Socket-local lifetime for this use of the file id
     */
    public function observeOpening(string $file, bool $demand): UploadMemoryOpening
    {
        $opening = $this->opening($file);
        if (!$demand || $opening === null || ($opening->requestId === null && $opening->claimed) || $opening->terminal !== null) {
            $opening = $this->beginOpening($this->prepareOpening($file));
        }
        $opening->claimed = $demand;
        if ($demand) {
            unset($this->awaitingCredit[$file]);
            $this->claimedFiles[$file] = $opening;
        }
        return $opening;
    }

    /**
     * @param string $file Browser file id
     * @return ?UploadMemoryOpening Current use of this id while its work or recent history is retained
     */
    public function opening(string $file): ?UploadMemoryOpening
    {
        return $this->awaitingCredit[$file] ?? $this->claimedFiles[$file] ?? $this->awaitingUntracked[$file] ?? $this->seenFiles[$file] ?? null;
    }

    /**
     * An untracked refusal names no file. At capacity the next Init replaces the oldest
     * outstanding candidate. Finishing unrelated files only rotates their recent history.
     *
     * @param UploadMemoryOpening $next Untracked Init observed at its original socket
     * @return UploadMemoryOpening Current use of this file, retained while its successor waits
     */
    public function holdUntracked(UploadMemoryOpening $next): UploadMemoryOpening
    {
        $file = $next->file;
        $current = $this->opening($file) ?? $this->observeOpening($file, false);
        $replaced = $this->awaitingUntracked[$file] ?? null;
        if ($replaced === null && count($this->awaitingUntracked) >= UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION) {
            $replaced = reset($this->awaitingUntracked);
        }
        if ($replaced !== null) {
            $this->forgetCancels($replaced->untracked);
            $replaced->untracked = null;
            unset($this->awaitingUntracked[$replaced->file]);
        }
        $current->untracked = $next;
        return $this->awaitingUntracked[$file] = $current;
    }

    /**
     * @param string $id Cancel request on this socket
     * @param string $file Local file id named by the action
     * @param list<UploadMemoryOpening> $openings The original candidates of this action
     */
    public function rememberCancel(string $id, string $file, array $openings): void
    {
        if ($openings !== [] && count($this->cancels) < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION) {
            $this->cancels[$id] ??= new UploadMemoryCancel($file, $openings);
        }
    }

    /** @return ?UploadMemoryCancel This action's original correlation, if admitted */
    public function cancelRequest(string $id): ?UploadMemoryCancel
    {
        return $this->cancels[$id] ?? null;
    }

    /** Consume one genuine outcome and return the opening if its original identity is already known. */
    public function observeCancelReply(string $id, bool $success, ?PeerNodeSession $sender): ?UploadMemoryOpening
    {
        $cancel = $this->cancels[$id] ?? null;
        if ($cancel === null || $cancel->answered) {
            return null;
        }
        if (!$success) {
            unset($this->cancels[$id]);
            return null;
        }
        $cancel->acknowledge($sender);
        $target = $cancel->identifies();
        if ($target !== null) {
            $target->awaitingCancelIdentity = $target->ownerTmpIndex === null;
        } elseif (!$cancel->hasCandidate()) {
            unset($this->cancels[$id]);
        }
        return $target;
    }

    /** @return ?UploadMemoryOpening An acknowledged action whose remaining target can now be identified */
    public function confirmedCancel(): ?UploadMemoryOpening
    {
        foreach ($this->cancels as $id => $cancel) {
            if (!$cancel->hasCandidate()) {
                unset($this->cancels[$id]);
                continue;
            }
            $opening = $cancel->identifies();
            if ($opening !== null) {
                $opening->awaitingCancelIdentity = $opening->ownerTmpIndex === null;
                if (!$opening->awaitingCancelIdentity) {
                    return $opening;
                }
            }
        }
        return null;
    }

    /** Release the ending target without turning eviction or an earlier success into an Init refusal. */
    public function forgetCancels(UploadMemoryOpening $opening, bool $refused = false): void
    {
        $opening->awaitingCancelIdentity = false;
        foreach ($this->cancels as $id => $cancel) {
            $cancel->forget($opening, $refused);
            if (!$cancel->hasCandidate()) {
                unset($this->cancels[$id]);
            }
        }
    }

    /** @param UploadMemoryOpening $opening Canceled file whose delayed READY or credit request may still reach this socket */
    public function rememberCanceled(UploadMemoryOpening $opening): void
    {
        $this->forgetCancels($opening);
        if ($this->awaitsFirstCredit($opening) || ($this->claimedFiles[$opening->file] ?? null) === $opening) {
            unset($this->awaitingCredit[$opening->file], $this->claimedFiles[$opening->file]);
            $this->remember($opening);
        } elseif ($this->opening($opening->file) === null) {
            $this->remember($opening);
        }
    }

    /**
     * @param UploadMemoryOpening $opening Tracked success whose file must outlive the recent history
     * @return bool Whether a live slot is available or the demand already owns this opening
     */
    public function canKeep(UploadMemoryOpening $opening): bool
    {
        return $opening->terminal !== null || $opening->claimed || isset($this->awaitingCredit[$opening->file])
            || count($this->awaitingCredit) < UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION;
    }

    /** @return bool Whether this exact installed declaration still occupies a pre-credit slot */
    public function awaitsFirstCredit(UploadMemoryOpening $opening): bool
    {
        return ($this->awaitingCredit[$opening->file] ?? null) === $opening;
    }

    /** @param UploadMemoryOpening $opening Successful declaration with room until the first request */
    public function keep(UploadMemoryOpening $opening): void
    {
        if (!$opening->claimed && $opening->terminal === null) {
            $this->awaitingCredit[$opening->file] = $opening;
        }
    }

    /**
     * @param string $file Browser file id
     * @param ?string $requestId Request whose Create distinguishes a tracked init
     * @param bool $replacesPending Whether an earlier init for this file still lacked a result
     * @return UploadMemoryOpening Candidate that may observe replication before the owner confirms the init
     */
    public function prepareOpening(string $file, ?string $requestId = null, bool $replacesPending = false): UploadMemoryOpening
    {
        $first = !$replacesPending && $this->opening($file) === null && !$this->forgotFileHistory;
        return new UploadMemoryOpening($this->acceptKey, $file, $first, $requestId);
    }

    /**
     * @param UploadMemoryOpening $opening New use that withdraws any terminal still queued for the previous one
     * @return UploadMemoryOpening The socket's current use of this id
     */
    public function beginOpening(UploadMemoryOpening $opening): UploadMemoryOpening
    {
        $file = $opening->file;
        $previous = $this->opening($file);
        if ($previous === $opening) {
            return $opening;
        }
        if ($previous !== null) {
            $previous->retired = true;
            $this->forgetCancels($previous);
            if ($previous->untracked !== null && $previous->untracked !== $opening) {
                $this->forgetCancels($previous->untracked);
            }
            $previous->untracked = null;
            $opening->reused = true;
        }
        foreach ($this->terminalNotices as $state => $live) {
            if ($state->clientUploadId === $file) {
                unset($this->terminalNotices[$state]);
            }
        }
        unset($this->awaitingUntracked[$file], $this->awaitingCredit[$file], $this->claimedFiles[$file]);
        return $this->remember($opening);
    }

    /** @param UploadMemoryOpening $opening Recent use retained for duplicate statuses and delayed replies */
    private function remember(UploadMemoryOpening $opening): UploadMemoryOpening
    {
        $file = $opening->file;
        unset($this->seenFiles[$file]);
        if (count($this->seenFiles) >= UploadsAgent::MAX_OPEN_UPLOADS_PER_CONNECTION) {
            $oldest = array_key_first($this->seenFiles);
            unset($this->seenFiles[$oldest]);
            $this->forgotFileHistory = true;
        }
        return $this->seenFiles[$file] = $opening;
    }

    /**
     * @param UploadStateSignalData $state Terminal belonging to an already settled demand
     * @return Closure(): bool Live through the final socket write or the next opening of this file
     */
    public function observeTerminal(UploadStateSignalData $state): Closure
    {
        $opening = $this->opening($state->clientUploadId) ?? $this->observeOpening($state->clientUploadId, false);
        $this->endOpening($opening, $state->phase ?? 'gone');
        $this->terminalNotices[$state] = true;
        return fn (): bool => isset($this->terminalNotices[$state]);
    }

    /** Release the current declaration's live slots once its terminal is known. */
    public function endOpening(UploadMemoryOpening $opening, string $phase): void
    {
        $opening->terminal = $phase;
        $opening->recheckingInstalled = false;
        $this->forgetCancels($opening);
        unset($this->awaitingCredit[$opening->file], $this->claimedFiles[$opening->file]);
        $this->remember($opening);
    }

    /**
     * Remember the incarnation only after the master has published its grant.
     * Repeated and later windows of that incarnation keep the admitted file offset.
     *
     * @param UploadMemoryReservation $reservation Published permission for this socket
     * @param ?UploadMemoryCreditDemand $source Issuing demand for browser input
     * @throws LogicException When the grant belongs to another socket or has not been published
     */
    public function allow(UploadMemoryReservation $reservation, ?UploadMemoryCreditDemand $source = null): void
    {
        if ($reservation->acceptKey !== $this->acceptKey || $reservation->sendUpToBytes === null) {
            throw new LogicException('Upload memory input needs its own published grant');
        }
        $permission = $this->permissions[$reservation->clientUploadId] ?? null;
        if ($permission === null || $permission->requestId !== $reservation->requestId) {
            $this->permissions[$reservation->clientUploadId] = new UploadMemoryInputPermission(
                $reservation->requestId,
                $reservation->offsetBytes,
                $source,
            );
        }
    }

    /**
     * @param UploadMemoryReservation $reservation Published boundary waiting for its socket write
     * @return bool Whether the socket still holds the permission that issued the boundary
     */
    public function permits(UploadMemoryReservation $reservation): bool
    {
        return ($this->permissions[$reservation->clientUploadId] ?? null)?->requestId === $reservation->requestId;
    }

    /**
     * Inspect at most the signature prefix, before the parser keeps an incomplete frame.
     * The length includes earlier fragments and this physical frame's declared payload.
     * Re-observing the same incomplete frame creates no second receipt or offset advance.
     * Malformed/non-upload signatures retain their existing binary semantics.
     *
     * @param string $prefix Available, unmasked prefix of the whole logical message
     * @param int $messageBytes Payload length through the current physical frame
     * @throws InvalidFrameException When signed raw bytes lack contiguous published permission
     * @throws LogicException When the pool identity sequence is exhausted
     */
    public function observe(string $prefix, int $messageBytes): void
    {
        $frame = UploadFrame::parse($prefix);
        if ($frame === null) {
            return;
        }
        $permission = $this->permissions[$frame->clientUploadId] ?? null;
        if ($this->messageUploadId === null) {
            $this->messageUploadId = $frame->clientUploadId;
            $this->messagePermission = $permission;
        }
        $rawBytes = $messageBytes - strlen($frame->clientUploadId) - 1;
        if ($rawBytes <= $this->messageRawBytes) {
            return;
        }
        if ($permission === null || $permission !== $this->messagePermission || $frame->clientUploadId !== $this->messageUploadId) {
            throw new InvalidFrameException('Upload frame has no current memory permission');
        }
        $byteCount = $rawBytes - $this->messageRawBytes;
        if ($byteCount > $this->pool->getAvailableBytes($permission->requestId, $permission->offsetBytes)) {
            throw new InvalidFrameException('Upload frame exceeds its memory permission');
        }
        $receipt = $this->pool->acceptPending($permission->requestId, $permission->offsetBytes, $byteCount);
        if ($receipt === null) {
            throw new InvalidFrameException('Upload frame memory permission has expired');
        }
        $permission->offsetBytes += $byteCount;
        $this->messageRawBytes = $rawBytes;
        $this->receiptIds[] = $receipt->id;
    }

    /**
     * Transfer the complete logical message to the master's queued-frame receipt tracking.
     *
     * @return ?UploadMemoryReceipt One pending receipt, or null for unsigned/empty raw input
     * @throws LogicException When a pending part was settled or assigned before message completion
     */
    public function finishMessage(): ?UploadMemoryReceipt
    {
        $receipt = $this->pool->coalescePending($this->receiptIds, $this->messagePermission?->source);
        $this->resetMessage();

        return $receipt;
    }

    /** Call only after the WS parser has removed the current raw input from its buffers. */
    public function discardMessage(): void
    {
        foreach ($this->receiptIds as $receiptId) {
            $this->pool->discardPending($receiptId);
        }
        $this->resetMessage();
    }

    /**
     * Cancel keeps the admitted incomplete frame until it is delivered or actually deleted.
     *
     * @param string $clientUploadId Socket-local upload to stop
     * @throws LogicException When an internal unused-capacity invariant is broken
     */
    public function cancel(string $clientUploadId): void
    {
        $this->pool->cancel($this->acceptKey, $clientUploadId);
        unset($this->permissions[$clientUploadId]);
        $opening = $this->claimedFiles[$clientUploadId] ?? null;
        if ($opening !== null && !$opening->recheckingInstalled) {
            if ($opening->ownerTmpIndex !== null) {
                $this->forgetCancels($opening);
            }
            $this->remember($opening);
            unset($this->claimedFiles[$clientUploadId]);
        }
    }

    /**
     * Call after the parser clears its buffers; queued/assigned receipts stay with their owners.
     *
     * @throws LogicException When an internal unused-capacity invariant is broken
     */
    public function close(): void
    {
        $this->discardMessage();
        $this->pool->closeConnection($this->acceptKey);
        $this->permissions = [];
        $this->cancels = [];
        $this->seenFiles = [];
        $this->awaitingUntracked = [];
        $this->awaitingCredit = [];
        $this->claimedFiles = [];
    }

    private function resetMessage(): void
    {
        $this->messagePermission = null;
        $this->messageUploadId = null;
        $this->messageRawBytes = 0;
        $this->receiptIds = [];
    }
}

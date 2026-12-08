<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadAcceptedDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadGrantedDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReleaseDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReserveDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerPackedUpload;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerUploadStream;
use Hilos\Core\Exception\LogicException;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use WeakReference;

/**
 * One node session's metadata over the master's existing pool, never a second pool.
 * Private to this process/session lifetime (framework-first.md and rt-context.md);
 * the replicated upload FSM and its truth source remain unchanged.
 */
final class UploadMemoryPeer
{
    private const string WINDOW_ID_SEPARATOR = ':window:';

    /** @var array<string, UploadMemoryPeerWindow> Receiver windows with unused capacity or a pending grant */
    private array $incoming = [];

    /** @var array<string, UploadMemoryPeerWindow> Only requests still waiting for receiver capacity */
    private array $waitingIncoming = [];

    /** @var array<string, UploadMemoryPeerGrant> Requests originated on this session */
    private array $outgoing = [];

    /** @var array<string, UploadMemoryPeerReceipt> Duplicate metadata for unsettled receiver portions only */
    private array $received = [];

    /** @var array<string, UploadMemoryPeerTransfer> Source debts awaiting acceptance and raw-reference deletion */
    private array $transfers = [];

    private readonly UploadMemoryPeerSequence $incomingSequence;

    private readonly UploadMemoryPeerSequence $receivedSequence;

    /** Physical replay ownership can outlast the session's logical close. */
    private readonly PeerUploadStream $stream;
    private int $sequence = 0;
    private ?UploadMemoryPeerGrant $cancelAfterGrant = null;
    private bool $waitingForRequest = false;

    private bool $closed = false;

    /**
     * @param UploadMemoryPool $pool The master's sole raw-byte ledger
     * @param PeerNodeSession $session Node generation that owns the windows
     * @param string $channel Master boot plus session generation and recipient
     * @param string $nodeId Recipient node identity
     */
    public function __construct(
        private readonly UploadMemoryPool $pool,
        public readonly PeerNodeSession $session,
        public readonly string $channel,
        public readonly string $nodeId,
    ) {
        $this->stream = $session->uploadStream();
        $this->incomingSequence = new UploadMemoryPeerSequence(self::WINDOW_ID_SEPARATOR, true);
        $this->receivedSequence = new UploadMemoryPeerSequence(':', false);
    }

    /** @return bool Whether new windows may still be acquired on this incarnation */
    public function isOpen(): bool
    {
        return !$this->closed && $this->session->acceptsUploads();
    }

    /** @return bool Whether the ended session has no source payload obligations left */
    public function canForget(): bool
    {
        return $this->closed && $this->transfers === [];
    }

    /** @return int Incoming capacity waits plus outgoing requests awaiting a grant, without received worker debts */
    public function pendingReservations(): int
    {
        $waiting = count($this->waitingIncoming);
        foreach ($this->outgoing as $grant) {
            if (!$grant->canceled && $grant->bytes === null) {
                $waiting++;
            }
        }

        return $waiting;
    }

    /** @return bool Whether a fresh acquisition can begin before either node holds capacity */
    public function canRequest(): bool
    {
        if (count($this->outgoing) < PeerUploadStream::RESERVE_WINDOW && $this->stream->canReserve()) {
            return true;
        }
        $this->waitingForRequest = true;
        return false;
    }

    /** @return bool Whether a release or a receipt (even on a replay) reopened a reservation wait */
    public function canResumeReservations(): bool
    {
        return $this->stream->canReserve() && ($this->cancelAfterGrant !== null
            || ($this->waitingForRequest && count($this->outgoing) < PeerUploadStream::RESERVE_WINDOW));
    }

    /**
     * @param int $bytes Full remaining demand or the lower node's existing hold
     * @return ?UploadMemoryPeerGrant Metadata to wait on, or null until a reverse upload receipt frees a slot
     * @throws PeerTransportException When the original session cannot accept a new acquisition
     */
    public function request(int $bytes): ?UploadMemoryPeerGrant
    {
        if (!$this->isOpen() || $this->sequence === PHP_INT_MAX) {
            throw new PeerTransportException('Upload acquisition has no live peer generation');
        }
        if (!$this->canRequest()) {
            return null;
        }
        if ($this->cancelAfterGrant !== null) {
            $this->release($this->cancelAfterGrant, 0);
        }
        $id = $this->channel . self::WINDOW_ID_SEPARATOR . ($this->sequence + 1);
        $this->stream->send(new PeerUploadReserveDTO($id, $bytes));
        ++$this->sequence;
        $grant = new UploadMemoryPeerGrant($id, $bytes);
        $this->outgoing[$id] = $grant;

        return $grant;
    }

    /**
     * @param PeerDTO $frame One of the four established-session upload control frames
     * @throws PeerTransportException When a live duplicate changes its metadata or a new ID breaks the ordered stream
     * @throws LogicException When a pool invariant is broken
     */
    public function receive(PeerDTO $frame): void
    {
        if ($this->closed) {
            return;
        }
        if ($frame instanceof PeerUploadReserveDTO) {
            $window = $this->incoming[$frame->reservationId] ?? null;
            if ($window === null) {
                if ($this->incomingSequence->hasPassed($frame->reservationId)) {
                    return;
                }
                // request() increments and queues synchronously; the session upload stream includes every reserve.
                $this->incomingSequence->advance($frame->reservationId);
                $window = $this->incoming[$frame->reservationId] = new UploadMemoryPeerWindow($frame->bytes, $this->session);
            }
            if ($window->requestedBytes !== $frame->bytes) {
                throw new PeerTransportException('Repeated peer reservation changed its byte count');
            }
            if ($window->reservation === null && !$window->canceled) {
                $this->waitingIncoming[$frame->reservationId] = $window;
            }
            if ($window->reservation !== null && !$window->canceled) {
                $this->stream->send(new PeerUploadGrantedDTO($frame->reservationId, $window->reservation->remainingBytes));
            }
            $this->wake();
        } elseif ($frame instanceof PeerUploadGrantedDTO) {
            $grant = $this->outgoing[$frame->reservationId] ?? null;
            if ($grant === null) {
                return;
            }
            if ($frame->bytes > $grant->requestedBytes || ($grant->bytes !== null && $grant->bytes !== $frame->bytes)) {
                throw new PeerTransportException('Peer grant contradicts its original window');
            }
            if ($grant->bytes === null) {
                $grant->bytes = $frame->bytes;
                $grant->remainingBytes = $frame->bytes;
            }
            if ($grant->canceled) {
                $this->release($grant, 0);
            }
        } elseif ($frame instanceof PeerUploadReleaseDTO) {
            $window = $this->incoming[$frame->reservationId] ?? null;
            if ($window === null) {
                return;
            }
            if ($window->reservation !== null) {
                if ($frame->remainingBytes > $window->reservation->byteCount) {
                    throw new PeerTransportException('Unused peer release exceeds its original grant');
                }
                $this->pool->releaseUnused($window->reservation->id, $frame->remainingBytes);
            }
            if ($frame->remainingBytes === 0) {
                $window->canceled = true;
                unset($this->waitingIncoming[$frame->reservationId], $this->incoming[$frame->reservationId]);
                $this->pool->cancel($this->channel, $frame->reservationId);
            }
        } elseif ($frame instanceof PeerUploadAcceptedDTO) {
            $transfer = $this->transfers[$frame->receiptId] ?? null;
            if ($transfer !== null && !$transfer->accepted) {
                $transfer->accepted = true;
                if ($transfer->file !== null) {
                    $this->session->sentUploadFiles->finish($transfer->file);
                }
            }
        }
    }

    /**
     * @param UploadMemoryPeerGrant $grant Request owned by this exact channel
     * @param int $remainingBytes Absolute unused capacity to retain
     * @throws PeerTransportException When a release exceeds the unused grant
     */
    public function release(UploadMemoryPeerGrant $grant, int $remainingBytes): void
    {
        if ($grant->canceled && $remainingBytes === 0 && !isset($this->outgoing[$grant->id])) {
            return;
        }
        if (($this->outgoing[$grant->id] ?? null) !== $grant || $remainingBytes < 0
            || $remainingBytes > $grant->remainingBytes) {
            throw new PeerTransportException('Invalid unused peer reservation release');
        }
        if ($remainingBytes > 0 && $remainingBytes === $grant->remainingBytes) {
            return;
        }
        $grant->remainingBytes = $remainingBytes;
        $grant->canceled = $remainingBytes === 0;
        if ($this->isOpen()) {
            // The final unanswered reserve must still earn a reverse receipt when the remote pool reopens.
            // Cancellation gives up the local hold now. The real grant returns here to release its remote hold.
            if ($grant->bytes === null && !$this->stream->canReserve()
                && $grant->id === $this->channel . self::WINDOW_ID_SEPARATOR . $this->sequence) {
                $this->cancelAfterGrant = $grant;
                return;
            }
            $this->stream->send(new PeerUploadReleaseDTO($grant->id, $remainingBytes));
        }
        if ($grant === $this->cancelAfterGrant) {
            $this->cancelAfterGrant = null;
        }
        if ($grant->canceled) {
            // Even cancellation before a grant is ordered after its reserve on this session.
            unset($this->outgoing[$grant->id]);
        }
    }

    /**
     * @param UploadMemoryReservationData $envelope Receiver window and sender portion identity
     * @param int $bytes Actual decoded signed frame's raw bytes
     * @param ?string $file File served by the uploads agent, when applicable
     * @return ?UploadMemoryReceipt Received debt, or null for an exact duplicate of an unsettled portion
     * @throws PeerTransportException When the portion is not covered by this session's unused grant
     * @throws LogicException When the pool conservation invariant is broken
     */
    public function accept(UploadMemoryReservationData $envelope, int $bytes, ?string $file = null): ?UploadMemoryReceipt
    {
        $previous = $this->received[$envelope->receiptId] ?? null;
        if ($previous !== null) {
            if ($previous->envelope->toArray() !== $envelope->toArray() || $bytes !== $envelope->bytes) {
                throw new PeerTransportException('Repeated peer receipt changed its portion');
            }
            return null;
        }
        if ($this->receivedSequence->hasPassed($envelope->receiptId)) {
            // No old ack is invented for an unknown identity in a gap of the pool's sequence.
            throw new PeerTransportException('Peer upload portion identity has already retired');
        }
        $window = $this->incoming[$envelope->reservationId] ?? null;
        if ($this->closed || $window === null || $window->canceled || $window->reservation === null || $bytes !== $envelope->bytes
            || $bytes > $this->pool->getAvailableBytes($window->reservation->requestId, $window->receivedBytes)) {
            throw new PeerTransportException('Peer upload portion has no matching unused reservation');
        }
        // sendPeerSignal() always splitPending()s immediately before FIFO enqueue, including parked frames.
        // Only those freshly minted portions advance this stream, never the older input/coalesced IDs.
        $this->receivedSequence->advance($envelope->receiptId);
        $receipt = $this->pool->acceptPending($window->reservation->requestId, $window->receivedBytes, $bytes);
        if ($receipt === null) {
            throw new PeerTransportException('Peer upload reservation expired before acceptance');
        }
        $window->receivedBytes += $bytes;
        $this->received[$envelope->receiptId] = new UploadMemoryPeerReceipt($envelope, $receipt->id, $file);
        if ($file !== null) {
            $this->session->receivedUploadFiles->begin($file);
        }

        return $receipt;
    }

    /**
     * @param string $reservationId Grant which just accepted this portion
     * @param string $file Key identified by the signed portion
     * @return UploadMemoryPeerWindow Original grant kept through the receiving worker's admission
     * @throws LogicException When a grant receives portions of different files
     */
    public function fileWindow(string $reservationId, string $file): UploadMemoryPeerWindow
    {
        $window = $this->incoming[$reservationId];
        $window->bindFile($file);
        return $window;
    }

    /**
     * @param WebSocketFrameBinarySignalDTO $frame Original admitted logical frame
     * @param PeerSignalDTO|PeerPackedUpload $portion Reserved signal or its preflighted bytes
     * @param ?string $file File served by the uploads agent, when applicable
     * @throws PeerTransportException When the portion cannot be encoded
     * @throws LogicException When a portion cannot bind to this exact peer generation
     */
    public function sendPortion(WebSocketFrameBinarySignalDTO $frame, PeerSignalDTO|PeerPackedUpload $portion, ?string $file = null): void
    {
        $packed = $portion instanceof PeerPackedUpload ? $portion : PeerPackedUpload::pack($portion);
        $receiptId = $packed->receiptId;
        if ($receiptId === null || $this->pool->assign($receiptId, $this->channel) === null) {
            throw new LogicException('Upload portion cannot enter this peer generation');
        }
        $transfer = $this->transfers[$receiptId] = new UploadMemoryPeerTransfer(WeakReference::create($frame), $file);
        $transfer->position = $this->stream->sendPacked($packed, $transfer->recordWrite(...));
        if ($file !== null) {
            $this->session->sentUploadFiles->begin($file);
        }
    }

    /** Called outside raw dispatch scopes, after actual transport removal and raw reference deletion. */
    public function afterDispatch(): void
    {
        foreach ($this->transfers as $receiptId => $transfer) {
            if (($transfer->accepted || $this->closed) && $transfer->frame->get() === null
                && !$this->stream->retains($transfer->position) && $transfer->isDrained()) {
                $this->pool->settle($receiptId, $this->channel);
                unset($this->transfers[$receiptId]);
            }
        }
        foreach ($this->received as $receiptId => $received) {
            if (!$this->pool->hasReceipt($received->receiptId)) {
                unset($this->received[$receiptId]);
                if ($received->file !== null) {
                    $this->session->receivedUploadFiles->finish($received->file);
                }
            }
        }
    }

    /**
     * A capacity/settings/link fact wakes metadata waiters without polling or resending requests.
     *
     * @throws LogicException When an internal receiver hold is inconsistent
     * @throws PeerTransportException When a receiver grant is invalid
     */
    public function wake(): void
    {
        if (!$this->isOpen()) {
            return;
        }
        if ($this->stream->canReserve()) {
            $this->waitingForRequest = false;
            if ($this->cancelAfterGrant !== null) {
                $this->release($this->cancelAfterGrant, 0);
            }
        }
        foreach ($this->waitingIncoming as $id => $window) {
            if ($window->canceled || $window->reservation !== null) {
                continue;
            }
            $held = $this->pool->hold($this->channel, $id, $window->requestedBytes);
            if ($held === null) {
                continue;
            }
            $window->reservation = $this->pool->publish($held->id);
            $window->observeGrant();
            unset($this->waitingIncoming[$id]);
            $this->stream->send(new PeerUploadGrantedDTO($id, $held->byteCount));
        }
    }

    /**
     * Release unused windows on session end. Physical writer copies and worker receipts settle independently.
     *
     * @throws LogicException When unused capacity is inconsistent
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->cancelAfterGrant = null;
        $this->waitingForRequest = false;
        $this->waitingIncoming = [];
        foreach ($this->outgoing as $grant) {
            $grant->canceled = true;
        }
        $this->incoming = [];
        $this->outgoing = [];
        $this->received = [];
        $this->pool->closeConnection($this->channel);
    }
}

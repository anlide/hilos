<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Socket\Transport\SocketTransportInterface;
use InvalidArgumentException;

/** One peer link's socket handle and transport. Its buffers belong to the incoming direction. */
final class ScriptedPeerTransport implements SocketTransportInterface
{
    /** @var list<string> Complete lines consumed by this reader */
    public private(set) array $deliveredFrames = [];
    public private(set) int $movedBytes = 0;
    public private(set) bool $vanished = false;
    /** @var ?Closure(string): void Observer of one nonempty transport read */
    public ?Closure $onReadBatch = null;
    /** @var ?Closure(string): void Network journal observing complete lines while this end has a peer link */
    public ?Closure $onFrameRead = null;

    /** @var ?Closure(): void Bound link's readiness notification */
    private ?Closure $wake = null;
    private bool $handshakePending;
    private bool $waitingForWrite = false;
    private string $readable = '';
    private ?string $held = null;
    private string $writeFragment = '';
    private string $readFragment = '';
    private int $writtenFrames = 0;
    private ?int $cutAtFrame = null;
    private ?string $cutFrameType = null;

    /**
     * @param ScriptedPeerPipe $pipe Connection shared with the other end
     * @param string $nodeId Node that owns this handle
     * @param string $peerNodeId Node identified by the peer certificate
     * @param int $capacityBytes Maximum unread bytes at this end
     * @param bool $delayTls Whether this end waits for manual TLS completion
     */
    public function __construct(
        private readonly ScriptedPeerPipe $pipe,
        private readonly string $nodeId,
        private readonly string $peerNodeId,
        private readonly int $capacityBytes,
        bool $delayTls = false,
    ) {
        $this->handshakePending = $delayTls;
    }

    /**
     * @internal Used by the journal and type-triggered cuts.
     * @param string $line One complete line without its LF
     * @return ?string Wire type from the envelope, or null if the line has no string type
     */
    public static function frameType(string $line): ?string
    {
        $envelope = json_decode($line, true);
        $type = is_array($envelope) ? ($envelope[PeerDTO::TYPE] ?? null) : null;
        return is_string($type) ? $type : null;
    }

    /**
     * @param EventLoop $loop Loop serving the two pipe ends
     * @param Closure(): void $wake One-shot readiness of the bound peer link
     */
    public function attachEventLoop(EventLoop $loop, Closure $wake): void
    {
        $this->wake = $wake;
    }

    /** Release both notifications at detach. */
    public function detachEventLoop(): void
    {
        $this->wake = null;
    }

    /**
     * @param int $length Most bytes to consume in this read
     * @return string Readable prefix, empty when waiting or drained
     */
    public function read(int $length): string
    {
        if ($this->handshakePending) {
            return '';
        }
        $bytes = substr($this->readable, 0, $length);
        $this->readable = substr($this->readable, strlen($bytes));
        $this->movedBytes += strlen($bytes);
        if ($bytes !== '') {
            $this->onReadBatch?->__invoke($bytes);
            $sender = $this->pipe->receiverFor($this->nodeId);
            if ($sender->waitingForWrite) {
                $sender->waitingForWrite = false;
                $sender->wake?->__invoke();
            }
        }

        $start = 0;
        while (($lf = strpos($bytes, "\n", $start)) !== false) {
            $line = $this->readFragment . substr($bytes, $start, $lf - $start);
            $this->deliveredFrames[] = $line;
            $this->readFragment = '';
            $this->onFrameRead?->__invoke($line);
            $start = $lf + 1;
        }
        $this->readFragment .= substr($bytes, $start);
        return $bytes;
    }

    /**
     * @param string $data Bytes offered to the far end
     * @return int Bytes accepted, zero while TLS is pending or the pipe is full
     */
    public function write(string $data): int
    {
        if ($this->handshakePending) {
            return 0;
        }
        if ($this->vanished) {
            return strlen($data);
        }
        $written = $this->pipe->receiverFor($this->nodeId)->receive($data);
        $this->waitingForWrite = $written < strlen($data);
        return $written;
    }

    /** @internal Discard the incoming stream when this handle's owner disappears. */
    public function vanish(): void
    {
        $this->vanished = true;
        $this->readable = '';
        $this->discardHeld();
    }

    /** Only a live handle signals its closure to the peer. */
    public function close(): void
    {
        if (!$this->vanished) {
            $this->pipe->cut();
        }
    }

    /** @return bool Whether this reader has drained a cut connection */
    public function isEndOfStream(): bool
    {
        return $this->pipe->isCut() && $this->readable === '';
    }

    /** @return bool Whether local TLS completion is still pending */
    public function needsHandshake(): bool
    {
        return $this->handshakePending;
    }

    /** @return int|bool True when ready, zero while pending, false if cut with nothing left to read */
    public function advanceHandshake(): int|bool
    {
        if (!$this->handshakePending) {
            return true;
        }
        return $this->isEndOfStream() ? false : 0;
    }

    /** Publishes local TLS readiness and wakes the bound link even with an empty input buffer. */
    public function completeHandshake(): void
    {
        if (!$this->handshakePending || $this->vanished || $this->isEndOfStream()) {
            return;
        }
        $this->handshakePending = false;
        $this->wake?->__invoke();
    }

    /** @return ?string Node ID vouched for by this end after TLS completion */
    public function verifiedPeerName(): ?string
    {
        return $this->handshakePending ? null : $this->peerNodeId;
    }

    /** @internal Keep subsequent writes in flight until release or cut. */
    public function holdIncoming(): void
    {
        $this->held ??= '';
    }

    /** @return ?string Bytes still held back from the local reader */
    public function heldInput(): ?string
    {
        return $this->held;
    }

    /** @internal Append held bytes behind any older readable bytes. */
    public function releaseIncoming(): void
    {
        if ($this->held !== null) {
            $this->readable .= $this->held;
            $this->held = null;
        }
    }

    /**
     * @internal Append one held line behind any older readable bytes and keep the others in flight.
     * @param ?string $frameType Wire type of the line to take ahead of the older ones, or null for the oldest
     * @return ?string That line without its LF, or null when no such complete line is held
     */
    public function releaseIncomingFrame(?string $frameType = null): ?string
    {
        $start = 0;
        while ($this->held !== null && ($lf = strpos($this->held, "\n", $start)) !== false) {
            $line = substr($this->held, $start, $lf - $start);
            if ($frameType === null || self::frameType($line) === $frameType) {
                $this->held = substr_replace($this->held, '', $start, $lf + 1 - $start);
                $this->readable .= $line . "\n";
                return $line;
            }
            $start = $lf + 1;
        }
        return null;
    }

    /** @internal A cut discards the bytes still in flight. */
    public function discardHeld(): void
    {
        $this->held = null;
    }

    /**
     * @internal
     * @param int $frames Absolute incoming frame number at which to cut
     */
    public function cutAfterFrame(int $frames): void
    {
        if ($frames <= $this->writtenFrames) {
            throw new InvalidArgumentException('The cut must name an incoming frame still to be written');
        }
        $this->cutAtFrame = $frames;
    }

    /**
     * @internal
     * @param string $frameType Wire type of the incoming frame at which to cut
     */
    public function cutOnFrameType(string $frameType): void
    {
        $this->cutFrameType = $frameType;
    }

    /**
     * @param string $data Far end's offered write
     * @return int Bounded prefix accepted, or the full length if a connection fault consumed the rest
     */
    private function receive(string $data): int
    {
        if ($this->vanished || $this->pipe->isCut()) {
            return strlen($data);
        }
        $available = $this->capacityBytes - strlen($this->readable);
        if ($this->held !== null) {
            $available -= strlen($this->held);
        }
        $bytes = substr($data, 0, $available);
        $start = 0;
        $frames = $this->writtenFrames;
        while (($lf = strpos($bytes, "\n", $start)) !== false) {
            $line = substr($bytes, $start, $lf - $start);
            if ($start === 0) {
                $line = $this->writeFragment . $line;
            }
            $start = $lf + 1;
            ++$frames;
            if (
                $frames === $this->cutAtFrame
                || ($this->cutFrameType !== null && self::frameType($line) === $this->cutFrameType)
            ) {
                $this->enqueue(substr($bytes, 0, $start));
                $this->writtenFrames = $frames;
                $this->writeFragment = '';
                $this->pipe->cut();
                return strlen($data);
            }
        }
        if ($start === 0) {
            $this->writeFragment .= $bytes;
        } else {
            $this->writeFragment = substr($bytes, $start);
        }
        $this->writtenFrames = $frames;
        $this->enqueue($bytes);
        return strlen($bytes);
    }

    /** @param string $bytes Bytes charged to capacity and traffic exactly once */
    private function enqueue(string $bytes): void
    {
        if ($this->held === null) {
            $this->readable .= $bytes;
            if ($bytes !== '' && !$this->handshakePending) {
                $this->wake?->__invoke();
            }
        } else {
            $this->held .= $bytes;
        }
        $this->movedBytes += strlen($bytes);
    }
}

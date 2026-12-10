<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Generator;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Socket\Exception\Base\MessageTooLongException;
use Hilos\Socket\JsonFrameCursor;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModePassDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeProgressDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeRefreezeDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeVerifyDTO;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Socket\Worker\WorkerDTO;
use SplQueue;

/** Worker framing over original native fragments, with no copy of an unread suffix. */
final class WorkerWindowInput
{
    public private(set) bool $deferred = false;
    /** @var SplQueue<string> Native reads not yet visited by the framing cursor */
    private readonly SplQueue $chunks;
    /** @var SplQueue<array{string, int, int}> Scanned ranges of the unfinished frame */
    private readonly SplQueue $prefix;
    private readonly JsonFrameCursor $cursor;
    private string $active = '';
    private int $queuedBytes = 0;
    private int $prefixBytes = 0;
    /** @var list<string> Extracted ranges of just the current frame */
    private array $parts = [];
    private ?string $lastPart = null;
    private ?string $extracted = null;
    private bool $extractedWindow = false;

    /** @param WorkerCircleWork $work Owner of the shared native IPC allowance */
    public function __construct(private readonly WorkerCircleWork $work)
    {
        $this->chunks = new SplQueue();
        $this->prefix = new SplQueue();
        $this->cursor = new JsonFrameCursor(
            member: WorkerDTO::TYPE,
            value: WorkerProtectedModeCircleDTO::MESSAGE_TYPE,
            reserveMarkedScan: static fn (int $bytes): ?int => $work->transportBudget()?->take($bytes),
            refundMarkedScan: static fn (int $bytes) => $work->transportBudget()?->refundUnusedBytes($bytes),
            reserveFromStart: true,
            additionalValues: [
                WorkerProtectedModePassDTO::MESSAGE_TYPE,
                WorkerProtectedModeProgressDTO::MESSAGE_TYPE,
                WorkerProtectedModeRefreezeDTO::MESSAGE_TYPE,
                WorkerProtectedModeVerifyDTO::MESSAGE_TYPE,
            ],
            reserveMarkedOperation: static fn (int $bytes): ?int => $work->reserveTransport($bytes) ? $bytes : null,
        );
    }

    /** @param string $chunk Original native input for this socket */
    public function append(string $chunk): void
    {
        $this->chunks->enqueue($chunk);
        $this->queuedBytes += strlen($chunk);
    }

    /** @return bool Whether the reader retains unconsumed input */
    public function hasBytes(): bool
    {
        return $this->extracted !== null || $this->queuedBytes > 0 || $this->cursor->consumed < strlen($this->active);
    }

    /**
     * @param int $maxUnreadBytes Unread JSON byte ceiling of the owning socket
     * @return ?string One frame ready for its DTO factory, possibly deferred until the next paid turn
     * @throws MessageTooLongException When the framing limit is exceeded
     * @throws InvalidArgumentException Never: cursor positions and reservation lengths are nonnegative
     */
    public function next(int $maxUnreadBytes): ?string
    {
        $this->deferred = false;
        if ($this->extracted === null) {
            while (!$this->cursor->complete($this->active, $this->queuedBytes + $this->prefixBytes, $maxUnreadBytes)) {
                if ($this->cursor->scanDeferred || (!$this->chunks->isEmpty() && !$this->work->reserveTransport(0))) {
                    $this->deferred = true;
                    return null;
                }
                if ($this->chunks->isEmpty()) {
                    return null;
                }
                $range = $this->cursor->retainMarkedPrefix($this->active);
                if ($range !== null) {
                    [$start, $length] = $range;
                    $this->prefix->enqueue([$this->active, $start, $length]);
                    $this->prefixBytes += $length;
                }
                $this->active = $this->chunks->dequeue();
                $this->queuedBytes -= strlen($this->active);
            }

            $this->extractedWindow = $this->cursor->scanNeedsReservation();
            $this->extracted = $this->extract();
            if ($this->extracted === null) {
                return null;
            }
        }

        if ($this->extractedWindow && !$this->reserveFrame(strlen($this->extracted))) {
            return null;
        }
        $message = $this->extracted;
        $this->extracted = null;

        return $message;
    }

    /** @return Generator<int, int> Release raw fragments after retirement revokes all parsing rights */
    public function retire(): Generator
    {
        $this->cursor->discardMarker();
        if ($this->extracted !== null) {
            yield from FreezePayloadRetirement::portions(strlen($this->extracted));
            $this->extracted = null;
        }
        if ($this->lastPart !== null) {
            yield from FreezePayloadRetirement::portions(strlen($this->lastPart));
            $this->lastPart = null;
        }
        while ($this->parts !== []) {
            yield from FreezePayloadRetirement::portions(strlen($this->parts[array_key_last($this->parts)]));
            array_pop($this->parts);
        }
        while (!$this->prefix->isEmpty()) {
            yield from FreezePayloadRetirement::portions($this->prefix->bottom()[2]);
            $this->prefix->dequeue();
        }
        yield from FreezePayloadRetirement::portions(strlen($this->active) - $this->cursor->consumed);
        $this->active = '';
        while (!$this->chunks->isEmpty()) {
            yield from FreezePayloadRetirement::portions(strlen($this->chunks->bottom()));
            $this->chunks->dequeue();
        }
    }

    /**
     * @param int $bytes Width of the complete frame
     * @return bool Whether its bounded extraction or decoding may start
     * @throws InvalidArgumentException Never: frame width cannot be negative
     */
    private function reserveFrame(int $bytes): bool
    {
        // Larger ordinary envelopes already paid for their scan. Native freeze envelopes are bounded.
        $this->deferred = !$this->work->reserveTransport($bytes <= WorkerProtectedModeCircleDTO::MAX_ENVELOPE_BYTES ? $bytes : 0);

        return !$this->deferred;
    }

    /**
     * @return ?string The current frame only, assembled from its individually reserved ranges
     * @throws InvalidArgumentException Never: cursor ranges have nonnegative lengths
     */
    private function extract(): ?string
    {
        [$offset, $length] = $this->cursor->completedRange();
        if ($this->prefixBytes === 0) {
            return !$this->extractedWindow || $this->reserveFrame($length) ? $this->cursor->take($this->active) : null;
        }
        $width = $this->prefixBytes + $length;
        $bounded = $this->extractedWindow && $width <= WorkerProtectedModeCircleDTO::MAX_ENVELOPE_BYTES;
        while (!$this->prefix->isEmpty()) {
            [$chunk, $start, $size] = $this->prefix->bottom();
            if (!$this->reserveFrame($bounded ? $size : 0)) {
                return null;
            }
            $this->parts[] = substr($chunk, $start, $size);
            $this->prefix->dequeue();
        }
        if ($this->lastPart === null) {
            if (!$this->reserveFrame($bounded ? $length : 0)) {
                return null;
            }
            $this->lastPart = substr($this->active, $offset, $length);
        }
        if ($bounded && !$this->reserveFrame($width)) {
            return null;
        }
        $this->parts[] = $this->lastPart;
        $message = implode($this->parts);
        $this->cursor->skip();
        $this->lastPart = null;
        $this->parts = [];
        $this->prefixBytes = 0;

        return $message;
    }
}

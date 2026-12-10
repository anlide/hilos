<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Generator;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use SplQueue;

/** Original IPC fragments once a freeze line needs its own physical turn. */
final class WorkerWindowOutput
{
    /** @var SplQueue<array{string|WorkerWindowFrame, bool}> Serialized lines with their local freeze accounting mark */
    private readonly SplQueue $chunks;
    private int $offset = 0;
    private int $piece = 0;
    private int $bytes = 0;

    /** @param string $ordinaryPrefix The existing writer's bytes preceding the first freeze line */
    public function __construct(string $ordinaryPrefix)
    {
        $this->chunks = new SplQueue();
        $this->append($ordinaryPrefix, false);
    }

    /**
     * @param string $bytes Original serialized fragment
     * @param bool $window Whether its physical offers share the freeze budget
     */
    public function append(string $bytes, bool $window): void
    {
        if ($bytes !== '') {
            $this->chunks->enqueue([$bytes, $window]);
            $this->bytes += strlen($bytes);
        }
    }

    /** @param string $bytes Replacement for the just-discarded head */
    public function prepend(string $bytes): void
    {
        $this->chunks->unshift([$bytes, false]);
        $this->bytes += strlen($bytes);
    }

    /** @param WorkerWindowFrame $line One shared line whose pieces must remain adjacent */
    public function appendFrame(WorkerWindowFrame $line): void
    {
        $this->chunks->enqueue([$line, true]);
        $this->bytes += $line->bytes;
    }

    /** @return int Bytes still owned by the writer */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /** @return int Unsupplied bytes of the current original fragment */
    public function headBytes(): int
    {
        return strlen($this->head()) - $this->offset;
    }

    /** @return bool Whether the current fragment belongs to a freeze window */
    public function isWindow(): bool
    {
        return $this->chunks->bottom()[1];
    }

    /** @return bool Whether offering the entire remaining head can reuse its original string */
    public function hasWholeHead(): bool
    {
        return $this->offset === 0;
    }

    /**
     * @param int $length Acknowledged or discarded bytes of the active fragment
     */
    public function consume(int $length): void
    {
        $this->offset += $length;
        $this->bytes -= $length;
        if ($this->headBytes() === 0) {
            $this->offset = 0;
            $line = $this->chunks->bottom()[0];
            if ($line instanceof WorkerWindowFrame && $line->piece(++$this->piece) !== null) {
                return;
            }
            $this->chunks->dequeue();
            $this->piece = 0;
        }
    }

    /**
     * @param int $length Bytes allowed to reach the original socket
     * @return string Only the authorized slice of the current fragment
     */
    public function prefix(int $length): string
    {
        $original = $this->head();
        return $this->offset === 0 && $length === strlen($original) ? $original : substr($original, $this->offset, $length);
    }

    /** @return Generator<int, int> Release of the revoked fragment without moving the next fragment */
    public function detachHead(): Generator
    {
        $length = $this->headBytes();
        [$original] = $this->chunks->dequeue();
        $this->offset = 0;
        $this->bytes -= $length;

        return self::releaseOriginal($original, $length);
    }

    /** @return string Active original bytes at the current position of the head line */
    private function head(): string
    {
        $line = $this->chunks->bottom()[0];
        return $line instanceof WorkerWindowFrame ? $line->piece($this->piece) : $line;
    }

    /** @return Generator<int, int> Release detached fragments on the original worker allowance */
    public function retire(): Generator
    {
        while ($this->bytes > 0) {
            yield from FreezePayloadRetirement::portions($this->headBytes());
            $this->consume($this->headBytes());
        }
    }

    /**
     * @param string $original Original storage retained until paid retirement
     * @param int $length Remaining logical bytes of that fragment
     * @return Generator<int, int> Paid release before dropping the original storage
     */
    private static function releaseOriginal(string $original, int $length): Generator
    {
        yield from FreezePayloadRetirement::portions($length);
        unset($original);
    }
}

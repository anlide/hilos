<?php

declare(strict_types=1);

namespace Hilos\Socket\Client;

use Generator;
use Hilos\Cluster\Peer\Topic\FreezeJsonWriter;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Socket\Worker\WorkerDTO;
use JsonException;

/** One prepared reassessment line shared by the original worker slots. */
final class WorkerWindowFrame
{
    /** @var list<string> Original pieces, including the final LF */
    private array $pieces = [];
    public private(set) int $bytes = 0;

    private function __construct()
    {
    }

    /** Releases the line's useful bytes after its last worker leaves. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->pieces);
    }

    /** @param WorkerCircleWork $work Owner of retirement once any use of this line shares its allowance */
    public function accountForRetirement(WorkerCircleWork $work): void
    {
        FreezePayloadRetirement::bind($this, $work->deferRelease);
    }

    /**
     * @param WorkerDTO $dto Reassessment rendered in the established worker wire format
     * @param WorkerCircleWork $work Owner of encoding and retirement
     * @return Generator<int, int, mixed, self> Paid preparation of each piece of the original line
     * @throws InvalidArgumentException Never: the fixed piece width is positive
     * @throws JsonException When the reassessment cannot be serialized
     */
    public static function prepare(WorkerDTO $dto, WorkerCircleWork $work): Generator
    {
        yield 0;
        $frame = new self();
        $frame->accountForRetirement($work);
        $writer = new FreezeJsonWriter($dto->toArray(), FreezePayloadRetirement::BYTES_PER_STEP);
        yield from $writer->collect($frame->append(...));
        yield strlen("\n");
        $frame->append("\n");
        return $frame;
    }

    /**
     * @param string $message Original line prepared outside the verification window, without the delimiter
     * @return self The same bytes retained with their delimiter for a possibly metered IPC turn
     */
    public static function fromSerialized(string $message): self
    {
        $frame = new self();
        $frame->append($message . "\n");
        return $frame;
    }

    /**
     * @param int $index Original piece selected by one physical writer
     * @return ?string Piece at that position, or null once the line drains
     */
    public function piece(int $index): ?string
    {
        return $this->pieces[$index] ?? null;
    }

    /** @param string $bytes Bounded encoder output */
    private function append(string $bytes): void
    {
        $this->pieces[] = $bytes;
        $this->bytes += strlen($bytes);
    }
}

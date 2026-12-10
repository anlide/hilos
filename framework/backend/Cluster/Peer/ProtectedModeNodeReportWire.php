<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\Topic\FreezeJsonWriter;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Core\Exception\InvalidArgumentException;
use JsonException;

/** Prepared pieces of one unnumbered JSON line shared by the exact working recipients. */
final class ProtectedModeNodeReportWire
{
    /** @var list<string> Bounded, immutable pieces after preparation, including the final LF */
    private array $pieces = [];
    private ?self $roster = null;

    public private(set) int $bytes = 0;

    /** @param Closure(Generator<int, ?int>): void $retire Schedules release on the shared freeze budget */
    private function __construct(Closure $retire)
    {
        FreezePayloadRetirement::bind($this, $retire);
    }

    /** Releases pieces in portions after the last outbound reader. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->pieces);
    }

    /**
     * @param PeerProtectedModeNodeReportDTO $report Full prepared report for the current local basis
     * @param Closure(Generator<int, ?int>): void $retire Schedules release on the shared freeze budget
     * @param ?self $previous Wire version with the identical immutable roster, when available
     * @return Generator<int, int, mixed, self> Paid preparation of the same single-line frame
     * @throws InvalidArgumentException Never: the fixed chunk size is positive
     * @throws JsonException When the diagnostic fields cannot be serialized
     */
    public static function prepare(PeerProtectedModeNodeReportDTO $report, Closure $retire, ?self $previous): Generator
    {
        $wire = new self($retire);
        $fields = $report->wireFields();
        $roster = $fields[PeerProtectedModeNodeReportDTO::quiesceNodeIds];
        if ($roster !== null) {
            if ($previous?->roster !== null) {
                $wire->roster = $previous->roster;
            } else {
                $wire->roster = new self($retire);
                $encode = new FreezeJsonWriter($roster, PeerFreezePartDTO::MAX_PART_BYTES);
                yield from $encode->collect($wire->roster->append(...));
            }
            $wire->bytes += $wire->roster->bytes;
        }
        // The three scalar fields and the roster key have a fixed-size prefix.
        yield 0;
        $prefix = substr(json_encode([
            PeerProtectedModeNodeReportDTO::TYPE => $fields[PeerProtectedModeNodeReportDTO::TYPE],
            PeerProtectedModeNodeReportDTO::phase => $fields[PeerProtectedModeNodeReportDTO::phase],
            PeerProtectedModeNodeReportDTO::term => $fields[PeerProtectedModeNodeReportDTO::term],
        ], JSON_THROW_ON_ERROR), 0, -1)
            . ',"' . PeerProtectedModeNodeReportDTO::quiesceNodeIds . '":' . ($roster === null ? 'null' : '');
        yield strlen($prefix);
        $wire->append($prefix);
        $first = true;
        $encode = new FreezeJsonWriter([
            PeerProtectedModeNodeReportDTO::pendingNodeIds => $fields[PeerProtectedModeNodeReportDTO::pendingNodeIds],
            PeerProtectedModeNodeReportDTO::initiatorNodeId => $fields[PeerProtectedModeNodeReportDTO::initiatorNodeId],
        ], PeerFreezePartDTO::MAX_PART_BYTES);
        yield from $encode->collect(static function (string $piece) use ($wire, &$first): void {
            if ($first) {
                $piece[0] = ',';
                $first = false;
            }
            $wire->append($piece);
        });
        yield strlen("\n");
        $wire->append("\n");
        return $wire;
    }

    /**
     * @param int $index Next piece from the exact recipient's write cursor
     * @return string Prepared bytes including the delimiter at the end
     */
    public function piece(int $index): string
    {
        if ($index > 0 && $this->roster !== null) {
            $count = count($this->roster->pieces);
            if ($index <= $count) {
                return $this->roster->pieces[$index - 1];
            }
            $index -= $count;
        }
        return $this->pieces[$index];
    }

    /** @param string $bytes One completed piece */
    private function append(string $bytes): void
    {
        $this->pieces[] = $bytes;
        $this->bytes += strlen($bytes);
    }
}

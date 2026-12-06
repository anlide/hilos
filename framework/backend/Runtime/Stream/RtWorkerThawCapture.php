<?php

declare(strict_types=1);

namespace Hilos\Runtime\Stream;

/** @internal Reader of the queued thaw positions at one admission on a physical worker stream. */
final readonly class RtWorkerThawCapture
{
    /**
     * @param RtWorkerThawTurns $turns Positions owned by the original worker stream
     * @param int $revision Admission revision of this reader
     * @param int $noticeThrough Last thaw notice admitted to the original stream before the capture
     */
    public function __construct(private RtWorkerThawTurns $turns, private int $revision, private int $noticeThrough)
    {
    }

    /**
     * @param string $collection Collection of the confirming write
     * @param string $row Confirmed row
     * @return ?int Latest thaw position at admission, including zero on an empty stream
     */
    public function queuedRevision(string $collection, string $row): ?int
    {
        return $this->turns->revisionAt($this->revision, $collection, $row);
    }

    /**
     * @param string $collection Original affected collection
     * @param string $row Original affected row
     * @return bool Whether a subsequent thaw already reached the captured worker
     */
    public function hasWrittenLater(string $collection, string $row): bool
    {
        return $this->turns->hasWrittenAfter($collection, $row, $this->noticeThrough);
    }
}

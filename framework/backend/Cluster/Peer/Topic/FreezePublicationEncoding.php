<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use JsonException;

/** Shares the ready part when one publication fits in a single ordinary peer frame. */
final class FreezePublicationEncoding
{
    public private(set) ?PeerFreezePartDTO $part = null;
    public private(set) ?string $packed = null;
    public private(set) bool $needsOwnCursor = false;

    private ?FreezeJsonWriter $writer = null;
    private ?string $raw = null;

    /**
     * @param FreezePayload $payload Pinned immutable value at this publication
     * @param int $version Number in the owner's topic
     * @param bool $snapshot Whether the value is a whole picture
     */
    public function __construct(private readonly FreezePayload $payload, private readonly int $version, private readonly bool $snapshot)
    {
    }

    /**
     * @param RtWorkBudget $budget Shared allowance for the next encoding step
     * @throws InvalidArgumentException Never: cursor costs are nonnegative
     * @throws JsonException When the next JSON token cannot be encoded
     * @throws PeerTransportException When the part envelope cannot be formed
     */
    public function advance(RtWorkBudget $budget): void
    {
        if ($this->part !== null || $this->needsOwnCursor) {
            return;
        }
        if ($this->raw === null) {
            $this->writer ??= new FreezeJsonWriter($this->payload, PeerFreezePartDTO::MAX_PART_BYTES);
            $this->raw = $this->writer->advance($budget);
            if ($this->raw !== null && !$this->writer->isFinished()) {
                $this->writer->cancel();
                $this->writer = null;
                $this->raw = null;
                $this->needsOwnCursor = true;
            }
            return;
        }
        if ($budget->takeExact(strlen($this->raw)) === null) {
            return;
        }
        $this->part = new PeerFreezePartDTO(
            $this->version, $this->snapshot ? PeerFreezePartDTO::SNAPSHOT : PeerFreezePartDTO::CHANGE, 0, true, base64_encode($this->raw),
        );
        $this->packed = $this->part->toJson();
        $this->raw = null;
        $this->writer = null;
    }
}

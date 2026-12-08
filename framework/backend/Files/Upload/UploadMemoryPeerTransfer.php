<?php

declare(strict_types=1);

namespace Hilos\Files\Upload;

use Hilos\Cluster\Peer\PeerLink;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use WeakMap;
use WeakReference;

/** One source debt, with a physical removal position for each writer used before acceptance. */
final class UploadMemoryPeerTransfer
{
    public bool $accepted = false;
    public int $position;
    /** @var WeakMap<PeerLink, int> Physical end of this portion on each writer */
    private readonly WeakMap $writers;

    /**
     * @param WeakReference<WebSocketFrameBinarySignalDTO> $frame Original logical frame, never retained strongly
     * @param ?string $file File whose next ordinary mutation waits for this acceptance
     */
    public function __construct(public readonly WeakReference $frame, public readonly ?string $file = null)
    {
        $this->writers = new WeakMap();
    }

    /**
     * @param PeerLink $writer Transport that took this portion
     * @param int $end End position assigned on that writer
     */
    public function recordWrite(PeerLink $writer, int $end): void
    {
        $this->writers[$writer] = $end;
    }

    /** @return bool Whether every writer released its physical copy, including native TLS */
    public function isDrained(): bool
    {
        foreach ($this->writers as $writer => $end) {
            if (!$writer->hasRemovedUploadThrough($end)) {
                return false;
            }
        }
        return true;
    }
}

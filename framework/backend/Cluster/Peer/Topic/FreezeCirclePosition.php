<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

/** The result of one full photograph offer on one logical session. */
final class FreezeCirclePosition
{
    public private(set) bool $offered = false;

    /** Null before numbering, false on final refusal, or the assigned control position. */
    public private(set) int|false|null $position = null;

    /**
     * @param int $term Authority that published or accepted the offer
     * @param string $generation Full freeze photographed
     * @param ?FreezeCircleBroadcast $broadcast Cohort of a common publication, absent for an addressed photograph
     */
    public function __construct(
        public readonly int $term,
        public readonly string $generation,
        public readonly ?FreezeCircleBroadcast $broadcast = null,
    ) {
    }

    /** Claims the session's send turn before encoding or admission can call back. */
    public function offer(): void
    {
        $this->offered = true;
    }

    /** @param int|false $position Position assigned by the transport, or final refusal */
    public function settle(int|false $position): void
    {
        $this->position ??= $position;
    }
}

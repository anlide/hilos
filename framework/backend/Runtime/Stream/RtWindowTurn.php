<?php

declare(strict_types=1);

namespace Hilos\Runtime\Stream;

use Closure;

/** Freeze work retained at an exact RT turn until dispatch or retirement. */
final readonly class RtWindowTurn
{
    /**
     * @param int $revision RT operation this turn follows
     * @param int $afterWrites Number of ordinary host writes that precede this turn
     * @param Closure(): (bool|void) $write Releases a reassessment or visits a peer publication
     * @param Closure(): bool $reserve Reserves a reassessment or checks whether a peer publication can be visited
     * @param int $bytes Wire bytes retained by the callbacks
     * @param ?object $peerOwner Exact publication holding this turn until its final part is numbered
     * @param ?Closure(): void $unwritten Continuation if a peer session ends before its publication turn
     */
    public function __construct(
        public int $revision, public int $afterWrites, public Closure $write, public Closure $reserve, public int $bytes,
        public ?object $peerOwner = null,
        public ?Closure $unwritten = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use WeakReference;

/** Unpublished release prepared for the occupied generation under its original authority. */
final readonly class FreezeLeaderRelease
{
    /**
     * @param int $term Authority that received the disable
     * @param ProtectedModeQuiesceData $freeze Occupied generation authorized by that disable
     * @param ?WeakReference<PeerNodeSession> $source Exact peer session, absent for local requests
     * @param Generator<int, int, mixed, array{FreezeIntent, bool}> $preparation Paid history and whether it releases the known target
     * @param ProtectedModeDisableSignalData $data Conditions to recheck at publication
     * @param ?PeerRequestReply $reply Original response, if requested
     * @param ?int $deadlineAtMs Deadline before release publication
     */
    public function __construct(
        public int $term,
        public ProtectedModeQuiesceData $freeze,
        public ?WeakReference $source,
        public Generator $preparation,
        public ProtectedModeDisableSignalData $data,
        public ?PeerRequestReply $reply,
        public ?int $deadlineAtMs,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Generator;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePreparedDescriptor;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\RtPreparedDraft;
use WeakReference;

/** Unpublished cohort, pinned to the authority that requested it. */
final class FreezeLeaderRound
{
    /** @var Generator<int, int, ?bool, ?FreezeBarrierRoster> Preparation of the selected cohort */
    public Generator $roster;

    /** @var ?Generator<int, int, mixed, FreezeIntent> Release carried from a predecessor generation */
    public ?Generator $release = null;

    /** @var ?Generator<int, int, mixed, RtPreparedDraft|PreparedFreezeWrite|null> Local activation prepared against the original row */
    public ?Generator $activation = null;

    /**
     * @param int $term Authority that requested the entry
     * @param ProtectedModeQuiesceData $freeze Descriptor of the new generation
     * @param string $entryMode Direct window or full stop
     * @param ?string $initiatorAcceptKey Local accept key carried into the new generation
     * @param ?FreezePreparedDescriptor $preparedDescriptor Carried descriptor of a continued freeze
     * @param ?Closure(): bool $canInstall Whether the original request still authorizes entry
     * @param ?WeakReference<PeerNodeSession> $source Exact peer enable session whose separate ready promise belongs to this round
     * @param ?PeerRequestReply $reply Original enable response
     * @param ?int $deadlineAtMs Deadline before this round's first write
     */
    public function __construct(
        public readonly int $term,
        public readonly ProtectedModeQuiesceData $freeze,
        public readonly string $entryMode,
        public readonly ?string $initiatorAcceptKey,
        public readonly ?FreezePreparedDescriptor $preparedDescriptor,
        public readonly ?Closure $canInstall,
        public readonly ?WeakReference $source,
        public readonly ?PeerRequestReply $reply,
        public readonly ?int $deadlineAtMs,
    ) {
    }
}

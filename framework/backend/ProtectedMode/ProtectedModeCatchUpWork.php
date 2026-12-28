<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Generator;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePreparedDescriptor;
use Hilos\Cluster\Peer\Topic\FreezeReleaseEvidence;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Runtime\RtPreparedDraft;
use WeakReference;

/** One local application attempt, with a lifetime independent of its freeze generation. */
final class ProtectedModeCatchUpWork
{
    /** @var ?ReHydrateVerdict Local barrier result, including failure or supersession */
    public private(set) ?ReHydrateVerdict $databaseVerdict = null;

    /** @var ?Generator<int, int, mixed, RtPreparedDraft|PreparedFreezeWrite|null> RT phase write bound to this local transition */
    public ?Generator $phaseDraft = null;

    public ?FreezeReleaseEvidence $releaseEvidence = null;

    public ?string $releasedGeneration = null;

    public ?FreezePreparedDescriptor $releaseTarget = null;

    /** @var ?Generator<int, int, mixed, bool> Exact release of the locally occupied generation */
    public ?Generator $releaseProof = null;

    /** @var ?WeakReference<FreezeIntent|FreezeReleaseEvidence> Exact restore close, or shared release evidence for other transitions */
    public ?WeakReference $refreezeSource = null;

    /** @var ?array{WeakReference, ?WeakReference} Mounted row and generation from which this proof started */
    public ?array $refreezeBasis = null;

    /** @var ?Generator<int, int, mixed, RefreezeProof> Relationship of the installed and incoming full freezes */
    public ?Generator $refreezeProof = null;

    /** Accepted immutable window that selected the right currently being written. */
    public ?FreezeWindow $writeWindow = null;

    public ?string $writeHash = null;

    public bool $writingPass = false;

    /** New window being checked against the exact right selected before this update. */
    public ?FreezeWindow $comparedWindow = null;

    /** @var ?Generator<int, int, mixed, bool> Exact entry comparison against a separately accepted window */
    public ?Generator $windowWriteCheck = null;

    /** Applied prefix of the current authority's cumulative pass list. */
    public int $windowPassIndex = 0;

    /** Applied prefix of the current authority's cumulative admission list. */
    public int $windowAdmissionIndex = 0;

    /** Prefix of the installed runtime admissions considered for notification. */
    public int $windowAdmissionNoticeIndex = 0;

    /** Whether the opening notice has considered the initiating session. */
    public bool $windowInitiatorConsidered = false;

    /** @param ?FreezeIntent $promotionSource Original publication selected before reissuing the target in this term */
    public function __construct(public readonly ?FreezeIntent $promotionSource = null)
    {
    }

    /**
     * Records only the first result for this attempt.
     *
     * @param ReHydrateVerdict $verdict Result of the numbered local database barrier
     */
    public function recordDatabaseVerdict(ReHydrateVerdict $verdict): void
    {
        $this->databaseVerdict ??= $verdict;
    }
}

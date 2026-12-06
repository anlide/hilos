<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use Hilos\Runtime\RtStaleness;
use Hilos\TruthSource\RtReplicaOriginMap;
use WeakReference;

/** A local freshness witness for an identity-bearing row during one continuous confirmation. */
final class RtRowFreshness
{
    private bool $withdrawn = false;

    /** @var WeakReference<RtReplicaOriginMap> Exact process-local owner of a replica episode */
    private readonly WeakReference $owner;

    /**
     * @param string $collection Local collection certifying the original identity
     * @param string $id Exact connection row
     * @param int $publication Original installed proof generation
     * @param RtReplicaOriginMap $owner Owner of replica episodes, including moves between origins
     * @param ?RtReplicaLossEpoch $replica Shared episode of the currently confirming source
     */
    public function __construct(
        private readonly string $collection,
        private readonly string $id,
        private readonly int $publication,
        RtReplicaOriginMap $owner,
        private ?RtReplicaLossEpoch $replica,
    ) {
        $this->owner = WeakReference::create($owner);
    }

    /** Unlinks only this witness when its last socket admission is retired. */
    public function __destruct()
    {
        RtStaleness::releaseFreshness($this->collection, $this->id, $this);
    }

    /** @return bool Whether the row still has its original uninterrupted confirmation */
    public function isCurrent(): bool
    {
        return !$this->withdrawn && $this->replica?->at === null
            && $this->publication === RtStaleness::publicationRevision($this->collection);
    }

    /** Withdraws the original confirmation even if a later thaw restores the row. */
    public function withdraw(): void
    {
        $this->withdrawn = true;
    }

    /**
     * @param RtReplicaOriginMap $owner Owner making a point change in its replica index
     * @param ?RtReplicaLossEpoch $replica New confirming episode, absent when the replica was removed
     */
    public function changeOrigin(RtReplicaOriginMap $owner, ?RtReplicaLossEpoch $replica): void
    {
        if ($this->owner->get() === $owner) {
            if (!$this->isCurrent() || $replica === null) {
                $this->withdraw();
            }
            $this->replica = $replica;
        }
    }
}

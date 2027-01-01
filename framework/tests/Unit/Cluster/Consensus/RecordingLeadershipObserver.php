<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Consensus;

use Hilos\Cluster\LeadershipObserver;

/**
 * Leadership observer that records every transition for assertions.
 */
final class RecordingLeadershipObserver implements LeadershipObserver
{
    /** @var list<int> Terms in which leadership was won */
    public array $becameLeader = [];

    /** @var list<int> Terms in which leadership was lost */
    public array $lostLeadership = [];

    /** @var int Count of quorum-gained transitions */
    public int $quorumGained = 0;

    /** @var int Count of quorum-lost transitions */
    public int $quorumLost = 0;

    public function onBecameLeader(int $term): void
    {
        $this->becameLeader[] = $term;
    }

    public function onLostLeadership(int $term): void
    {
        $this->lostLeadership[] = $term;
    }

    public function onQuorumGained(): void
    {
        $this->quorumGained++;
    }

    public function onQuorumLost(): void
    {
        $this->quorumLost++;
    }
}

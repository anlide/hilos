<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Hilos;

/** Supply the master's independent claim in placement tests that drive peer frames directly. */
trait MembershipLeadershipFixture
{
    /**
     * @param string $master Master owning the fresh membership copy
     * @param int $term Term in that copy
     * @param bool $leads Whether the master leads in the given term
     */
    private function observeMaster(string $master, int $term, bool $leads = true): void
    {
        $cluster = Hilos::$cluster ??= new ClusterContext();
        $leadership = $cluster->leadership();
        if (!$leadership instanceof MembershipLeadership) {
            $leadership = new MembershipLeadership();
            $cluster->registerLeadership($leadership);
        }
        if ($leadership->refresh([$master => new MembershipLeadershipClaim($term, $leads)])) {
            $cluster->placement()?->onMembershipLeadershipChanged();
        }
    }
}

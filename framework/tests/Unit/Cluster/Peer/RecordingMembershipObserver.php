<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\MembershipObserver;

/**
 * Records joins, departures and the other accepted record changes from a real peer server.
 */
final class RecordingMembershipObserver implements MembershipObserver
{
    /** @var list<string> Node ids reported joined */
    public array $joined = [];

    /** @var list<string> Node ids reported left */
    public array $left = [];

    /** @var list<ClusterNode> Records changed without a join or a departure, in notification order */
    public array $recordsChanged = [];

    /**
     * @param ClusterNode $node Node that joined
     */
    public function onNodeJoined(ClusterNode $node): void
    {
        $this->joined[] = $node->nodeId;
    }

    /**
     * @param ClusterNode $node Node that left
     */
    public function onNodeLeft(ClusterNode $node): void
    {
        $this->left[] = $node->nodeId;
    }

    /**
     * @param ClusterNode $node Record changed without a join or a departure
     */
    public function onNodeRecordChanged(ClusterNode $node): void
    {
        $this->recordsChanged[] = $node;
    }
}

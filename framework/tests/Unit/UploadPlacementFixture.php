<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementViewDTO;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Constants\HilosAgentType;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use Hilos\Tests\Unit\Cluster\Placement\PlacementViewTestExecutor;
use Hilos\Tests\Unit\Cluster\Placement\PlacementViewTestMesh;

/** Drive upload placement through the follower's membership and placement-view inputs. */
trait UploadPlacementFixture
{
    use MembershipLeadershipFixture;

    private function installUploadPlacement(string $node): PlacementViewTestMesh
    {
        $mesh = new PlacementViewTestMesh();
        $placement = new ClusterPlacement($node, $mesh, new PlacementViewTestExecutor());
        Hilos::$cluster->registerPlacement($placement);
        Hilos::$cluster->registerWorkerPlacement($placement);
        $this->observeMaster('leader', 1);
        $placement->onPlacementQuery('leader', new PeerPlacementQueryDTO('query', 1));

        return $mesh;
    }

    private function publishUploadPlacement(int $revision, string $node, int $sequence, int $term = 1): void
    {
        $agent = HilosAgentType::HILOS_UPLOADS;
        $record = new PlacementRecord($agent, null, $node, PlacementState::Started,
            placementId: new PlacementId('leader', 1, $sequence), workerStarted: true);
        $snapshot = new PlacementSnapshot('leader', $term, $revision, [$record]);
        Hilos::$cluster->placement()->onPlacementView('leader', new PeerPlacementViewDTO('leader',
            [$node => [new PeerPlacedAgentEntry($agent, null)]], $snapshot));
    }
}

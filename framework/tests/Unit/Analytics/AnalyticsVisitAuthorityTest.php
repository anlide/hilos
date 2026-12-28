<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Core\Analytics\AnalyticsVisitClaim;
use Hilos\Core\Analytics\AnalyticsVisitStart;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Analytics\VisitRestoreResult;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Database\Object\Item\AnalyticsVisitHead as ObjectAnalyticsVisitHead;
use Hilos\Database\View\Item\AnalyticsVisitHead;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AnalyticsVisitAuthorityTest extends TestCase
{
    private const string MASTER = '1234567890abcdef';
    private const string NEXT_MASTER = 'abcdef1234567890';

    /** A retained order or an advance on a continuous scale needs ordinary confirmation. */
    public function testTheIssuingTermAndLeaderOrderPlacements(): void
    {
        $head = self::head();
        self::assertFalse(new AnalyticsVisitClaim(new PlacementId('west', 7, 12), self::MASTER, 21, $head)->requireNewPlace());
        self::assertFalse(new AnalyticsVisitClaim(new PlacementId('west', 7, 13), self::MASTER, 21, $head)->requireNewPlace());
        self::assertFalse(new AnalyticsVisitClaim(new PlacementId('east', 8, 1), self::MASTER, 21, $head)->requireNewPlace());
        self::assertTrue(new AnalyticsVisitClaim(new PlacementId('east', 7, 13), self::MASTER, 80, $head)->requireNewPlace());
        self::assertTrue(new AnalyticsVisitClaim(new PlacementId('east', 6, 90), self::MASTER, 80, $head)->requireNewPlace());
        self::assertTrue(new AnalyticsVisitClaim(new PlacementId('west', 7, 11), self::MASTER, 21, $head)->requireNewPlace());
    }

    /** @param int $sequence A repeated or delayed dispatch from the same master, even with a later placement */
    #[TestWith([20])]
    #[TestWith([19])]
    public function testRepeatedAndDelayedStarts(int $sequence): void
    {
        $claim = new AnalyticsVisitClaim(new PlacementId('east', 8, 1), self::MASTER, $sequence, self::head());
        $this->expectException(WriteNotAllowedException::class);
        $claim->requireNewPlace();
    }

    /** Dispatch numbers have no order between different launches or across the label migration. */
    public function testAChangedOrUnknownMasterRequiresFreshPlacementOnlyInClusterMode(): void
    {
        $order = new PlacementId('west', 7, 12);
        $head = self::head();
        self::assertTrue(new AnalyticsVisitClaim($order, self::NEXT_MASTER, 1, $head)->requireNewPlace());
        self::assertTrue(new AnalyticsVisitClaim(new PlacementId('west', 8, 1), self::NEXT_MASTER, 21, $head)->requireNewPlace());
        self::assertTrue(new AnalyticsVisitClaim($order, self::MASTER, 1, self::head(null))->requireNewPlace());
        self::assertFalse(new AnalyticsVisitClaim(null, self::NEXT_MASTER, 1, $head)->requireNewPlace());
        self::assertFalse(new AnalyticsVisitClaim($order, self::MASTER, 1, null)->requireNewPlace());
    }

    /** A head with a local dispatch has no cluster order to retain. */
    public function testTheFirstClusterOrderAfterAStandaloneHeadRequiresANewPlace(): void
    {
        $head = ObjectAnalyticsVisitHead::create();
        $head->masterStart = self::MASTER;
        $head->startSequence = 1;
        $head->ownerEpoch = 1;
        $head->ownerKey = str_repeat('ac', 16);
        $claim = new AnalyticsVisitClaim(new PlacementId('west', 1, 1), self::MASTER, 2, new AnalyticsVisitHead($head));
        self::assertTrue($claim->requireNewPlace());
    }

    /** A restored installation still needs confirmation for its retained order. */
    public function testRestoredOrdersDoNotInheritTheArchivedSequence(): void
    {
        $order = new PlacementId('west', 7, 12);
        $round = new VisitRestore(str_repeat('b', 32), 'generation');
        foreach ([self::MASTER, self::NEXT_MASTER] as $master) {
            $claim = new AnalyticsVisitClaim($order, $master, 1, self::head(), $round);
            $check = new AnalyticsVisitsRestoreCheckedSignalData($claim->claimId, $round, VisitRestoreResult::Restored);
            self::assertFalse($claim->requireNewPlace($check));
        }
    }

    /** An election can preserve both the hosted worker and the exact order already in the head. */
    public function testTheSuccessorAdoptsTheWorkerWithoutIssuingAnotherStart(): void
    {
        $mesh = new FakePlacementMesh(['host' => ['slots=10']], linked: ['host'], online: ['east', 'host']);
        $executor = new FakePlacementExecutor();
        $placement = new ClusterPlacement('east', $mesh, $executor);
        $topics = new PlacementTopicsFixture('east', $placement);
        $order = new PlacementId('west', 7, 12);
        $placement->onBecameLeader(1000.0, 8);
        $topics->hosted('host', new HostedAgentsPicture([
            new PeerPlacedAgentEntry('render', null, $order, PlacementState::Started, workerStarted: true),
        ], null));
        $placement->tick(1000.0);
        $adopted = $placement->confirmedWorkerOrder('render', 'host');
        self::assertEquals($order, $adopted);
        self::assertSame([], $executor->executed);
        self::assertSame([], $mesh->sent);
        $this->expectException(WriteNotAllowedException::class);
        new AnalyticsVisitClaim($adopted, self::MASTER, 20, self::head())->requireNewPlace();
    }

    /** The optional fields of an older start do not establish a dispatch. */
    public function testOnlyStandaloneAcceptsANumberedStartWithoutPlacement(): void
    {
        $local = new AnalyticsVisitStart(null, 1, self::MASTER);
        self::assertTrue($local->isEligible(false));
        self::assertFalse($local->isEligible(true));
        self::assertFalse(new AnalyticsVisitStart(null, null, self::MASTER)->isEligible(false));
        self::assertFalse(new AnalyticsVisitStart(null, 0, self::MASTER)->isEligible(false));
        $order = new PlacementId('west', 7, 12);
        self::assertFalse(new AnalyticsVisitStart($order, null, self::MASTER)->isEligible(true));
        self::assertFalse(new AnalyticsVisitStart($order, 20, self::MASTER)->isEligible(false));
        self::assertTrue(new AnalyticsVisitStart($order, 20, self::MASTER)->isEligible(true));
        self::assertFalse(new AnalyticsVisitStart($order, 20, null)->isEligible(true));
        self::assertFalse(new AnalyticsVisitStart(null, 1, null)->isEligible(false));
        self::assertFalse(new AnalyticsVisitStart(null, 1, '1234')->isEligible(false));
        self::assertFalse(new AnalyticsVisitStart(null, 1, '1234567890ABCDEF')->isEligible(false));
    }

    /**
     * @param ?string $masterStart Label kept in the head, absent until the first transfer after migration
     * @return AnalyticsVisitHead Dispatch 20 made under the original leader
     */
    private static function head(?string $masterStart = self::MASTER): AnalyticsVisitHead
    {
        $head = ObjectAnalyticsVisitHead::create();
        $head->ownerEpoch = 5;
        $head->ownerKey = str_repeat('ac', 16);
        $head->masterStart = $masterStart;
        $head->leaderNodeId = 'west';
        $head->placementTerm = 7;
        $head->placementSequence = 12;
        $head->startSequence = 20;
        return new AnalyticsVisitHead($head);
    }
}

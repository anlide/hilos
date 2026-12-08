<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementViewDTO;
use Hilos\Cluster\Placement\AgentLocationKind;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Peer\MembershipLeadershipFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

require_once __DIR__ . '/ClusterPlacementViewTest.php';

/** A follower receives the exact peer outcome independently of the leader's published view. */
final class ClusterPlacementVerdictTest extends TestCase
{
    use MembershipLeadershipFixture;

    private PlacementViewTestMesh $mesh;
    private ClusterPlacement $placement;
    private ?ClusterContext $previousCluster;

    /** @var class-string<Hilos> Application whose registry was bound before the test */
    private string $previousApp;

    protected function setUp(): void
    {
        $this->previousCluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PlacementViewTestHilos::class);
        $this->mesh = new PlacementViewTestMesh();
        $this->placement = new ClusterPlacement('follower', $this->mesh, new PlacementViewTestExecutor());
        $this->observeMaster('leader', 1);
        $this->placement->onPlacementQuery('leader', new PeerPlacementQueryDTO('query', 1));
    }

    protected function tearDown(): void
    {
        Hilos::$cluster = $this->previousCluster;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        parent::tearDown();
    }

    public function testThePublishedHostWinsEvenWhenTheViewWakeDeliversStarted(): void
    {
        $order = new PlacementId('leader', 1, 1);
        $ask = $this->ask($order);
        $answered = false;
        $this->placement->setHoldWake(function (?string $agentId) use (&$answered, $ask): void {
            if (!$answered && $agentId === 'render:9') {
                $answered = true;
                $this->mesh->answerRequest($ask, PeerPlacementVerdictDTO::placed('render', '9', 'node-h'));
            }
        });
        $this->publish(1, new PlacementRecord('render', '9', 'node-j', PlacementState::Started, placementId: $order));
        self::assertTrue($answered);
        self::assertSame('node-j', $this->placement->locate('render', '9')->nodeId);
        self::assertFalse($this->placement->awaitsAnnouncedSignalStart('render:9', $order));
    }

    public function testRemovingTheRecordWakesANewRequestImmediately(): void
    {
        $this->publish(1, new PlacementRecord('render', '9', 'node-h', PlacementState::Started));
        $ask = $this->ask();
        $this->publish(2);
        $this->publish(3, new PlacementRecord('chat', null, 'node-j', PlacementState::Started));

        $retries = [];
        $this->placement->setRetryWake(function (string $agentId, bool $due = false) use (&$retries): void {
            self::assertSame('render:9', $agentId);
            self::assertTrue($due);
            self::assertNull($this->placement->onDemandRetryAt($agentId));
            $retries[] = $this->ask();
        });
        $stale = PeerPlacementVerdictDTO::placed('render', '9', 'node-h');
        $this->mesh->answerRequest($ask, $stale);
        self::assertSame(AgentLocationKind::Unknown, $this->placement->locate('render', '9')->kind);
        self::assertCount(1, $retries);
        self::assertNotSame($ask, $retries[0]);
        $this->mesh->answerRequest($ask, $stale);
        self::assertCount(1, $retries);
        $this->mesh->answerRequest($retries[0], PeerPlacementVerdictDTO::placed('render', '9', 'node-j'));
        self::assertSame('node-j', $this->placement->locate('render', '9')->nodeId);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStartedSuppliesTheFirstAddress(bool $unrelatedView): void
    {
        $ask = $this->ask();
        if ($unrelatedView) {
            $this->publish(1, new PlacementRecord('chat', null, 'node-j', PlacementState::Started));
        }
        $this->mesh->answerRequest($ask, PeerPlacementVerdictDTO::placed('render', '9', 'node-h'));
        self::assertSame('node-h', $this->placement->locate('render', '9')->nodeId);
    }

    #[TestWith(['leader', 2, true])]
    #[TestWith(['leader', 1, true])]
    #[TestWith(['previous', 3, true])]
    #[TestWith(['leader', 3, false])]
    public function testStartedOnThePublishedHostHonorsTheOrderAtRequestTime(string $issuer, int $sequence, bool $acceptsStart): void
    {
        $initial = new PlacementId('leader', 1, 2);
        $original = new PlacementRecord('render', '9', 'follower', PlacementState::Started, placementId: $initial);
        $this->publish(1, $original);
        $current = $this->placement->observeLocalSignalPlacement('render:9');
        self::assertNotNull($current);
        $ask = $this->ask();
        $order = new PlacementId($issuer, 1, $sequence);
        $this->publish(2, new PlacementRecord('render', '9', 'follower', PlacementState::Started, placementId: $order));
        $this->publish(3, $original);
        self::assertTrue($current($this->placement));
        $this->mesh->answerRequest($ask, PeerPlacementVerdictDTO::placed('render', '9', 'follower'));
        self::assertSame(AgentLocationKind::Here, $this->placement->locate('render', '9')->kind);
        self::assertSame(!$acceptsStart, $current($this->placement), 'Only an applicable Started reply supersedes the observed local answer');
    }

    /** @return PeerPlacementRequestDTO Request as delivered to the mesh */
    private function ask(?PlacementId $admitted = null): PeerPlacementRequestDTO
    {
        $this->placement->requirePlacement('render', '9', admittedOrder: $admitted);
        $ask = $this->mesh->sent[array_key_last($this->mesh->sent)][1];
        self::assertInstanceOf(PeerPlacementRequestDTO::class, $ask);
        return $ask;
    }

    /** Publish the live addresses and full records in one accepted revision. */
    private function publish(int $revision, PlacementRecord ...$records): void
    {
        $nodes = [];
        foreach ($records as $record) {
            if ($record->state->hostsAgent()) {
                $nodes[$record->nodeId][] = new PeerPlacedAgentEntry($record->agentType, $record->agentIndex);
            }
        }
        $snapshot = new PlacementSnapshot('leader', 1, $revision, $records);
        $this->placement->onPlacementView('leader', new PeerPlacementViewDTO('leader', $nodes, $snapshot));
    }
}

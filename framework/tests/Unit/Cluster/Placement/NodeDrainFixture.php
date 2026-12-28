<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Placement;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodeDrainControl;
use Hilos\Cluster\Placement\NodeDrainMesh;
use Hilos\Cluster\Placement\NodeDrainReport;
use Hilos\Cluster\Placement\NodeDrainSource;
use Hilos\Cluster\Placement\NodeDrainState;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeControl;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementPolicy;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use ReflectionProperty;

/** Inline source acknowledgments with real placement selection and worker evidence. */
trait NodeDrainFixture
{
    private const int TERM = 7;

    private string $previousApp;
    private ScriptedPeerNetwork $network;
    private ControlTestLeadership $leadership;
    private ClusterPlacement $leader;
    private FakePlacementMesh $mesh;
    private FakePlacementExecutor $executor;
    private PlacementTopicsFixture $topics;
    private NodeDrainControl $control;

    /** @var array<string, NodeDrainState> Each process owns its record */
    private array $records = [];

    /** @var array<string, NodeDrainSource> Direct recipients */
    private array $sources = [];

    /** @var ?Closure(PeerNodeDrainDTO): void Runs before a write reaches the source */
    private ?Closure $beforeWrite = null;

    /** @var ?Closure(PeerNodeDrainDTO, Closure, PeerRequestOutcome): void Controls delivery of a write acknowledgement */
    private ?Closure $onWrite = null;

    /** @param ?PlacementPolicy $policy Project override installed through the placement constructor */
    private function setUpDrain(?PlacementPolicy $policy = null): void
    {
        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, MoveRuleTestHilos::class);
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a', NodeRole::Master);
        Hilos::$cluster = $this->network->within('a', static fn (): ClusterContext => Hilos::$cluster);
        $this->leadership = new ControlTestLeadership(self::TERM);
        Hilos::$cluster->registerLeadership($this->leadership);
        Hilos::$cluster->registerLocalStart('a-start');
        $this->mesh = new FakePlacementMesh(
            ['a' => ['slots=100'], 'b' => ['slots=50'], 'c' => ['slots=30']], linked: ['b', 'c'], online: ['a', 'b', 'c'],
        );
        $this->executor = new FakePlacementExecutor();
        $this->leader = new ClusterPlacement('a', $this->mesh, $this->executor, policy: $policy);
        Hilos::$cluster->registerPlacement($this->leader);
        $this->topics = new PlacementTopicsFixture('a', $this->leader, rejoinStops: true);
        $this->leader->onBecameLeader(1000.0, self::TERM);
        foreach (['a', 'b', 'c'] as $node) {
            if ($node !== 'a') {
                Hilos::$cluster->registry()->recordPeer(NodeIdentity::of($node, $node, NodeRole::Slave, []), 1.0, $node . '-start');
                $this->topics->hosted($node, new HostedAgentsPicture([], null));
            }
            $this->records[$node] = new NodeDrainState($node, MoveRuleTestHilos::AGENTS);
            $this->sources[$node] = new NodeDrainSource($node, $this->records[$node], NodeDrainSource::PAGE_BYTES,
                placement: $node === 'a' ? $this->leader : null);
        }
        $port = $this->createStub(NodeDrainMesh::class);
        $port->method('drainStart')->willReturnCallback(static fn (string $node): string => $node . '-start');
        $port->method('requestDrain')->willReturnCallback($this->deliver(...));
        $modes = new NodePlacementModeControl('a', new ControlTestMesh());
        $this->control = new NodeDrainControl('a', $modes, $port, $this->records['a'], $this->leader);
        $this->leader->bindNodeDrain($this->control, $this->sources['a']);
        Hilos::$cluster->registerNodeDrainControl($this->control);
        $this->turns(3);
    }

    private function tearDownDrain(): void
    {
        $this->network->close();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
    }

    private function deliver(string $node, PeerNodeDrainDTO $request, Closure $reply, Closure $mayAdmit): void
    {
        self::assertTrue($mayAdmit());
        $source = $this->sources[$node];
        if ($source->collecting() && $request->action === PeerNodeDrainDTO::READ) {
            $source->afterCollection(fn () => $this->deliver($node, $request, $reply, $mayAdmit));
            return;
        }
        if ($node !== 'a' && $request->action === PeerNodeDrainDTO::FINISH) {
            $this->records[$node]->confirmPass($request->start, $request->revision, $request->version, true, false);
        }
        if ($request->action === PeerNodeDrainDTO::PUT) {
            ($this->beforeWrite)?->__invoke($request);
        }
        $outcome = $source->apply($request);
        if ($request->action === PeerNodeDrainDTO::PUT && $this->onWrite !== null) {
            ($this->onWrite)($request, static fn (?PeerRequestOutcome $receipt = null) => $reply($receipt ?? $outcome), $outcome);
        } else {
            $reply($outcome);
        }
    }

    private function local(string $type, ?string $index = null): void
    {
        $this->leader->placeAgentOnNode($type, $index, 'a');
        $this->leader->noteAgentStarted($type, $index, placementId: $this->leader->localPlacementId($index === null ? $type : "$type:$index"));
        $this->turns(3);
    }

    private function block(string $node = 'a'): void
    {
        $mode = new NodePlacementModeState(NodePlacementMode::Blocked, 1);
        $this->mesh->placementReadings[$node] = NodePlacementReading::Blocked;
        if ($node === 'a') {
            Hilos::$cluster->registerLocalPlacementMode($mode);
        } else {
            Hilos::$cluster->registry()->notePlacementMode($node, $mode->mode, $mode->revision, 2.0);
            $this->records[$node]->confirmLocalContext($node . '-start', $mode);
        }
    }

    private function begin(string $node = 'a'): void
    {
        $this->control->request($node, static function (NodeDrainReport $report): void {
            self::assertContains($report->status, [NodeDrainReport::IN_PROGRESS, NodeDrainReport::PARTIAL, NodeDrainReport::COMPLETE]);
        });
    }

    private function report(string $node = 'a'): NodeDrainReport
    {
        return $this->records[$node]->read($node, $node . '-start', 1, $node === 'a');
    }

    /** @return list<array{string, PeerPlaceAgentDTO}> Actual destination orders */
    private function starts(): array
    {
        return array_values(array_filter($this->mesh->sent, static fn (array $sent): bool => $sent[1] instanceof PeerPlaceAgentDTO));
    }

    private function turns(int $count = 12, float $now = 1000.1): void
    {
        for ($turn = 0; $turn < $count; ++$turn) {
            $this->leader->tick($now);
        }
    }
}

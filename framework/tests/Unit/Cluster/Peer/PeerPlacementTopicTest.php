<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentFailureKey;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsCover;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopic;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopicSession;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PeerTopicPicture;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Cluster\Peer\Topic\PlacementViewChange;
use Hilos\Cluster\Peer\Topic\PlacementViewPicture;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\HostedStopRemovals;
use Hilos\Cluster\Placement\PageMirrorProof;
use Hilos\Cluster\Placement\PlacementCapabilityRequirements;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Daemon\AgentRestartDoor;
use Hilos\Core\Daemon\PageMirrorReader;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementExecutor;
use Hilos\Tests\Unit\Cluster\Placement\FakePlacementMesh;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

final class PeerPlacementTopicTest extends TestCase
{
    use MembershipLeadershipFixture;
    use PeerResendWindowScenario;

    private const PeerTopicName HOSTED = PeerTopicName::HostedAgents;
    private const PeerTopicName VIEW = PeerTopicName::PlacementView;

    private ScriptedPeerNetwork $network;

    /** @var ?class-string<Hilos> Facade before a page mirror scenario */
    private ?string $pageMirrorAppClass = null;

    private ?PageMirrorReader $pageMirrorReader = null;

    /** @var array<string, EventLoop> Manually advanced transport loops */
    private array $loops = [];

    /** @var array<string, array<string, list<array{PeerNodeSession, int, ?PeerTopicPicture}>>> Committed observations */
    private array $observed = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        foreach (['a', 'b'] as $node) {
            $this->network->addNode($node);
            $this->attachLoop($node);
        }
    }

    protected function tearDown(): void
    {
        $this->pageMirrorReader?->bind(null);
        if ($this->pageMirrorAppClass !== null) {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->pageMirrorAppClass);
        }
        foreach ($this->loops as $node => $loop) {
            $this->network->server($node)->detachEventLoop();
            $loop->close();
        }
        $this->network->close();
    }

    public function testFirstHostedSnapshotLetsAnIndependentAddressPassItsLocalStop(): void
    {
        $mesh = new FakePlacementMesh(['a' => ['slots=10'], 'b' => ['slots=10']], linked: ['leader']);
        $local = new FakePlacementExecutor();
        $remote = new FakePlacementExecutor();
        $a = new ClusterPlacement('a', $mesh, $local);
        $b = new ClusterPlacement('b', $mesh, $remote);
        $old = new PeerPlaceAgentDTO('render', '9', new PlacementId('leader', 0, 1));
        $independent = new PeerPlaceAgentDTO('render', '10', new PlacementId('leader', 0, 2));
        $server = $this->network->server('a');
        $this->network->within('a', static function () use ($mesh, $a, $old, $local, $server): void {
            $mesh->receivePlaceRequest($a, 'leader', $old);
            $server->registerHostedAgentsTopic($a, rejoinStops: true);
            $local->holdStopped = true;
            $a->stopAgentOnNode($old->agentType, $old->agentIndex, 'a');
        });
        $this->network->within('b', static fn () => $mesh->receivePlaceRequest($b, 'leader', $independent));
        self::assertSame([['render', '10']], $remote->executed);
        self::assertSame([['render', '9']], $local->revoked);
        self::assertTrue($a->hasPendingLocalStop(PeerLink::orderAgentId($old->agentType, $old->agentIndex)));
        $this->hosted('b');

        $seen = [];
        $sink = $this->createStub(AgentSignalSink::class);
        $sink->method('deliverSignalToAgent')->willReturnCallback(static function (
            string $type, ?string $index, SignalDTO $signal,
        ) use (&$seen): void {
            $seen[] = [$type, $index, $signal->signalName->getName()];
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $pipe = $this->connect();
        $held = $this->session('a', 'b');
        $incoming = $this->session('b', 'a');
        $last = $held->session->admittedThrough();
        self::assertNull($this->fresh('b', $incoming, self::HOSTED));
        $signal = static fn (string $name): SignalDTO => new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName($name), new SignalData(),
        );
        $signalA = $signal('after local Stop');
        $signalB = $signal('independent');
        $this->network->within('a', static function () use ($server, $old, $independent, $signalA, $signalB): void {
            self::assertTrue($server->sendSignalToNode('b', $old->agentType, $old->agentIndex, $signalA));
            self::assertTrue($server->sendSignalToNode('b', $independent->agentType, $independent->agentIndex, $signalB));
        });
        $this->network->run();
        self::assertSame($last + 1, $held->session->admittedThrough());
        self::assertSame($last + 1, $held->session->writtenThrough());
        self::assertSame($last + 1, $incoming->session->receivedThrough());
        self::assertSame([['render', '10', 'independent']], $seen);
        self::assertNull($this->fresh('b', $incoming, self::HOSTED));

        $this->network->within('a', $local->releaseStopped(...));
        $this->awaitHostedSnapshot('b', 'a', 2);
        $this->tick('a');
        $this->network->run();
        self::assertSame([['render', '10', 'independent'], ['render', '9', 'after local Stop']], $seen);
        $frames = $this->numberedAfter($pipe, 'a', $last);
        self::assertSame(range($last + 1, $last + 3), array_column($frames, PeerSessionWire::FIELD_SEQUENCE));
        self::assertSame([0, 0, 0], array_column($frames, PeerSessionWire::FIELD_AFTER));
        self::assertSame([PeerSignalDTO::MESSAGE_TYPE, PeerTopicSnapshotDTO::MESSAGE_TYPE, PeerSignalDTO::MESSAGE_TYPE],
            array_column($frames, PeerDTO::TYPE));
        self::assertSame($signalB->toArray(), PeerSignalDTO::fromArray($frames[0])->signal->toArray());
        self::assertSame($signalA->toArray(), PeerSignalDTO::fromArray($frames[2])->signal->toArray());
        self::assertSame([], $this->fresh('b', $incoming, self::HOSTED)->agents);
        self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
        self::assertSame($last + 3, $held->session->writtenThrough());
        self::assertSame($last + 3, $incoming->session->receivedThrough());
        self::assertFalse($held->placementTopic(self::HOSTED)->holdsAgent(PeerLink::orderAgentId($old->agentType, $old->agentIndex)));
        self::assertFalse($held->hasUnsentTurns());
    }

    /**
     * The removal is the one a stopped copy publishes behind the peers' answers; its publication is
     * red without the wait ahead of the hosted removal in {@see ClusterPlacement::trackLocalStop()}.
     */
    #[TestWith([false], 'refused at once')]
    #[TestWith([true], 'refused while RT is open')]
    public function testTheLastRemovalRepairsOnTheSameWriterBeforeDependentControls(bool $behindRt): void
    {
        $pauseRt = $this->controlRtWake('a');
        $pipe = $this->connect();
        $mesh = new FakePlacementMesh(['a' => ['slots=10']], linked: ['b']);
        $placement = new ClusterPlacement('a', $mesh, new FakePlacementExecutor());
        $place = new PeerPlaceAgentDTO('render', '9', new PlacementId('b', 1, 1));
        $this->network->within('a', static fn () => $mesh->receivePlaceRequest($placement, 'b', $place));
        $reader = new PeerPlacedAgentEntry($place->agentType, $place->agentIndex, $place->placementId, PlacementState::Started);
        $this->network->server('a')->registerHostedAgentsTopic($placement, static function (): void {});
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $a = $this->session('a', 'b');
        $b = $this->session('b', 'a');
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(function () use ($b): void {
            self::assertSame([], $this->fresh('b', $b, self::HOSTED)->agents);
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $writer = $a->writer();
        $last = $a->session->counters()->sent;
        $pipe->hold('a');
        $stream = null;
        if ($behindRt) {
            $stream = $a->rtSyncStream();
            $pauseRt($stream);
            $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        } else {
            $this->fillPhysicalQueue($writer);
        }

        $key = PeerLink::orderAgentId($reader->agentType, $reader->agentIndex);
        $mesh->holdRtWritesAnswered = true;
        $this->network->within('a', static fn () => $placement->noteAgentStopped($reader->agentType, $reader->agentIndex));
        self::assertCount(1, $mesh->heldRtWritesAnswered);
        // The removal is published once the peers answered the writes of the stopped copy, not before.
        self::assertEquals([$reader], $placement->hostedAgentsPicture()->agents);
        $publication = $this->network->within('a', fn () =>
            $this->network->server('a')->captureBroadcastDelivery($mesh->releaseRtWritesAnswered(...)));
        if (!$behindRt) {
            $this->deliverPublications($publication);
        }
        self::assertSame([], $mesh->heldRtWritesAnswered);
        self::assertSame([], $placement->hostedAgentsPicture()->agents);
        self::assertTrue($a->placementTopic(self::HOSTED)->holdsAgent($key));
        self::assertFalse($a->placementTopic(self::HOSTED)->holdsAgent(PeerLink::orderAgentId('unrelated', null)));
        self::assertSame($last, $a->session->counters()->sent);
        if ($behindRt) {
            $this->fillPhysicalQueue($writer);
        }
        $this->request('a', 'b', new PeerStopAgentDTO($reader->agentType, $reader->agentIndex, 1, 'stop-after-removal'));
        $this->request('a', 'b', new PeerAgentRestartDTO('after-stop', 'a', 'unrelated', null, null, false));
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('after-removal'), new SignalData(), [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value],
        );
        self::assertTrue($this->network->within('a', fn () => $this->network->server('a')->sendSignalToNode(
            'b', $reader->agentType, $reader->agentIndex, $signal,
        )));
        if ($stream !== null) {
            $this->deliverPublications($publication);
            $this->network->within('a', $stream->releaseWaiting(...));
        }
        self::assertSame($last, $a->session->counters()->sent, 'The failed removal and dependent stop have no positions');
        self::assertEquals([$reader], $this->fresh('b', $b, self::HOSTED)->agents);

        $this->network->within('a', $writer->write(...));
        if (!$behindRt) {
            // The readiness event got through, but another independent batch used the freed slots.
            $this->fillPhysicalQueue($writer);
        }
        $this->tick('a');
        if (!$behindRt) {
            self::assertSame($last, $a->session->counters()->sent, 'A refused retry cannot give the Stop its position');
        }

        $pipe->release('a');
        $this->network->run();
        if ($stream !== null) {
            $this->network->within('a', static fn () => $stream->pump(new RtWorkBudget()));
        }
        $this->tick('a');
        $this->network->run();
        $this->tick('a');
        $this->network->run();
        $this->tick('b');
        $this->network->run();

        self::assertSame($writer, $a->writer());
        self::assertSame($b, $this->session('b', 'a'));
        self::assertSame([], $this->fresh('b', $b, self::HOSTED)->agents);
        self::assertFalse($a->placementTopic(self::HOSTED)->holdsAgent($key));
        self::assertSame([1, 2], array_column($this->observations('b', self::HOSTED), 1));
        $numbered = $this->numberedAfter($pipe, 'a', $last);
        self::assertSame(
            [PeerTopicSnapshotDTO::MESSAGE_TYPE, PeerStopAgentDTO::MESSAGE_TYPE, PeerAgentRestartDTO::MESSAGE_TYPE],
            array_column($numbered, PeerDTO::TYPE),
        );
        self::assertSame([$last + 1, $last + 2, $last + 3], array_column($numbered, PeerSessionWire::FIELD_SEQUENCE));
        self::assertSame([], $this->framesOf($pipe, 'b', PeerTopicResyncDTO::MESSAGE_TYPE));
        if ($behindRt) {
            self::assertSame([1, 1], array_column($numbered, PeerSessionWire::FIELD_AFTER));
        }
    }

    /** A numbered full picture orders the addresses it removes until the writer puts the picture on the wire. */
    public function testUnconfirmedSignalsFollowTheNumberedHostedSnapshotThatDropsTheirAddresses(): void
    {
        $pipe = $this->connect();
        $entry = new PeerPlacedAgentEntry('render', '9');
        $failure = new HostedAgentFailure(
            new HostedAgentFailureKey('render', '10', new PlacementId('b', 1, 1)), 'worker unavailable', 1, false,
        );
        $this->register('a', self::HOSTED, new HostedAgentsPicture([$entry], null, [$failure]));
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $held = $this->session('a', 'b');
        $last = $held->session->admittedThrough();
        self::assertTrue($held->session->hasReceipt($last));
        $old = $this->fresh('b', $this->session('b', 'a'), self::HOSTED);
        self::assertEquals([$entry], $old->agents);
        self::assertEquals([$failure], $old->failures());

        $writer = $held->writer();
        $offset = count($pipe->deliveredFrames('a'));
        $bytes = $pipe->movedBytes();
        new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($writer, 0);
        $snapshot = new PeerTopicSnapshotDTO(self::HOSTED, 2, new HostedAgentsPicture([], null));
        $this->network->within('a', static fn () => $held->placementTopic(self::HOSTED)->offer($snapshot, $snapshot->toJson(), []));
        self::assertSame($last + 1, $held->session->admittedThrough());

        $server = $this->network->server('a');
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('after-hosted-snapshot'), new SignalData(), [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value],
        );
        $this->network->within('a', static function () use ($server, $signal): void {
            foreach (['9', '10', 'independent'] as $index) {
                self::assertTrue($server->sendSignalToNode('b', 'render', $index, $signal));
            }
        });
        self::assertSame($bytes, $pipe->movedBytes());
        $this->network->within('a', $writer->write(...));
        $this->network->run();

        $frames = array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_slice($pipe->deliveredFrames('a'), $offset),
        );
        self::assertSame(
            [PeerSignalDTO::MESSAGE_TYPE, PeerTopicSnapshotDTO::MESSAGE_TYPE, PeerSignalDTO::MESSAGE_TYPE, PeerSignalDTO::MESSAGE_TYPE],
            array_column($frames, PeerDTO::TYPE),
        );
        self::assertSame($last + 1, $frames[1][PeerSessionWire::FIELD_SEQUENCE]);
        $sent = PeerTopicSnapshotDTO::fromArray($frames[1]);
        self::assertSame(self::HOSTED, $sent->topic);
        self::assertSame(2, $sent->version);
        self::assertSame([], $sent->picture->agents);
        self::assertSame([], $sent->picture->failures());
        foreach ([0 => 'independent', 2 => '9', 3 => '10'] as $offset => $index) {
            self::assertArrayNotHasKey(PeerSessionWire::FIELD_SEQUENCE, $frames[$offset]);
            $sentSignal = PeerSignalDTO::fromArray($frames[$offset]);
            self::assertSame('render', $sentSignal->agentType);
            self::assertSame($index, $sentSignal->agentIndex);
            self::assertSame($signal->toArray(), $sentSignal->signal->toArray());
        }
    }

    /**
     * @param bool $deltas Publish the first addresses as deltas instead of a full picture
     */
    #[TestWith([false], 'held snapshot')]
    #[TestWith([true], 'held address deltas')]
    public function testTheNextHostedSnapshotOrdersVerdictsForHeldAddresses(bool $deltas): void
    {
        $pipe = $this->connect();
        $this->hosted('a');
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $source = $this->session('b', 'a');
        $stream = $this->session('a', 'b')->rtSyncStream();
        $settle = $this->holdHostedOrderWrites();
        $entry = new PeerPlacedAgentEntry('render', 'active');
        $failure = new HostedAgentFailure(new HostedAgentFailureKey('render', 'failed', new PlacementId('a', 1, 1)), 'No worker', 1, false);
        $first = new HostedAgentsPicture([$entry], null, [$failure]);
        $empty = new HostedAgentsPicture([], null);
        $version = PeerTopicSnapshotDTO::FIRST_VERSION;
        $this->sendHostedOrderWrite($stream, 'first');
        if ($deltas) {
            $this->sendFrame('a', 'b', new PeerTopicChangeDTO(self::HOSTED, ++$version, new HostedAgentsChange($entry)));
            $this->sendFrame('a', 'b', new PeerTopicChangeDTO(self::HOSTED, ++$version, new HostedAgentsChange($failure)));
        } else {
            $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, ++$version, $first));
        }
        $this->sendHostedOrderWrite($stream, 'second');
        $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, ++$version, $empty));

        $observed = [];
        $onOutcome = function (PeerRequestOutcome $outcome) use ($source, &$observed): void {
            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            self::assertInstanceOf(PeerPlacementVerdictDTO::class, $outcome->reply);
            $observed[$outcome->reply->agentIndex][] = $this->fresh('b', $source, self::HOSTED);
        };
        foreach ([$entry->agentIndex, $failure->key->agentIndex, 'independent'] as $index) {
            $this->sendHostedVerdict($source, $index, $onOutcome);
        }
        $this->flushHostedOrderControls();
        $snapshots = array_filter(
            $this->framesOf($pipe, 'a', PeerTopicSnapshotDTO::MESSAGE_TYPE),
            static fn (array $header): bool => $header[PeerTopicSnapshotDTO::FIELD_TOPIC] === self::HOSTED->value,
        );
        self::assertSame($deltas ? [0, 2] : [0, 1, 2], array_column($snapshots, PeerSessionWire::FIELD_AFTER));
        if ($deltas) {
            self::assertSame([1, 1], array_column($this->framesOf($pipe, 'a', PeerTopicChangeDTO::MESSAGE_TYPE), PeerSessionWire::FIELD_AFTER));
        }
        foreach ($this->framesOf($pipe, 'a', PeerRequestOutcomeDTO::MESSAGE_TYPE) as $outcome) {
            self::assertArrayNotHasKey(PeerSessionWire::FIELD_AFTER, $outcome);
        }
        self::assertEquals(['independent' => [$empty]], $observed);
        self::assertTrue($source->holdsHostedFact('render:active'));
        self::assertTrue($source->holdsHostedFact('render:failed'));
        self::assertFalse($source->holdsHostedFact('render:independent'));

        $settle('first');
        self::assertEquals($first, $this->fresh('b', $source, self::HOSTED));
        self::assertEquals(['independent' => [$empty]], $observed, 'Both removed addresses still wait for the second snapshot');

        $settle('second');
        self::assertFalse($source->holdsHostedFact('render:active'));
        self::assertSame($version, $source->placementTopic(self::HOSTED)->copyVersion());
        self::assertEquals(['independent' => [$empty], 'active' => [$empty], 'failed' => [$empty]], $observed);

        $this->sendHostedOrderWrite($stream, 'third');
        $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, ++$version, $empty));
        $this->sendHostedVerdict($source, $entry->agentIndex, $onOutcome);
        $this->flushHostedOrderControls();
        self::assertSame($version - 1, $source->placementTopic(self::HOSTED)->copyVersion());
        self::assertEquals([$empty, $empty], $observed[$entry->agentIndex], 'Released publications no longer cover the address');
        $settle('third');
        self::assertSame($version, $source->placementTopic(self::HOSTED)->copyVersion());
    }

    /** A repair covers the last applied addresses while its copy is stale. */
    public function testTheRepairOrdersAVerdictForAnAddressInTheStaleHostedCopy(): void
    {
        $this->connect();
        $entry = new PeerPlacedAgentEntry('render', 'active');
        $this->hosted('a', [$entry]);
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $source = $this->session('b', 'a');
        $version = PeerTopicSnapshotDTO::FIRST_VERSION + 2;
        $change = new HostedAgentsChange(new PeerPlacedAgentEntry('render', 'later'));
        $this->sendFrame('a', 'b', new PeerTopicChangeDTO(self::HOSTED, $version, $change));
        $this->network->run();
        self::assertNull($this->fresh('b', $source, self::HOSTED));
        self::assertSame(PeerTopicSnapshotDTO::FIRST_VERSION, $source->placementTopic(self::HOSTED)->copyVersion());

        $settle = $this->holdHostedOrderWrites();
        $this->sendHostedOrderWrite($this->session('a', 'b')->rtSyncStream(), 'repair');
        $empty = new HostedAgentsPicture([], null);
        $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, $version, $empty));
        $observed = [];
        $this->sendHostedVerdict($source, $entry->agentIndex, function (PeerRequestOutcome $outcome) use ($source, &$observed): void {
            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            self::assertInstanceOf(PeerPlacementVerdictDTO::class, $outcome->reply);
            $observed[] = $this->fresh('b', $source, self::HOSTED);
        });
        $this->flushHostedOrderControls();
        self::assertNull($this->fresh('b', $source, self::HOSTED));
        self::assertSame([], $observed);

        $settle('repair');
        self::assertSame($version, $source->placementTopic(self::HOSTED)->copyVersion());
        self::assertEquals([$empty], $observed);
    }

    /** The master publishes a hosted fact on a later pass, while a restart is answered at once. */
    public function testARestartIsAnsweredAfterTheFactItPublished(): void
    {
        $this->connect();
        $id = new PlacementId('b', 1, 1);
        $running = new PeerPlacedAgentEntry('render', '9', $id, PlacementState::Started, workerStarted: true);
        $restarting = new PeerPlacedAgentEntry('render', '9', $id, PlacementState::Placing);
        $publisher = $this->hosted('a', [$running]);
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $server = $this->network->server('a');
        $later = [];
        $server->setSourceInterestDelivery(static function (Closure $delivery) use (&$later): void {
            $later[] = $delivery;
        });
        $door = $this->createStub(AgentRestartDoor::class);
        $door->method('requestPeerAgentRestart')->willReturnCallback(static function () use ($publisher, $restarting): void {
            $publisher->publish(new HostedAgentsChange($restarting), [PeerLink::orderAgentId('render', '9')]);
        });
        new ReflectionProperty(PeerServer::class, 'agentRestartDoor')->setValue($server, $door);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($server, new ClusterPlacement('a', $server, new FakePlacementExecutor()));

        $seen = [];
        $source = $this->session('b', 'a');
        $onOutcome = function (PeerRequestOutcome $outcome) use ($source, &$seen): void {
            self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
            $seen[] = $this->fresh('b', $source, self::HOSTED)->agents;
        };
        $restart = new PeerAgentRestartDTO('restart', 'b', 'render', '9', null, false);
        $this->network->within('b', fn () => $this->network->server('b')->request('a', $restart, $onOutcome));
        $settle = function (): void {
            for ($round = 0; $round < 4; ++$round) {
                $this->flushHostedOrderControls();
            }
        };
        $settle();
        self::assertCount(1, $later);
        self::assertSame([], $seen);

        $this->deliverPublications($later[0](new SignalDispatch(null, static function (): Generator {
            yield from [];
        })));
        $settle();
        self::assertEquals([[$restarting]], $seen);
    }

    #[TestWith([true], 'an already offered fact orders the commands')]
    #[TestWith([false], 'a later fact leaves the accepted floor intact')]
    public function testFreezeKeepsTheOriginalHostedFloorAndRestartOrder(bool $factFirst): void
    {
        $pauseRt = $this->controlRtWake('a');
        $pipe = $this->connect();
        $entry = new PeerPlacedAgentEntry('render', '9');
        $publisher = $this->hosted('a', [$entry]);
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $a = $this->session('a', 'b');
        $b = $this->session('b', 'a');
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $node) =>
            new RtReplicaOriginMap()->captureConfirmation($node, new RtNodeSourceMap()));
        $sink->method('applyRemoteRtSync')->willReturnCallback(static fn (string $node, string $type, SignalDTO $signal) =>
            RtSyncStreamSettle::settle($signal->data, true));
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $server = $this->network->server('a');
        $stream = $a->rtSyncStream();
        $pauseRt($stream);
        $this->network->within('a', static function () use ($stream, $server): void {
            $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
            $server->retainLocalFreezeWindowInput(new FreezeWindowInput('hosted-floor', null, []));
        });
        $this->tick('a');

        $key = PeerLink::orderAgentId($entry->agentType, $entry->agentIndex);
        $publish = fn (): Generator => $this->network->within('a', static fn () => $server->captureBroadcastDelivery(
            static fn () => $publisher->publish(new HostedAgentsChange(new HostedAgentRemoval($entry->agentType, $entry->agentIndex, null)), [$key]),
        ));
        $publication = $factFirst ? $publish() : null;
        $last = $a->session->admittedThrough();
        $orders = [
            new PeerAgentRestartDTO('restart-a', 'a', 'render', '9', null, false),
            new PeerPlaceAgentDTO('render', '10', new PlacementId('a', 1, 1)),
            new PeerStopAgentDTO('render', '10', 1, 'stop-b'),
            new PeerAgentRestartDTO('restart-b', 'a', 'render', '10', null, false),
        ];
        $this->network->within('a', static function () use ($server, $orders): void {
            foreach ($orders as $order) {
                $server->request('b', $order, static fn () => null);
            }
        });
        $publication ??= $publish();
        self::assertSame($last, $a->session->admittedThrough());
        self::assertTrue($a->placementTopic(self::HOSTED)->holdsAgent($key));

        $this->network->within('a', static fn () => $stream->pump(new RtWorkBudget()));
        for ($round = 0; $round < ScriptedPeerNetwork::MAX_ROUNDS && $a->session->admittedThrough() === $last; ++$round) {
            $this->tick('a');
            $this->tick('b');
            $this->network->run();
        }
        self::assertSame($last + 1, $a->session->admittedThrough());
        $this->network->within('a', static fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        self::assertSame($last + ($factFirst ? 1 : 5), $a->session->admittedThrough());
        self::assertEquals([$entry], $this->fresh('b', $b, self::HOSTED)->agents);

        $this->deliverPublications($publication);
        for ($round = 0; $round < ScriptedPeerNetwork::MAX_ROUNDS && $b->session->receivedThrough() < $last + 6; ++$round) {
            $this->tick('a');
            $this->tick('b');
            $this->network->run();
        }
        $numbered = $this->numberedAfter($pipe, 'a', $last);
        $types = array_map(static fn (PeerDTO $order): string => $order->getType(), $orders);
        self::assertSame($factFirst
            ? [PeerFreezePartDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE, ...$types]
            : [PeerFreezePartDTO::MESSAGE_TYPE, ...$types, PeerTopicChangeDTO::MESSAGE_TYPE], array_column($numbered, PeerDTO::TYPE));
        self::assertSame(range($last + 1, $last + 6), array_column($numbered, PeerSessionWire::FIELD_SEQUENCE));
        self::assertSame($last + 6, $b->session->receivedThrough());
        self::assertSame([], $this->fresh('b', $b, self::HOSTED)->agents);
    }

    #[TestWith([false, false], 'old and new admissions take one position each')]
    #[TestWith([true, false], 'old permission is withdrawn')]
    #[TestWith([false, true], 'session ends with the successor queued')]
    #[TestWith([false, false, false], 'synchronous admission holds the same keys')]
    public function testHostedCallbackKeepsItsPlacementOrderUntilItReturns(bool $refuse, bool $end, bool $factFirst = true): void
    {
        $pipe = $this->connect();
        $entry = new PeerPlacedAgentEntry('render', '9');
        $publisher = $this->hosted('a', [$entry]);
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $held = $this->session('a', 'b');
        $server = $this->network->server('a');
        $key = PeerLink::orderAgentId($entry->agentType, $entry->agentIndex);
        $publication = !$factFirst ? null : $this->network->within('a', static fn () => $server->captureBroadcastDelivery(
            static fn () => $publisher->publish(new HostedAgentsChange(new HostedAgentRemoval($entry->agentType, $entry->agentIndex, null)), [$key]),
        ));
        $last = $held->session->admittedThrough();
        $boundary = $factFirst ? $last + 1 : $last;
        $old = new PeerStopAgentDTO('render', '9', 1, 'old');
        $new = new PeerStopAgentDTO('render', '10', 1, 'new');
        $outcomes = [];
        $done = static function (string $id) use (&$outcomes): Closure {
            return static function (PeerRequestOutcome $outcome) use (&$outcomes, $id): void {
                $outcomes[$id][] = $outcome->outcome;
            };
        };
        $this->network->within('a', static fn () => $server->request('b', $old, $done($old->stopId), static function () use (
            $server, $held, $new, $done, $boundary, $refuse, $end,
        ): bool {
            self::assertSame($boundary, $held->session->admittedThrough());
            $server->request('b', $new, $done($new->stopId));
            self::assertSame($boundary, $held->session->admittedThrough());
            if ($end) {
                $held->session->end(PeerSessionEndReason::PeerEnded);
            }
            return !$refuse;
        }));
        self::assertSame($factFirst ? $last : $last + 1, $held->session->admittedThrough());
        if ($publication !== null) {
            $this->deliverPublications($publication);
        }
        for ($round = 0; $round < 4; ++$round) {
            $this->tick('a');
            $this->tick('b');
            $this->network->run();
        }
        $stops = $this->framesOf($pipe, 'a', PeerStopAgentDTO::MESSAGE_TYPE);
        self::assertSame($end ? [] : ($refuse ? ['new'] : ['old', 'new']), array_column($stops, PeerStopAgentDTO::FIELD_STOP_ID));
        self::assertSame($end ? [] : ($refuse ? [$boundary + 1] : [$boundary + 1, $boundary + 2]),
            array_column($stops, PeerSessionWire::FIELD_SEQUENCE));
        self::assertCount(1, $outcomes['old']);
        self::assertCount(1, $outcomes['new']);
        if ($refuse || $end) {
            self::assertSame([DeliveryOutcome::NotDelivered], $outcomes['old']);
        }
        if ($end) {
            self::assertSame([DeliveryOutcome::NotDelivered], $outcomes['new']);
        }
    }

    public function testTheSameVersionRepairFencesOnlyAddressesKnownByThatSession(): void
    {
        $pipe = $this->connect();
        $reader = new PeerPlacedAgentEntry('reader', '5');
        $this->hosted('a', [$reader]);
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->network->run();
        $session = $this->session('a', 'b');
        $last = $session->session->counters()->sent;
        $topic = $session->placementTopic(self::HOSTED);
        $key = PeerLink::orderAgentId($reader->agentType, $reader->agentIndex);

        $this->network->within('a', $topic->requestSnapshot(...));
        self::assertTrue($topic->holdsAgent($key));
        self::assertFalse($topic->holdsAgent(PeerLink::orderAgentId('other', null)));
        $this->request('a', 'b', new PeerStopAgentDTO($reader->agentType, $reader->agentIndex, 1, 'stop-after-repair'));
        self::assertSame($last, $session->session->counters()->sent);

        $this->tick('a');
        $this->network->run();
        $this->tick('a');
        $this->network->run();
        self::assertSame(
            [PeerTopicSnapshotDTO::MESSAGE_TYPE, PeerStopAgentDTO::MESSAGE_TYPE],
            array_column($this->numberedAfter($pipe, 'a', $last), PeerDTO::TYPE),
        );
        self::assertFalse($topic->holdsAgent($key));
    }

    #[TestWith([true], 'hosted fact before placement')]
    #[TestWith([false], 'placement before hosted fact')]
    public function testTheFollowerReconcilesBothOrdersOfThePublishedProof(bool $factFirst): void
    {
        [$placement, $reader] = $this->pageMirrorReader('b');
        $address = new AgentId('render', '9');
        $initialSlot = $this->indexMirrorPage($reader->router, $address, 'original');
        $original = $this->mirrorEntry($address, new PlacementId('a', 1, 1));
        $replacement = $this->mirrorEntry($address, new PlacementId('a', 1, 2), str_repeat('b', 32));

        $server = $this->network->server('b');
        $server->registerHostedAgentsTopic($placement);
        $server->registerPlacementViewTopic($placement);
        $hosted = $this->hosted('a', [$original]);
        $view = $this->view('a', $this->mirrorView('a', 1, 'a', $original));
        $this->network->within('b', fn () => $this->observeMaster('a', 1));
        $this->connect();
        $this->start('b', 'a', self::HOSTED);
        $this->start('b', 'a', self::VIEW);

        $offers = [];
        $reader->setListener(static function (AgentId $address, PageMirrorProof $proof, ?int $through) use (&$offers): void {
            $offers[] = [$address->index, $proof->order, $proof->generation, $through];
        });
        $this->network->run();
        $this->tick('b');
        self::assertEquals([['9', $original->placementId, null, $initialSlot]], $offers);

        $sendFact = static fn () => $hosted->publish(new HostedAgentsChange($replacement));
        $sendView = fn () => $view->publish(new PlacementViewChange($this->mirrorView('a', 2, 'a', $replacement)));
        $this->network->within('a', $factFirst ? $sendFact : $sendView);
        $this->network->run();
        self::assertNull($this->network->within('b', fn () => $reader->currentProof($address)));
        $this->tick('b');
        self::assertCount(1, $offers);

        $this->network->within('a', $factFirst ? $sendView : $sendFact);
        $this->network->run();
        $lateSlot = $this->indexMirrorPage($reader->router, $address, 'later');
        self::assertGreaterThan($initialSlot, $lateSlot);
        self::assertTrue($this->loops['b']->hasReadyWork());
        $this->tick('b');
        self::assertEquals(['9', $replacement->placementId, $replacement->pageMirrorGeneration, $initialSlot], $offers[1]);
        self::assertCount(2, $offers);

        $legacy = $this->mirrorEntry($address, $replacement->placementId);
        $this->network->within('a', static fn () => $hosted->publish(new HostedAgentsChange($legacy)));
        $this->network->run();
        $this->tick('b');
        self::assertEquals(['9', $replacement->placementId, null, null], $offers[2]);

        // A new execution of the same order still differs from the last known generation.
        $restarted = $this->mirrorEntry($address, $replacement->placementId, str_repeat('c', 32));
        $this->network->within('a', static fn () => $hosted->publish(new HostedAgentsChange($restarted)));
        $this->network->run();
        $this->tick('b');
        self::assertEquals(['9', $restarted->placementId, $restarted->pageMirrorGeneration, $lateSlot], $offers[3]);
        self::assertCount(4, $offers);

        $next = $this->mirrorEntry($address, $replacement->placementId, str_repeat('d', 32));
        $this->network->within('a', static fn () => $hosted->publish(new HostedAgentsChange($next)));
        $this->network->run();
        $waiting = $this->network->within('b', fn () => $reader->currentProof($address));
        self::assertInstanceOf(PageMirrorProof::class, $waiting);
        $this->network->within('a', static fn () => $hosted->publish(new HostedAgentsChange(
            new HostedAgentRemoval($next->agentType, $next->agentIndex, $next->placementId),
        )));
        $this->network->run();
        $this->tick('b');
        self::assertFalse($this->network->within('b', fn () => $reader->isCurrent($address, $waiting)));
        self::assertCount(4, $offers);

        $this->indexMirrorPage($reader->router, $address, 'after-withdrawal');
        $this->network->within('a', static fn () => $hosted->publish(new HostedAgentsChange($next)));
        $this->network->run();
        $this->tick('b');
        self::assertEquals(['9', $next->placementId, $next->pageMirrorGeneration, $lateSlot], $offers[4]);
        self::assertCount(5, $offers);
    }

    public function testRepairAndPublisherReconnectionWakeTheSameLaunchWithoutAnotherCohort(): void
    {
        [$placement, $reader] = $this->pageMirrorReader('b');
        $address = new AgentId('render', '9');
        $entry = $this->mirrorEntry($address, new PlacementId('a', 1, 1), str_repeat('a', 32));
        $initialSlot = $this->indexMirrorPage($reader->router, $address, 'original');
        $server = $this->network->server('b');
        $server->registerHostedAgentsTopic($placement);
        $server->registerPlacementViewTopic($placement);
        $author = $this->network->server('a');
        $publisher = $this->hosted('a', [$entry]);
        $this->view('a', $this->mirrorView('a', 1, 'a', $entry));
        $this->network->within('b', fn () => $this->observeMaster('a', 1));
        $pipe = $this->connect();
        $this->start('b', 'a', self::HOSTED);
        $this->start('b', 'a', self::VIEW);
        $cutoffs = [];
        $reader->setListener(static function (AgentId $address, PageMirrorProof $proof, ?int $through) use (&$cutoffs): void {
            $cutoffs[] = $through;
        });
        $this->network->run();
        $this->tick('b');
        $original = $this->network->within('b', fn () => $reader->currentProof($address));
        self::assertInstanceOf(PageMirrorProof::class, $original);
        self::assertSame([$initialSlot], $cutoffs);

        $snapshot = $publisher->snapshot();
        $this->sendFrame('a', 'b', $snapshot);
        $this->network->run();
        $this->tick('b');
        self::assertSame([$initialSlot], $cutoffs);

        $held = $this->network->within('a', static fn () => $author->captureBroadcastDelivery(
            static function () use ($publisher, $entry): void {
                $publisher->publish(new HostedAgentsChange($entry));
                $publisher->publish(new HostedAgentsChange($entry));
            },
        ));
        $latest = new PeerTopicChangeDTO(self::HOSTED, $publisher->currentVersion(), new HostedAgentsChange($entry));
        $this->sendFrame('a', 'b', $latest);
        $this->sendFrame('a', 'b', $snapshot);
        $this->network->run();
        self::assertNull($this->network->within('b', fn () => $reader->currentProof($address)));
        self::assertSame([$initialSlot], $cutoffs);

        $this->sendFrame('a', 'b', $publisher->snapshot());
        unset($held);
        $this->network->run();
        $this->tick('b');
        self::assertSame([$initialSlot, null], $cutoffs);
        self::assertFalse($this->network->within('b', fn () => $reader->isCurrent($address, $original)));
        $repaired = $this->network->within('b', fn () => $reader->currentProof($address));
        self::assertInstanceOf(PageMirrorProof::class, $repaired);

        $source = $this->session('b', 'a');
        $writer = $source->writer();
        $pipe->cut();
        $this->network->run();
        $replacement = $this->connect('b', 'a');
        self::assertSame($source, $this->session('b', 'a'));
        self::assertNotSame($writer, $source->writer());
        self::assertTrue($this->network->within('b', fn () => $reader->isCurrent($address, $repaired)));
        self::assertSame([$initialSlot, null], $cutoffs);

        $replacement->cut();
        $this->network->run();
        $this->network->outlast('b', 'a');
        $this->network->outlast('a', 'b');
        $this->connect();
        self::assertNotSame($source, $this->session('b', 'a'));
        $this->start('b', 'a', self::HOSTED);
        $this->start('b', 'a', self::VIEW);
        $this->network->run();
        $this->tick('b');
        self::assertSame([$initialSlot, null, null], $cutoffs);
        self::assertFalse($this->network->within('b', fn () => $reader->isCurrent($address, $repaired)));
    }

    public function testAnInheritedOrderKeepsItsBasisUntilALegacyWorkerMoves(): void
    {
        [$placement, $reader] = $this->pageMirrorReader('b');
        $this->network->addNode('c');
        $this->attachLoop('c');
        $address = new AgentId('render', '9');
        $cutoff = $this->indexMirrorPage($reader->router, $address, 'original');
        $entry = $this->mirrorEntry($address, new PlacementId('a', 1, 1));
        $moved = $this->mirrorEntry($address, new PlacementId('c', 2, 1));
        $server = $this->network->server('b');
        $server->registerHostedAgentsTopic($placement);
        $server->registerPlacementViewTopic($placement);
        $formerHost = $this->hosted('a', [$entry]);
        $this->hosted('c');
        $this->view('a', $this->mirrorView('a', 1, 'a', $entry));
        $this->view('c', $this->mirrorView('c', 1, 'a', $entry, 2));
        $this->network->within('b', fn () => $this->observeMaster('a', 1));
        $this->connect('a', 'b');
        $this->connect('c', 'b');

        $offers = [];
        $reader->setListener(static function (AgentId $owner, PageMirrorProof $proof, ?int $through) use (&$offers): void {
            $offers[] = [$proof->nodeId, $through];
        });
        $this->tick('b');
        self::assertSame([['a', $cutoff]], $offers);

        $this->network->within('b', fn () => $this->observeMaster('c', 2));
        $this->network->run();
        $this->tick('b');
        self::assertSame([['a', $cutoff], ['a', null]], $offers);
        $this->sendFrame('c', 'b', new PeerTopicSnapshotDTO(self::HOSTED, 2, new HostedAgentsPicture([$moved], null)));
        $this->network->run();
        self::assertEquals([$moved], $this->fresh('b', $this->session('b', 'c'), self::HOSTED)?->agents);
        $joinedCutoff = $this->indexMirrorPage($reader->router, $address, 'during-move');
        $movedView = $this->mirrorView('c', 2, 'c', $moved, 2);
        $source = $this->session('b', 'c');
        $version = $source->placementTopic(self::VIEW)->copyVersion() + 1;
        $this->network->within('b', static function () use ($server, $placement, $source, $version, $movedView): void {
            // Accept the view in the placement phase while the hosted address pass is still queued.
            $server->onTopicChangeReceived($source, new PeerTopicChangeDTO(self::VIEW, $version, new PlacementViewChange($movedView)));
            $placement->dispatchReady();
        });
        self::assertEquals($movedView, $this->fresh('b', $source, self::VIEW));
        self::assertEquals($moved->placementId, $this->network->within('b', fn () => $placement->confirmedWorkerOrder('render:9', 'c')));
        $proof = $this->network->within('b', fn () => $reader->currentProof($address));
        self::assertInstanceOf(PageMirrorProof::class, $proof);
        $this->tick('b');
        self::assertSame([['a', $cutoff], ['a', null], ['c', $joinedCutoff]], $offers);

        $this->network->within('a', static fn () => $formerHost->publish(new HostedAgentsChange(
            new HostedAgentRemoval($entry->agentType, $entry->agentIndex, $entry->placementId),
        )));
        $this->network->run();
        $this->tick('b');
        self::assertTrue($this->network->within('b', fn () => $reader->isCurrent($address, $proof)));
        self::assertCount(3, $offers);
    }

    public function testASnapshotFinishesItsOriginalAddressCohortWithoutAnotherFrame(): void
    {
        [$placement, $reader] = $this->pageMirrorReader('b');
        $server = $this->network->server('b');
        $server->registerHostedAgentsTopic($placement);
        $server->registerPlacementViewTopic($placement);
        $this->hosted('a');
        $entries = $records = $routes = [];
        for ($number = 1; $number <= 70; ++$number) {
            $address = new AgentId('render', (string)$number);
            $entry = $this->mirrorEntry($address, new PlacementId('a', 1, $number));
            if ($number < 70) {
                $cutoff = $this->indexMirrorPage($reader->router, $address, 'page-' . $number);
            }
            $entries[] = $entry;
            $routes[] = new PeerPlacedAgentEntry($entry->agentType, $entry->agentIndex);
            $records[] = new PlacementRecord($entry->agentType, $entry->agentIndex, 'a', PlacementState::Started,
                placementId: $entry->placementId, workerStarted: true);
        }
        $this->view('a', new PlacementViewPicture(new PlacementView('a', ['a' => $routes], new PlacementSnapshot('a', 1, 1, $records))));
        $this->network->within('b', fn () => $this->observeMaster('a', 1));
        $this->connect();
        $offers = [];
        $reader->setListener(static function (AgentId $owner, PageMirrorProof $proof, ?int $through) use (&$offers): void {
            $offers[$owner->index] = $through;
        });
        $this->tick('b');
        $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, 2, new HostedAgentsPicture($entries, null)));
        $this->network->run();
        $this->indexMirrorPage($reader->router, $address, 'too-late');

        $this->tick('b');
        self::assertNotEmpty($offers);
        self::assertLessThan(69, count($offers));
        self::assertTrue($this->loops['b']->hasReadyWork());
        for ($turn = 0; $turn < 4; ++$turn) {
            $this->tick('b');
        }
        ksort($offers);
        self::assertSame(array_fill_keys(range(1, 69), $cutoff), $offers);
    }

    public function testPlacementViewsKeepProgressAndRevisitTheEarlierAddresses(): void
    {
        [$placement, $reader] = $this->pageMirrorReader('b');
        $server = $this->network->server('b');
        $server->registerHostedAgentsTopic($placement);
        $server->registerPlacementViewTopic($placement);
        $publisher = $this->hosted('a');
        for ($number = 1; $number <= 130; ++$number) {
            $cutoff = $this->indexMirrorPage($reader->router, new AgentId('render', (string)$number), 'page-' . $number);
        }
        $first = $this->mirrorEntry(new AgentId('render', '1'), new PlacementId('a', 1, 1));
        $last = $this->mirrorEntry(new AgentId('render', '130'), new PlacementId('a', 1, 130));
        $view = static function (int $revision, PeerPlacedAgentEntry ...$confirmed): PlacementViewPicture {
            $unrelated = new PeerPlacedAgentEntry('render', 'unrelated', new PlacementId('a', 1, 130 + $revision));
            $entries = [...$confirmed, $unrelated];
            $records = array_map(static fn (PeerPlacedAgentEntry $entry): PlacementRecord => new PlacementRecord(
                $entry->agentType, $entry->agentIndex, 'a', PlacementState::Started,
                placementId: $entry->placementId, workerStarted: true,
            ), $entries);
            return new PlacementViewPicture(new PlacementView(
                'a', ['a' => $entries], new PlacementSnapshot('a', 1, $revision, $records),
            ));
        };
        $viewPublisher = $this->view('a', $view(1));
        $this->network->within('b', fn () => $this->observeMaster('a', 1));
        $this->connect();
        $offers = [];
        $reader->setListener(static function (AgentId $owner, PageMirrorProof $proof, ?int $through) use (&$offers): void {
            $offers[] = [$owner->index, $through];
        });
        $this->network->within('a', static function () use ($publisher, $first, $last): void {
            $publisher->publish(new HostedAgentsChange($first));
            $publisher->publish(new HostedAgentsChange($last));
        });
        $this->network->run();
        for ($turn = 0; $turn < 6; ++$turn) {
            $this->tick('b');
        }
        self::assertSame([], $offers);

        for ($revision = 2; $revision <= 7; ++$revision) {
            $picture = $revision === 2 ? $view($revision, $last) : $view($revision, $first, $last);
            $this->network->within('a', static fn () => $viewPublisher->publish(new PlacementViewChange($picture)));
            $this->network->run();
            $this->tick('b');
        }
        self::assertContains(['130', $cutoff], $offers);
        for ($turn = 0; $turn < 10; ++$turn) {
            $this->tick('b');
        }
        sort($offers);
        self::assertSame([['1', $cutoff], ['130', $cutoff]], $offers);
        self::assertFalse($this->loops['b']->hasReadyWork());
    }

    public function testLocalStartReachesTheReaderOnlyAfterItsWriteBarrier(): void
    {
        $executor = new FakePlacementExecutor();
        $executor->waitsForWorker = true;
        $mesh = new FakePlacementMesh(['a' => ['slots=10']], online: ['a']);
        $placement = new ClusterPlacement('a', $mesh, $executor);
        [, $reader] = $this->pageMirrorReader('a', $placement);
        $address = new AgentId('render', '9');
        $cutoff = $this->indexMirrorPage($reader->router, $address, 'original');
        $offers = [];
        $reader->setListener(static function (AgentId $owner, PageMirrorProof $proof, ?int $through) use (&$offers): void {
            $offers[] = [$proof, $through];
        });
        $this->network->within('a', static function () use ($placement, $address): void {
            $placement->onBecameLeader(1000.0, 1);
            $placement->placeAgentOnBestNode($address->type, $address->index);
        });
        $order = $placement->localPlacementId('render:9');
        self::assertInstanceOf(PlacementId::class, $order);
        $executor->seatedWorkerId = 7;
        $execution = $this->createStub(AgentDaemonInterface::class);
        $finish = null;
        $this->network->within('a', static function () use ($placement, $address, $order, $execution, &$finish): void {
            $placement->noteAgentStarted($address->type, $address->index, placementId: $order, execution: $execution,
                afterWrites: static function (Closure $published) use (&$finish): void {
                    $finish = $published;
                });
        });
        self::assertEquals($order, $this->network->within('a', static fn () => $placement->confirmedWorkerOrder('render:9', 'a')));
        self::assertNull($this->network->within('a', fn () => $reader->currentProof($address)));
        $this->tick('a');
        self::assertSame([], $offers);

        $this->network->within('a', $finish);
        $this->indexMirrorPage($reader->router, $address, 'later');
        self::assertTrue($this->loops['a']->hasReadyWork());
        $this->tick('a');
        self::assertCount(1, $offers);
        self::assertSame($cutoff, $offers[0][1]);
        self::assertNotNull($offers[0][0]->generation);
        self::assertTrue($this->network->within('a', fn () => $reader->isCurrent($address, $offers[0][0])));
    }

    #[TestWith([false], 'gap after a fresh copy')]
    #[TestWith([true], 'gap before the first fresh copy')]
    public function testAGapRetriesTheRequestAndHealsWithoutANewPublication(bool $beforeFirst): void
    {
        $pipe = $this->connect();
        $publisher = $this->view('a', $this->viewPicture('a', 1));
        if (!$beforeFirst) {
            $this->view('b');
            $this->start('b', 'a', self::VIEW);
        }
        $this->start('a', 'b', self::VIEW);
        $this->network->run();
        if ($beforeFirst) {
            $this->view('b');
        }

        $latest = $this->viewPicture('a', 3);
        $walk = $this->holdViewPublications($publisher, $latest);
        $this->sendFrame('a', 'b', new PeerTopicChangeDTO(self::VIEW, 3, new PlacementViewChange($latest)));
        $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::VIEW, 2, $this->viewPicture('a', 2)));
        $this->network->run();
        $a = $this->session('a', 'b');
        $b = $this->session('b', 'a');
        $writer = $b->writer();
        self::assertNull($this->fresh('b', $b, self::VIEW));
        self::assertSame($beforeFirst ? [] : [1, 1], array_column($this->observations('b', self::VIEW), 1));

        $this->fillPhysicalQueue($writer);
        $last = $b->session->counters()->sent;
        $this->tick('b');
        self::assertSame($last, $b->session->counters()->sent, 'The first recovery request acquired no position');
        $repairPipe = $pipe;
        if ($beforeFirst) {
            $this->network->run();
        } else {
            $pipe->cut();
            $this->network->run();
            $repairPipe = $this->connect();
            self::assertSame($b, $this->session('b', 'a'));
            self::assertNotSame($writer, $b->writer());
        }
        $this->tick('b');
        self::assertSame($last + 1, $b->session->counters()->sent);
        if ($beforeFirst) {
            $this->fillPhysicalQueue($a->writer());
            $this->deliverPublications($walk);
            $this->network->within('a', $a->writer()->write(...));
            $this->tick('a');
        }
        $this->network->within('b', $b->writer()->write(...));
        $this->network->within('a', $a->writer()->read(...));
        $requests = array_values(array_filter($repairPipe->deliveredFrames('b'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerTopicResyncDTO::MESSAGE_TYPE));
        self::assertCount(1, $requests);
        $duplicate = $requests[0] . "\n";
        self::assertSame(strlen($duplicate), $repairPipe->endFor('b')->write($duplicate));
        $this->network->run();
        $this->tick('a');
        $this->network->run();
        $this->tick('b');

        self::assertEquals($latest, $this->fresh('b', $b, self::VIEW));
        self::assertSame($beforeFirst ? [3] : [1, 1, 3], array_column($this->observations('b', self::VIEW), 1));
        self::assertSame($a, $this->session('a', 'b'));
        self::assertSame($last + 1, $b->session->counters()->sent);
        if (!$beforeFirst) {
            $this->deliverPublications($walk);
        }
        $this->network->run();
        $versions = $this->snapshotVersions($pipe, 'a', self::VIEW);
        if ($repairPipe !== $pipe) {
            $versions = [...$versions, ...$this->snapshotVersions($repairPipe, 'a', self::VIEW)];
        }
        self::assertSame([1, 2, 3], $versions, 'A queued sufficient snapshot also satisfies the request');

        if (!$beforeFirst) {
            $this->assertStandaloneReceiptMakesARequestRunnable($repairPipe);
        }
    }

    /** @param bool $end Whether the exact hosted session ends before it can repair the gap */
    #[TestWith([false], 'a covering snapshot replaces the address evidence')]
    #[TestWith([true], 'session end retires the address evidence')]
    public function testHostedChangesDuringAGapHoldOnlyTheirOwnAddresses(bool $end): void
    {
        $mesh = new FakePlacementMesh(['a' => ['render', 'slots=10'], 'b' => []], online: ['a', 'b']);
        $executor = $this->createStub(PlacementCapabilityRequirements::class);
        $executor->method('requiredCapabilities')->willReturn(['render']);
        $executor->method('fixedRequiredCapabilities')->willReturn(['render']);
        $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        $executor->method('executePlacement')->willReturn(1);
        $placement = new ClusterPlacement('a', $mesh, $executor);
        $this->network->server('a')->registerHostedAgentsTopic($placement);
        $publisher = $this->hosted('b');
        $pipe = $this->connect('b', 'a');
        $this->start('b', 'a', self::HOSTED);
        $this->awaitHostedSnapshot('a', 'b');
        $source = $this->session('a', 'b');
        $topic = $source->placementTopic(self::HOSTED);
        $writer = $source->writer();
        self::assertNotNull($writer);
        self::assertFalse($writer->remoteIdentity()->hasCapability('render'));

        $skipped = new PeerPlacedAgentEntry('render', 'A', new PlacementId('previous', 7, 1), PlacementState::Started, workerStarted: true);
        $first = new PeerPlacedAgentEntry('render', 'B', new PlacementId('previous', 7, 2), PlacementState::Started, workerStarted: true);
        $next = new PeerPlacedAgentEntry('render', 'C', new PlacementId('previous', 7, 3), PlacementState::Started, workerStarted: true);
        $changes = [];
        $server = $this->network->server('b');
        $this->network->within('b', static function () use ($server, $publisher, $skipped, $first, $next, &$changes): void {
            // Hold the normal fan-out so the test can deliver only selected versions before repair.
            $server->captureBroadcastDelivery(static function () use ($publisher, $skipped, $first, $next, &$changes): void {
                foreach ([$skipped, $first, $next, new HostedAgentRemoval('render', 'B', $first->placementId)] as $fact) {
                    $changes[] = $publisher->publish(new HostedAgentsChange($fact));
                }
            });
        });
        [$older, $gap, $later, $removal] = $changes;
        $this->sendFrame('b', 'a', $gap);
        $this->network->run();
        self::assertNull($topic->freshPicture());
        self::assertSame(PeerTopicSnapshotDTO::FIRST_VERSION, $topic->copyVersion());
        self::assertSame($source, $this->session('a', 'b'));
        $this->network->within('a', static function () use ($placement): void {
            $placement->onBecameLeader(1000.0, 8);
            $placement->placeAgentOnNode('render', 'B', 'a');
        });
        self::assertNull($placement->registry()->get('render:B'));

        $this->sendFrame('b', 'a', $later);
        $this->sendFrame('b', 'a', $older);
        $this->sendFrame('b', 'a', $removal);
        $this->sendFrame('b', 'a', new PeerTopicSnapshotDTO(
            self::HOSTED, $later->version, new HostedAgentsPicture([$skipped, $first, $next], null),
        ));
        $this->network->run();
        self::assertNull($topic->freshPicture());
        self::assertTrue($topic->hasObservedHostedAddress(PeerLink::orderAgentId('render', 'B')));
        self::assertFalse($topic->hasObservedHostedAddress(PeerLink::orderAgentId('render', 'A')));
        $this->network->within('a', static function () use ($placement): void {
            $placement->placeAgentOnNode('render', 'C', 'a');
            $placement->placeAgentOnNode('render', 'D', 'a');
        });
        self::assertNull($placement->registry()->get('render:C'));
        self::assertSame('a', $placement->registry()->get('render:D')?->nodeId);

        if ($end) {
            $this->network->within('a', static fn () => $source->session->end(PeerSessionEndReason::Left));
            $this->tick('a');
            self::assertFalse($topic->hasObservedHostedAddress(PeerLink::orderAgentId('render', 'B')));
            self::assertFalse($topic->hasObservedHostedAddress(PeerLink::orderAgentId('render', 'C')));
            return;
        }

        $last = $source->session->counters()->sent;
        $this->tick('a');
        $this->awaitHostedSnapshot('a', 'b', $removal->version);
        $requests = array_filter($this->numberedAfter($pipe, 'a', $last),
            static fn (array $frame): bool => $frame[PeerDTO::TYPE] === PeerTopicResyncDTO::MESSAGE_TYPE);
        self::assertCount(1, $requests);
        self::assertSame($source, $this->session('a', 'b'));
        self::assertFalse($topic->hasObservedHostedAddress(PeerLink::orderAgentId('render', 'B')));
        self::assertTrue($topic->hasObservedHostedAddress(PeerLink::orderAgentId('render', 'C')));
        $this->network->within('a', static fn () => $placement->tick(1001.0));
        self::assertSame('a', $placement->registry()->get('render:B')?->nodeId);
        self::assertSame('b', $placement->registry()->get('render:C')?->nodeId);
    }

    /** @param ?int $prefix Bytes allowed through from the first report, or null to leave it queued */
    #[TestWith([null], 'reports waiting in the FIFO')]
    #[TestWith([0], 'head report staged with no bytes sent')]
    #[TestWith([1], 'head report already started on the wire')]
    public function testNodeReportRevocationReleasesPlacementRepairAtTheWireBoundary(?int $prefix): void
    {
        $capacity = 16384;
        $pipe = $this->connect(capacityBytes: $capacity);
        $mesh = new FakePlacementMesh(['a' => ['slots=10']], linked: ['b']);
        $placement = new ClusterPlacement('a', $mesh, new FakePlacementExecutor());
        $place = new PeerPlaceAgentDTO('reader', '9', new PlacementId('b', 1, 1));
        $this->network->within('a', static fn () => $mesh->receivePlaceRequest($placement, 'b', $place));
        $entry = new PeerPlacedAgentEntry($place->agentType, $place->agentIndex, $place->placementId, PlacementState::Started);
        $this->network->server('a')->registerHostedAgentsTopic($placement, static function (): void {});
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $a = $this->session('a', 'b');
        $b = $this->session('b', 'a');
        $writer = $a->writer();
        $server = $this->network->server('a');

        $pipe->hold('a');
        $ping = new PeerPingDTO('occupy-pipe');
        $json = $ping->toJson();
        $this->network->within('a', function () use ($writer, $ping, $json, $capacity, $prefix): void {
            self::assertSame(PeerSendAdmission::Accepted,
                $writer->sendPackedFrame($ping, str_pad($json, $capacity - strlen("\n") - ($prefix ?? 0))));
            $writer->write();
        });
        self::assertFalse($writer->hasPendingWrite());
        $receiver = $pipe->endFor('b');
        $bytesBeforeReports = $receiver->movedBytes;
        $framesBeforeReports = count($pipe->deliveredFrames('a'));
        $publishReport = new ReflectionMethod($server, 'tickProtectedModeNodeReports');
        $lastReport = new ReflectionProperty($server, 'lastProtectedModeNodeReportAt');
        $interval = Closure::bind(static fn (): float => PeerServer::PROTECTED_MODE_NODE_REPORT_INTERVAL_SEC, null, PeerServer::class)();
        $slots = Closure::bind(static fn (): int => PeerLink::SESSION_FRAMES_PER_WRITE, null, PeerLink::class)();
        for ($i = 0; $i < $slots; ++$i) {
            $this->tick('a');
            $this->network->within('a', fn () => $publishReport->invoke($server, $lastReport->getValue($server) + $interval));
        }
        self::assertFalse($writer->hasPlacementTopicWriteSpace());
        if ($prefix !== null) {
            $this->tick('a');
            $this->network->within('a', $writer->write(...));
            $unstarted = new ReflectionProperty($writer, 'unstartedNodeReport')->getValue($writer);
            self::assertSame($prefix > 0, $unstarted === null);
        }
        $bytesBeforeRevocation = $bytesBeforeReports + ($prefix ?? 0);
        self::assertSame($bytesBeforeRevocation, $receiver->movedBytes);

        $last = $a->session->counters()->sent;
        $acknowledged = $a->session->counters()->acknowledged;
        $this->network->within('a', static fn () => $placement->noteAgentStopped($entry->agentType, $entry->agentIndex));
        $this->tick('a');
        self::assertSame($last, $a->session->counters()->sent);
        self::assertEquals([$entry], $this->fresh('b', $b, self::HOSTED)->agents);

        $leadership = $this->createStub(Leadership::class);
        $leadership->method('leaderId')->willReturn('b');
        $this->network->within('a', static function () use ($server, $leadership): void {
            Hilos::$cluster->registerLeadership($leadership);
            $server->protectedModeReportEpoch();
        });
        $this->network->within('a', $writer->write(...));
        $started = $prefix > 0;
        self::assertSame(!$started, $writer->hasPlacementTopicWriteSpace());
        self::assertSame($bytesBeforeRevocation, $receiver->movedBytes);
        $this->tick('a');
        self::assertSame($acknowledged, $a->session->counters()->acknowledged);
        self::assertSame($writer, $a->writer());
        if ($started) {
            self::assertSame($last, $a->session->counters()->sent, 'The report still owns its position after starting');
        } else {
            self::assertSame($last + 1, $a->session->counters()->sent, 'Revoking the reports alone must position the repair');
        }

        $pipe->release('a');
        for ($turn = 0; $turn < 64 && $this->snapshotVersions($pipe, 'a', self::HOSTED) === [1]; ++$turn) {
            $this->tick('a');
            $this->tick('b');
            $this->network->run();
        }
        self::assertSame([1, 2], $this->snapshotVersions($pipe, 'a', self::HOSTED));
        $positioned = $this->numberedAfter($pipe, 'a', $last);
        self::assertCount(1, $positioned);
        self::assertSame($last + 1, $positioned[0][PeerSessionWire::FIELD_SEQUENCE]);
        self::assertSame([], $positioned[0][PeerTopicSnapshotDTO::FIELD_PICTURE][HostedAgentsPicture::FIELD_AGENTS]);
        if ($started) {
            $frames = array_slice($pipe->deliveredFrames('a'), $framesBeforeReports);
            self::assertInstanceOf(PeerProtectedModeNodeReportDTO::class, PeerDTO::fromWire($frames[1]));
        }
    }

    public function testAChangeWhileTheRepairIsBeingPreparedFollowsItsSnapshot(): void
    {
        $pauseRt = $this->controlRtWake('a');
        $pipe = $this->connect();
        $entry = new PeerPlacedAgentEntry('reader', null);
        $replacement = new PeerPlacedAgentEntry('replacement', null);
        $publisher = null;
        $publisher = $this->hosted('a', [$entry], static function (PeerNodeSession $held, PeerTopicSnapshotDTO $frame) use (
            &$publisher, $entry, $replacement,
        ): array {
            if ($frame->version === 2) {
                $topic = $held->placementTopic(self::HOSTED);
                self::assertTrue($topic->holdsAgent(PeerLink::orderAgentId($entry->agentType, $entry->agentIndex)));
                self::assertFalse($topic->holdsAgent(PeerLink::orderAgentId($replacement->agentType, $replacement->agentIndex)));
                $publisher->publish(new HostedAgentsChange($replacement), [PeerLink::orderAgentId($replacement->agentType, null)]);
            }
            return $frame->picture->entriesByOrderKey();
        });
        $this->hosted('b');
        $this->start('a', 'b', self::HOSTED);
        $this->awaitHostedSnapshot('b', 'a');
        $a = $this->session('a', 'b');
        $b = $this->session('b', 'a');
        $this->fillPhysicalQueue($a->writer());
        $this->network->within('a', static fn () => $publisher->publish(
            new HostedAgentsChange(new HostedAgentRemoval($entry->agentType, null, null)), [PeerLink::orderAgentId($entry->agentType, null)],
        ));
        $this->network->run();
        $this->tick('a');
        $this->network->run();
        $this->tick('a');
        $this->network->run();

        self::assertSame([1, 2, 3], array_column($this->observations('b', self::HOSTED), 1));
        self::assertEquals([[$entry], [], [$replacement]], array_column(array_column($this->observations('b', self::HOSTED), 2), 'agents'));
        $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, 2, new HostedAgentsPicture([$entry], null)));
        $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, 3, new HostedAgentsPicture([$replacement], null)));
        $this->network->run();
        self::assertSame([1, 2, 3], array_column($this->observations('b', self::HOSTED), 1));

        $stream = $a->rtSyncStream();
        $pauseRt($stream);
        $positions = $a->session->counters()->sent;
        $this->network->within('a', static function () use ($publisher, $stream, $entry, $replacement): void {
            $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
            $publisher->publish(new HostedAgentsChange(new HostedAgentRemoval($replacement->agentType, null, null)));
            $publisher->publish(new HostedAgentsChange($entry));
        });
        self::assertSame($positions + 2, $a->session->counters()->sent);
        $this->network->run();
        self::assertEquals([$replacement], $this->fresh('b', $b, self::HOSTED)->agents);
        $this->network->within('a', static fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        $this->tick('a');
        $this->network->within('a', static fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        $deltas = array_filter(
            $this->framesOf($pipe, 'a', PeerTopicChangeDTO::MESSAGE_TYPE),
            static fn (array $header): bool => $header[PeerTopicChangeDTO::FIELD_TOPIC] === self::HOSTED->value,
        );
        self::assertSame([4, 5], array_column($deltas, PeerTopicChangeDTO::FIELD_VERSION));
        self::assertSame([1, 1], array_column($deltas, PeerSessionWire::FIELD_AFTER));
        $this->tick('b');
        $this->network->run();

        $retired = $b->placementTopic(self::HOSTED);
        $pipe->cut();
        $this->network->run();
        $this->network->outlast('b', 'a');
        $this->network->within('a', static fn () =>
            $publisher->publish(new HostedAgentsChange(new HostedAgentRemoval($entry->agentType, null, null))));
        $newPipe = $this->connect();
        $fresh = $this->session('b', 'a');
        self::assertNotSame($b, $fresh);
        $retired->receive(new PeerTopicSnapshotDTO(self::HOSTED, 7, new HostedAgentsPicture([$entry], null)));
        $retired->progress();
        $this->tick('b');

        self::assertNull($this->fresh('b', $b, self::HOSTED));
        self::assertSame([], $this->fresh('b', $fresh, self::HOSTED)->agents);
        self::assertSame([1, 2, 3, 4, 5, 5, 6], array_column($this->observations('b', self::HOSTED), 1));
        self::assertSame([], $this->framesOf($newPipe, 'b', PeerTopicResyncDTO::MESSAGE_TYPE));
    }

    public function testReplacementWritersReplayNumberedFactsAndRepairBothDirections(): void
    {
        $pipe = $this->connect();
        $first = new PeerPlacedAgentEntry('first', null);
        $later = new PeerPlacedAgentEntry('later', null);
        $hosted = $this->hosted('a', [$first]);
        $this->hosted('b');
        $view = $this->view('b', $this->viewPicture('b', 1));
        $this->view('a');
        $this->start('a', 'b', self::HOSTED);
        $this->start('b', 'a', self::VIEW);
        $this->network->run();
        $a = $this->session('a', 'b');
        $b = $this->session('b', 'a');
        $oldA = $a->writer();
        $oldB = $b->writer();
        $last = $a->session->counters()->sent;
        $pipe->hold('a');
        $this->network->within('a', static fn () => $hosted->publish(new HostedAgentsChange($later)));
        $this->network->within('a', $oldA->write(...));
        self::assertSame($last + 1, $a->session->writtenThrough());

        $this->fillPhysicalQueue($oldA);
        $this->fillPhysicalQueue($oldB);
        $this->network->within('a', static fn () => $hosted->publish(new HostedAgentsChange(new HostedAgentRemoval($first->agentType, null, null))));
        $this->network->within('b', fn () => $view->publish(new PlacementViewChange($this->viewPicture('b', 2))));
        self::assertSame($last + 1, $a->session->counters()->sent);
        self::assertEquals([$first], $this->fresh('b', $b, self::HOSTED)->agents);
        self::assertEquals($this->viewPicture('b', 1), $this->fresh('a', $a, self::VIEW));

        $pipe->cut();
        $this->network->run();
        $replacement = $this->connect();
        $this->tick('a');
        $this->tick('b');
        $this->network->run();

        self::assertSame($a, $this->session('a', 'b'));
        self::assertSame($b, $this->session('b', 'a'));
        self::assertNotSame($oldA, $a->writer());
        self::assertNotSame($oldB, $b->writer());
        self::assertEquals([$later], $this->fresh('b', $b, self::HOSTED)->agents);
        self::assertEquals($this->viewPicture('b', 2), $this->fresh('a', $a, self::VIEW));
        $replay = $this->framesOf($replacement, 'a', PeerTopicChangeDTO::MESSAGE_TYPE);
        self::assertSame([$last + 1], array_column($replay, PeerSessionWire::FIELD_SEQUENCE));
        self::assertSame([2], array_column($replay, PeerTopicChangeDTO::FIELD_VERSION));

        $replacement->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->outlast('b', 'a');
        $fresh = $this->connect();
        $freshA = $this->session('a', 'b');
        $firstPosition = $freshA->session->counters()->sent;
        $this->fillPhysicalQueue($freshA->writer());
        $this->start('a', 'b', self::HOSTED);
        self::assertSame($firstPosition, $freshA->session->counters()->sent, 'The first snapshot acquired no position');
        $this->start('b', 'a', self::VIEW);
        $this->network->run();
        $this->tick('a');
        $this->network->run();
        self::assertNotSame($a, $this->session('a', 'b'));
        self::assertNotSame($b, $this->session('b', 'a'));
        self::assertSame([3], $this->snapshotVersions($fresh, 'a', self::HOSTED));
        self::assertSame([2], $this->snapshotVersions($fresh, 'b', self::VIEW));
    }

    #[TestWith([false], 'the retained copy is current')]
    #[TestWith([true], 'a gap withdrew the retained copy')]
    public function testTheReturningWriterRestoresOnlyAUsableHostedCopy(bool $stale): void
    {
        $mesh = new FakePlacementMesh(['b' => ['slots=10']], linked: ['b'], online: ['a', 'b']);
        $placement = new ClusterPlacement('a', $mesh, new FakePlacementExecutor());
        $observer = $this->createMock(MembershipObserver::class);
        $observer->method('onNodeJoined')->willReturnCallback(static fn (ClusterNode $node) => $placement->noteNodeOnline($node->nodeId, 1000.2));
        $observer->method('onNodeLeft')->willReturnCallback(static fn (ClusterNode $node) => $placement->noteNodeOffline($node->nodeId, 1000.1));
        $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($observer));
        $this->network->server('a')->registerHostedAgentsTopic($placement, rejoinStops: true);
        $running = new PeerPlacedAgentEntry('render', '9', new PlacementId('a', 1, 1), PlacementState::Started, workerStarted: true);
        $this->hosted('b', [$running]);
        $this->network->within('a', static fn () => $placement->onBecameLeader(1000.0, 1));
        $this->connect('b', 'a');
        $this->network->within('a', static fn () => $placement->tick(1000.0));
        $held = $this->session('a', 'b');
        $writer = $held->writer();
        self::assertEquals($running->placementId, $this->network->within('a', static fn () => $placement->confirmedWorkerOrder('render:9', 'b')));
        $server = $this->network->server('b');
        $membership = new ReflectionProperty($server, 'membershipTopic')->getValue($server);
        self::assertInstanceOf(MembershipTopic::class, $membership);
        $this->network->within('b', static fn () => $membership->publishLeaving(null));
        $this->network->run();
        self::assertTrue($held->announcedLeave);
        self::assertNull($this->network->within('a', static fn () => $placement->confirmedWorkerOrder('render:9', 'b')));
        self::assertNull($this->network->within('a', static fn () => $placement->placeAgentOnBestNode('render', '10')));
        self::assertSame([], $mesh->sent);

        if ($stale) {
            $this->sendFrame('b', 'a', new PeerTopicChangeDTO(self::HOSTED, 3, new HostedAgentsChange($running)));
            $this->network->run();
            self::assertNull($held->placementTopic(self::HOSTED)->freshPicture());
        }
        // Inspect the writer handover before the event loop dispatches any owed repair.
        $replacement = $this->network->link('a', 'b');
        $this->network->run();
        $this->network->within('a', static fn () => $placement->tick(1000.2));

        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotSame($writer, $held->writer());
        self::assertFalse($held->announcedLeave);
        self::assertSame([], $this->snapshotVersions($replacement, 'b', self::HOSTED));
        $routableOrder = $this->network->within('a', static fn () => $placement->confirmedWorkerOrder('render:9', 'b'));
        self::assertEquals($stale ? null : $running->placementId, $routableOrder);
        if ($stale) {
            self::assertSame([], $mesh->sent);
        } else {
            self::assertCount(1, $mesh->sent);
            self::assertInstanceOf(PeerPlaceAgentDTO::class, $mesh->sent[0][1]);
            self::assertSame('10', $mesh->sent[0][1]->agentIndex);
        }
    }

    #[TestWith([null], 'writer replacement after the replay')]
    #[TestWith([PlacementState::Placing], 'the current assignment starts while RT holds the replay')]
    #[TestWith([PlacementState::Started], 'the current worker confirms while RT holds the replay')]
    #[TestWith([null, 'before position'], 'the hosted copy needs repair before the Stop can take a position')]
    #[TestWith([null, 'after position'], 'a positioned Stop outlives a gap in the hosted copy')]
    public function testTheStrayStopGetsNewRequestCoordinatesOnlyOnANewSession(?PlacementState $beforeConfirmation, ?string $gap = null): void
    {
        $nowMs = 100000;
        $requestNow = static function () use (&$nowMs): int {
            return $nowMs;
        };
        $this->network->within('b', $this->network->server('b')->detachEventLoop(...));
        $this->network->restart('b', requestNowMs: $requestNow);
        $this->network->within('b', fn () => $this->network->server('b')->attachEventLoop($this->loops['b']));
        $this->network->addNode('c', requestNowMs: $requestNow);
        $this->attachLoop('c');
        $server = $this->network->server('c');
        $placement = new ClusterPlacement('c', $server, new FakePlacementExecutor());
        $localPublisher = $server->registerHostedAgentsTopic($placement, rejoinStops: true);
        $this->network->within('c', static function () use ($placement, $server): void {
            $server->publishLeadership(1, true);
            $placement->onBecameLeader(1000.0, 1);
        });
        $current = new PeerPlacedAgentEntry('render', '9', new PlacementId('c', 1, 2), PlacementState::Started, workerStarted: true);
        $stray = new PeerPlacedAgentEntry('render', '9', new PlacementId('c', 1, 1), PlacementState::Started, workerStarted: true);
        $starting = $beforeConfirmation === null ? $current : new PeerPlacedAgentEntry('render', '9', $current->placementId, $beforeConfirmation);
        $currentPublisher = $this->hosted('a', [$starting]);
        $publisher = $this->hosted('b', [$stray]);
        $this->connect('a', 'c');
        $this->awaitHostedSnapshot('c', 'a');
        $this->network->within('c', static fn () => $placement->tick(1000.0));

        $first = $this->connect('c', 'b');
        $this->awaitHostedSnapshot('c', 'b');
        $old = $this->session('c', 'b');
        $first->hold('b');
        $this->network->within('c', static fn () => $placement->tick(1000.1));
        $this->network->run();
        $original = $this->framesOf($first, 'c', PeerStopAgentDTO::MESSAGE_TYPE);
        self::assertCount(1, $original);
        $first->cut();
        $this->network->run();
        $this->network->outlast('c', 'b');
        $this->network->outlast('b', 'c');

        ++$nowMs;
        $pauseRt = $this->controlRtWake('c');
        $fresh = $this->connect('c', 'b');
        $this->awaitHostedSnapshot('c', 'b');
        $held = $this->session('c', 'b');
        self::assertNotSame($old, $held);
        $writer = $held->writer();
        $hostServer = $this->network->server('b');
        $incoming = $this->session('b', 'c');
        $executor = new FakePlacementExecutor();
        $executor->holdStopped = true;
        $host = new ClusterPlacement('b', $hostServer, $executor);
        new ReflectionProperty(ClusterPlacement::class, 'hosted')->setValue($host, [
            'render:9' => new PlacementRecord('render', '9', 'b', PlacementState::Started, placementId: $stray->placementId),
        ]);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($hostServer, $host);
        $this->network->within('b', static fn () => new ReflectionMethod(ClusterPlacement::class, 'answerTo')->invoke($host, 'c', 1));

        $stream = null;
        if ($beforeConfirmation !== null || $gap) {
            $stream = $held->rtSyncStream();
            $pauseRt($stream);
            $this->network->within('c', static function () use ($stream, $server): void {
                $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'c');
                $server->request('b', new PeerPlaceAgentDTO('render', '10', new PlacementId('c', 1, 3)), static function (): void {});
            });
        }
        $publication = null;
        if ($gap === 'before position') {
            $publication = $this->network->within('c', static fn () => $server->captureBroadcastDelivery(
                static fn () => $localPublisher->publish(
                    new HostedAgentsChange(new HostedAgentRemoval('render', '9', $stray->placementId)), [PeerLink::orderAgentId('render', '9')],
                ),
            ));
        }
        $this->network->within('c', static fn () => $placement->tick(1000.2));
        $this->network->run();
        $early = $this->framesOf($fresh, 'c', PeerStopAgentDTO::MESSAGE_TYPE);
        if ($publication === null) {
            self::assertCount(1, $early);
            self::assertSame($stray->placementId->toArray(), $early[0][PeerStopAgentDTO::FIELD_PLACEMENT_ID]);
            self::assertSame($stream === null ? 0 : 1, $early[0][PeerSessionWire::FIELD_AFTER]);
            self::assertNotContains($early[0][PeerRequestWire::FIELD_REQUEST_ID],
                array_column($this->framesOf($fresh, 'b', PeerRequestOutcomeDTO::MESSAGE_TYPE), PeerRequestWire::FIELD_REQUEST_ID));
        } else {
            self::assertSame([], $early);
            $attempts = new ReflectionProperty(ClusterPlacement::class, 'cleanupStops');
            $cleanup = $attempts->getValue($placement)['render:9']['b'];
            self::assertTrue($cleanup->pending);
            self::assertFalse($cleanup->positioned);
        }
        if ($stream !== null) {
            self::assertSame(0, $incoming->rtSyncStream()->incomingCompletedThrough());
            self::assertSame([], $executor->revoked);
        }
        if ($beforeConfirmation !== null) {
            $this->network->within('a', static fn () => $currentPublisher->publish(new HostedAgentsChange($current)));
            $this->awaitHostedSnapshot('c', 'a', $currentPublisher->currentVersion());
            $this->network->run();
            $this->network->within('c', static fn () => $placement->tick(1000.2));
            self::assertTrue($placement->registry()->get('render:9')?->workerStarted);
        }
        if ($gap !== null) {
            $version = $held->placementTopic(self::HOSTED)->copyVersion() + 2;
            $this->sendFrame('b', 'c', new PeerTopicChangeDTO(self::HOSTED, $version, new HostedAgentsChange($stray)));
            $this->network->run();
            self::assertNull($this->fresh('c', $held, self::HOSTED));
            if ($publication !== null) {
                $offer = $cleanup->offer;
                $this->network->within('c', static function () use ($publication): void {
                    foreach ($publication as $_) {
                    }
                });
                $this->tick('c');
                $this->network->run();
                $this->tick('c');
                self::assertSame([], $this->framesOf($fresh, 'c', PeerStopAgentDTO::MESSAGE_TYPE));
                self::assertSame($offer, $cleanup->offer);
                self::assertFalse($cleanup->pending, 'The publication released an offer that could no longer be admitted');
                self::assertFalse($cleanup->positioned);

                $this->sendFrame('b', 'c', new PeerTopicSnapshotDTO(self::HOSTED, $version, new HostedAgentsPicture([$stray], null)));
                $this->network->run();
                $this->network->within('c', static fn () => $placement->tick(1000.2));
                $this->network->run();
                self::assertSame($offer + 1, $cleanup->offer);
                self::assertTrue($cleanup->positioned);
            }
        }
        if ($stream !== null) {
            self::assertSame([], $executor->revoked);
            $this->network->within('c', static fn () => $stream->pump(new RtWorkBudget()));
            $this->network->run();
            $this->tick('b');
            $this->network->run();
            self::assertSame(1, $incoming->rtSyncStream()->incomingCompletedThrough());
        }
        self::assertSame([['render', '9']], $executor->revoked);
        $replay = $this->framesOf($fresh, 'c', PeerStopAgentDTO::MESSAGE_TYPE);
        self::assertCount(1, $replay);
        self::assertNotContains($replay[0][PeerRequestWire::FIELD_REQUEST_ID],
            array_column($this->framesOf($fresh, 'b', PeerRequestOutcomeDTO::MESSAGE_TYPE), PeerRequestWire::FIELD_REQUEST_ID));
        if ($publication === null) {
            self::assertSame($early, $replay);
        }
        self::assertSame($stream === null ? 0 : 1, $replay[0][PeerSessionWire::FIELD_AFTER]);
        self::assertSame($original[0][PeerStopAgentDTO::FIELD_STOP_ID], $replay[0][PeerStopAgentDTO::FIELD_STOP_ID]);
        self::assertSame($stray->placementId->toArray(), $replay[0][PeerStopAgentDTO::FIELD_PLACEMENT_ID]);
        self::assertNotSame($original[0][PeerRequestWire::FIELD_REQUEST_ID], $replay[0][PeerRequestWire::FIELD_REQUEST_ID]);
        self::assertGreaterThan($original[0][PeerRequestWire::FIELD_DEADLINE_AT_MS], $replay[0][PeerRequestWire::FIELD_DEADLINE_AT_MS]);

        $replacement = $this->connect('b', 'c');
        self::assertSame($held, $this->session('c', 'b'));
        self::assertNotSame($writer, $held->writer());
        if ($gap !== null) {
            $this->sendFrame('b', 'c', new PeerTopicSnapshotDTO(self::HOSTED, $version + 1, new HostedAgentsPicture([$stray], null)));
        } else {
            $this->network->within('b', static fn () => $publisher->publish(new HostedAgentsChange($stray)));
        }
        $this->tick('b');
        $this->network->run();
        $this->network->within('c', static fn () => $placement->tick(1000.3));
        $this->network->run();
        self::assertSame([], $this->framesOf($replacement, 'c', PeerStopAgentDTO::MESSAGE_TYPE));
        $this->network->within('b', $executor->releaseStopped(...));
        $this->tick('b');
        $this->network->run();
        $this->tick('c');
        $outcomes = $this->framesOf($replacement, 'b', PeerRequestOutcomeDTO::MESSAGE_TYPE);
        self::assertCount(1, $outcomes);
        self::assertSame($replay[0][PeerRequestWire::FIELD_REQUEST_ID], $outcomes[0][PeerRequestWire::FIELD_REQUEST_ID]);
        self::assertSame(DeliveryOutcome::Done->value, $outcomes[0][PeerRequestOutcomeDTO::FIELD_OUTCOME]);
        self::assertSame(
            $replay[0][PeerStopAgentDTO::FIELD_STOP_ID], $outcomes[0][PeerRequestOutcomeDTO::FIELD_REPLY][PeerStopAgentDTO::FIELD_STOP_ID],
        );
        self::assertSame([['render', '9']], $executor->revoked);
        self::assertEquals($current->placementId, $placement->registry()->get('render:9')?->placementId);
    }

    #[TestWith(['outcome'], 'a late outcome releases the paused reader without input')]
    #[TestWith(['replacement'], 'the new writer replays the paused position and preserves a contradiction')]
    #[TestWith(['gap'], 'a second gap can check accepted covers while its correcting snapshot waits')]
    #[TestWith(['authority'], 'authority changes while the next snapshot is waiting')]
    #[TestWith(['departure'], 'the exact session leaves with the next position still unapplied')]
    public function testFullHostedCoveragePausesBeforeTheNextReceivePosition(string $finish): void
    {
        $mesh = new FakePlacementMesh(['c' => ['slots=10']], linked: ['a', 'c'], online: ['b', 'a', 'c']);
        $placement = new ClusterPlacement('b', $mesh, new FakePlacementExecutor());
        $server = $this->network->server('b');
        $versions = [];
        $server->registerHostedAgentsTopic($placement, static function (PeerNodeSession $source, ?HostedAgentsPicture $picture, int $version)
            use (&$versions): void {
            if ($picture !== null) {
                $versions[] = $version;
            }
        }, rejoinStops: true);
        $this->view('b');
        $entry = new PeerPlacedAgentEntry('render', 'stop', new PlacementId('b', 1, 1), PlacementState::Started, workerStarted: true);
        $this->hosted('a', [$entry]);
        $this->view('a');
        $this->network->addNode('c');
        $this->attachLoop('c');
        $this->hosted('c');
        $this->network->within('b', static fn () => $placement->onBecameLeader(1000.0, 1));
        $this->connect('c', 'b');
        $pipe = $this->connect();
        $held = $this->session('b', 'a');
        $topic = $held->placementTopic(self::HOSTED);
        $writer = $held->writer();
        $coverCount = new ReflectionProperty(PeerPlacementTopicSession::class, 'retainedCoverCount');
        $coverBytes = new ReflectionProperty(PeerPlacementTopicSession::class, 'retainedCoverBytes');
        $this->network->within('b', static fn () => $placement->tick(1000.0));
        self::assertEquals($entry->placementId, $placement->confirmedWorkerOrder('render:stop', 'a'));
        $this->network->within('b', static fn () => $placement->placeAgentOnNode('render', 'stop', 'c'));
        self::assertNotEmpty($mesh->sent);
        $stop = end($mesh->sent)[1];
        self::assertInstanceOf(PeerStopAgentDTO::class, $stop);
        $release = $placement->registry()->capacityReleaseRevision();

        // Advance the placement pass separately from peer receipt and the physical cleanup ready ticket.
        $placementLoop = new EventLoop();
        $this->network->within('b', static fn () => $placement->attachEventLoop($placementLoop));
        $advancePlacement = static function () use ($placement, $placementLoop): void {
            $placementLoop->tick();
            $placement->dispatchReady();
        };
        try {
            $entries = [];
            foreach (range(1, 2 * HostedAgentsCover::ENTRIES_PER_BLOCK + 1) as $index) {
                $entries[] = new PeerPlacedAgentEntry('roster', (string)$index, new PlacementId('b', 1, $index + 1), PlacementState::Started);
            }
            $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, 2, new HostedAgentsPicture([$entry, ...$entries], null)));
            $this->sendFrame('a', 'b', new PeerTopicChangeDTO(self::HOSTED, 3,
                new HostedAgentsChange(new HostedAgentRemoval($entry->agentType, $entry->agentIndex, $entry->placementId))));
            $version = 3;
            if ($finish === 'gap') {
                $version += 2;
                $this->sendFrame('a', 'b', new PeerTopicChangeDTO(self::HOSTED, $version, new HostedAgentsChange($entries[0])));
            }
            for ($cover = 0; $cover < PeerPlacementTopicSession::MAX_HOSTED_COVERS; ++$cover) {
                $picture = new HostedAgentsPicture($finish === 'replacement' && $cover === 1 ? [...$entries, $entry] : $entries, null);
                $coverVersion = $cover === 0 && $finish === 'gap' ? $version : ++$version;
                $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, $coverVersion, $picture));
                if ($cover === 0 && $finish === 'outcome') {
                    $this->network->run();
                    self::assertSame(1, $coverCount->getValue($topic));
                    $space = PeerPlacementTopicSession::HOSTED_COVER_WINDOW_BYTES - $coverBytes->getValue($topic);
                    self::assertTrue($topic->hasStopCoverCapacity($space));
                    self::assertFalse($topic->hasStopCoverCapacity($space + 1));
                }
            }
            $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, $version, new HostedAgentsPicture($entries, null)));
            $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::VIEW, 2, $this->viewPicture('a', 2)));
            $this->network->run();
            self::assertSame($version, $topic->copyVersion());
            self::assertSame(2, $held->placementTopic(self::VIEW)->copyVersion());
            self::assertSame($this->session('a', 'b')->session->counters()->sent, $held->session->receivedThrough());
            self::assertSame(1, count(array_keys($versions, $version, true)));

            $basis = new ReflectionProperty(ClusterPlacement::class, 'hostedPlacement')->getValue($placement);
            $proofs = $basis->snapshotWork['a']->stopRemovals;
            $covers = new ReflectionProperty(HostedStopRemovals::class, 'covers')->getValue($proofs);
            $coverBlocks = new ReflectionProperty(HostedAgentsCover::class, 'blocks');
            self::assertCount(PeerPlacementTopicSession::MAX_HOSTED_COVERS, $covers);
            self::assertSame(PeerPlacementTopicSession::MAX_HOSTED_COVERS, $coverCount->getValue($topic));
            $chargedBytes = 0;
            foreach ($covers as [$coveredVersion, $cover]) {
                self::assertGreaterThan(0, $cover->bytes);
                $chargedBytes += $cover->bytes;
            }
            self::assertSame($chargedBytes, $coverBytes->getValue($topic));
            self::assertLessThanOrEqual(PeerPlacementTopicSession::HOSTED_COVER_WINDOW_BYTES, $chargedBytes);
            $firstCover = $covers->bottom()[1];
            $blocks = $coverBlocks->getValue($firstCover);
            self::assertSame([HostedAgentsCover::ENTRIES_PER_BLOCK, HostedAgentsCover::ENTRIES_PER_BLOCK, 1], array_map(count(...), $blocks));
            unset($blocks);

            if ($finish === 'gap') {
                $version += 2;
                $this->sendFrame('a', 'b', new PeerTopicChangeDTO(self::HOSTED, $version, new HostedAgentsChange($entries[0])));
                $this->network->run();
                self::assertNull($topic->freshPicture());
            } else {
                ++$version;
            }
            $position = $held->session->receivedThrough();
            $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::HOSTED, $version, new HostedAgentsPicture($entries, null)));
            $this->sendFrame('a', 'b', new PeerTopicSnapshotDTO(self::VIEW, 3, $this->viewPicture('a', 3)));
            $this->network->run();
            self::assertTrue($topic->holdsSnapshotReader($writer));
            self::assertSame($position, $held->session->receivedThrough());
            self::assertSame(2, $held->placementTopic(self::VIEW)->copyVersion());
            self::assertEquals($entry->placementId, $placement->registry()->get('render:stop')?->placementId);

            if ($finish === 'replacement') {
                $pipe->cut();
                $writer->markShouldClose();
                $this->network->run();
                $this->connect();
                self::assertSame($held, $this->session('b', 'a'));
                self::assertNotSame($writer, $held->writer());
                self::assertFalse($topic->holdsSnapshotReader($writer));
                $writer = $held->writer();
                self::assertTrue($topic->holdsSnapshotReader($writer));
                self::assertSame($position, $held->session->receivedThrough());
            } elseif ($finish === 'departure') {
                $this->network->within('b', static fn () => $held->session->end(PeerSessionEndReason::Left));
                $this->tick('b');
                self::assertSame(0, $coverCount->getValue($topic));
                self::assertCount(0, $coverBlocks->getValue($firstCover));
                self::assertFalse($topic->holdsSnapshotReader($writer));
                self::assertNotContains($version, $versions);
                return;
            }

            $writer->attachEventLoop($this->loops['b'], $writer->read(...));
            $this->tick('b');
            if ($finish === 'outcome') {
                $cleanup = new ReflectionProperty($server, 'peerCleanup')->getValue($server);
                $cleanup->advance();
                $cleanup->beginTurn();
                $spent = 0;
                $cleanup->start(static function () use (&$spent): bool {
                    return ++$spent < PeerCleanup::STEPS_PER_TURN - 1;
                });
                self::assertSame(PeerCleanup::STEPS_PER_TURN - 1, $spent);
                $this->network->within('b', static fn () => $mesh->answerStopRequest($stop));
                self::assertSame($release + 1, $placement->registry()->capacityReleaseRevision());
                self::assertNull($cleanup->runPortion(newTurn: false));
                self::assertCount(2, $coverBlocks->getValue($firstCover));
                self::assertSame(PeerPlacementTopicSession::MAX_HOSTED_COVERS, $coverCount->getValue($topic));
                self::assertSame($chargedBytes, $coverBytes->getValue($topic));
                self::assertSame($position, $held->session->receivedThrough());
            } elseif ($finish === 'authority') {
                $this->network->within('b', $placement->onLostLeadership(...));
            } else {
                $this->network->within('b', $advancePlacement);
            }

            // Only the peer cleanup and parser ready tickets run here.
            $observed = false;
            $other = $this->loops['b']->createReadyWork(static function () use (&$observed): void {
                $observed = true;
            });
            $other->markReady();
            for ($turn = 0; $turn < 4 && $topic->copyVersion() !== $version; ++$turn) {
                $this->tick('b');
            }
            self::assertTrue($observed);
            self::assertFalse($topic->holdsSnapshotReader($writer));
            self::assertSame($version, $topic->copyVersion());
            self::assertSame($position + 2, $held->session->receivedThrough());
            self::assertSame(3, $held->placementTopic(self::VIEW)->copyVersion());
            self::assertSame(1, count(array_keys($versions, $version, true)));

            for ($turn = 0; $turn < 24 && $placement->hasReadyWork(); ++$turn) {
                $this->network->within('b', $advancePlacement);
                $this->tick('b');
            }
            self::assertSame(0, $coverCount->getValue($topic));
            self::assertSame(0, $coverBytes->getValue($topic));
            if ($finish === 'authority') {
                self::assertNull($placement->registry()->get('render:stop'));
                return;
            }
            if ($finish === 'replacement') {
                self::assertSame($release, $placement->registry()->capacityReleaseRevision());
                self::assertEquals($entry->placementId, $placement->registry()->get('render:stop')?->placementId);
                $this->network->within('b', static fn () => $mesh->answerStopRequest($stop));
            } elseif ($finish === 'gap') {
                self::assertSame($release + 1, $placement->registry()->capacityReleaseRevision());
                $this->network->within('b', static fn () => $mesh->answerStopRequest($stop));
            }
            self::assertSame($release + 1, $placement->registry()->capacityReleaseRevision());
        } finally {
            $writer->detachEventLoop();
            $placement->detachEventLoop();
            $placementLoop->close();
        }
    }

    /**
     * Releases a small waiting head by a real ACK while the large suffix remains parked and the writer does no I/O.
     *
     * @param ScriptedPeerPipe $previous Original connection before opening one with space for the test window
     */
    private function assertStandaloneReceiptMakesARequestRunnable(ScriptedPeerPipe $previous): void
    {
        $previous->cut();
        $this->network->run();
        $pipe = $this->connect(capacityBytes: PeerSession::RESEND_LIMIT_BYTES * 2);
        $a = $this->session('a', 'b');
        $b = $this->session('b', 'a');
        $aWriter = $a->writer();
        $bWriter = $b->writer();

        $this->sendFrame('a', 'b', new PeerTopicChangeDTO(self::VIEW, 5, new PlacementViewChange($this->viewPicture('a', 5))));
        $gapPosition = $a->session->counters()->sent;
        // Put the gap on the wire before A reads the head and can acknowledge it on another frame.
        for ($turn = 0; $turn < 64 && $aWriter->hasPendingWrite(); ++$turn) {
            $this->tick('a');
            $this->network->within('a', $aWriter->write(...));
        }
        self::assertFalse($aWriter->hasPendingWrite());
        $head = $this->fact('head', str_repeat('x', 2048), 'b');
        $this->sendFrame('b', 'a', $head);
        $headPosition = $b->session->counters()->sent;
        $this->network->within('b', $bWriter->write(...));
        $this->network->within('a', $aWriter->read(...));

        $pipe->hold('b');
        $this->fillSessionWindow($bWriter, PeerSession::RESEND_LIMIT_BYTES - strlen($this->packForSession($head, $b)));
        $waiting = $this->fact('small-waiting', 'queued', 'b');
        $this->sendFrame('b', 'a', $waiting);
        $this->fillSessionWindow($bWriter, PeerSession::RESEND_LIMIT_BYTES - strlen($this->packForSession($waiting, $b)), write: false);
        $last = $b->session->counters()->sent;
        self::assertFalse($bWriter->hasPendingWrite());
        self::assertFalse($b->session->canRetainPayload(strlen((new PeerTopicResyncDTO(self::VIEW))->toJson())));

        for ($turn = 0; $turn < 64 && $b->session->receivedThrough() < $gapPosition; ++$turn) {
            $this->tick('b');
            $this->network->within('b', $bWriter->read(...));
        }
        self::assertSame($gapPosition, $b->session->receivedThrough());
        self::assertNull($this->fresh('b', $b, self::VIEW));
        $this->tick('b');
        self::assertSame($last, $b->session->counters()->sent);
        $this->network->within('a', $aWriter->write(...));
        $this->network->within('b', $bWriter->read(...));
        $acks = $this->framesOf($pipe, 'a', PeerSessionAckDTO::MESSAGE_TYPE);
        self::assertSame($headPosition, end($acks)[PeerSessionWire::FIELD_ACKNOWLEDGED]);
        $this->tick('b');
        self::assertSame($last + 1, $b->session->counters()->sent);
        self::assertSame($bWriter, $b->writer());
        self::assertNull($b->session->endReason());
    }

    /**
     * @param PeerLink $writer B's writer
     * @param int $bytes Exact payload space to use
     * @param bool $write Whether to stage the bytes on the scripted connection
     */
    private function fillSessionWindow(PeerLink $writer, int $bytes, bool $write = true): void
    {
        $held = $writer->nodeSession();
        for ($offset = 0; $bytes > 0; ++$offset) {
            $size = $bytes <= self::WINDOW_PART_BYTES * 2 ? $bytes : self::WINDOW_PART_BYTES;
            $id = 'window-' . $offset;
            $jsonBytes = strlen($this->packForSession($this->fact($id, '', 'b'), $held));
            $this->sendFrame('b', 'a', $this->fact($id, str_repeat('x', $size - $jsonBytes), 'b'));
            if ($write) {
                $this->network->within('b', $writer->write(...));
                self::assertFalse($writer->hasPendingWrite());
            }
            $bytes -= $size;
        }
    }

    /** @param PeerLink $writer Writer to occupy with unrelated link-local traffic */
    private function fillPhysicalQueue(PeerLink $writer): void
    {
        $slots = Closure::bind(static fn (): int => PeerLink::SESSION_FRAMES_PER_WRITE, null, PeerLink::class)();
        $ping = new PeerPingDTO('occupy-writer');
        for ($left = $slots; $left > 0 && $writer->hasPlacementTopicWriteSpace(); --$left) {
            self::assertSame(PeerSendAdmission::Accepted, $writer->sendPackedFrame($ping, $ping->toJson()));
        }
        self::assertFalse($writer->hasPlacementTopicWriteSpace());
    }

    /**
     * @param PeerPlacementTopic $publisher A's placement view author
     * @param PlacementViewPicture $latest Last published picture
     * @return Generator<int, void> The two publications' held recipient walks
     */
    private function holdViewPublications(PeerPlacementTopic $publisher, PlacementViewPicture $latest): Generator
    {
        $server = $this->network->server('a');
        return $this->network->within('a', fn () => $server->captureBroadcastDelivery(function () use ($publisher, $latest): void {
            $publisher->publish(new PlacementViewChange($this->viewPicture('a', 2)));
            $publisher->publish(new PlacementViewChange($latest));
        }));
    }

    /** @param Generator<int, void> $walk Retained publication walk on node a */
    private function deliverPublications(Generator $walk): void
    {
        $this->network->within('a', static function () use ($walk): void {
            foreach ($walk as $_) {
            }
        });
    }

    /**
     * @param string $node Socket master
     * @param ?ClusterPlacement $placement Local placement owner when supplied by the scenario
     * @return array{ClusterPlacement, PageMirrorReader} Current owners of facts and local browser interest
     */
    private function pageMirrorReader(string $node, ?ClusterPlacement $placement = null): array
    {
        $this->pageMirrorAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, PageMirrorTopicTestHilos::class);
        if ($placement === null) {
            $server = $this->network->server($node);
            $placement = new ClusterPlacement($node, $server, new FakePlacementExecutor());
            new ReflectionProperty(PeerServer::class, 'placement')->setValue($server, $placement);
            $this->network->within($node, static fn () => Hilos::$cluster->registerPlacement($placement));
        }
        $this->pageMirrorReader = new PageMirrorReader($placement, new SignalRouter());
        $this->pageMirrorReader->bind($this->loops[$node]);
        return [$placement, $this->pageMirrorReader];
    }

    /**
     * @param SignalRouter $router Socket master's registry
     * @param AgentId $owner Effective serving agent
     * @param string $acceptKey Connection opening its page
     * @return int Watermark when the opening joined the address index
     */
    private function indexMirrorPage(SignalRouter $router, AgentId $owner, string $acceptKey): int
    {
        $router->subscribeToPage('render', new WebSocketPageSubscribeSignalDTO($acceptKey, 'render'));
        $router->bindPageAgent($acceptKey, 'render', $owner->type, $owner->index);
        return $router->servingPageWatermark();
    }

    /**
     * @param AgentId $address Serving worker address
     * @param PlacementId $order Order completed by the worker
     * @param ?string $generation Opaque proof carried by updated publishers
     * @return PeerPlacedAgentEntry Published worker start
     */
    private function mirrorEntry(AgentId $address, PlacementId $order, ?string $generation = null): PeerPlacedAgentEntry
    {
        return new PeerPlacedAgentEntry($address->type, $address->index, $order, PlacementState::Started,
            workerStarted: true, pageMirrorGeneration: $generation);
    }

    /**
     * @param string $leader Current publishing authority
     * @param int $revision Registry revision
     * @param string $host Current hosting node
     * @param PeerPlacedAgentEntry $entry Agent and its confirmed order
     * @param int $term Current term, which may have inherited the order
     * @return PlacementViewPicture Complete authority view for the address
     */
    private function mirrorView(string $leader, int $revision, string $host, PeerPlacedAgentEntry $entry, int $term = 1): PlacementViewPicture
    {
        $record = new PlacementRecord($entry->agentType, $entry->agentIndex, $host, PlacementState::Started,
            placementId: $entry->placementId, workerStarted: true);
        $route = new PeerPlacedAgentEntry($entry->agentType, $entry->agentIndex);
        return new PlacementViewPicture(new PlacementView($leader, [$host => [$route]], new PlacementSnapshot($leader, $term, $revision, [$record])));
    }

    /**
     * @param string $dialer Node opening the connection
     * @param string $acceptor Node answering the handshake
     * @param int $capacityBytes Maximum unread bytes per direction
     * @return ScriptedPeerPipe Connection with both initial freeze snapshots accepted
     */
    private function connect(
        string $dialer = 'a', string $acceptor = 'b', int $capacityBytes = ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES,
    ): ScriptedPeerPipe {
        $dialingServer = $this->network->server($dialer);
        $acceptingServer = $this->network->server($acceptor);
        $pipe = $this->network->link($dialer, $acceptor, $capacityBytes);
        // A deferred read of a node report can still hold physical writes after the numbered bootstrap is acknowledged.
        $readBufferReady = new ReflectionProperty(AbstractClient::class, 'readBufferReady');
        $this->network->run();
        for ($turn = 0; $turn < 64; ++$turn) {
            $dialingSession = $dialingServer->workingFreezeSession($acceptor);
            $acceptingSession = $acceptingServer->workingFreezeSession($dialer);
            if ($dialingSession !== null && $acceptingSession !== null
                && $dialingServer->freezePicture($dialingSession) !== null && $acceptingServer->freezePicture($acceptingSession) !== null
                && $dialingSession->session->counters()->acknowledged === $acceptingSession->session->receivedThrough()
                && $acceptingSession->session->counters()->acknowledged === $dialingSession->session->receivedThrough()
                && !$dialingSession->writer()->hasPendingWrite() && !$acceptingSession->writer()->hasPendingWrite()
                && !$readBufferReady->getValue($dialingSession->writer()) && !$readBufferReady->getValue($acceptingSession->writer())
                && !$this->loops[$dialer]->hasReadyWork() && !$this->loops[$acceptor]->hasReadyWork()) {
                return $pipe;
            }
            $this->tick($dialer);
            $this->tick($acceptor);
            $this->network->run();
        }
        self::fail('Both peer routes must finish their initial freeze snapshots');
    }

    /**
     * @param string $receiver Node that needs the hosted picture before the scenario continues
     * @param string $publisher Node sending the picture
     * @param int $version Expected version of the hosted picture
     */
    private function awaitHostedSnapshot(string $receiver, string $publisher, int $version = 1): void
    {
        $session = $this->session($receiver, $publisher);
        $this->network->run();
        for ($turn = 0; $turn < 64; ++$turn) {
            if ($session->placementTopic(self::HOSTED)?->copyVersion() === $version && $this->fresh($receiver, $session, self::HOSTED) !== null) {
                return;
            }
            $this->tick($publisher);
            $this->tick($receiver);
            $this->network->run();
        }
        self::fail("{$receiver} did not receive hosted picture {$version} from {$publisher}");
    }

    /** @return Closure(string): void Settles a delivered write and runs the receiver's ready work */
    private function holdHostedOrderWrites(): Closure
    {
        $settlements = [];
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $node) =>
            new RtReplicaOriginMap()->captureConfirmation($node, new RtNodeSourceMap()));
        $sink->method('applyRemoteRtSync')->willReturnCallback(
            static function (string $node, string $type, SignalDTO $signal) use (&$settlements): void {
                $settlements[$signal->data->stateId] = static fn () => RtSyncStreamSettle::settle($signal->data, true);
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        return function (string $row) use (&$settlements): void {
            self::assertArrayHasKey($row, $settlements);
            $this->network->within('b', $settlements[$row]);
            $this->tick('b');
            $this->network->run();
            $this->flushHostedOrderControls();
        };
    }

    /**
     * @param RtSyncStreamChannel $stream Sending direction of the hosted publisher
     * @param string $row Identifies the write whose settlement the scenario controls
     */
    private function sendHostedOrderWrite(RtSyncStreamChannel $stream, string $row): void
    {
        $this->network->within('a', static fn () => $stream->send(new RtSyncCreatedSignalData('orders', $row, []), 'a'));
    }

    /**
     * @param PeerNodeSession $source Hosted publisher's exact session at the reader
     * @param string $index Address answered by the nested verdict
     * @param Closure(PeerRequestOutcome): void $onOutcome Callback of the waiting request
     */
    private function sendHostedVerdict(PeerNodeSession $source, string $index, Closure $onOutcome): void
    {
        $requests = new ReflectionProperty(PeerServer::class, 'requests')->getValue($this->network->server('b'));
        $pending = $requests->open($source, $onOutcome);
        $verdict = PeerPlacementVerdictDTO::notPlaced('render', $index, PlacementState::Unplaced, 'No host')->withAuthorityTerm(1);
        $this->sendFrame('a', 'b', new PeerRequestOutcomeDTO($pending->id, DeliveryOutcome::Done, reply: $verdict));
    }

    /** Reads the offered writes and control frames and delivers any ready outcomes. */
    private function flushHostedOrderControls(): void
    {
        $this->tick('a');
        $this->network->run();
        $this->tick('b');
        $this->network->run();
    }

    /** @param string $node Node owning the loop */
    private function attachLoop(string $node): void
    {
        $this->loops[$node] = new EventLoop();
        $this->network->within($node, fn () => $this->network->server($node)->attachEventLoop($this->loops[$node]));
    }

    /**
     * The handshake can open the RT stream before a scenario starts holding its writes.
     * @param string $node Node owning the streams and their dispatch
     * @return Closure(RtSyncStreamChannel): void Switches one exact stream to manual pumping
     */
    private function controlRtWake(string $node): Closure
    {
        $paused = null;
        $pending = [];
        $ready = $this->loops[$node]->createReadyWork(static function () use (&$paused, &$pending): void {
            $batch = $pending;
            $pending = [];
            foreach ($batch as $stream) {
                if ($stream !== $paused) {
                    $stream->pump(new RtWorkBudget());
                }
            }
        });
        $this->network->server($node)->setRtSyncStreamWake(static function (RtSyncStreamChannel $stream) use (&$paused, &$pending, $ready): void {
            if ($stream !== $paused) {
                $pending[spl_object_id($stream)] = $stream;
                $ready->markReady();
            }
        });
        return static function (RtSyncStreamChannel $stream) use (&$paused): void {
            $paused = $stream;
        };
    }

    /** @param string $node Node whose event loop takes one bounded pass */
    private function tick(string $node): void
    {
        $this->network->within($node, $this->loops[$node]->tick(...));
    }

    /**
     * @param string $from Publisher
     * @param string $to Exact recipient
     * @param PeerTopicName $topic Opted-in topic
     */
    private function start(string $from, string $to, PeerTopicName $topic): void
    {
        $this->network->within($from, fn () => $this->network->server($from)->startPlacementTopic($this->session($from, $to), $topic));
    }

    /**
     * @param string $from Sender
     * @param string $to Recipient
     * @param PeerDTO $frame Frame offered through normal transport
     */
    private function sendFrame(string $from, string $to, PeerDTO $frame): void
    {
        self::assertTrue($this->network->within($from, fn () => $this->network->server($from)->sendToNode($to, $frame)));
    }

    /** @param PeerStopAgentDTO|PeerAgentRestartDTO $request Numbered order waiting behind hosted facts */
    private function request(string $from, string $to, PeerStopAgentDTO|PeerAgentRestartDTO $request): void
    {
        $this->network->within($from, fn () => $this->network->server($from)->request($to, $request, static function (): void {}));
    }

    /**
     * @param string $node Node with the subscription
     * @param PeerNodeSession $held Source generation used for the read
     * @param PeerTopicName $topic Opted-in topic
     * @return ?PeerTopicPicture Current picture
     */
    private function fresh(string $node, PeerNodeSession $held, PeerTopicName $topic): ?PeerTopicPicture
    {
        return $this->network->server($node)->freshPlacementTopicPicture($held, $topic);
    }

    /**
     * @param string $node Author
     * @param list<PeerPlacedAgentEntry> $entries Initial roster
     * @param ?Closure(PeerNodeSession, PeerTopicSnapshotDTO): array<string, PeerPlacedAgentEntry> $snapshotKeys Snapshot's additional addresses
     * @return PeerPlacementTopic Publication port
     */
    private function hosted(string $node, array $entries = [], ?Closure $snapshotKeys = null): PeerPlacementTopic
    {
        return $this->register($node, self::HOSTED, new HostedAgentsPicture($entries, null), $snapshotKeys);
    }

    /**
     * @param string $node Author
     * @param ?PlacementViewPicture $picture Initial view
     * @return PeerPlacementTopic Publication port
     */
    private function view(string $node, ?PlacementViewPicture $picture = null): PeerPlacementTopic
    {
        return $this->register($node, self::VIEW, $picture ?? new PlacementViewPicture(null));
    }

    /**
     * @param string $node Installing node
     * @param PeerTopicName $topic Opted-in topic
     * @param PeerTopicPicture $picture Author's initial picture
     * @param ?Closure(PeerNodeSession, PeerTopicSnapshotDTO): array<string, PeerPlacedAgentEntry> $snapshotKeys Snapshot's additional addresses
     * @return PeerPlacementTopic Publication port
     */
    private function register(string $node, PeerTopicName $topic, PeerTopicPicture $picture, ?Closure $snapshotKeys = null): PeerPlacementTopic
    {
        return $this->network->server($node)->registerPlacementTopic(
            $topic,
            $picture,
            function (PeerNodeSession $source, ?PeerTopicPicture $accepted, int $version) use ($node, $topic): void {
                $this->observed[$node][$topic->value][] = [$source, $version, $accepted];
            },
            $snapshotKeys,
        );
    }

    /**
     * @param string $leader Author's node
     * @param int $revision Version of the complete placement registry
     * @return PlacementViewPicture Routing and recovery picture
     */
    private function viewPicture(string $leader, int $revision): PlacementViewPicture
    {
        return new PlacementViewPicture(new PlacementView($leader, [], new PlacementSnapshot($leader, 1, $revision, [])));
    }

    /**
     * @param string $node Node receiving the topic
     * @param PeerTopicName $topic Observed topic
     * @return list<array{PeerNodeSession, int, ?PeerTopicPicture}> Notifications in commit order
     */
    private function observations(string $node, PeerTopicName $topic): array
    {
        return $this->observed[$node][$topic->value] ?? [];
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to inspect
     * @param string $from Publisher
     * @param PeerTopicName $topic Opted-in topic
     * @return list<int> Received snapshot versions of the topic
     */
    private function snapshotVersions(ScriptedPeerPipe $pipe, string $from, PeerTopicName $topic): array
    {
        $frames = array_filter(
            $this->framesOf($pipe, $from, PeerTopicSnapshotDTO::MESSAGE_TYPE),
            static fn (array $header): bool => $header[PeerTopicSnapshotDTO::FIELD_TOPIC] === $topic->value,
        );
        return array_column($frames, PeerTopicSnapshotDTO::FIELD_VERSION);
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to inspect
     * @param string $from Frame sender
     * @param string $type DTO type
     * @return list<array<string, mixed>> Parsed frames of that type
     */
    private function framesOf(ScriptedPeerPipe $pipe, string $from, string $type): array
    {
        $frames = [];
        foreach ($pipe->deliveredFrames($from) as $line) {
            if (ScriptedPeerTransport::frameType($line) === $type) {
                $frames[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        return $frames;
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to inspect
     * @param string $from Frame sender
     * @param int $position Last position preceding the observed turn
     * @return list<array<string, mixed>> Later numbered frames
     */
    private function numberedAfter(ScriptedPeerPipe $pipe, string $from, int $position): array
    {
        $frames = [];
        foreach ($pipe->deliveredFrames($from) as $line) {
            $frame = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (($frame[PeerSessionWire::FIELD_SEQUENCE] ?? 0) > $position) {
                $frames[] = $frame;
            }
        }
        return $frames;
    }
}

/** Agent catalog for the page mirror scenarios. */
abstract class PageMirrorTopicTestHilos extends Hilos
{
    public const array AGENTS = [
        'render' => [
            AgentRegistryKey::INDEXED => true,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ];
}

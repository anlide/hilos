<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Runtime\State\Item\HilosSessionRotation;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakReference;

/** Peer request decisions cross the real numbered sessions on the scripted network. */
final class PeerRequestOutcomeTest extends TestCase
{
    use MembershipLeadershipFixture;

    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private int $receiverMs = 100_000;
    /** @var list<PeerRequestOutcome> Decisions in sender callback order */
    private array $outcomes = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a', requestNowMs: static fn (): int => 100_000);
        $this->network->addNode('b', requestNowMs: fn (): int => $this->receiverMs);
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    private function ask(string $nodeId = 'b', int $term = 7): void
    {
        $this->network->within('a', fn () => $this->network->server('a')->request(
            $nodeId, new PeerPlacementRequestDTO('render', '9', $term),
            function (PeerRequestOutcome $outcome): void {
                $this->outcomes[] = $outcome;
            },
        ));
    }

    private function placement(?PlacementExecutor $executor = null, string $node = 'b'): ClusterPlacement
    {
        if ($executor === null) {
            $executor = $this->createStub(PlacementExecutor::class);
            $executor->method('placementProfile')->willReturn(ResourceProfile::none());
        }
        $placement = new ClusterPlacement($node, $this->createStub(PlacementMesh::class), $executor);
        $this->network->within($node, static function () use ($placement): void {
            $placement->onBecameLeader(1000.0, 7);
            $placement->tick(1000.0);
        });
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($this->network->server($node), $placement);
        return $placement;
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDoneCarriesTheVerdictAfterImmediateOrDeferredPlacement(bool $deferred): void
    {
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', $deferred ? PlacementState::Placing : PlacementState::Started));
        $this->ask();
        self::assertSame([], $this->outcomes);
        $this->network->run();
        if ($deferred) {
            self::assertSame([], $this->outcomes);
            $this->network->within('b', fn () => $placement->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1)));
            $this->network->run();
        }
        self::assertEquals([new PeerRequestOutcome(
            DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7),
        )], $this->outcomes);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFinalPlacementDiagnosisAnswersTheLiveSession(bool $claimRefused): void
    {
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $this->ask();
        $this->network->run();
        self::assertSame([], $this->outcomes);
        $this->network->within('b', static function () use ($placement, $claimRefused): void {
            if ($claimRefused) {
                $placement->refusePlacement('render', '9', 'host');
            } else {
                $placement->noteNodeOffline('host', 1000.0);
                $placement->tick(1100.0);
            }
        });
        $this->network->run();
        self::assertCount(1, $this->outcomes);
        $outcome = $this->outcomes[0];
        self::assertSame(DeliveryOutcome::Done, $outcome->outcome);
        self::assertSame($claimRefused ? PlacementState::Refused : PlacementState::Unplaced, $outcome->reply->state);
        self::assertSame($claimRefused ? 'the agent was refused an RT claim another node already holds' : 'no online node to place the agent on',
            $outcome->reply->reason);
        self::assertSame(7, $outcome->reply->authorityTerm);
        self::assertFalse($this->pipe->isCut());
    }

    public function testStoppedPlacementServesOnlyDemandFromSurvivingSessions(): void
    {
        $this->network->addNode('c', requestNowMs: static fn (): int => 100_000);
        $survivingPipe = $this->network->link('c', 'b');
        $this->network->run();
        $placement = $this->placement();
        $placing = new PlacementRecord('render', '9', 'host', PlacementState::Placing);
        $placement->registry()->put($placing);
        $surviving = [];
        $this->network->within('c', function () use (&$surviving): void {
            $this->network->server('c')->request('b', new PeerPlacementRequestDTO('render', '9', 7),
                static function (PeerRequestOutcome $outcome) use (&$surviving): void {
                    $surviving[] = $outcome;
                });
        });
        $stop = fn () => $placement->onAgentStatus('host', PeerAgentStatusDTO::stopped('render', '9'));
        $this->endAskingSession();
        $session = $this->session('b', 'c');
        $survivingPipe->cut();
        $this->network->run();
        $this->network->link('c', 'b');
        $this->network->run();
        self::assertSame($session, $this->session('b', 'c'));
        $this->network->link('a', 'b');
        $this->network->run();
        $this->endAskingSession();
        $this->network->within('b', $stop);
        $this->network->run();
        self::assertCount(1, $surviving);
        self::assertSame(DeliveryOutcome::Done, $surviving[0]->outcome);
        self::assertSame(PlacementState::Unplaced, $surviving[0]->reply->state);

        $placement->registry()->put($placing);
        $this->network->link('a', 'b');
        $this->network->run();
        $this->endAskingSession();
        $this->network->within('b', $stop);
        $this->network->run();
        self::assertNull($placement->registry()->get('render:9'));
        self::assertCount(1, $surviving);
    }

    private function endAskingSession(): void
    {
        $this->ask();
        $this->ask();
        $this->network->run();
        $ended = $this->session('b', 'a');
        self::assertCount(2, $ended->deferredReplies);
        $this->network->within('b', static fn () => $ended->session->end(PeerSessionEndReason::PeerEnded));
        $this->network->run();
        self::assertCount(0, $ended->deferredReplies);
    }

    public function testWrongTermRefusesWithoutBreakingTheSession(): void
    {
        $this->placement();
        $this->ask(term: 8);
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);
        self::assertFalse($this->pipe->isCut());
    }

    public function testHandlerFailureIsLoggedAndASecondRequestUsesTheSameSession(): void
    {
        $executor = $this->createStub(PlacementExecutor::class);
        $executor->method('requiredCapabilities')->willThrowException(new EventLoopException('placement timer unavailable'));
        $this->placement($executor);
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->ask();
            $this->ask(term: 8);
            $this->network->run();
            self::assertEquals([
                new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
                new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader),
            ], $this->outcomes);
            self::assertStringContainsString('Peer request handler failed: placement timer unavailable', (string)file_get_contents($log));
            self::assertFalse($this->pipe->isCut());
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testThrowAfterPreparingTheReplyPublishesOnlyHandlerFailed(bool $defer): void
    {
        $session = $this->session('b', 'a');
        $sent = $session->session->counters()->sent;
        $calls = [];
        $this->network->within('b', function () use ($session, $sent, $defer, &$calls): void {
            $this->network->server('b')->receiveRequest($session, new PeerRequestWire(15, $this->receiverMs + 1),
                static function (PeerRequestReply $reply) use ($defer, $session, $sent, &$calls): void {
                    if ($defer) {
                        $reply->defer();
                    }
                    $reply->done(PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7));
                    $calls[] = $session->session->counters()->sent - $sent;
                    throw new EventLoopException('placement timer unavailable');
                });
        });
        self::assertSame([0], $calls);
        $this->network->run();
        $outcomes = array_filter($this->pipe->deliveredFrames('b'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE);
        self::assertCount(1, $outcomes);
        self::assertEquals(new PeerRequestOutcomeDTO(15, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
            PeerRequestOutcomeDTO::fromArray(json_decode(reset($outcomes), true, flags: JSON_THROW_ON_ERROR)));
    }

    public function testReceiverExpiresAHeldRequestExactlyAtItsDeadlineBeforePlacement(): void
    {
        $executor = $this->createMock(PlacementExecutor::class);
        $executor->expects(self::never())->method('requiredCapabilities');
        $placement = $this->placement($executor);
        $this->pipe->hold('a');
        $this->ask();
        $this->network->run();
        $this->receiverMs += 30_000;
        self::assertSame([], $this->outcomes);
        $this->pipe->release('a');
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Expired)], $this->outcomes);
        self::assertNull($placement->registry()->get('render:9'));
    }

    public function testMissingSessionAndDisconnectedUnwrittenRequestFinishOnALaterTurn(): void
    {
        $this->ask('missing');
        self::assertSame([], $this->outcomes);
        $this->network->run();
        $held = $this->session('a', 'b');
        $this->pipe->cut();
        $this->network->run();
        $this->ask();
        self::assertCount(1, $this->outcomes);
        $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        self::assertCount(1, $this->outcomes);
        $this->network->run();
        self::assertEquals(array_fill(0, 2, new PeerRequestOutcome(DeliveryOutcome::NotDelivered)), $this->outcomes);
    }

    public function testNativeLoopDeliversOnlyOnePortionOfSenderCallbacksPerTurn(): void
    {
        $server = $this->network->server('a');
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            for ($i = 0; $i <= PeerPayloadSpan::BLOCK_FRAMES; ++$i) {
                $this->ask('missing');
            }
            self::assertSame([], $this->outcomes);
            $this->network->within('a', $loop->tick(...));
            self::assertCount(PeerPayloadSpan::BLOCK_FRAMES, $this->outcomes);
            $this->network->within('a', $loop->tick(...));
            $expected = array_fill(0, PeerPayloadSpan::BLOCK_FRAMES + 1, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
            self::assertEquals($expected, $this->outcomes);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testEndingTheAskingSessionReleasesPlacementProofsInPortions(): void
    {
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $placement = new ClusterPlacement('a', $server, $this->createStub(PlacementExecutor::class));
        $loop = new EventLoop();
        $proofs = [];
        $closed = [];
        $placement->setRetryWake(static function (string $agentId) use (&$closed): void {
            $closed[] = $agentId;
        });
        try {
            $this->network->within('a', function () use ($placement, $server, $loop, $held, &$proofs): void {
                $this->observeMaster('b', 7);
                $placement->onPlacementQuery('b', new PeerPlacementQueryDTO('rebuild', 7));
                $server->attachEventLoop($loop);
                $order = new PlacementId('b', 7, 1);
                for ($i = 0; $i <= 2 * PeerPayloadSpan::BLOCK_FRAMES; ++$i) {
                    $basis = $placement->requirePlacement('policy', 'idle-' . $i, admittedOrder: $order);
                    self::assertNotNull($basis);
                    $proofs['policy:idle-' . $i] = WeakReference::create($basis);
                }
                unset($basis);
                $now = hrtime(true) / 1e9;
                foreach ([10.0, 20.0] as $elapsed) {
                    $placement->tick($now + $elapsed);
                    self::assertNull($placement->onDemandRetryAt('policy:idle-0'));
                    self::assertNull($placement->requirePlacement('policy', 'idle-0', admittedOrder: $order));
                }
                $held->session->end(PeerSessionEndReason::Silence);
            });
            $live = static fn (WeakReference $proof): bool => $proof->get() !== null;
            self::assertCount(2 * PeerPayloadSpan::BLOCK_FRAMES + 1, array_filter($proofs, $live));
            self::assertSame([], $closed);
            foreach ([PeerPayloadSpan::BLOCK_FRAMES + 1, 1, 0] as $remaining) {
                $this->network->within('a', $loop->tick(...));
                self::assertCount($remaining, array_filter($proofs, $live));
                self::assertSame(array_slice(array_keys($proofs), 0, count($proofs) - $remaining), $closed);
                self::assertSame(array_slice(array_keys($proofs), count($closed)), array_keys(array_filter($proofs, $live)));
            }
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testSuccessfulReturnSuppliesAnEmptyAnswerUnlessDeferred(): void
    {
        $outcomes = [];
        $send = static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        };
        $deferred = new PeerRequestReply($send);
        $deferred->defer();
        $deferred->returned();
        self::assertSame([], $outcomes);
        new PeerRequestReply($send)->returned();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $outcomes);
        $deferred->refuse(DeliveryRefusalReason::NotLeader);
        self::assertEquals(new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader), $outcomes[1]);
    }

    public function testWrittenUnacknowledgedRequestIsUnknownAfterSessionEnd(): void
    {
        $held = $this->session('a', 'b');
        $this->pipe->hold('a');
        $this->ask();
        $this->network->run();
        self::assertGreaterThan($held->session->counters()->acknowledged, $held->session->writtenThrough());
        $this->pipe->cut();
        $this->network->run();
        $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAcknowledgedRequestIsUnknownWhenItsAnswerIsLostOrStillDeferred(bool $loseAnswer): void
    {
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $this->ask();
        $this->network->run();
        $held = $this->session('a', 'b');
        self::assertSame($held->session->counters()->sent, $held->session->counters()->acknowledged);
        self::assertSame([], $this->outcomes);
        if ($loseAnswer) {
            $this->pipe->hold('b');
            $this->network->within('b', fn () => $placement->onAgentStatus('host', PeerAgentStatusDTO::started('render', '9', 1)));
            $this->network->run();
        }
        $this->pipe->cut();
        $this->network->run();
        $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($held, $this->session('a', 'b'));
        $this->network->within('b', $placement->onLostLeadership(...));
        $this->network->run();
        self::assertNotContains(PeerRequestOutcomeDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $fresh->deliveredFrames('b')));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
    }

    public function testSecondAnswerProducesOnlyOneOutcome(): void
    {
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Placing));
        $this->ask();
        $this->network->run();
        $group = new ReflectionProperty(ClusterPlacement::class, 'placementVerdictWaiters')->getValue($placement)['render:9'];
        [, $reply] = reset($group);
        $log = tempnam(sys_get_temp_dir(), 'peer-request');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->network->within('b', static function () use ($reply): void {
                $reply->done();
                $reply->refuse(DeliveryRefusalReason::NotLeader);
            });
            $this->network->run();
            self::assertStringContainsString('Ignoring a second answer to a peer request', (string)file_get_contents($log));
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done)], $this->outcomes);
        $types = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames('b'));
        self::assertSame(1, array_count_values($types)[PeerRequestOutcomeDTO::MESSAGE_TYPE]);
    }

    #[TestWith(['connected'])]
    #[TestWith(['resume'])]
    #[TestWith(['end'])]
    public function testRtWritesAndEarlierAgentStatusPrecedeTheVerdictAndTheFollowingRequest(string $ending): void
    {
        $server = $this->network->server('b');
        $held = $this->session('b', 'a');
        $server->setRtSyncStreamWake(static function (): void {});
        $stream = $held->rtSyncStream();
        $received = [];
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $node) =>
            new RtReplicaOriginMap()->captureConfirmation($node, new RtNodeSourceMap()));
        $sink->method('applyRemoteRtSync')->willReturnCallback(
            static function (string $node, string $type, SignalDTO $signal) use (&$received): void {
                $received[] = $signal->data->stateId;
                RtSyncStreamSettle::settle($signal->data, true);
            },
        );
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $placement = $this->placement();
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Started));
        $before = $held->session->counters()->sent;
        $sender = $this->session('a', 'b');
        $this->pipe->hold('b');
        $stream->send(new RtSyncDeletedSignalData(HilosSessionRotation::RT_COLLECTION, 'first'), 'b');
        $this->network->within('b', static fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        self::assertFalse($stream->isWriting());
        self::assertSame([], $received);
        $stream->send(new RtSyncDeletedSignalData(HilosSessionRotation::RT_COLLECTION, 'second'), 'b');
        $this->network->within('b', static fn () => $server->sendToNode('a', PeerAgentStatusDTO::started('render', '9', 1)));
        $this->network->within('a', function () use (&$received): void {
            $this->network->server('a')->request('b', new PeerPlacementRequestDTO('render', '9', 7),
                function (PeerRequestOutcome $outcome) use (&$received): void {
                    $received[] = $outcome->outcome;
                    $this->outcomes[] = $outcome;
                });
        });
        $this->network->run();
        $reverse = [];
        $this->network->within('b', static function () use ($server, &$reverse): void {
            $server->request('a', new PeerPlacementRequestDTO('render', '9', 7),
                static function (PeerRequestOutcome $outcome) use (&$reverse): void {
                    $reverse[] = $outcome;
                });
        });
        self::assertSame($before, $held->session->counters()->sent);
        self::assertSame([], $this->outcomes);
        self::assertSame([], $reverse);
        if ($ending === 'connected') {
            $this->pipe->release('b');
        } else {
            $this->pipe->cut();
            $this->network->run();
            self::assertSame($before, $held->session->counters()->sent);
            self::assertSame([], $this->outcomes);
            self::assertSame([], $reverse);
            if ($ending === 'end') {
                $this->network->within('b', fn () => $held->session->end(PeerSessionEndReason::Silence));
                $this->network->within('a', fn () => $sender->session->end(PeerSessionEndReason::Silence));
            }
            $this->pipe = $this->network->link('a', 'b');
            $this->network->run();
            if ($ending === 'end') {
                self::assertNotSame($held, $this->session('b', 'a'));
                self::assertSame([DeliveryOutcome::Unknown], $received);
                self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
                self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $reverse);
                foreach (['a', 'b'] as $side) {
                    $types = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames($side));
                    self::assertNotContains(PeerRequestOutcomeDTO::MESSAGE_TYPE, $types);
                    self::assertNotContains(PeerPlacementRequestDTO::MESSAGE_TYPE, $types);
                }
                return;
            }
            self::assertSame($held, $this->session('b', 'a'));
            self::assertSame($sender, $this->session('a', 'b'));
            $bootstrap = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames('b'));
            self::assertNotContains(PeerTopicSnapshotDTO::MESSAGE_TYPE, $bootstrap);
            self::assertSame($before, $held->session->counters()->sent);
            self::assertSame([], $this->outcomes);
            self::assertSame([], $reverse);
        }
        $this->network->within('b', static fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        self::assertSame(['first', 'second', DeliveryOutcome::Done], $received);
        $ordered = [
            PeerRtSyncStreamDTO::MESSAGE_TYPE, PeerRtSyncStreamDTO::MESSAGE_TYPE, PeerAgentStatusDTO::MESSAGE_TYPE,
            PeerRequestOutcomeDTO::MESSAGE_TYPE, PeerPlacementRequestDTO::MESSAGE_TYPE,
        ];
        $types = array_map(ScriptedPeerTransport::frameType(...), $this->pipe->deliveredFrames('b'));
        self::assertSame($ordered, array_values(array_intersect($types, $ordered)));
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Done,
            reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7))], $this->outcomes);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $reverse);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRequestWaitingBehindAnAgentVerdictEitherResumesOrEndsUnwritten(bool $resume): void
    {
        $held = $this->session('a', 'b');
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $stream = $held->link()->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $placement = $this->placement(node: 'a');
        $placement->registry()->put(new PlacementRecord('render', '9', 'host', PlacementState::Started));
        $before = $held->session->counters()->sent;
        $reverse = [];
        $this->network->within('b', function () use (&$reverse): void {
            $this->network->server('b')->request('a', new PeerPlacementRequestDTO('render', '9', 7),
                static function (PeerRequestOutcome $outcome) use (&$reverse): void {
                    $reverse[] = $outcome;
                });
        });
        $this->network->run();
        self::assertSame([], $reverse);
        $this->ask();
        self::assertSame($before, $held->session->counters()->sent);
        if ($resume) {
            $this->pipe->cut();
            $this->network->run();
            $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($held, $this->session('a', 'b'));
            $this->network->within('a', static fn () => $stream->pump(new RtWorkBudget()));
        } else {
            $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        }
        $this->network->run();
        if ($resume) {
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NotLeader)], $this->outcomes);
            self::assertEquals([new PeerRequestOutcome(
                DeliveryOutcome::Done, reply: PeerPlacementVerdictDTO::placed('render', '9', 'host')->withAuthorityTerm(7),
            )], $reverse);
        } else {
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes);
        }
    }
}

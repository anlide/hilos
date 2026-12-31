<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Error;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderObservation;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\FreezeWindowAdmission;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\PageReturnAdmission;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\FreezeReassessmentDecision;
use Hilos\ProtectedMode\FreezeWindowReassessment;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\HilosProbeFleetStatus;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Exception\SocketTlsHandshakeException;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\Transport\TlsContext;
use Hilos\Socket\Transport\TlsSocketTransport;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\ProtectedMode\ClusterProtectedModeTestRtContext;
use Hilos\Tests\Unit\ReassessTestBrowser;
use Hilos\Tests\Unit\ReassessTestManager;
use Hilos\Tests\Unit\ReassessTestPrivatePage;
use Hilos\Tests\Unit\Socket\MutualTlsFixture;
use Hilos\Tests\Unit\Socket\TlsTestExchange;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestManager;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestWorkerServer;
use Hilos\Tests\Unit\Socket\WebSocket\LivenessTestClient;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Socket;
use SplQueue;
use stdClass;
use WeakReference;

/** Native peer deadlines use original positive spans and addressed past observations, without expiry waits. */
final class PeerLinkLivenessEventLoopTest extends TestCase
{
    private EventLoop $loop;

    private MutualTlsFixture $fixture;

    private ?TlsTestExchange $exchange = null;

    private PeerServer $server;
    private NodeRole $localRole = NodeRole::Master;

    private ?EnvAccessor $previousEnv;

    private ?ClusterContext $previousCluster;

    /** @var array<string, string|false> Environment restored after each case */
    private array $previousValues = [];

    /** @var list<PeerLink> Actual connections closed before the native base */
    private array $links = [];

    /** @var list<Socket> Socket-pair ends outside the TLS fixture */
    private array $sockets = [];

    /** Both real mTLS roles acquire a silence bound before any TLS or application handshake. */
    public function testAcceptedTlsTimesOutBeforeHandshakeInsideTheGuardedPortion(): void
    {
        $this->assertTlsHalfOpenExpires(false);
    }

    /** @param bool $endBeforeBinding Whether the first binding session ends before it can take a position */
    #[TestWith([false], 'the first exact session waits')]
    #[TestWith([true], 'the first exact session ends while waiting')]
    public function testReleasedOfflineDebtWaitsForBindingAndLiveFanOut(bool $endBeforeBinding): void
    {
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation($this->local()->nodeId));
        $this->server->attachEventLoop($this->loop);
        $this->server->setRtSyncStreamWake(static function (RtSyncStreamChannel $stream): void {
            while ($stream->pump(new RtWorkBudget())) {
            }
        });
        $observer = 'observer';
        $observerWire = $this->connectFreezePeer($observer);
        $observerSession = $this->server->freezeSession($observer);
        $recipient = 'offline-reader';
        Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of($recipient, 'Offline reader', NodeRole::Slave, []), microtime(true));
        $checks = 0;
        $permission = new FreezeWindowReassessment(static function () use (&$checks): FreezeReassessmentDecision {
            ++$checks;
            return FreezeReassessmentDecision::Release;
        }, static fn () => self::fail('An original release should never wait for authority again'));
        iterator_to_array($this->server->pageAccessReassessDelivery(self::reassessmentSignal('verifier-tab'), $permission));
        self::assertSame(2, $checks);
        $observerSession->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'earlier', ['rank' => 1]), $this->local()->nodeId);

        $jobs = new SplQueue();
        $acceptWork = static function (Closure $work) use ($jobs): void {
            $jobs->enqueue($work);
        };
        $this->server->setSourceInterestDelivery($acceptWork);
        $publisher = $this->get($this->server, 'connectionsTopic');
        $orders = $this->get($this->server, 'connectionsOrders');
        $version = $publisher->currentVersion();
        $nextId = $orders->nextId();
        $dispatch = new SignalDispatch(null, static function (): Generator {
            yield from [];
        });
        $runBinding = static function () use ($jobs, $dispatch): void {
            while (!$jobs->isEmpty()) {
                foreach ($jobs->dequeue()($dispatch) as $_) {
                }
            }
        };
        $waitForBootstrap = function (PeerLink $link) use ($jobs): void {
            $bootstrap = $this->get($this->server, 'freezeBootstrap');
            for ($turn = 0; $turn < 32; ++$turn) {
                $held = $link->nodeSession();
                if ($held?->writer() === $link && !isset($bootstrap[$held]) && !$jobs->isEmpty()) {
                    return;
                }
                $this->loop->tick();
            }
            self::fail('The new writer did not reach browser topic bootstrap');
        };
        try {
            [$link, $wire] = $this->openFreezePeer($recipient, null);
            $waitForBootstrap($link);
            $held = $link->nodeSession();
            self::assertNotNull($held);
            $budget = $this->server->freezeTransportBudget();
            self::assertNotNull($budget->takeExact($budget->availableBytes()));
            $runBinding();
            self::assertSame($version, $publisher->currentVersion());
            self::assertSame($nextId, $orders->nextId());
            self::assertTrue($orders->hasUnboundRequests($recipient));
            self::assertFalse($publisher->serves($held));
            self::assertTrue($held->hasUnsentTurns());

            if ($endBeforeBinding) {
                $held->session->end(PeerSessionEndReason::PeerEnded);
                [$link, $wire] = $this->openFreezePeer($recipient, null, PeerTestStart::RESTARTED);
                $waitForBootstrap($link);
                $replacement = $link->nodeSession();
                self::assertNotNull($replacement);
                self::assertNotSame($held->remoteStart, $replacement->remoteStart);
                $held = $replacement;
                $budget = $this->server->freezeTransportBudget();
                self::assertNotNull($budget->takeExact($budget->availableBytes()));
                $runBinding();
            }
            for ($turn = 0; $turn < 32 && !$publisher->serves($held); ++$turn) {
                $this->loop->tick();
            }
            self::assertTrue($publisher->serves($held));
            self::assertFalse($orders->hasUnboundRequests($recipient));
            self::assertSame($version + 1, $publisher->currentVersion());
            self::assertSame($nextId + 1, $orders->nextId());
            self::assertSame(2, $checks);

            $position = $observerSession->session->admittedThrough();
            $budget = $this->server->freezeTransportBudget();
            if ($budget->availableBytes() > 0) {
                self::assertNotNull($budget->takeExact($budget->availableBytes()));
            }
            self::assertCount(1, $jobs);
            $fanOut = $jobs->dequeue()($dispatch);
            for ($turn = 0; $turn < 8 && $fanOut->valid() && $fanOut->current() !== true; ++$turn) {
                $fanOut->next();
            }
            self::assertTrue($fanOut->current());
            self::assertSame($position, $observerSession->session->admittedThrough());

            $link->write();
            $fresh = $this->readAvailable($wire);
            $this->readAvailable($observerWire);
            $this->loop->tick();
            for ($turn = 0; $turn < 16 && $fanOut->valid(); ++$turn) {
                $fanOut->next();
            }
            self::assertFalse($fanOut->valid());
            self::assertSame($position + 1, $observerSession->session->admittedThrough());
            $link->write();
            $observerSession->writer()->write();
            $fresh .= $this->readAvailable($wire);
            $live = $this->readAvailable($observerWire);
            $snapshot = $publisher->snapshot();
            $order = $snapshot->picture->order($nextId);
            self::assertSame($held->remoteStart, $order->toStart);
            self::assertStringContainsString('"version":' . $snapshot->version . ',"picture"', $fresh);
            self::assertStringContainsString($order->toJson(), $fresh);
            $delta = new PeerTopicChangeDTO(
                PeerTopicName::BrowserConnections,
                $snapshot->version,
                new ConnectionsChange([], [], putOrders: [$order]),
            );
            $after = $observerSession->outgoingRtRevision();
            self::assertGreaterThan(0, $after);
            $marked = PeerSessionWire::packAfter($delta->toJson(), $delta->frameDelivery(), $after);
            $line = PeerSessionWire::line(PeerSessionEnvelope::numbered($position + 1, 0, $marked)) . "\n";
            self::assertStringContainsString($line, $live);

            $this->server->dropClient($observerSession->writer());
            [$resumed, $replayWire] = $this->openFreezePeer($observer, new PeerHandshakeSession($observerSession->id, $position));
            $replayed = '';
            for ($turn = 0; $turn < 32 && !str_contains($replayed, $line); ++$turn) {
                $this->loop->tick();
                $replayed .= $this->readAvailable($replayWire);
            }
            self::assertSame($resumed, $observerSession->writer());
            self::assertStringContainsString($line, $replayed);
            self::assertSame(2, $checks);
        } finally {
            $this->server->removeSourceInterestDelivery($acceptWork);
            $this->server->setRtSyncStreamWake(null);
            $this->server->detachEventLoop();
        }
    }

    /** @param bool $ack Whether a receipt releases the original replay position */
    #[TestWith([true], 'partial native write, resume and receipt')]
    #[TestWith([false], 'partial native write, resume and session end')]
    public function testNumberedFreezeReassessmentPaysForPartialWriteReplayAndRelease(bool $ack): void
    {
        $this->server->attachEventLoop($this->loop);
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation($this->local()->nodeId));
        $id = 'reassess-reader';
        $far = $this->connectFreezePeer($id);
        $held = $this->server->freezeSession($id);
        $writer = $held->writer();
        $session = $held->session;
        $base = $session->writtenThrough();
        $receipt = (new PeerSessionAckDTO($base))->toJson() . "\n";
        self::assertSame(strlen($receipt), socket_write($far, $receipt));
        for ($dispatch = 0; $dispatch < 32 && $session->counters()->acknowledged < $base; ++$dispatch) {
            $this->loop->tick();
            $writer->read();
        }
        self::assertSame($base, $session->counters()->acknowledged);

        $checks = 0;
        $permission = new FreezeWindowReassessment(static function () use (&$checks): FreezeReassessmentDecision {
            ++$checks;
            return FreezeReassessmentDecision::Release;
        }, static fn () => self::fail('An applied window should release its original turn'));
        $signal = self::reassessmentSignal('original-tab');
        iterator_to_array($this->server->pageAccessReassessDelivery($signal, $permission));
        $this->server->broadcastPageAccessReassess(self::reassessmentSignal('ordinary-tab'));
        $action = new WebSocketActionSignalDTO('browser-key', 'rename', [], requestId: 'ordinary-request');
        $offered = 0;
        $ordinary = new PeerSignalDTO(
            $this->local()->nodeId,
            $id,
            'reader',
            null,
            new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::ACTION), new SignalName($action->action), $action,
            ),
            localReply: new PeerFrameReply(PeerSignalDTO::MESSAGE_TYPE, null, static function () use (&$offered): void {
                ++$offered;
            }),
        );
        $writer->sendFrame($ordinary);
        self::assertSame($base + 3, $session->admittedThrough());
        self::assertSame($base, $session->writtenThrough());

        $freeze = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [], putOrders: [
            new ConnectionsOrder(1, $id, $held->remoteStart, ConnectionsOrderKind::ReassessConnection, 'original-tab'),
        ]));
        $payload = PeerSessionWire::packAfter($freeze->toJson(), $freeze->frameDelivery(), 0);
        $wire = PeerSessionWire::line(PeerSessionEnvelope::numbered($base + 1, 0, $payload)) . "\n";
        $transport = $this->get($writer, 'transport');
        $offers = [];
        $transport->onWriteOffer = static function (string $offered) use (&$offers): void {
            $offers[] = $offered;
        };
        $transport->writeLimitBytes = 0;
        $writer->write();
        self::assertSame([$wire], $offers);
        self::assertSame('', $this->readAvailable($far));
        self::assertSame(0, $this->get($writer, 'tapeOffset'));
        $transport->writeLimitBytes = 64;
        $writer->write();
        self::assertSame([$wire, $wire], $offers);
        self::assertSame(substr($wire, 0, $transport->writeLimitBytes), $this->readAvailable($far));
        self::assertSame($wire, $this->get($writer, 'writeBuffer'));
        self::assertSame($transport->writeLimitBytes, $this->get($writer, 'tapeOffset'));
        self::assertSame($base + 1, $session->writtenThrough());

        $budget = $this->server->freezeTransportBudget();
        $tail = strlen($wire) - $transport->writeLimitBytes;
        self::assertNotNull($budget->takeExact($budget->availableBytes() - $tail));
        $writer->write();
        self::assertSame([$wire, $wire], $offers);
        self::assertSame('', $this->readAvailable($far));
        self::assertSame($wire, $this->get($writer, 'writeBuffer'));
        self::assertSame(substr($wire, $transport->writeLimitBytes), $this->get($writer, 'tapeSlice'));
        self::assertSame(0, $budget->availableBytes());
        while ($budget->takeExact() !== null) {
        }
        $writer->write();
        self::assertSame('', $this->readAvailable($far));

        $leaves = [];
        $this->trackFreezeLeaves($this->get($session, 'outstanding'), $leaves);
        self::assertCount(1, $leaves);
        self::assertSame(strlen($payload), $leaves[0][1]);
        $this->server->dropClient($writer);
        [$next, $nextFar] = $this->openFreezePeer($id, new PeerHandshakeSession($held->id, $base));
        $next->read();
        $next->write();
        $replay = $this->readAvailable($nextFar);
        self::assertSame($next, $held->writer());
        self::assertSame($base + 1, $session->writtenThrough());
        self::assertStringNotContainsString('original-tab', $replay);
        for ($dispatch = 0; $dispatch < 32; ++$dispatch) {
            $this->loop->tick();
            $replay .= $this->readAvailable($nextFar);
            if ($held->writer() === $next && !$next->hasPendingWrite()) {
                break;
            }
        }
        self::assertSame($held, $this->server->freezeSession($id));
        self::assertSame($next, $held->writer());
        self::assertSame(1, $checks);
        self::assertSame(1, $offered);
        $frames = array_values(array_filter(explode("\n", $replay), static fn (string $line): bool => in_array(
            ScriptedPeerTransport::frameType($line), [PeerTopicChangeDTO::MESSAGE_TYPE, PeerSignalDTO::MESSAGE_TYPE], true,
        )));
        $ordinaryReassess = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 3, new ConnectionsChange([], [], putOrders: [
            new ConnectionsOrder(2, $id, $held->remoteStart, ConnectionsOrderKind::ReassessConnection, 'ordinary-tab'),
        ]));
        self::assertSame([
            rtrim($wire, "\n"),
            PeerSessionWire::line(PeerSessionEnvelope::numbered(
                $base + 2, 0, PeerSessionWire::packAfter($ordinaryReassess->toJson(), $ordinaryReassess->frameDelivery(), 0),
            )),
            PeerSessionWire::line(PeerSessionEnvelope::numbered(
                $base + 3, 0, PeerSessionWire::packAfter($ordinary->toJson(), $ordinary->frameDelivery(), 0),
            )),
        ], $frames);

        if ($ack) {
            $receipt = (new PeerSessionAckDTO($base + 3))->toJson() . "\n";
            self::assertSame(strlen($receipt), socket_write($nextFar, $receipt));
        } else {
            $session->end(PeerSessionEndReason::PeerEnded);
        }
        for ($dispatch = 0; $dispatch < 32 && $leaves[0][0]->get() !== null; ++$dispatch) {
            $this->loop->tick();
        }
        self::assertNull($leaves[0][0]->get());
        self::assertSame(1, $checks);
        self::assertSame(1, $offered);
    }

    public function testSharedReassessmentBodyIsReleasedAfterBothOriginalSubscribers(): void
    {
        $this->server->attachEventLoop($this->loop);
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation($this->local()->nodeId));
        $firstWire = $this->connectFreezePeer('first-reader');
        $secondWire = $this->connectFreezePeer('second-reader');
        $first = $this->server->freezeSession('first-reader');
        $second = $this->server->freezeSession('second-reader');
        foreach ([[$first, $firstWire], [$second, $secondWire]] as [$held, $far]) {
            $receipt = (new PeerSessionAckDTO($held->session->writtenThrough()))->toJson() . "\n";
            self::assertSame(strlen($receipt), socket_write($far, $receipt));
            $held->writer()->read();
        }
        for ($dispatch = 0; $dispatch < 32 && $this->loop->hasReadyWork(); ++$dispatch) {
            $this->loop->tick();
        }
        $checks = 0;
        iterator_to_array($this->server->pageAccessReassessDelivery(
            self::reassessmentSignal('shared-tab'), static function () use (&$checks): bool {
                return ++$checks === 1;
            },
        ));
        for ($dispatch = 0; $dispatch < 32 && $this->loop->hasReadyWork(); ++$dispatch) {
            $this->loop->tick();
            $this->readAvailable($firstWire);
            $this->readAvailable($secondWire);
        }

        $leaves = [];
        $this->trackFreezeLeaves($this->get($first->session, 'outstanding'), $leaves);
        $this->trackFreezeLeaves($this->get($second->session, 'outstanding'), $leaves);
        self::assertCount(2, $leaves);
        $firstPayload = $leaves[0][0]->get()->retainedPayload(0);
        $secondPayload = $leaves[1][0]->get()->retainedPayload(0);
        self::assertSame($firstPayload->body, $secondPayload->body);
        $body = WeakReference::create($firstPayload->body);
        $bodyBytes = array_sum(array_map(strlen(...), $firstPayload->body->parts));
        $firstBytes = strlen($firstPayload->after);
        $secondBytes = strlen($secondPayload->after);
        self::assertSame([$bodyBytes + 1 + $firstBytes, $bodyBytes + 1 + $secondBytes], array_column($leaves, 1));
        unset($firstPayload, $secondPayload);

        $receipt = (new PeerSessionAckDTO($first->session->writtenThrough()))->toJson() . "\n";
        self::assertSame(strlen($receipt), socket_write($firstWire, $receipt));
        $first->writer()->read();
        $used = 0;
        for ($dispatch = 0; $dispatch < 32 && $this->loop->hasReadyWork(); ++$dispatch) {
            $this->loop->tick();
            $used += $this->server->freezeTransportBudget()->usedBytes();
        }
        self::assertNull($leaves[0][0]->get());
        self::assertNotNull($body->get());
        self::assertSame($firstBytes, $used);

        $receipt = (new PeerSessionAckDTO($second->session->writtenThrough()))->toJson() . "\n";
        self::assertSame(strlen($receipt), socket_write($secondWire, $receipt));
        $second->writer()->read();
        $used = 0;
        for ($dispatch = 0; $dispatch < 32 && $this->loop->hasReadyWork(); ++$dispatch) {
            $this->loop->tick();
            $used += $this->server->freezeTransportBudget()->usedBytes();
        }
        self::assertNull($leaves[1][0]->get());
        self::assertNull($body->get());
        self::assertSame($secondBytes + $bodyBytes, $used);
    }

    public function testOrdinaryRtPumpsWhileNativeReassessmentFanOutWaits(): void
    {
        $previousRouter = Hilos::$sr;
        $this->server->attachEventLoop($this->loop);
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation($this->local()->nodeId));
        $id = 'reassess-reader';
        $this->connectFreezePeer($id);
        $session = $this->server->freezeSession($id)->session;
        $base = $session->admittedThrough();
        $daemon = new DeliveryTestManager();
        $daemon->registerServer($this->server);
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $this->loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $dispatchSignals = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            iterator_to_array($this->server->pageAccessReassessDelivery(
                self::reassessmentSignal('waiting-tab'), static fn (): bool => true,
            ));
            $budget = $this->server->freezeTransportBudget();
            self::assertNotNull($budget->takeExact($budget->availableBytes()));
            $sent = [];
            $ordinary = new RtSyncStreamChannel(
                static function (RtSyncStreamFrame $frame) use (&$sent): void {
                    $sent[] = $frame->sequence;
                },
                static fn () => self::fail('The independent stream only sends RT'),
                $daemon->wakeRtSyncStream(...),
            );
            $ordinary->send(new RtSyncCreatedSignalData('independent', 'row', ['rank' => 1]));
            $dispatchSignals->invoke($daemon);
            self::assertSame([1], $sent);
            self::assertSame($base, $session->admittedThrough());

            $this->loop->tick();
            $dispatchSignals->invoke($daemon);
            self::assertSame($base + 1, $session->admittedThrough());
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $this->server->detachEventLoop();
            Hilos::$sr = $previousRouter;
        }
    }

    public function testEndedSessionRetiresQueuedWindowTurnsAlongsideIndependentFreezeWork(): void
    {
        $this->server->attachEventLoop($this->loop);
        $paused = null;
        $this->server->setRtSyncStreamWake(static function (RtSyncStreamChannel $stream) use (&$paused): void {
            if ($stream !== $paused) {
                while ($stream->pump(new RtWorkBudget())) {
                }
            }
        });
        $far = $this->connectFreezePeer('original-reader');
        $held = $this->server->freezeSession('original-reader');
        $stream = $paused = $held->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), $this->local()->nodeId);
        $topic = $this->get($this->server, 'freezeTopic');
        $before = $held->session->counters()->sent;
        $windows = [];
        $publicationCallbacks = [];
        $publicationBodies = [];
        $count = FreezeDispatchBudget::STEPS + 8;
        for ($index = 0; $index < $count; ++$index) {
            $publication = new PeerTopicChangeDTO(
                PeerTopicName::Freeze, $index + 2, new FreezeChange(FreezeChange::KIND_WINDOW_INPUT, null),
            );
            $topic->queuePublication($held, $publication);
            $publicationCallbacks[] = WeakReference::create($this->get($stream, 'windowTurns')->top()->write);
            $publicationBodies[] = WeakReference::create($publication);
            $permission = new FreezeWindowReassessment(
                static fn (): FreezeReassessmentDecision => FreezeReassessmentDecision::Revoke,
                static fn () => self::fail('An ended session may never park a reassessment on its old window'),
            );
            $signal = self::reassessmentSignal("tab-{$index}");
            $windows[] = [WeakReference::create($permission), strlen("tab-{$index}")];
            iterator_to_array($this->server->pageAccessReassessDelivery($signal, $permission));
        }
        unset($permission, $publication);
        $ordinary = new stdClass();
        $ordinaryRef = WeakReference::create($ordinary);
        $held->writeAfterFreezePublication(static function () use ($ordinary): void {
            self::fail('The ordinary write to the ended session should be discarded');
        }, [], placement: true);
        unset($ordinary);
        self::assertSame($before, $held->session->counters()->sent);
        self::assertCount($count, array_filter($windows, static fn (array $turn): bool => $turn[0]->get() !== null));

        $neighbor = $this->connectFreezePeer('next-reader');
        $before = $held->session->counters()->sent;
        $held->session->end(PeerSessionEndReason::PeerEnded);
        $this->server->retainLocalFreezeWindowInput(self::freezeInput(30));
        self::assertSame($before, $held->session->counters()->sent);
        $remaining = 3 * $count;
        $written = 0;
        $tail = '';
        for ($dispatch = 0; $dispatch < 64 && ($remaining > 0 || $written === 0 || $ordinaryRef->get() !== null); ++$dispatch) {
            $this->loop->tick();
            $released = array_filter($windows, static fn (array $turn): bool => $turn[0]->get() === null);
            $windows = array_diff_key($windows, $released);
            $releasedPublications = array_filter($publicationCallbacks, static fn (WeakReference $turn): bool => $turn->get() === null);
            $publicationCallbacks = array_diff_key($publicationCallbacks, $releasedPublications);
            $releasedBodies = array_filter($publicationBodies, static fn (WeakReference $body): bool => $body->get() === null);
            $publicationBodies = array_diff_key($publicationBodies, $releasedBodies);
            $wireBytes = $this->readFreezeBytes($neighbor, $tail, $written);
            $budget = $this->server->freezeTransportBudget();
            self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
            self::assertLessThanOrEqual($budget->usedSteps(), count($released) + count($releasedPublications) + count($releasedBodies));
            self::assertLessThanOrEqual($budget->usedBytes(), array_sum(array_column($released, 1)) + $wireBytes);
            $remaining = count($windows) + count($publicationCallbacks) + count($publicationBodies);
        }
        self::assertSame(0, $remaining);
        self::assertNull($ordinaryRef->get());
        self::assertGreaterThan(0, $written);
        self::assertStringNotContainsString(PeerTopicName::BrowserConnections->value, $this->readAvailable($far));
    }

    /** A promoted outgoing TLS connection has the same constructor-age deadline as an acceptor. */
    public function testOutgoingTlsTimesOutBeforeHandshakeInsideTheGuardedPortion(): void
    {
        $this->assertTlsHalfOpenExpires(true);
    }

    /** Observe accepted wire positions, written bytes and released payload leaves across native ready connections. */
    public function testFreezeTransportSharesOneNativeDispatchAllowance(): void
    {
        $shared = new FreezeDispatchBudget();
        $this->server->shareFreezeWorkBudget($shared);
        $this->server->attachEventLoop($this->loop);
        try {
            $peers = [];
            for ($number = 1; $number <= 10; ++$number) {
                $id = "freeze-reader-{$number}";
                $peers[$id] = $this->connectFreezePeer($id);
            }
            $snapshots = [];
            $sessions = [];
            foreach ($peers as $id => $far) {
                $session = $this->server->freezeSession($id);
                self::assertNotNull($session);
                $sessions[$id] = $session->session;
                $part = new PeerFreezePartDTO(1, PeerFreezePartDTO::SNAPSHOT, 0, true,
                    base64_encode((new FreezePicture(null, null, self::freezeInput(20)))->toJson()));
                $wire = PeerSessionWire::line(PeerSessionEnvelope::numbered(1, 0, $part->toJson())) . "\n";
                $snapshots[$id] = strlen($wire);
                self::assertSame(strlen($wire), socket_write($far, $wire));
            }
            self::assertGreaterThan(32768, array_sum($snapshots));

            $competing = new SplQueue();
            for ($index = 0; $index < 32; ++$index) {
                $competing->enqueue(str_repeat('w', 2048));
            }
            $shared->workerDemand = static fn (): bool => !$competing->isEmpty();
            $worker = $this->loop->createReadyWork(function () use ($shared, $competing): void {
                if (!$competing->isEmpty() && $shared->worker($this->loop)->takeExact(strlen($competing->bottom())) !== null) {
                    $competing->dequeue();
                }
            });
            $this->server->retainLocalFreezeWindowInput(self::freezeInput(30));
            $bytesWritten = [];
            $tails = array_fill_keys(array_keys($peers), '');
            for ($dispatch = 0; $dispatch < 512; ++$dispatch) {
                $before = $competing->count();
                $worker->markReady();
                $this->loop->tick();
                $observed = ($before - $competing->count()) * 2048;
                foreach ($peers as $id => $far) {
                    if (isset($snapshots[$id]) && $sessions[$id]->receivedThrough() === 1) {
                        $observed += $snapshots[$id];
                        unset($snapshots[$id]);
                    }
                    $observed += $this->readFreezeBytes($far, $tails[$id], $bytesWritten[$id]);
                }
                self::assertLessThanOrEqual(32768, $observed);
                self::assertLessThanOrEqual(32, $shared->peer($this->loop)->usedSteps() + $shared->worker($this->loop)->usedSteps());
                if ($snapshots === [] && $competing->isEmpty()
                    && count(array_filter($bytesWritten, static fn (int $bytes): bool => $bytes > 4096)) === count($peers)
                    && array_all($sessions, static fn (PeerSession $session): bool => $session->admittedThrough() === $session->writtenThrough())
                    && !$this->loop->hasReadyWork()) {
                    break;
                }
            }
            self::assertSame([], $snapshots);
            self::assertTrue($competing->isEmpty());
            self::assertCount(count($peers), array_filter($bytesWritten, static fn (int $bytes): bool => $bytes > 4096));

            $replayed = $this->resumeFreezePeers($peers);
            self::assertSame($bytesWritten, $replayed);

            $leaves = [];
            foreach ($sessions as $session) {
                $this->trackFreezeLeaves(new ReflectionProperty(PeerSession::class, 'outstanding')->getValue($session), $leaves);
            }
            $remaining = array_sum(array_column($leaves, 1));
            self::assertGreaterThan(32768, $remaining);
            foreach (array_keys($peers) as $index => $id) {
                if ($index % 2 === 0) {
                    $ack = (new PeerSessionAckDTO($sessions[$id]->writtenThrough()))->toJson() . "\n";
                    self::assertSame(strlen($ack), socket_write($peers[$id], $ack));
                    continue;
                }
                $this->loop->createReadyWork(static fn () => $sessions[$id]->end(PeerSessionEndReason::PeerEnded))->markReady();
            }
            for ($dispatch = 0; $dispatch < 512 && $remaining > 0; ++$dispatch) {
                $this->loop->tick();
                $next = 0;
                foreach ($leaves as [$leaf, $bytes]) {
                    if ($leaf->get() !== null) {
                        $next += $bytes;
                    }
                }
                self::assertLessThanOrEqual(32768, $remaining - $next);
                $remaining = $next;
            }
            self::assertSame(0, $remaining);
        } finally {
            $this->server->detachEventLoop();
        }
    }

    /**
     * @param bool $firstPartWritten Whether the request arrives after the first part reaches the socket
     * @param bool $sessionEnds Whether the original peer leaves before numbering the subscribe
     * @param bool $replace Whether the same delivery ID selects a new return address
     */
    #[TestWith([false], 'publisher owes its visit')]
    #[TestWith([true], 'final part still pending')]
    #[TestWith([false, true], 'session ends before its publication visit')]
    #[TestWith([true, true], 'session ends behind the final part')]
    #[TestWith([false, false, true], 'replace the socket return before the publication visit')]
    #[TestWith([true, false, true], 'replace the socket return behind the final part')]
    public function testFirstMaintenanceSubscribeFollowsTheLastPartOfItsWindowInput(
        bool $firstPartWritten, bool $sessionEnds = false, bool $replace = false,
    ): void {
        $this->localRole = NodeRole::Slave;
        putenv('CLUSTER_NODE_ROLE=' . NodeRole::Slave->value);
        $holdFinalPart = $firstPartWritten && ($sessionEnds || $replace);
        if ($holdFinalPart) {
            putenv('CLUSTER_SESSION_RESEND_WINDOW_BYTES=8192');
        }
        $this->server = new PeerServer(
            '127.0.0.1', 0, $this->local(), [], PeerTestTls::unread(), PeerTestMarkers::shared(),
            ...PeerTestVoting::startup($this->local()),
        );
        $this->server->attachEventLoop($this->loop);
        $origin = $this->local()->nodeId;
        $leader = 'maintenance-owner';
        $far = $this->connectFreezePeer($leader);
        $held = $this->server->freezeSession($leader);
        $page = HilosPageConstants::HILOS_MAINTENANCE;
        $acceptKey = 'maintenance-tab';
        $request = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page), new WebSocketPageSubscribeSignalDTO($acceptKey, $page, deliveryId: $acceptKey . ':1'),
        );
        $token = 'browser session';
        $held->rtSyncStream()->send(new RtSyncCreatedSignalData('connections', $acceptKey, ['sessionToken' => $token]), $origin);
        $connectionPosition = $held->outgoingRtRevision();
        $input = self::freezeInput(104);
        $this->server->retainLocalFreezeWindowInput(new FreezeWindowInput($input->freezeId, null, [
            ...$input->admissions,
            new FreezeWindowAdmission(hash('sha256', 'verification code'), ProtectedModeRuntime::hashSessionToken($token)),
        ]));
        $wire = '';
        if ($firstPartWritten) {
            for ($dispatch = 0; $dispatch < 128 && !str_contains($wire, PeerFreezePartDTO::MESSAGE_TYPE); ++$dispatch) {
                $this->loop->tick();
                $wire .= $this->readAvailable($far);
            }
            self::assertStringContainsString(PeerFreezePartDTO::MESSAGE_TYPE, $wire);
            self::assertStringNotContainsString('"last":true', $wire);
        }
        $base = $held->session->admittedThrough();
        $admission = new PeerPageAdmission(str_repeat('b', 32), $held);
        $socketReturn = null;
        if ($replace) {
            self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
            array_push($this->sockets, ...$pair);
            $browser = new LivenessTestClient($pair[0]);
            $browser->acceptKey = $acceptKey;
            $socketReturn = new PageReturnAdmission($admission, $page, 'maintenance', $acceptKey . ':1', [],
                $browser->pageConnectionIdentity(), WeakReference::create($browser), static fn (): bool => true, null);
            $browser->rememberPageReturnAdmission($socketReturn);
        }
        $refusals = [];
        $this->server->setPeerRefusalFactory(static function (PeerDTO $frame) use (&$refusals): ?Closure {
            if (!$frame instanceof PeerSignalDTO || !$frame->signal->data instanceof WebSocketPageSubscribeSignalDTO) {
                return null;
            }
            $deliveryId = $frame->signal->data->deliveryId;
            return static function () use (&$refusals, $deliveryId): void {
                $refusals[] = $deliveryId;
            };
        });
        self::assertTrue($this->server->sendSignalToNode(
            $leader, 'maintenance', null, $request, pageAdmission: $admission,
            windowAdmissionCurrent: static fn (): bool => true, windowSubscribeReturn: $socketReturn,
        ));
        self::assertSame($base, $held->session->admittedThrough(), 'subscribe is waiting for its publication to take position');
        self::assertGreaterThan(0, $this->get($held, 'windowSubscribeBytes'));
        self::assertTrue($this->server->sendSignalToNode($leader, 'unrelated', null, self::reassessmentSignal('another-tab')));
        self::assertSame($base + 1, $held->session->admittedThrough());

        if ($holdFinalPart) {
            for ($dispatch = 0; $dispatch < 16 && !$held->rtSyncStream()->hasPeerFreezeFollowers(); ++$dispatch) {
                $this->loop->tick();
            }
            self::assertTrue($held->rtSyncStream()->hasPeerFreezeFollowers());
            self::assertSame($base + 1, $held->session->admittedThrough());
        }
        if ($sessionEnds) {
            $held->session->end(PeerSessionEndReason::PeerEnded);
            for ($dispatch = 0; $dispatch < 16; ++$dispatch) {
                $this->loop->tick();
            }
            self::assertSame([$acceptKey . ':1'], $refusals);
            self::assertSame(0, $this->get($held, 'windowSubscribeBytes'));
            self::assertSame($base + 1, $held->session->admittedThrough());
            return;
        }
        if ($replace) {
            $admission = new PeerPageAdmission(str_repeat('c', 32), $held);
            $socketReturn = new PageReturnAdmission($admission, $page, 'maintenance', $acceptKey . ':1', [],
                $browser->pageConnectionIdentity(), WeakReference::create($browser), static fn (): bool => true, null);
            $browser->rememberPageReturnAdmission($socketReturn);
            self::assertSame(0, $this->get($held, 'windowSubscribeBytes'));
            self::assertTrue($this->server->sendSignalToNode(
                $leader, 'maintenance', null, $request, pageAdmission: $admission,
                windowAdmissionCurrent: static fn (): bool => true, windowSubscribeReturn: $socketReturn,
            ));
        }
        $acknowledged = 0;
        for ($dispatch = 0; $dispatch < 256 && !str_contains($wire, '"agentType":"maintenance"'); ++$dispatch) {
            if ($holdFinalPart && $acknowledged < $held->session->writtenThrough()) {
                $acknowledged = $held->session->writtenThrough();
                $receipt = new PeerSessionAckDTO($acknowledged)->toJson() . "\n";
                self::assertSame(strlen($receipt), socket_write($far, $receipt));
            }
            $this->loop->tick();
            $wire .= $this->readAvailable($far);
        }
        $frames = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", rtrim($wire, "\n")),
        );
        $parts = array_keys(array_filter($frames, static fn (array $frame): bool => $frame['type'] === PeerFreezePartDTO::MESSAGE_TYPE));
        $requests = array_keys(array_filter($frames, static fn (array $frame): bool =>
            $frame['type'] === PeerSignalDTO::MESSAGE_TYPE && $frame[PeerSignalDTO::FIELD_AGENT_TYPE] === 'maintenance',
        ));
        self::assertSame(0, $this->get($held, 'windowSubscribeBytes'));
        self::assertGreaterThan(1, count($parts));
        self::assertTrue($frames[max($parts)]['last']);
        self::assertSame([max($parts) + 1], $requests);
        self::assertSame($origin, $frames[$requests[0]][PeerSignalDTO::FIELD_ORIGIN_NODE_ID]);
        self::assertGreaterThan(0, $connectionPosition);
        self::assertSame($connectionPosition, $frames[$requests[0]][PeerSessionWire::FIELD_AFTER]);
        self::assertSame($request->toArray(), $frames[$requests[0]][PeerSignalDTO::FIELD_SIGNAL]);
        self::assertSame($admission->id, $frames[$requests[0]][PeerSignalDTO::FIELD_PAGE_ADMISSION_ID]);
        self::assertSame([], $refusals);
    }

    public function testFreezePartAtTheNativeDelimiterBoundaryWaitsForAnotherDispatch(): void
    {
        $this->server->attachEventLoop($this->loop);
        $id = 'part-reader';
        $far = $this->connectFreezePeer($id);
        $held = $this->server->freezeSession($id);
        $link = $held->writer();
        $session = $held->session;
        $base = $session->receivedThrough();
        $part = new PeerFreezePartDTO(1, PeerFreezePartDTO::SNAPSHOT, 0, true,
            base64_encode((new FreezePicture(null, null, self::freezeInput(20)))->toJson()));
        $line = PeerSessionWire::line(PeerSessionEnvelope::numbered($base + 1, 0, $part->toJson()));
        $split = strpos($line, PeerFreezePartDTO::MESSAGE_TYPE) + strlen(PeerFreezePartDTO::MESSAGE_TYPE) + 1;
        $first = substr($line, 0, $split);
        $last = substr($line, $split);
        self::assertSame(strlen($first), socket_write($far, $first));
        $link->read();
        self::assertSame($first, $this->get($link, 'readBuffer'));

        $transport = $this->get($link, 'transport');
        $transport->readLimits = [strlen($last), strlen("\n")];
        $budget = $this->server->freezeTransportBudget();
        self::assertNotNull($budget->takeExact($budget->availableBytes() - strlen($last)));
        self::assertSame(strlen($last . "\n"), socket_write($far, $last . "\n"));
        $link->read();
        self::assertSame([], $transport->readLimits);
        self::assertSame(0, $budget->availableBytes());
        self::assertSame($last, $this->get($link, 'readBuffer'));
        self::assertSame([$first, 0, strlen($first)], $this->get($link, 'inputPrefixes')->bottom());
        self::assertSame("\n", $this->get($link, 'inputChunks')->bottom());
        self::assertSame($base, $session->receivedThrough());

        self::assertNull($this->server->freezePicture($held));
        for ($dispatch = 0; $dispatch < 64 && $this->server->freezePicture($held) === null; ++$dispatch) {
            $this->loop->tick();
        }
        self::assertSame($base + 1, $session->receivedThrough());
        self::assertNotNull($this->server->freezePicture($held));
    }

    /** @param bool $endSession Whether the publisher leaves while its first picture is still being prepared */
    #[TestWith([false], 'the snapshot releases the next version')]
    #[TestWith([true], 'the next session accepts its own snapshot')]
    public function testFreshReassessmentSnapshotWithCompletedRtWaitsForLocalIndex(bool $endSession): void
    {
        $previousRt = Hilos::$rt;
        $this->server->attachEventLoop($this->loop);
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation($this->local()->nodeId));
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            Hilos::$rt = new ClusterProtectedModeTestRtContext();
            Hilos::$rt->mountFeatureRuntime([]);
            Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow(new ProtectedModeQuiesceData(
                'manual_maintenance', 'index', null, $this->local()->nodeId, 'operator-session', 'freeze-window',
            ), null);
            $origin = 'reassess-source';
            $far = $this->connectFreezePeer($origin);
            $held = $this->server->freezeSession($origin);
            $base = $held->session->receivedThrough();
            $orders = array_map(static fn (int $id): ConnectionsOrder => new ConnectionsOrder(
                $id, 'offline-node', PeerTestStart::SAME, ConnectionsOrderKind::ReassessConnection, "tab-{$id}",
            ), range(1, 64));
            $snapshot = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture(['first-tab'], $orders));
            $next = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange(['later-tab'], []));

            $line = PeerSessionWire::line(PeerSessionEnvelope::numbered($base + 1, 0,
                PeerSessionWire::packAfter($snapshot->toJson(), $snapshot->frameDelivery(), 0)));
            self::assertSame(strlen($line), socket_write($far, $line));
            $held->writer()->read();
            self::assertSame($base, $held->session->receivedThrough());
            $budget = $this->server->freezeTransportBudget();
            self::assertNotNull($budget->takeExact($budget->availableBytes()));
            $wire = "\n" . PeerSessionWire::line(PeerSessionEnvelope::numbered($base + 2, 0, $next->toJson())) . "\n";
            self::assertSame(strlen($wire), socket_write($far, $wire));
            $held->writer()->read();
            self::assertSame($base + 1, $held->session->receivedThrough());
            self::assertNull($this->get($this->server, 'connectionsCopies')[$held] ?? null);
            if ($endSession) {
                $pending = $this->get($this->server, 'connectionsInput');
                self::assertCount(1, $pending);
                foreach ($pending as $frame => $_) {
                    self::assertNull($this->get($frame->picture, 'byId'), 'Wire decoding left the paid order index to the acceptance cursor');
                }
            }
            $this->loop->tick();
            self::assertNull($this->get($this->server, 'connectionsCopies')[$held] ?? null);

            if ($endSession) {
                $held->session->end(PeerSessionEndReason::PeerEnded);
                $far = $this->connectFreezePeer($origin);
                $replacement = $this->server->freezeSession($origin);
                self::assertNotSame($held, $replacement);
                $fresh = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 3, new ConnectionsPicture(['replacement-tab']));
                $wire = PeerSessionWire::line(PeerSessionEnvelope::numbered($replacement->session->receivedThrough() + 1, 0,
                    $fresh->toJson())) . "\n";
                self::assertSame(strlen($wire), socket_write($far, $wire));
                $replacement->writer()->read();
                self::assertNull($this->get($this->server, 'connectionsCopies')[$held] ?? null);
                $copy = $this->get($this->server, 'connectionsCopies')[$replacement];
                self::assertSame(3, $copy->version);
                self::assertSame(['replacement-tab'], $copy->picture->acceptKeys);
                return;
            }
            $indexedBytes = $this->server->freezeTransportBudget()->usedBytes();
            for ($dispatch = 0; $dispatch < 32 && $this->loop->hasReadyWork(); ++$dispatch) {
                $this->loop->tick();
                $indexedBytes += $this->server->freezeTransportBudget()->usedBytes();
            }
            $copy = $this->get($this->server, 'connectionsCopies')[$held] ?? null;
            self::assertSame($base + 2, $held->session->receivedThrough());
            self::assertSame(2, $copy?->version);
            self::assertSame(['first-tab', 'later-tab'], $copy->picture->acceptKeys);
            self::assertCount(64, $copy->picture->orders);
            self::assertGreaterThanOrEqual(array_sum(array_map(static fn (ConnectionsOrder $order): int => $order->usefulBytes(), $orders)),
                $indexedBytes);
        } finally {
            $this->server->detachEventLoop();
            Hilos::$rt = $previousRt;
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        }
    }

    #[TestWith([NodeRole::Master])]
    #[TestWith([NodeRole::Slave])]
    public function testNativeReassessmentReachesTheLocalWorkerAfterRt(NodeRole $role): void
    {
        $this->localRole = $role;
        putenv('CLUSTER_NODE_ROLE=' . $role->value);
        Hilos::$env = new EnvAccessor();
        $this->server = new PeerServer(
            '127.0.0.1', 0, $this->local(), [], PeerTestTls::unread(), PeerTestMarkers::shared(),
            ...PeerTestVoting::startup($this->local()),
        );
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation($this->local()->nodeId));
        $previousRt = Hilos::$rt;
        $previousRouter = Hilos::$sr;
        $previousBrowser = Hilos::$browser;
        $daemon = new DeliveryTestManager();
        $workers = new DeliveryTestWorkerServer();
        $work = $workers->circleWork();
        $daemon->registerServer($this->server);
        $daemon->registerServer($workers);
        Hilos::$cluster->registerClientSignalSink($daemon);
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $this->loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        $this->server->attachEventLoop($this->loop);
        $work->bind($this->loop);

        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$ipc, $reader] = $pair;
        foreach ($pair as $socket) {
            socket_set_nonblock($socket);
            $this->sockets[] = $socket;
        }
        $worker = $this->getMockBuilder(WorkerClient::class)
            ->setConstructorArgs([$ipc, $this->createStub(AgentManagerDaemon::class), $workers])
            ->onlyMethods(['rtReadInterests', 'awaitsRtSnapshotFor'])
            ->getMock();
        $worker->method('rtReadInterests')->willReturn(['orders' => 1, 'rooms' => 1]);
        $readinessVisits = [];
        $ordinaryWrites = [];
        $ordinary = new RtSyncStreamChannel(
            function (RtSyncStreamFrame $frame) use (&$ordinaryWrites): void {
                $ordinaryWrites[$frame->sequence] = $this->loop->dispatchNumber();
            },
            static fn () => self::fail('The independent stream only sends RT'),
            $daemon->wakeRtSyncStream(...),
        );
        $worker->method('awaitsRtSnapshotFor')->willReturnCallback(
            function (string $collection) use ($work, $ordinary, &$readinessVisits): bool {
                $readinessVisits[$collection][] = $this->loop->dispatchNumber();
                if ($collection === 'orders') {
                    $budget = $work->transportBudget();
                    self::assertNotNull($budget->takeExact($budget->availableBytes()));
                    $ordinary->send(new RtSyncCreatedSignalData('independent', 'row', ['rank' => 1]));
                }
                return false;
            },
        );
        $worker->setWorkerIndex(1);
        $rtReleased = false;
        $worker->setRtSyncStreamWake(static function (RtSyncStreamChannel $stream) use ($daemon, &$rtReleased): void {
            if ($rtReleased) {
                $daemon->wakeRtSyncStream($stream);
            }
        });
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($workers, $worker);
        $worker->attachEventLoop($this->loop, static function (): void {});
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            Hilos::$rt = new ClusterProtectedModeTestRtContext();
            Hilos::$rt->mountFeatureRuntime([]);
            Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow(new ProtectedModeQuiesceData(
                'manual_maintenance', 'index', null, $this->local()->nodeId, 'operator-session', 'freeze-window',
            ), null);
            $origin = 'reassess-source';
            $far = $this->connectFreezePeer($origin);
            $held = $this->server->freezeSession($origin);
            $session = $held->session;
            $base = $session->receivedThrough();
            $earlier = new RtSyncCreatedSignalData('orders', 'earlier', ['rank' => 1]);
            $workerStream = $worker->rtSyncStream();
            $workerStream->send($earlier);
            $incomingRt = new PeerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('b', 32), 1));
            $localStart = $this->server->localStart();
            $olderOrders = array_map(
                static fn (int $id): ConnectionsOrder =>
                    new ConnectionsOrder($id, 'ordinary-target', $localStart, ConnectionsOrderKind::Close, "tab-{$id}"),
                range(1, 63),
            );
            $olderOrders[] = new ConnectionsOrder(
                64, 'ordinary-target', $localStart, ConnectionsOrderKind::LeaveGroups, 'group-tab', throughMembershipGeneration: 1,
            );
            $snapshot = new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([], $olderOrders));
            $person = new ConnectionsOrder(65, $this->local()->nodeId, $localStart, ConnectionsOrderKind::ReassessUser, userId: 41);
            $connection = new ConnectionsOrder(66, $this->local()->nodeId, $localStart, ConnectionsOrderKind::ReassessConnection, 'reopened-tab');
            $offlineReassessment = new ConnectionsOrder(67, 'offline-node', PeerTestStart::SAME, ConnectionsOrderKind::ReassessUser, userId: 41);
            $change = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [], putOrders: [
                $person, $connection, $offlineReassessment,
            ]));
            $snapshotLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($base + 1, 0, $snapshot->toJson())) . "\n";
            $changeLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($base + 2, 0, PeerSessionWire::packAfter(
                $change->toJson(), $change->frameDelivery(), $incomingRt->frame->sequence,
            ))) . "\n";
            $later = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 3, new ConnectionsChange(['later-tab'], []));
            $laterLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($base + 3, 0, $later->toJson())) . "\n";
            $link = $held->writer();
            $prefix = substr($changeLine, 0, intdiv(strlen($changeLine), 2));
            self::assertSame(strlen($snapshotLine . $prefix), socket_write($far, $snapshotLine . $prefix));
            $link->read();
            self::assertSame($base + 1, $session->receivedThrough());
            $copy = $this->get($this->server, 'connectionsCopies')[$held];
            $original = $copy->picture->order(64);

            $this->server->dropClient($link);
            [$next, $far] = $this->openFreezePeer($origin, new PeerHandshakeSession($held->id, $session->writtenThrough()));
            for ($dispatch = 0; $dispatch < 32 && $held->writer() !== $next; ++$dispatch) {
                $this->loop->tick();
            }
            self::assertSame($next, $held->writer());
            $wire = $changeLine . $changeLine . $laterLine;
            self::assertSame(strlen($wire), socket_write($far, $wire));
            $next->read();
            self::assertSame($base + 3, $session->receivedThrough());
            self::assertSame(1, $session->counters()->duplicatesDropped);
            self::assertSame(0, $held->rtSyncStream()->incomingCompletedThrough());
            self::assertNull(Hilos::$cluster->clientConnections()->nodeFor('later-tab'));
            self::assertSame('', $this->readAvailable($reader));

            $ping = new PeerPingDTO('held-reassessment');
            $control = $ping->toJson() . "\n";
            self::assertSame(strlen($control), socket_write($far, $control));
            $wire = '';
            $dispatchSignals = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            for ($dispatch = 0; $dispatch < 32 && !str_contains($wire, (new PeerPongDTO($ping->nonce))->toJson()); ++$dispatch) {
                $this->loop->tick();
                $dispatchSignals->invoke($daemon);
                $wire .= $this->readAvailable($far);
            }
            self::assertStringContainsString((new PeerPongDTO($ping->nonce))->toJson(), $wire);
            self::assertNull(Hilos::$cluster->clientConnections()->nodeFor('later-tab'));

            $terminal = $incomingRt->toJson() . "\n";
            $this->loop->createReadyWork(function (): void {
                $budget = $this->server->freezeTransportBudget();
                self::assertNotNull($budget->takeExact($budget->availableBytes()));
            })->markReady();
            self::assertSame(strlen($terminal), socket_write($far, $terminal));
            $next->read();
            $this->loop->tick();
            self::assertSame(1, $copy->version);
            self::assertSame([], $readinessVisits);
            $ipcBytes = '';
            $applied = [];
            $encoded = false;
            for ($dispatch = 0; $dispatch < 128 && count($applied) < 2; ++$dispatch) {
                $this->loop->tick();
                $dispatchSignals->invoke($daemon);
                $worker->write();
                $ipcBytes .= $this->readAvailable($reader);
                if (!$rtReleased && $work->transportBudget()->usedBytes() > 0) {
                    $encoded = true;
                }
                if (!$rtReleased && $this->get($workerStream, 'windowTurns')?->count() === 1) {
                    self::assertSame('', $ipcBytes);
                    $rtReleased = true;
                    $daemon->wakeRtSyncStream($workerStream);
                }
                $wire .= $this->readAvailable($far);
                $lines = explode("\n", $wire);
                $wire = array_pop($lines);
                foreach ($lines as $line) {
                    $frame = PeerDTO::fromWire($line);
                    if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange) {
                        self::assertSame([], $frame->change->putOrders);
                        array_push($applied, ...array_column($frame->change->putApplied, 'id'));
                    }
                }
            }
            self::assertTrue($encoded);
            self::assertTrue($rtReleased, 'The reassessments waited in the original worker RT turn');
            self::assertSame(1, $held->rtSyncStream()->incomingCompletedThrough());
            self::assertSame($origin, Hilos::$cluster->clientConnections()->nodeFor('later-tab'));
            self::assertSame(3, $copy->version);
            self::assertSame($original, $copy->picture->order(64));
            self::assertSame([65, 66], $applied);
            self::assertCount(2, $readinessVisits['rooms']);
            foreach ($readinessVisits['rooms'] as $attempt => $dispatch) {
                self::assertGreaterThan($readinessVisits['orders'][$attempt], $dispatch);
                self::assertSame($readinessVisits['orders'][$attempt], $ordinaryWrites[$attempt + 1] ?? null);
            }
            $frames = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", rtrim($ipcBytes, "\n")));
            self::assertCount(3, $frames);
            self::assertInstanceOf(WorkerRtSyncStreamDTO::class, $frames[0]);
            self::assertSame(1, $frames[0]->frame->sequence);
            self::assertEquals(new WorkerPageAccessReassessMessageDTO(41), $frames[1]);
            self::assertEquals(new WorkerPageAccessReassessConnectionsMessageDTO(['reopened-tab']), $frames[2]);

            $debt = $copy->picture->order(67);
            self::assertEquals($offlineReassessment, $debt);
            self::assertNotNull($copy->picture->order(61));
            $ordinaryChanges = [
                4 => new ConnectionsChange([], [], removeOrders: [61]),
                5 => new ConnectionsChange([], [], removeOrders: [64]),
                6 => new ConnectionsChange(['after-removal-tab'], []),
            ];
            foreach ($ordinaryChanges as $version => $ordinaryChange) {
                $this->loop->tick();
                $ordinaryFrame = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, $version, $ordinaryChange);
                self::assertFalse($ordinaryFrame->frameDelivery()->carriesAfter());
                $position = $session->receivedThrough() + 1;
                $line = PeerSessionWire::line(PeerSessionEnvelope::numbered($position, 0, $ordinaryFrame->toJson()));
                self::assertSame(strlen($line), socket_write($far, $line));
                $next->read();
                // Let the reader classify the frame before exhausting the application allowance.
                $budget = $this->server->freezeTransportBudget();
                self::assertNotNull($budget->takeExact($budget->availableBytes()));
                $usedSteps = $budget->usedSteps();
                self::assertSame(1, socket_write($far, "\n"));
                $next->read();
                self::assertSame($position, $session->receivedThrough());
                self::assertSame($version, $copy->version);
                self::assertSame($debt, $copy->picture->order(67));
                self::assertSame(0, $budget->availableBytes());
                self::assertSame($usedSteps, $budget->usedSteps());
            }
            self::assertNull($copy->picture->order(61));
            self::assertNull($copy->picture->order(64));
            self::assertSame($origin, Hilos::$cluster->clientConnections()->nodeFor('after-removal-tab'));

            $this->loop->tick();
            $ordinaryIds = range(1, 40);
            $batch = new PeerTopicChangeDTO(
                PeerTopicName::BrowserConnections, 7, new ConnectionsChange([], [], removeOrders: $ordinaryIds),
            );
            self::assertFalse($batch->frameDelivery()->carriesAfter());
            $batchPosition = $session->receivedThrough() + 1;
            $batchLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($batchPosition, 0, $batch->toJson()));
            self::assertSame(strlen($batchLine), socket_write($far, $batchLine));
            $next->read();
            $ordinaryWork = $this->get($this->server, 'peerCleanup');
            $leaveOrdinarySteps = function (int $steps) use ($ordinaryWork): void {
                $ordinarySteps = $this->get($ordinaryWork, 'remaining') - $steps;
                self::assertGreaterThan(0, $ordinarySteps);
                $ordinaryWork->start(static function () use (&$ordinarySteps): bool {
                    return --$ordinarySteps > 0;
                });
            };
            $budget = $this->server->freezeTransportBudget();
            self::assertNotNull($budget->takeExact($budget->availableBytes()));
            $freezeSteps = $budget->usedSteps();
            $emptyFreeze = $this->loop->createReadyWork(function () use (&$emptyFreeze): void {
                $budget = $this->server->freezeTransportBudget();
                self::assertNotNull($budget->takeExact($budget->availableBytes()));
                $emptyFreeze->markReady();
            });
            $emptyFreeze->markReady();
            $leaveOrdinarySteps(2);
            self::assertSame(1, socket_write($far, "\n"));
            $next->read();
            self::assertSame($batchPosition, $session->receivedThrough());
            self::assertSame(6, $copy->version);
            self::assertSame(0, $this->get($ordinaryWork, 'remaining'));
            self::assertSame($freezeSteps, $budget->usedSteps());
            $beforeBatch = $copy->picture;
            try {
                for ($dispatch = 0; $dispatch < 32 && $copy->version === 6; ++$dispatch) {
                    $this->loop->tick();
                    if ($copy->version === 6) {
                        self::assertSame($beforeBatch, $copy->picture);
                    }
                    self::assertSame(0, $this->server->freezeTransportBudget()->availableBytes());
                }
            } finally {
                $emptyFreeze->close();
            }
            self::assertSame(7, $copy->version);
            foreach ($ordinaryIds as $id) {
                self::assertNull($copy->picture->order($id));
            }
            self::assertSame($debt, $copy->picture->order(67));

            $this->loop->tick();
            $ordinaryPrefix = range(41, 60);
            $removedIds = [...$ordinaryPrefix, 62, ...$applied];
            $remove = new PeerTopicChangeDTO(
                PeerTopicName::BrowserConnections, 8, new ConnectionsChange([], [], removeOrders: $removedIds),
            );
            self::assertFalse($remove->frameDelivery()->carriesAfter());
            $removePosition = $session->receivedThrough() + 1;
            $removal = PeerSessionWire::line(PeerSessionEnvelope::numbered($removePosition, 0, $remove->toJson()));
            self::assertSame(strlen($removal), socket_write($far, $removal));
            $next->read();
            $firstRemovalBytes = strlen((string)$removedIds[0]);
            $setupSteps = null;
            $this->loop->createReadyWork(function () use ($next, $firstRemovalBytes, &$setupSteps): void {
                $next->read();
                $budget = $this->server->freezeTransportBudget();
                self::assertNotNull($budget->takeExact($budget->availableBytes() - $firstRemovalBytes));
                $setupSteps = $budget->usedSteps();
            })->markReady();
            $leaveOrdinarySteps(2);
            $budget = $this->server->freezeTransportBudget();
            self::assertNotNull($budget->takeExact($budget->availableBytes()));
            $freezeSteps = $budget->usedSteps();
            self::assertSame(1, socket_write($far, "\n"));
            $next->read();
            self::assertSame($removePosition, $session->receivedThrough());
            self::assertSame(7, $copy->version);
            self::assertSame(0, $this->get($ordinaryWork, 'remaining'));
            self::assertSame($freezeSteps, $budget->usedSteps());
            self::assertNotNull($copy->picture->order(62));
            self::assertNotNull($copy->picture->order(65));
            self::assertNotNull($copy->picture->order(66));
            self::assertSame(0, $budget->availableBytes());

            $following = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 9, new ConnectionsChange(['after-batch-tab'], []));
            $followingLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($removePosition + 1, 0, $following->toJson())) . "\n";
            self::assertSame(strlen($followingLine), socket_write($far, $followingLine));
            $beforeRemoval = $copy->picture;
            $this->loop->tick();
            $budget = $this->server->freezeTransportBudget();
            self::assertNotNull($setupSteps);
            self::assertSame($setupSteps + 2, $budget->usedSteps());
            self::assertSame(0, $budget->availableBytes());
            self::assertSame($removePosition + 1, $session->receivedThrough());
            self::assertSame(7, $copy->version);
            self::assertSame($beforeRemoval, $copy->picture);
            self::assertNull(Hilos::$cluster->clientConnections()->nodeFor('after-batch-tab'));

            $removalBytes = $firstRemovalBytes;
            $pending = $this->get($this->server, 'connectionsInput');
            $prepared = false;
            for ($dispatch = 0; $dispatch < 32 && $prepared === false; ++$dispatch) {
                $this->loop->tick();
                $dispatchSignals->invoke($daemon);
                $removalBytes += $this->server->freezeTransportBudget()->usedBytes();
                self::assertSame(7, $copy->version);
                self::assertSame($beforeRemoval, $copy->picture);
                self::assertCount(1, $pending);
                $prepared = $pending->getIterator()->current();
            }
            self::assertInstanceOf(ConnectionsOrderObservation::class, $prepared);
            self::assertNull($prepared->all->get($removedIds[0]));
            self::assertNull($prepared->all->get(66));
            self::assertNull(Hilos::$cluster->clientConnections()->nodeFor('after-batch-tab'));
            for ($dispatch = 0; $dispatch < 32 && $copy->version !== 9; ++$dispatch) {
                $this->loop->tick();
                $dispatchSignals->invoke($daemon);
                $removalBytes += $this->server->freezeTransportBudget()->usedBytes();
            }
            self::assertSame(9, $copy->version);
            self::assertCount(0, $pending);
            $observations = $this->get($this->get($this->server, 'connectionsOrders'), 'observed');
            self::assertSame($prepared, $observations[$origin]);
            self::assertSame($origin, Hilos::$cluster->clientConnections()->nodeFor('after-batch-tab'));
            foreach ($ordinaryPrefix as $id) {
                self::assertNull($copy->picture->order($id));
            }
            self::assertNull($copy->picture->order(62));
            self::assertNull($copy->picture->order(65));
            self::assertNull($copy->picture->order(66));
            self::assertSame($debt, $copy->picture->order(67));
            self::assertSame(array_sum(array_map(static fn (int $id): int => strlen((string)$id), $removedIds)), $removalBytes);

            Hilos::$rt->hilosProtectedModeRuntime->actions->enterInactive();
            ExecutionContext::run(new ExecutionFrame(), function () use ($frames): void {
                Hilos::$browser = new ReassessTestBrowser();
                $owner = new ReassessTestManager();
                $page = ReassessTestPrivatePage::PAGE;
                $owner->handleDaemonMessage(new DaemonAgentMessageDTO(ReassessTestManager::AGENT_ID, new SignalDTO(
                    new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                    new SignalName($page), new WebSocketPageSubscribeSignalDTO('reopened-tab', $page),
                )));
                self::assertSame(1, $owner->pageFactory->getPage($page)->subscribeCount);
                while (Hilos::$sr->getNextQueuedSignal() !== null) {
                }
                $owner->handleDaemonMessage($frames[2]);
                $decision = Hilos::$sr->getNextQueuedSignal();
                self::assertSame(SignalTypeConstants::PAGE_ACCESS_REASSESS, $decision?->signalType->getType());
                $owner->handleDaemonMessage(new DaemonAgentMessageDTO(ReassessTestManager::AGENT_ID, $decision));
                self::assertSame(2, $owner->pageFactory->getPage($page)->subscribeCount);
            });
        } finally {
            $worker->close();
            $work->bind(null);
            $this->server->detachEventLoop();
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            Hilos::$sr = $previousRouter;
            Hilos::$browser = $previousBrowser;
            Hilos::$rt = $previousRt;
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        }
    }

    public function testByteRefusalsPayForQueueVisitsDuringTheOriginalSubscriberWalk(): void
    {
        $this->server->attachEventLoop($this->loop);
        $readers = [];
        for ($index = 0; $index <= FreezeDispatchBudget::STEPS; ++$index) {
            $readers[] = $this->connectFreezePeer("walk-reader-{$index}");
        }
        $topic = $this->get($this->server, 'freezeTopic');
        $incoming = new class extends SplQueue {
            public int $visits = 0;

            /** @return mixed Exact head removed in this visit */
            public function dequeue(): mixed
            {
                ++$this->visits;
                return parent::dequeue();
            }
        };
        $outgoing = clone $incoming;
        $this->set($topic, 'incoming', $incoming);
        $this->set($topic, 'outgoing', $outgoing);
        $remainingBytes = 64;
        $gate = $this->loop->createReadyWork(function () use ($remainingBytes): void {
            $budget = $this->server->freezeTransportBudget();
            self::assertSame(FreezeDispatchBudget::BYTES - $remainingBytes, $budget->takeExact(FreezeDispatchBudget::BYTES - $remainingBytes));
        });
        $gate->markReady();
        $this->server->retainLocalFreezeWindowInput(self::freezeInput(3));
        $this->get($topic, 'delivery')->next();
        $cursor = $outgoing->bottom();
        $advance = new ReflectionMethod(FreezeTopic::class, 'advanceOutputCursor');
        for ($dispatch = 0; $dispatch < 128 && $this->get($cursor, 'packed') === null; ++$dispatch) {
            $advance->invoke($topic, $cursor, new RtWorkBudget(FreezeDispatchBudget::STEPS, FreezeDispatchBudget::BYTES));
        }
        self::assertNotNull($this->get($cursor, 'packed'));
        $first = $cursor->session;
        $position = $first->session->nextPosition();
        $picture = new FreezePicture(null, null, self::freezeInput(3));
        $topic->receivePart($first, new PeerFreezePartDTO(1, PeerFreezePartDTO::SNAPSHOT, 0, true, base64_encode($picture->toJson())));
        $senders = $this->get($topic, 'senders');
        $queued = function () use ($senders): int {
            $count = 0;
            foreach ($senders as $sender) {
                $count += $this->get($sender, 'pending')->count();
            }
            return $count;
        };
        $prepared = $queued();

        $this->loop->tick();
        $walked = $queued() - $prepared;
        self::assertGreaterThan(1, $walked);
        self::assertGreaterThan(0, $incoming->visits);
        self::assertGreaterThan(0, $outgoing->visits);
        self::assertLessThanOrEqual(
            $this->server->freezeTransportBudget()->usedSteps() - 1,
            $incoming->visits + $outgoing->visits + $walked,
        );
        self::assertSame($position, $first->session->nextPosition());
        self::assertTrue($topic->holdsRead($first));
        self::assertTrue($this->loop->hasReadyWork());

        for ($dispatch = 0; $dispatch < 128 && $topic->hasDelivery(); ++$dispatch) {
            $this->loop->tick();
            foreach ($readers as $far) {
                $this->readAvailable($far);
            }
        }
        self::assertFalse($topic->hasDelivery());
        self::assertFalse($topic->holdsRead($first));
        self::assertGreaterThan($position, $first->session->nextPosition());
    }

    /** Binding, unrelated readiness and queued output retain exactly the original future deadline. */
    public function testOriginalAgeAndFutureTimerSurviveIdleTrafficAndRebinding(): void
    {
        [$link] = $this->plain();
        $heard = self::now() - 0.5;
        $this->set($link, 'lastHeardAt', $heard);
        $this->bind($link);
        $timer = $this->timer($link);
        $this->assertSame(1.0, $this->get($link, 'keepaliveIntervalSec'));
        $this->assertSame(5.0, $this->get($link, 'linkTimeoutSec'));
        $this->assertSame($heard + 5.0, $timer->getDeadline());
        $generation = $this->get($timer, 'generation');
        $this->loop->tick();
        [$other, $far] = $this->plain();
        $this->bind($other);
        socket_write($far, (new PeerPongDTO())->toJson());
        $link->sendFrame(new PeerPongDTO());
        for ($pass = 0; $pass < 8; ++$pass) {
            $link->onTick();
            $this->loop->tick();
        }
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
        $this->assertSame($heard + 5.0, $timer->getDeadline());
        $this->assertSame($generation, $this->get($timer, 'generation'));
        $this->assertFalse($this->loop->hasReadyWork());
        $this->bind($link);
        $this->assertSame($heard + 5.0, $this->timer($link)->getDeadline());
        $this->assertNull($timer->getDeadline());
        $this->loop->tick();
        $this->assertFalse($this->loop->hasReadyWork());
    }

    /** An escaped old callback and queued ticket cannot cue the new binding of the same link. */
    public function testDetachInvalidatesActivatedAndEscapedOldNotifications(): void
    {
        [$link] = $this->plain();
        $this->bind($link);
        $this->loop->tick();
        $timer = $this->timer($link);
        $escaped = $this->get($timer, 'callback');
        $ticket = $this->get($timer, 'ready');
        $this->expire($link);
        $this->loop->tick();
        $this->assertFalse($link->shouldClose(), 'timer callback only cues a client portion');
        $this->set($link, 'lastHeardAt', self::now());
        $this->bind($link);
        $this->loop->tick();
        $deadline = $this->timer($link)->getDeadline();
        $escaped();
        $ticket->markReady();
        $this->assertTrue($ticket->isClosed());
        $this->assertFalse($this->get($link, 'livenessReady'));
        $this->assertFalse($this->loop->hasReadyWork());
        $this->assertSame($deadline, $this->timer($link)->getDeadline());
        $this->assertFalse($link->shouldClose());
    }

    /** Activation enables max(lastHeard+interval,lastPing+interval); a late due sends just once. */
    public function testExactNearestPingDeadlineAndTimeoutBeforePing(): void
    {
        [$link, $far] = $this->plain();
        $now = self::now();
        $heard = $now - 2.0;
        $this->set($link, 'lastHeardAt', $heard);
        $this->set($link, 'lastPingAt', $now - 0.25);
        $this->bind($link);
        $link->activate($this->remote());
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
        $this->assertSame($now + 0.75, $this->timer($link)->getDeadline());
        $this->loop->tick();
        $this->set($link, 'lastPingAt', $now + 10.0);
        $this->arm($link);
        $this->assertSame($heard + 5.0, $this->timer($link)->getDeadline(), 'silence bounds even a later spaced ping');
        $this->set($link, 'lastPingAt', $now - 2.0);
        $this->arm($link);
        $this->loop->tick();
        $this->assertSame(0, $link->uploadOutboundPosition(), 'a due timer sends no protocol frame itself');
        $beforeAction = self::now();
        $this->loop->tick();
        $bytes = socket_read($far, 65536);
        $this->assertIsString($bytes);
        $this->assertSame(1, substr_count($bytes, PeerPingDTO::MESSAGE_TYPE));
        $sentAt = $this->get($link, 'lastPingAt');
        $this->assertGreaterThanOrEqual($beforeAction, $sentAt);
        $this->assertSame($sentAt + 1.0, $this->timer($link)->getDeadline());
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'), 'outbound ping is no proof of life');
        $link->onTick();
        $this->assertSame($sentAt, $this->get($link, 'lastPingAt'));
        $position = $link->uploadOutboundPosition();
        $this->expire($link);
        $this->loop->tick();
        $this->assertFalse($link->shouldClose());
        $this->loop->tick();
        $this->assertTrue($link->shouldClose());
        $this->assertSame($position, $link->uploadOutboundPosition(), 'close wins even when a ping is also due');
        $this->assertNull($link->getSocket());
    }

    /** Real new bytes, even a JSON fragment, precede an already cued timeout in the client guard. */
    public function testNewPartialBytesOnTheDuePassRenewSilenceBeforeTimeout(): void
    {
        [$link, $far] = $this->plain();
        $this->bind($link);
        $this->loop->tick();
        $this->expire($link);
        $this->loop->tick();
        $this->assertTrue($this->get($link, 'livenessReady'));
        $this->assertFalse($link->shouldClose());
        $before = self::now();
        socket_write($far, '{"type":');
        $this->loop->tick();
        $heard = $this->get($link, 'lastHeardAt');
        $this->assertGreaterThanOrEqual($before, $heard);
        $this->assertFalse($link->shouldClose());
        $this->assertSame($heard + 5.0, $this->timer($link)->getDeadline());
        $link->read();
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'), 'empty EAGAIN is no renewal');
        $this->assertSame($heard + 5.0, $this->timer($link)->getDeadline());
    }

    /** Whole buffered frames retain the byte observation; a timer still closes their silent connection. */
    public function testBufferedParserContinuationDoesNotRenewSilence(): void
    {
        [$link, $far] = $this->plain();
        $this->bind($link);
        $this->loop->tick();
        socket_write($far, str_repeat((new PeerPongDTO())->toJson() . "\n", 65));
        $link->read();
        $heard = $this->get($link, 'lastHeardAt');
        $this->assertTrue(new ReflectionProperty(AbstractClient::class, 'readBufferReady')->getValue($link));
        $link->read();
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
        $this->expire($link);
        for ($pass = 0; $pass < 4; ++$pass) {
            $this->loop->tick();
        }
        $this->assertTrue($link->shouldClose());
        $this->assertNull($link->getSocket());
    }

    /** stopReading discards transport bytes without refreshing silence, including a due pass. */
    public function testStoppedReadingCannotKeepADuplicateAlive(): void
    {
        [$link, $far] = $this->plain();
        $this->bind($link);
        $this->loop->tick();
        $link->stopReading();
        $this->expire($link);
        $heard = $this->get($link, 'lastHeardAt');
        $this->loop->tick();
        socket_write($far, (new PeerPongDTO())->toJson());
        $this->loop->tick();
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
        $this->assertNull($link->getSocket());
    }

    /** CONNECTED/WANT progress is not inbound application data; a live session still cannot migrate. */
    public function testActualTlsHandshakeDoesNotRenewAgeAndRebindKeepsTheNativeBase(): void
    {
        $link = $this->tlsExchangeLink();
        $heard = $this->get($link, 'lastHeardAt');
        $this->exchange->handshake();
        $this->assertSame([], $this->exchange->failures);
        $this->assertSame('node-b', $link->certifiedPeerName());
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
        $this->exchange->bindClient('accepting', $link);
        $this->assertSame($heard + 5.0, $this->timer($link)->getDeadline());
        $otherLoop = new EventLoop();
        try {
            $link->attachEventLoop($otherLoop, static function (): void {});
            $this->fail('a liveness rebind must not permit live TLS migration');
        } catch (SocketTlsHandshakeException) {
            $this->assertNull($this->get($link, 'livenessTimer'));
            $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
        } finally {
            $otherLoop->close();
        }
    }

    /** A replaced link that waits for the peer's close pings no more, writes nothing and keeps only its silence deadline. */
    public function testTlsReplacedLinkKeepsOnlyItsSilenceDeadline(): void
    {
        $link = $this->tlsExchangeLink();
        $this->exchange->handshake();
        $link->activate($this->remote());
        $heard = $this->get($link, 'lastHeardAt');
        $this->assertLessThan($heard + 5.0, $this->timer($link)->getDeadline(), 'A working link is due a ping first');
        $link->sendFrame(new PeerPongDTO());
        $link->markReplaced(close: false);
        $this->assertSame($heard + 5.0, $this->timer($link)->getDeadline());
        $this->assertFalse($link->hasPendingWrite(), 'What the replaced link held for the peer is dropped');
        $link->sendFrame(new PeerPingDTO());
        $link->write();
        $this->assertFalse($link->hasPendingWrite());
        $this->assertFalse($link->shouldClose(), 'The side that switched first waits for the peer to close it');
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
    }

    /** A real native TLS application read, unlike CONNECTED or an empty probe, renews the owned timer. */
    public function testActualTlsApplicationBytesRenewTheDeadline(): void
    {
        $link = $this->tlsExchangeLink();
        $this->exchange->handshake();
        $heard = $this->get($link, 'lastHeardAt');
        $frame = (new PeerPongDTO())->toJson();
        $this->assertSame(0, $this->exchange->transports['dialing']->write($frame));
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'), 'native enqueue has not delivered application bytes');
        $this->exchange->runUntil(fn(): bool => $this->get($link, 'lastHeardAt') > $heard);
        $renewed = $this->get($link, 'lastHeardAt');
        $this->assertSame($renewed + 5.0, $this->timer($link)->getDeadline());
        $this->assertSame(strlen($frame), $this->exchange->transports['dialing']->write($frame));
        $link->read();
        $this->assertSame($renewed, $this->get($link, 'lastHeardAt'));
        $this->assertFalse($link->shouldClose());
        $this->assertSame([], $this->exchange->failures);
    }

    /** A prefetched resumption hello cannot take the writer before native READ observes the dialer's close. */
    public function testPrefetchedTlsHelloFromAClosedDialKeepsTheWriter(): void
    {
        [$writer] = $this->plain();
        $this->bind($writer);
        $this->activateCandidate($writer);
        $remote = $this->remote();
        $session = $this->server->uploadSessionToNode($remote->nodeId);
        self::assertSame($writer, $session?->writer());

        $link = $this->tlsExchangeLink();
        $exchange = $this->exchange;
        $exchange->handshake();
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($this->server, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($this->server, $link);
        $accepting = $exchange->transports['accepting'];
        $dialing = $exchange->transports['dialing'];
        $link->detachEventLoop();
        $notify = $exchange->loop->createReadyWork(static function (): void {});
        try {
            $accepting->attachEventLoop($exchange->loop, $notify->markReady(...));
            $hello = new PeerHelloDTO(
                PeerProtocol::VERSION,
                $remote->nodeId,
                $remote->name,
                $remote->role,
                $remote->capabilities,
                PeerTestMarkers::onWire(),
                PeerTestStart::SAME,
                PeerTestLimits::onWire(),
                voting: PeerTestVoting::forRole($remote->nodeId, $remote->role),
                session: $this->server->sessionClaimFor($remote->nodeId),
            );
            $wire = $hello->toJson() . "\n";
            $native = new ReflectionProperty(TlsSocketTransport::class, 'event')->getValue($accepting);
            $dialing->write($wire);
            $exchange->runUntil(fn (): bool => $native->input->length === strlen($wire));
            $dialing->close();

            $exchange->bindClient('accepting', $link);
            // The input is already decrypted. READ has yet to poll the close behind it.
            $link->read();
            self::assertSame(0, $native->input->length);
            self::assertFalse($link->shouldClose());
            self::assertSame($writer, $session->writer());
            $exchange->runUntil(fn (): bool => $link->shouldClose() || $exchange->failures !== []);
            self::assertSame([], $exchange->failures);
            self::assertTrue($link->shouldClose());
            $this->server->dropClient($link);
            self::assertSame($writer, $session->writer());
            self::assertSame($session->id, $this->server->sessionClaimFor($remote->nodeId)?->id);
        } finally {
            $notify->close();
        }
    }

    /** The addressed admission can run after the old deadline while a native hello still waits for the next poll. */
    #[TestWith([-1])]
    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([-1, true])]
    public function testSessionAdmissionUsesTheOriginalReadTimeOfADeferredTlsHello(int $readOrder, bool $close = false): void
    {
        $canResume = $readOrder <= 0 && !$close;
        $observer = $this->createMock(MembershipObserver::class);
        $observer->expects($this->once())->method('onNodeJoined');
        $observer->expects($canResume ? $this->never() : $this->once())->method('onNodeLeft');
        Hilos::$cluster->registerMembershipObserver($observer);
        [$writer] = $this->plain();
        $this->bind($writer);
        $this->activateCandidate($writer);
        $remote = $this->remote();
        $session = $this->server->uploadSessionToNode($remote->nodeId);
        self::assertNotNull($session);
        $this->server->dropClient($writer);
        self::assertNull($session->writer());
        self::assertTrue(Hilos::$cluster->registry()->isOnline($remote->nodeId));

        $link = $this->readDeferredTlsResumeHello();
        self::assertNull($session->writer(), 'The hello still awaits the next transport portion');

        // Move the existing deadline around the actual read, keeping it due by the addressed admission.
        $heardAt = $link->lastHeardAt();
        $session->disconnectDeadline = $heardAt - $readOrder * (self::now() - $heardAt) / 2;
        if ($close) {
            $this->server->dropClient($link);
        }
        $admitted = $this->server->uploadSessionToNode($remote->nodeId);
        if (!$canResume) {
            self::assertNull($admitted);
            self::assertSame(PeerSessionEndReason::Silence, $session->session->endReason());
            self::assertFalse(Hilos::$cluster->registry()->isOnline($remote->nodeId));
            return;
        }

        self::assertSame($session, $admitted);
        self::assertSame($link->silenceDeadline(), $session->disconnectDeadline);
        self::assertTrue(Hilos::$cluster->registry()->isOnline($remote->nodeId));
        $exchange = $this->exchange;
        $exchange->runUntil(fn (): bool => str_contains($exchange->received['dialing'], "\n") || $exchange->failures !== []);
        $confirmation = $this->confirmWelcome($exchange->received['dialing'], $session->id);
        $exchange->runUntil(fn (): bool => $exchange->transports['dialing']->write($confirmation) === strlen($confirmation));
        $exchange->runUntil(fn (): bool => $session->writer() === $link || $exchange->failures !== [] || $link->shouldClose());
        self::assertSame([], $exchange->failures);
        self::assertSame($link, $session->writer());
        self::assertSame($session->id, $this->server->sessionClaimFor($remote->nodeId)?->id);
    }

    /** A hello on another live link makes the silent writer's close a cut and supplies the disconnect check. */
    public function testDeferredTlsHelloKeepsTheSessionOnWriterSilenceAndDisconnectTimer(): void
    {
        $observer = $this->createMock(MembershipObserver::class);
        $observer->expects($this->once())->method('onNodeJoined');
        $observer->expects($this->never())->method('onNodeLeft');
        Hilos::$cluster->registerMembershipObserver($observer);
        [$writer] = $this->plain();
        $this->bind($writer);
        $this->activateCandidate($writer);
        $nodeId = $this->remote()->nodeId;
        $session = $this->server->uploadSessionToNode($nodeId);
        self::assertNotNull($session);
        $link = $this->readDeferredTlsResumeHello();
        self::assertSame($writer, $session->writer());

        $this->expire($writer);
        $this->loop->tick();
        $this->loop->tick();
        self::assertTrue($writer->closedBySilence());
        self::assertNull($session->writer());
        self::assertSame($link->silenceDeadline(), $session->disconnectDeadline);

        $session->disconnectDeadline = $link->lastHeardAt();
        PeerTestSession::outlast($this->server, $nodeId);
        self::assertNull($session->session->endReason());
        self::assertSame($link->silenceDeadline(), $session->disconnectDeadline);
        self::assertSame($session->id, $this->server->sessionClaimFor($nodeId)?->id);
        self::assertTrue(Hilos::$cluster->registry()->isOnline($nodeId));
    }

    /** Preparing shutdown retires dial owners while the established link keeps its original silence bound. */
    public function testPreparingShutdownRetainsEstablishedTimeoutUntilTheExactDrop(): void
    {
        $link = $this->tlsExchangeLink();
        $this->exchange->handshake();
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($this->server, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($this->server, $link);
        $this->activateCandidate($link);
        $heard = $this->get($link, 'lastHeardAt');
        $timer = $this->timer($link);
        $this->server->prepareShutdown();
        $this->assertSame($timer, $this->timer($link));
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
        $this->assertFalse($this->server->isReadyToShutdown());
        $this->expire($link);
        for ($pass = 0; $pass < 4; ++$pass) {
            $this->exchange->loop->tick();
        }
        $this->assertTrue($link->shouldClose());
        $this->assertNull($timer->getDeadline());
        $this->server->dropClient($link);
        $this->assertNull($this->get($link, 'livenessTimer'));
        $this->assertFalse($link->hasPendingWrite());
        $this->assertFalse($this->server->isReadyToShutdown());
        $this->server->onTick();
        $this->assertTrue($this->server->isReadyToShutdown());
        $this->assertSame([], $this->server->getClients());
        $this->assertSame([], $this->exchange->failures);
    }

    /** A duplicate clears identity before waiting for its original timeout and queued native output. */
    public function testDuplicateTlsOutputRemainsBoundedWithoutPingOrDeparture(): void
    {
        $link = $this->tlsExchangeLink();
        $this->exchange->handshake();
        $link->activate($this->remote());
        $link->sendFrame(new PeerPongDTO());
        $link->write();
        $heard = $this->get($link, 'lastHeardAt');
        $link->discardAsDuplicate();
        $this->assertNull($link->remoteIdentity());
        $this->assertNull($link->candidateIdentity());
        $this->assertTrue($link->hasPendingWrite());
        $this->assertFalse($link->shouldClose());
        $this->assertSame($heard + 5.0, $this->timer($link)->getDeadline());
        $this->exchange->runUntil(fn(): bool => $link->shouldClose() && $this->exchange->received['dialing'] !== '');
        $this->assertFalse($link->hasPendingWrite());
        $this->assertSame(0.0, $this->get($link, 'lastPingAt'));
    }

    /** Replaced-link closes preserve the new route/report; timeout plus EOF departs exactly once. */
    public function testOldRouteAndSimultaneousTimeoutEofUseTheSingleExactDropPath(): void
    {
        $observer = $this->createMock(MembershipObserver::class);
        $observer->expects($this->once())->method('onNodeLeft');
        Hilos::$cluster->registerMembershipObserver($observer);
        [$old] = $this->plain();
        $this->bind($old);
        $this->activateCandidate($old);
        [$current, $far] = $this->plain();
        $this->bind($current);
        $this->activateCandidate($current);
        $report = new PeerProtectedModeNodeReportDTO(null, null, null, null, null);
        $this->set($this->server, 'protectedModeNodeReports', ['node-b' => $report]);
        $this->loop->tick();
        $this->expire($old);
        $this->loop->tick();
        $this->loop->tick();
        $this->assertNull($old->getSocket());
        $this->assertTrue($this->server->hasActiveLinkToNode('node-b'));
        $this->assertSame(['node-b' => $report], $this->get($this->server, 'protectedModeNodeReports'));
        $this->expire($current);
        $this->loop->tick();
        socket_shutdown($far);
        $this->loop->tick();
        $this->loop->tick();
        $current->close();
        $this->assertFalse($this->server->hasActiveLinkToNode('node-b'));
        $this->assertSame([], $this->get($this->server, 'protectedModeNodeReports'));
        $this->assertNull($current->getSocket());
        $this->assertFalse($current->hasPendingWrite());
        $this->assertSame([], $this->server->getClients());
        $this->assertFalse($this->loop->hasReadyWork());
        // The node leaves once, with the end of its session.
        PeerTestSession::outlast($this->server, 'node-b');
    }

    /** The RT stream is the session's: a write taken through the replaced link leaves by the replacement, and the next one follows it there. */
    public function testAWriteTakenThroughAReplacedLinkLeavesByTheReplacementInTheSameStream(): void
    {
        [$old, $oldFar] = $this->plain();
        $this->bind($old);
        $this->activateCandidate($old);
        [$current, $far] = $this->plain();
        $this->bind($current);
        $this->activateCandidate($current);
        $this->assertTrue($old->isReplaced());
        $this->assertSame($current->rtSyncStream(), $old->rtSyncStream(), 'Both links reach the one stream of their session');
        $parts = static function (string $bytes): array {
            $frames = $bytes === '' ? [] : array_map(PeerDTO::fromWire(...), explode("\n", rtrim($bytes, "\n")));

            return array_values(array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO));
        };

        $old->rtSyncStream()->send(new RtSyncCreatedSignalData(HilosProbeFleetStatus::RT_COLLECTION, 'w1', ['jobsDone' => 1]), 'node-a');
        $old->write();
        $this->assertSame([], $parts($this->readAvailable($oldFar)), 'Nothing goes on the replaced route');
        $first = $parts(PeerTestSession::drainWriter($current, $far));
        $this->assertCount(1, $first, 'The write leaves by the session\'s writer');

        $current->rtSyncStream()->send(new RtSyncCreatedSignalData(HilosProbeFleetStatus::RT_COLLECTION, 'w2', ['jobsDone' => 2]), 'node-a');
        $second = $parts(PeerTestSession::drainWriter($current, $far));
        $this->assertCount(1, $second);
        $this->assertSame([$first[0]->frame->streamId, $first[0]->frame->sequence + 1], [$second[0]->frame->streamId, $second[0]->frame->sequence],
            'The next write is the next operation of the same stream');
    }

    /** Isolate facade state; native cases always use the unmodified positive production intervals. */
    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;
        foreach ([
            'SOCKET_READ_BUFFER_SIZE' => '65536',
            'CLUSTER_ENABLED' => 'true',
            'CLUSTER_NODE_ID' => 'node-a',
            'CLUSTER_NODE_NAME' => 'Local',
            'CLUSTER_NODE_ROLE' => 'master',
            'CLUSTER_LINK_KEEPALIVE_INTERVAL_MS' => null,
            'CLUSTER_LINK_TIMEOUT_MS' => null,
            'CLUSTER_SESSION_RESEND_WINDOW_BYTES' => null,
        ] as $key => $value) {
            $this->previousValues[$key] = getenv($key);
            putenv($value === null ? $key : $key . '=' . $value);
        }
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = new ClusterContext();
        $this->loop = new EventLoop();
        $this->fixture = new MutualTlsFixture();
        $this->server = new PeerServer(
            '127.0.0.1', 0, $this->local(), [], PeerTestTls::unread(), PeerTestMarkers::shared(),
            ...PeerTestVoting::startup($this->local()),
        );
    }

    /** Release timers and owner tickets before transport sockets and their native base. */
    protected function tearDown(): void
    {
        $this->exchange?->close();
        foreach ($this->links as $link) {
            $link->close();
        }
        $this->loop->close();
        $this->fixture->close();
        foreach ($this->sockets as $socket) {
            try {
                socket_close($socket);
            } catch (Error) {
                // The guarded drop already closed this end.
            }
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        foreach ($this->previousValues as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    /**
     * @param bool $dialer Role of the half-open native TLS end
     */
    private function assertTlsHalfOpenExpires(bool $dialer): void
    {
        $authority = $this->fixture->issueAuthority('Peer liveness CA');
        $pem = $this->fixture->issueNode('node-a', $authority);
        $trust = $this->fixture->trustFile($authority);
        [$accepted, $dialed] = $this->fixture->connectSockets();
        $socket = $dialer ? $dialed : $accepted;
        $transport = $dialer
            ? TlsSocketTransport::dialing($socket, TlsContext::dialing($pem, $trust))
            : TlsSocketTransport::accepting($socket, TlsContext::accepting($pem, $trust));
        $link = new PeerLink($socket, $this->server, $this->local(), $dialer, $transport);
        $this->links[] = $link;
        $heard = self::now() - 5.0;
        $this->set($link, 'lastHeardAt', $heard);
        $this->bind($link);
        $this->assertSame($heard + 5.0, $this->timer($link)->getDeadline());
        $this->loop->tick();
        $this->assertTrue($transport->needsHandshake());
        $this->assertFalse($link->shouldClose(), 'native due callback cannot close outside the client guard');
        $this->loop->tick();
        $this->assertTrue($link->shouldClose());
        $this->assertSame($heard, $this->get($link, 'lastHeardAt'));
        $this->assertTrue($this->get($link, 'droppedHere'));
        $this->assertNull($link->getSocket());
        $this->assertNull($this->get($link, 'livenessTimer'));
        $this->assertSame([], $this->server->getClients());
    }

    /** @param PeerLink $link Candidate with the same handshake agreement as the far end */
    private function activateCandidate(PeerLink $link): void
    {
        $remote = $this->remote();
        $claim = $this->server->sessionClaimFor($remote->nodeId);
        $this->set($link, 'remoteStart', PeerTestStart::SAME);
        $this->set($link, 'remoteVoting', PeerTestVoting::forRole($remote->nodeId, $remote->role));
        $this->set($link, 'sessionPlan', $this->server->planAcceptedSession($remote->nodeId, PeerTestStart::SAME, $claim));
        $this->server->registerCandidate($link, $remote);
        $this->server->activateCandidate($link, $remote);
    }

    /** @return array{PeerLink, Socket} Link and its controllable inbound application source */
    private function plain(): array
    {
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            socket_set_nonblock($socket);
            $this->sockets[] = $socket;
        }
        $link = new PeerLink($pair[0], $this->server, $this->local(), false, new PlainSocketTransport($pair[0]));
        $this->links[] = $link;
        return [$link, $pair[1]];
    }

    /**
     * @param string $id Node authenticated by the named native test transport
     * @return Socket Reader end of the working native connection
     */
    private function connectFreezePeer(string $id): Socket
    {
        [$link, $far] = $this->openFreezePeer($id, null);
        for ($dispatch = 0; $dispatch < 32; ++$dispatch) {
            $this->loop->tick();
            $this->readAvailable($far);
            if ($this->server->freezeSession($id)?->writer() === $link && !$link->hasPendingWrite() && !$this->loop->hasReadyWork()) {
                return $far;
            }
        }
        self::fail('Native freeze peer did not settle its handshake');
    }

    /**
     * @param string $id Node authenticated by the named native test transport
     * @param ?PeerHandshakeSession $claim Previously established logical session
     * @param string $start Authenticated start of the caller
     * @return array{PeerLink, Socket} Connection with its hello or resume confirmation ready for the native read watch
     */
    private function openFreezePeer(string $id, ?PeerHandshakeSession $claim, string $start = PeerTestStart::SAME): array
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            socket_set_nonblock($socket);
            $this->sockets[] = $socket;
        }
        $link = new PeerLink($pair[0], $this->server, $this->local(), false, new NamedPeerTestTransport($pair[0], $id));
        $this->links[] = $link;
        $this->bind($link);
        $role = $this->localRole === NodeRole::Master ? NodeRole::Slave : NodeRole::Master;
        $hello = new PeerHelloDTO(PeerProtocol::VERSION, $id, $id, $role, [], PeerTestMarkers::onWire(), $start,
            PeerTestLimits::onWire(),
            voting: PeerTestVoting::forRole($id, $role),
            session: $claim);
        $line = $hello->toJson() . "\n";
        self::assertSame(strlen($line), socket_write($pair[1], $line));
        if ($claim !== null) {
            $link->read();
            $link->write();
            $confirmation = $this->confirmWelcome($this->readAvailable($pair[1]), $claim->id);
            self::assertSame(strlen($confirmation), socket_write($pair[1], $confirmation));
        }
        return [$link, $pair[1]];
    }

    /**
     * @param string $wire Native bytes starting with the acceptor's welcome
     * @param string $sessionId Session the dialer offered to resume
     * @return string The dialer's confirmation, ready to send
     */
    private function confirmWelcome(string $wire, string $sessionId): string
    {
        $frame = PeerDTO::fromWire(explode("\n", $wire, 2)[0]);
        self::assertInstanceOf(PeerWelcomeDTO::class, $frame);
        self::assertTrue($frame->keepNew);
        self::assertSame($sessionId, $frame->session?->id);
        return new PeerResumeConfirmDTO($sessionId)->toJson() . "\n";
    }

    /**
     * @param array<string, Socket> $peers Connections with unacknowledged freeze positions, replaced in place
     * @return array<string, int> Freeze bytes replayed on each replacement, beyond its initial snapshot
     */
    private function resumeFreezePeers(array &$peers): array
    {
        $held = [];
        $writers = [];
        foreach (array_keys($peers) as $id) {
            $held[$id] = $this->server->freezeSession($id);
            $writer = $held[$id]->writer();
            $this->server->dropClient($writer);
            [$writers[$id], $peers[$id]] = $this->openFreezePeer($id, new PeerHandshakeSession($held[$id]->id, 0));
        }
        $tails = array_fill_keys(array_keys($peers), '');
        $replayed = [];
        $snapshots = array_fill_keys(array_keys($peers), 0);
        for ($dispatch = 0; $dispatch < 128; ++$dispatch) {
            $this->loop->tick();
            $observed = 0;
            foreach ($peers as $id => $far) {
                $observed += $this->readFreezeBytes($far, $tails[$id], $replayed[$id], $snapshots[$id]);
            }
            self::assertLessThanOrEqual(32768, $observed);
            if (!$this->loop->hasReadyWork()) {
                break;
            }
        }
        foreach ($writers as $id => $writer) {
            self::assertSame($held[$id], $this->server->freezeSession($id));
            self::assertSame($writer, $held[$id]->writer());
            self::assertFalse($writer->hasPendingWrite());
            self::assertGreaterThan(0, $snapshots[$id]);
            $replayed[$id] -= $snapshots[$id];
        }
        return $replayed;
    }

    /**
     * @param int $count Number of valid admissions in the snapshot or replacement
     * @return FreezeWindowInput Contribution published by a native peer
     */
    private static function freezeInput(int $count): FreezeWindowInput
    {
        return new FreezeWindowInput('window', null, array_map(static fn (int $index): FreezeWindowAdmission => new FreezeWindowAdmission(
            hash('sha256', "pass-{$index}"),
            hash('sha256', "session-{$index}"),
        ), range(1, $count)));
    }

    /**
     * @param string $acceptKey Original socket named by the ordinary reassessment DTO
     * @return SignalDTO Reassessment announced through the production peer sender
     */
    private static function reassessmentSignal(string $acceptKey): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
            new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
            new PageAccessReassessConnectionsSignalData([$acceptKey]),
        );
    }

    /**
     * @param Socket $far Connected native reader
     * @param string $tail Incomplete line retained between dispatch observations
     * @param ?int $written Complete freeze wire bytes already observed on this connection
     * @param ?int $snapshotBytes Optional replay snapshot tally, including its envelope
     * @return int Complete freeze wire bytes that arrived in this dispatch
     */
    private function readFreezeBytes(Socket $far, string &$tail, ?int &$written, ?int &$snapshotBytes = null): int
    {
        $lines = explode("\n", $tail . $this->readAvailable($far));
        $tail = array_pop($lines);
        $bytes = 0;
        foreach ($lines as $line) {
            if (ScriptedPeerTransport::frameType($line) === PeerFreezePartDTO::MESSAGE_TYPE) {
                $bytes += strlen($line) + 1;
                if ($snapshotBytes !== null && PeerDTO::fromWire($line)->kind === PeerFreezePartDTO::SNAPSHOT) {
                    $snapshotBytes += strlen($line) + 1;
                }
            }
        }
        $written = ($written ?? 0) + $bytes;
        return $bytes;
    }

    /**
     * @param PeerPayloadSpan $span Replay storage before the ordinary ACK or end
     * @param list<array{WeakReference, int}> $leaves Weak observations that retain no payload ownership
     */
    private function trackFreezeLeaves(PeerPayloadSpan $span, array &$leaves): void
    {
        if ($span->left !== null) {
            $this->trackFreezeLeaves($span->left, $leaves);
            $this->trackFreezeLeaves($span->right, $leaves);
        } elseif ($span->frameIndex->isFreezePosition(0)) {
            $leaves[] = [WeakReference::create($span), $span->bytes];
        }
    }

    /**
     * @param Socket $socket Far end of a socket pair
     * @return string Bytes already waiting on it, without waiting for more
     */
    private function readAvailable(Socket $socket): string
    {
        $read = [$socket];
        $write = null;
        $except = null;
        $bytes = '';
        while (socket_select($read, $write, $except, 0) > 0) {
            $chunk = socket_read($socket, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bytes .= $chunk;
            $read = [$socket];
        }

        return $bytes;
    }

    /**
     * @param PeerLink $link Real client on the native loop
     */
    private function bind(PeerLink $link): void
    {
        if (!in_array($link, $this->server->getClients(), true)) {
            new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($this->server, $link);
            new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($this->server, $link);
        }
        $link->attachEventLoop($this->loop, function () use ($link): void {
            $link->read();
            $link->onTick();
            $link->write();
            if ($link->shouldClose()) {
                $this->server->dropClient($link);
            }
        });
    }

    /** @return PeerLink Real mutual TLS link with its production guarded read/tick/write order */
    private function tlsExchangeLink(): PeerLink
    {
        $authority = $this->fixture->issueAuthority('Peer liveness CA');
        $trust = $this->fixture->trustFile($authority);
        $this->exchange = new TlsTestExchange($this->fixture,
            $this->fixture->issueNode('node-a', $authority), $this->fixture->issueNode('node-b', $authority), $trust, $trust);
        $link = new PeerLink($this->exchange->sockets['accepting'], $this->server, $this->local(), false,
            $this->exchange->transports['accepting']);
        $this->exchange->bindClient('accepting', $link);
        return $link;
    }

    /** @return PeerLink Native accepting link after the hello read and before the next TLS poll */
    private function readDeferredTlsResumeHello(): PeerLink
    {
        $link = $this->tlsExchangeLink();
        $exchange = $this->exchange;
        $exchange->handshake();
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($this->server, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($this->server, $link);
        $accepting = $exchange->transports['accepting'];
        $link->detachEventLoop();
        $notify = $exchange->loop->createReadyWork(static function (): void {});
        try {
            $accepting->attachEventLoop($exchange->loop, $notify->markReady(...));
            $remote = $this->remote();
            $wire = (new PeerHelloDTO(
                PeerProtocol::VERSION,
                $remote->nodeId,
                $remote->name,
                $remote->role,
                $remote->capabilities,
                PeerTestMarkers::onWire(),
                PeerTestStart::SAME,
                PeerTestLimits::onWire(),
                voting: PeerTestVoting::forRole($remote->nodeId, $remote->role),
                session: $this->server->sessionClaimFor($remote->nodeId),
            ))->toJson() . "\n";
            $native = new ReflectionProperty(TlsSocketTransport::class, 'event')->getValue($accepting);
            $exchange->transports['dialing']->write($wire);
            $exchange->runUntil(fn (): bool => $native->input->length === strlen($wire));
            $exchange->runUntil(fn (): bool => $exchange->transports['dialing']->write($wire) === strlen($wire));
            $exchange->bindClient('accepting', $link);
            $link->read();
            self::assertSame(0, $native->input->length);
            self::assertFalse($link->shouldClose());
            return $link;
        } finally {
            $notify->close();
        }
    }

    /**
     * @param PeerLink $link Addressed connection whose existing silence is brought to the inclusive boundary
     */
    private function expire(PeerLink $link): void
    {
        $this->set($link, 'lastHeardAt', self::now() - 5.0);
        $this->arm($link);
    }

    /**
     * @param PeerLink $link Addressed deadline observation
     */
    private function arm(PeerLink $link): void
    {
        new ReflectionMethod($link, 'armLiveness')->invoke($link);
    }

    /**
     * @param PeerLink $link Bound native client
     * @return EventLoopTimer Its current owned silence/quiet handle
     */
    private function timer(PeerLink $link): EventLoopTimer
    {
        return $this->get($link, 'livenessTimer');
    }

    /**
     * @param object $owner Object whose private observation is inspected
     * @param string $field Local member
     * @return mixed Exact current value
     */
    private function get(object $owner, string $field): mixed
    {
        return new ReflectionProperty($owner, $field)->getValue($owner);
    }

    /**
     * @param object $owner Object whose original observation is addressed
     * @param string $field Local member
     * @param mixed $value Exact test observation
     */
    private function set(object $owner, string $field, mixed $value): void
    {
        new ReflectionProperty($owner, $field)->setValue($owner, $value);
    }

    /** @return NodeIdentity Local certified role */
    private function local(): NodeIdentity
    {
        return NodeIdentity::of('node-a', 'Local', $this->localRole, []);
    }

    /** @return NodeIdentity Remote certified role */
    private function remote(): NodeIdentity
    {
        return NodeIdentity::of('node-b', 'Remote', NodeRole::Master, []);
    }

    /** @return float Monotonic seconds, used only for addressed observations */
    private static function now(): float
    {
        return hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
    }
}

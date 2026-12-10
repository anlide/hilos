<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Error;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerPageAccessReassessDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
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
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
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
use Hilos\Core\Daemon\PageReturnAdmission;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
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
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Socket\Worker\WorkerDTO;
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
use ReflectionGenerator;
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

    /** @param bool $ack Whether the original replay position is released by a receipt or by session end */
    #[TestWith([true], 'partial native write, resume and receipt')]
    #[TestWith([false], 'partial native write, resume and session end')]
    public function testNumberedFreezeReassessmentPaysForPartialWriteReplayAndRelease(bool $ack): void
    {
        $this->server->attachEventLoop($this->loop);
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

        $freeze = new PeerPageAccessReassessDTO($this->local()->nodeId, $signal);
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
        self::assertStringNotContainsString(PeerPageAccessReassessDTO::MESSAGE_TYPE, $replay);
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
            ScriptedPeerTransport::frameType($line), [PeerPageAccessReassessDTO::MESSAGE_TYPE, PeerSignalDTO::MESSAGE_TYPE], true,
        )));
        $ordinaryReassess = new PeerPageAccessReassessDTO($this->local()->nodeId, self::reassessmentSignal('ordinary-tab'));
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
                static fn () => self::fail('An ended session may never number its old reassessments'),
                static fn () => self::fail('An ended session may never park a reassessment on its old window'),
            );
            $signal = self::reassessmentSignal("tab-{$index}");
            $frame = new PeerPageAccessReassessDTO($this->local()->nodeId, $signal);
            $marked = PeerSessionWire::packAfter($frame->toJson(), $frame->frameDelivery(), $stream->outgoingRevision());
            $windows[] = [WeakReference::create($permission), strlen($marked) + 1];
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
        self::assertStringNotContainsString(PeerPageAccessReassessDTO::MESSAGE_TYPE, $this->readAvailable($far));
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
        $this->server = new PeerServer('127.0.0.1', 0, $this->local(), [], PeerTestTls::unread(), PeerTestMarkers::shared());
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

    #[TestWith([NodeRole::Master])]
    #[TestWith([NodeRole::Slave])]
    public function testNativeReassessmentReachesTheLocalWorkerAfterRt(NodeRole $role): void
    {
        $this->localRole = $role;
        putenv('CLUSTER_NODE_ROLE=' . $role->value);
        Hilos::$env = new EnvAccessor();
        $this->server = new PeerServer('127.0.0.1', 0, $this->local(), [], PeerTestTls::unread(), PeerTestMarkers::shared());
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
        $worker = new WorkerClient($ipc, $this->createStub(AgentManagerDaemon::class), $workers);
        $worker->setWorkerIndex(1);
        $rtReleased = false;
        $worker->setRtSyncStreamWake(static function (RtSyncStreamChannel $stream) use ($daemon, &$rtReleased): void {
            if ($rtReleased) {
                $daemon->wakeRtSyncStream($stream);
            }
        });
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($workers, $worker);
        $worker->attachEventLoop($this->loop, static function (): void {});
        try {
            $origin = 'reassess-source';
            $far = $this->connectFreezePeer($origin);
            $held = $this->server->freezeSession($origin);
            $session = $held->session;
            $base = $session->receivedThrough();
            $earlier = new RtSyncCreatedSignalData('orders', 'earlier', ['rank' => 1]);
            $workerStream = $worker->rtSyncStream();
            $workerStream->send($earlier);
            $incomingRt = new PeerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('b', 32), 1));
            $byUser = new SignalDTO(
                new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_USER),
                new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_USER), new PageAccessReassessUserSignalData(41),
            );
            $single = self::reassessmentSignal('reopened-tab');
            $keys = array_map(static fn (int $index): string => 'tab-' . str_pad((string)$index, 40, '0', STR_PAD_LEFT), range(1, 960));
            $keys[0] = 'Вернувшаяся вкладка';
            $many = new SignalDTO(
                $single->signalSource, $single->signalType, $single->signalName, new PageAccessReassessConnectionsSignalData($keys),
            );
            $lines = [(new PeerPingDTO())->toJson()];
            foreach ([$byUser, $single, $many] as $index => $signal) {
                $frame = new PeerPageAccessReassessDTO($origin, $signal);
                $mark = $signal === $many ? $incomingRt->frame->sequence : 0;
                $marked = PeerSessionWire::packAfter($frame->toJson(), $frame->frameDelivery(), $mark);
                $lines[] = PeerSessionWire::line(PeerSessionEnvelope::numbered($base + $index + 1, 0, $marked));
            }
            self::assertGreaterThan(FreezeDispatchBudget::BYTES, strlen($lines[3]));
            $wire = implode("\n", [...$lines, '']);
            $largeOffset = strlen($wire) - strlen($lines[3]) - strlen("\n");
            $markerSplit = strpos($lines[3], PeerPageAccessReassessDTO::MESSAGE_TYPE) + intdiv(strlen(PeerPageAccessReassessDTO::MESSAGE_TYPE), 2);
            $stringSplit = strpos($lines[3], $keys[0]) + 1;
            $link = $held->writer();
            $transport = $this->get($link, 'transport');
            $transport->readLimits = [$largeOffset + $markerSplit, $stringSplit - $markerSplit, strlen($wire) - $largeOffset - $stringSplit];
            $budget = $this->server->freezeTransportBudget();
            while ($budget->takeExact() !== null) {
            }
            self::assertSame(strlen($wire), socket_write($far, $wire));
            $link->read();
            self::assertSame([], $transport->readLimits);
            self::assertSame($base, $session->receivedThrough());
            self::assertSame('', $this->readAvailable($reader));

            $competingSteps = 0;
            $work->enqueue((static function () use (&$competingSteps): Generator {
                for ($step = 0; $step < 2 * FreezeDispatchBudget::STEPS; ++$step) {
                    yield 1024;
                    ++$competingSteps;
                }
            })());
            $ipcBytes = '';
            $outgoingPeer = '';
            $shared = new ReflectionProperty(DaemonManager::class, 'freezeDispatchBudget')->getValue($daemon);
            $dispatchSignals = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            $reassessments = new ReflectionProperty(RtSyncStreamChannel::class, 'windowTurns');
            $interrupted = false;
            $rangesObserved = false;
            $encodingOverlapped = false;
            $ping = new PeerPingDTO('held-reassessment');
            $pong = new PeerPongDTO($ping->nonce);
            $pingSent = false;
            $terminalSent = false;
            for ($dispatch = 0; $dispatch < 4096; ++$dispatch) {
                $this->loop->tick();
                $dispatchSignals->invoke($daemon);
                $worker->write();
                $ipcBytes .= $this->readAvailable($reader);
                $outgoingPeer .= $this->readAvailable($far);
                $peerBudget = $shared->peer($this->loop);
                $workerBudget = $shared->worker($this->loop);
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $peerBudget->usedSteps() + $workerBudget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $peerBudget->usedBytes() + $workerBudget->usedBytes());
                if (!$interrupted && $session->receivedThrough() === $base + 2 && ($read = $this->get($link, 'reassessmentRead')) !== null) {
                    if (!$rangesObserved) {
                        $ranges = iterator_to_array($this->get($link, 'inputPrefixes'));
                        self::assertSame([
                            [substr($wire, 0, $largeOffset + $markerSplit), $largeOffset, $markerSplit],
                            [substr($lines[3], $markerSplit, $stringSplit - $markerSplit), 0, $stringSplit - $markerSplit],
                        ], $ranges);
                        self::assertSame(substr($lines[3] . "\n", $stringSplit), $this->get($link, 'readBuffer'));
                        unset($ranges);
                        $rangesObserved = true;
                    }
                    $reading = new ReflectionGenerator($read)->getExecutingGenerator();
                    $accepted = $reading->key();
                    $filtering = new ReflectionGenerator($reading)->getFunction()->getName() === 'fromStreamedFields';
                    unset($read, $reading);
                    if ($filtering && $accepted >= 2 * FreezeDispatchBudget::STEPS && $accepted < count($keys)) {
                        self::assertSame(2, $reassessments->getValue($workerStream)?->count());
                        self::assertSame('', $ipcBytes);
                        $far = $this->resumeAfterReassessmentCut($link, $origin, $base + 2, array_slice($keys, 0, $accepted), $work);
                        self::assertSame(2, $reassessments->getValue($workerStream)?->count());
                        self::assertSame('', $this->readAvailable($reader));
                        $replayed = $lines[3] . "\n" . $lines[3] . "\n";
                        self::assertSame(strlen($replayed), socket_write($far, $replayed));
                        $interrupted = true;
                    }
                }
                if ($interrupted && $session->receivedThrough() === $base + 3 && $peerBudget->usedBytes() > 0 && $workerBudget->usedBytes() > 0) {
                    $encodingOverlapped = true;
                }
                if (!$terminalSent && $interrupted && $session->receivedThrough() === $base + 3) {
                    self::assertSame(0, $held->rtSyncStream()->incomingCompletedThrough());
                    self::assertSame(2, $reassessments->getValue($workerStream)?->count());
                    if (!$pingSent) {
                        $control = $ping->toJson() . "\n";
                        self::assertSame(strlen($control), socket_write($far, $control));
                        $pingSent = true;
                    } elseif (str_contains($outgoingPeer, $pong->toJson() . "\n")) {
                        $terminal = $incomingRt->toJson() . "\n";
                        self::assertSame(strlen($terminal), socket_write($far, $terminal));
                        $terminalSent = true;
                    }
                }
                if ($interrupted && !$rtReleased && $reassessments->getValue($workerStream)?->count() === 3) {
                    self::assertSame('', $ipcBytes);
                    $rtReleased = true;
                    $daemon->wakeRtSyncStream($workerStream);
                }
                if ($session->receivedThrough() === $base + 3 && $session->counters()->duplicatesDropped > 0
                    && substr_count($ipcBytes, "\n") === 4 && !$worker->hasPendingWrite()) {
                    break;
                }
            }
            self::assertTrue($rangesObserved);
            self::assertTrue($interrupted, 'The connection was cut inside the accepted list');
            self::assertTrue($encodingOverlapped, 'The overlapping native cursors both spent bytes');
            self::assertSame($base + 3, $session->receivedThrough());
            self::assertTrue($terminalSent, 'Independent control passed while the reassessment was held');
            self::assertSame(1, $held->rtSyncStream()->incomingCompletedThrough());
            self::assertSame(1, $session->counters()->duplicatesDropped);
            self::assertTrue($rtReleased, 'The reassessment waited in the original worker RT turn');
            self::assertSame(2 * FreezeDispatchBudget::STEPS, $competingSteps);
            self::assertStringNotContainsString(PeerPageAccessReassessDTO::MESSAGE_TYPE, $outgoingPeer);
            self::assertSame(4, substr_count($ipcBytes, "\n"));
            $frames = array_map(WorkerDTO::factoryWorkerDTO(...), explode("\n", rtrim($ipcBytes, "\n")));
            self::assertCount(4, $frames);
            self::assertInstanceOf(WorkerRtSyncStreamDTO::class, $frames[0]);
            self::assertSame(1, $frames[0]->frame->sequence);
            self::assertStringEndsWith(new WorkerPageAccessReassessConnectionsMessageDTO($keys)->toJson() . "\n", $ipcBytes);
            self::assertEquals(new WorkerPageAccessReassessMessageDTO(41), $frames[1]);
            self::assertEquals(new WorkerPageAccessReassessConnectionsMessageDTO(['reopened-tab']), $frames[2]);
            self::assertEquals(new WorkerPageAccessReassessConnectionsMessageDTO($keys), $frames[3]);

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
        $this->server = new PeerServer('127.0.0.1', 0, $this->local(), [], PeerTestTls::unread(), PeerTestMarkers::shared());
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
     * @param PeerLink $link Reader cut while filtering the original position
     * @param string $origin Remote identity for the same-session resume
     * @param int $position Last accepted position before the cut
     * @param list<string> $accepted Prefix already visited by the departed reader
     * @param WorkerCircleWork $work Independent freeze work sharing the retirement allowance
     * @return Socket Far end of the resumed session
     */
    private function resumeAfterReassessmentCut(PeerLink $link, string $origin, int $position, array $accepted, WorkerCircleWork $work): Socket
    {
        $held = $this->server->freezeSession($origin);
        $topic = $this->get($this->server, 'freezeTopic');
        $retirements = $this->get($topic, 'retirements');
        $this->server->dropClient($link);
        self::assertNull($this->get($link, 'reassessmentRead'));
        self::assertNull($this->get($link, 'inputPrefixes'));
        self::assertSame('', $this->get($link, 'readBuffer'));
        self::assertSame($position, $held->session->receivedThrough());

        $release = null;
        foreach ($retirements as $candidate) {
            $trace = new ReflectionGenerator($candidate)->getTrace();
            if (($trace[0]['class'] ?? null) === FreezePayloadRetirement::class && ($trace[0]['args'][0] ?? null) === [$accepted]) {
                $release = $candidate;
                break;
            }
        }
        unset($trace, $candidate);
        self::assertNotNull($release, 'The partially built list still owns all of its visited keys');
        self::assertSame(0, $release->key());

        $competingSteps = 0;
        $work->enqueue((static function () use (&$competingSteps): Generator {
            for ($index = 0; $index < 2 * FreezeDispatchBudget::STEPS; ++$index) {
                yield 1024;
                ++$competingSteps;
            }
        })());
        $releaseCharges = 0;
        $overlap = false;
        for ($dispatch = 0; $dispatch < count($accepted) && $release->valid(); ++$dispatch) {
            $before = $release->key();
            $competingBefore = $competingSteps;
            $this->loop->tick();
            $peer = $this->server->freezeTransportBudget();
            $worker = $work->transportBudget();
            $after = $release->key() ?? count($accepted) + 1;
            self::assertLessThanOrEqual($peer->usedSteps(), $after - $before);
            self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $peer->usedSteps() + $worker->usedSteps());
            self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $peer->usedBytes() + $worker->usedBytes());
            $bytes = 0;
            for ($step = max(1, $before); $step < $after; ++$step) {
                $bytes += strlen($accepted[count($accepted) - $step]);
            }
            self::assertLessThanOrEqual($peer->usedBytes(), $bytes);
            $releaseCharges += $bytes;
            $overlap = $overlap || ($bytes > 0 && $competingSteps > $competingBefore);
            self::assertSame($position, $held->session->receivedThrough());
            self::assertLessThanOrEqual(count($accepted) + 1, $after);
        }
        self::assertFalse($release->valid());
        self::assertTrue($overlap);
        self::assertSame(array_sum(array_map(strlen(...), $accepted)), $releaseCharges);
        [$next, $far] = $this->openFreezePeer($origin, new PeerHandshakeSession($held->id, $held->session->writtenThrough()));
        for ($dispatch = 0; $dispatch < FreezeDispatchBudget::STEPS && $held->writer() !== $next; ++$dispatch) {
            $this->loop->tick();
        }
        self::assertSame($held, $this->server->freezeSession($origin));
        self::assertSame($next, $held->writer());
        self::assertSame($position, $held->session->receivedThrough());

        return $far;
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
     * @return array{PeerLink, Socket} New connection with a hello waiting on its native read watch
     */
    private function openFreezePeer(string $id, ?PeerHandshakeSession $claim): array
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
        $hello = new PeerHelloDTO(PeerProtocol::VERSION, $id, $id, $role, [], PeerTestMarkers::onWire(), PeerTestStart::SAME,
            session: $claim);
        $line = $hello->toJson() . "\n";
        self::assertSame(strlen($line), socket_write($pair[1], $line));
        return [$link, $pair[1]];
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

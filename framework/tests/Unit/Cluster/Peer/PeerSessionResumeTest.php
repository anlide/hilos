<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Generator;
use WeakReference;
use RuntimeException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use Random\RandomException;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\AgentDeliveryOutcome;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\ClientSocketDetacher;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerClockProbeDTO;
use Hilos\Cluster\Peer\DTO\PeerConnectionsSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadGrantedDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerFrameOutcome;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Session\PeerSessionRemainder;
use Hilos\Cluster\RtSyncSink;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\DaemonSection\DTO\IntegrationsPeerConnectionsSnapshotSignalData;
use Hilos\Files\Upload\DTO\UploadCreditRequestSignalData;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Files\Upload\UploadMemoryCreditDemand;
use Hilos\Files\Upload\UploadMemoryMaster;
use Hilos\Files\Upload\UploadMemoryRemoteUpload;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\DaemonWorkerSignalDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Observe application delivery independently of the bytes crossing either connection. */
final class PeerSessionResumeTest extends TestCase
{
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;
    /** @var list<string> Row ids delivered to the receiving DB sink, in call order */
    private array $delivered = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork(self::WINDOW_PART_BYTES);
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->registerReceivingSink();
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testRedialReplaysOnlyTheMissingSuffixBeforeBootstrap(): void
    {
        $this->network->within('a', fn () => $this->network->server('a')->announceSourceInterest(['orders'], [], 1));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $first->cutAfter('a', count($first->deliveredFrames('a')) + 2);
        foreach (['1', '2', '3', '4', '5'] as $id) {
            $this->send($this->fact($id));
        }
        $this->network->run();
        self::assertTrue($first->isCut());
        self::assertSame(['1', '2'], $this->delivered);

        $log = tempnam(sys_get_temp_dir(), 'peer-resume');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $second = $this->network->link('a', 'b');
            $this->network->run();
            self::assertStringContainsString('Peer session to b resumed with 3 frames to replay', (string) file_get_contents($log));
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
        self::assertSame(['1', '2', '3', '4', '5'], $this->delivered);
        $lines = $second->deliveredFrames('a');
        self::assertSame(['peer_hello', 'peer_db_sync', 'peer_db_sync', 'peer_db_sync', 'peer_source_interest'],
            array_map(ScriptedPeerTransport::frameType(...), array_slice($lines, 0, 5)));
        $replayed = [];
        foreach ($lines as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerDbSyncDTO) {
                $replayed[] = $frame->signal->data->idString;
            }
        }
        self::assertSame(['3', '4', '5'], $replayed);
    }

    public function testAcceptorResumesAFullWindowAcrossTwoWriterCuts(): void
    {
        $this->network->within('a', fn () => $this->network->server('a')->announceSourceInterest(['orders'], [], 1));
        $first = $this->network->link('a', 'b', PeerSession::RESEND_LIMIT_BYTES * 2);
        $this->network->run();
        $sender = $this->session('a', 'b');
        $prefix = $sender->session->writtenThrough();
        $ids = $this->cutWithFullResendWindow($first, 'b');
        $last = $prefix + count($ids);
        self::assertSame($last, $sender->session->writtenThrough());
        self::assertSame($prefix, $sender->session->counters()->acknowledged);

        // Lose the replacement before B can acknowledge the replay.
        $second = $this->network->link('b', 'a');
        $second->cutAfterFirst('a', PeerWelcomeDTO::MESSAGE_TYPE);
        $this->network->run();
        self::assertTrue($second->isCut());
        self::assertNull($sender->session->endReason());
        self::assertNull($sender->link());
        self::assertSame($last + 1, $sender->session->counters()->sent);
        self::assertSame($last, $sender->session->writtenThrough());
        self::assertSame($prefix, $sender->session->counters()->acknowledged);
        self::assertSame([], $this->delivered);

        $third = $this->network->link('b', 'a', self::WINDOW_PART_BYTES);
        $this->network->run();
        self::assertSame($sender, $this->session('a', 'b'));
        self::assertFalse($third->isCut());
        self::assertSame($ids, $this->delivered);
        $this->assertWindowAndBootstrap($third, $prefix, count($ids), ['peer_source_interest', 'peer_source_interest']);
    }

    public function testDialerWithAFullResendWindowCanAnswerThePeerBootstrap(): void
    {
        $server = $this->network->server('a');
        $sink = $this->createStub(RtSyncSink::class);
        $answers = [];
        $sink->method('answerSourceInterest')->willReturnCallback(
            function (string $nodeId, array $added, int $number) use ($server, &$answers): void {
                $server->sendSourceInterestAnswered($nodeId, $number);
                $session = $this->session('a', 'b')->session;
                $answers[] = [$session->counters()->acknowledged, $session->writtenThrough(), $session->counters()->sent];
            },
        );
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $this->network->within('b', fn () => $this->network->server('b')->announceSourceInterest(['orders'], [], 1));
        $first = $this->network->link('a', 'b', PeerSession::RESEND_LIMIT_BYTES * 2);
        $this->network->run();
        $sender = $this->session('a', 'b');
        $prefix = $sender->session->writtenThrough();
        $ids = $this->cutWithFullResendWindow($first, 'b');
        $answers = [];
        $second = $this->network->link('a', 'b', self::WINDOW_PART_BYTES);
        $this->network->run();

        $last = $prefix + count($ids);
        self::assertSame([[$prefix, $last, $last + 1]], $answers);
        self::assertNull($sender->session->endReason());
        self::assertFalse($second->isCut());
        self::assertSame($ids, $this->delivered);
        $this->assertWindowAndBootstrap($second, $prefix, count($ids), ['peer_source_interest_answered']);
    }

    public function testOneReceiptReleasesMoreThanASocketOfWaitingFramesOnTheSameWriter(): void
    {
        $pipe = $this->network->link('a', 'b', PeerSession::RESEND_LIMIT_BYTES * 2);
        $this->network->run();
        $sender = $this->session('a', 'b')->session;
        $first = $sender->writtenThrough() + 1;
        $writer = $this->session('a', 'b')->link();
        $pipe->hold('a');
        $expected = [];
        $releaseBytes = $this->socketBufferLimit() * 2;
        for ($remaining = PeerSession::RESEND_LIMIT_BYTES; $remaining > 0; $remaining -= $size) {
            $id = (string)count($expected);
            $expected[] = $id;
            $size = min($id === '0' ? $releaseBytes : self::WINDOW_PART_BYTES, $remaining);
            $this->send($this->fact($id, str_repeat('x', $size - strlen($this->fact($id, '')->toJson()))));
            for ($part = 0; $part <= intdiv($size, $this->socketBufferLimit()); ++$part) {
                $writer->write();
            }
            self::assertFalse($writer->shouldClose());
            self::assertFalse($writer->hasPendingWrite());
        }
        $lastInWindow = $sender->writtenThrough();
        $waitingFrameBytes = intdiv($releaseBytes, $this->sessionFrameBudget() * 2);
        for ($remaining = $releaseBytes; $remaining > 0; $remaining -= $size) {
            $id = (string)count($expected);
            $expected[] = $id;
            $size = min($waitingFrameBytes, $remaining);
            $this->send($this->fact($id, str_repeat('y', $size - strlen($this->fact($id, '')->toJson()))));
        }
        self::assertSame($lastInWindow, $sender->writtenThrough());
        self::assertSame($first - 1, $sender->counters()->acknowledged);
        $pipe->release('a');
        $this->network->run();
        self::assertSame($writer, $this->session('a', 'b')->link());
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame([], $this->network->membership('b')->left);
        self::assertSame($expected, $this->delivered);
        $positions = $this->dbSyncPositions($pipe);
        self::assertSame($expected, array_column($positions, 0));
        $last = $first + count($expected) - 1;
        self::assertSame(range($first, $last), array_column($positions, 1));
        self::assertSame($last, $sender->counters()->acknowledged);
        $responses = array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('b'));
        $acks = array_filter($responses, static fn (PeerDTO $frame): bool => $frame instanceof PeerSessionAckDTO);
        self::assertContains($first, array_column($acks, 'acknowledged'));
        self::assertSame($last, end($acks)->acknowledged);
    }

    /** The numbered wire suffix crosses the FIFO cap while the raw payloads leave bootstrap room. */
    public function testReplayAcrossTheNativeBufferLimitDrainsBeforeBootstrap(): void
    {
        $this->network->within('a', fn () => $this->network->server('a')->announceSourceInterest(['orders'], [], 1));
        $frames = $this->sessionFrameBudget() * 4;
        $freeBytes = 2048;
        $first = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $sender = $this->session('a', 'b');
        $prefix = $sender->session->writtenThrough();
        $size = intdiv($this->socketBufferLimit() - $freeBytes, $frames);
        $expected = [];
        for ($i = 0; $i < $frames; ++$i) {
            $expected[] = (string)$i;
            $padding = $size - strlen($this->fact((string)$i, '')->toJson());
            $this->send($this->fact((string)$i, str_repeat('x', $padding)));
            if (($i + 1) % $this->sessionFrameBudget() === 0) {
                $sender->link()->write();
                $first->acceptorEnd()->read($this->socketBufferLimit());
            }
        }
        self::assertSame($prefix + $frames, $sender->session->writtenThrough());
        $first->cut();
        $this->network->run();
        self::assertSame([], $this->delivered);

        $this->network->addNode('c');
        $otherPipe = $this->network->link('a', 'c');
        $this->network->run();
        $other = $this->session('a', 'c')->link();
        $second = $this->network->link('b', 'a');
        foreach (['b', 'a', 'b', 'a'] as $node) {
            $this->network->within($node, $this->network->server($node)->onTick(...));
        }
        $writer = $sender->link();
        self::assertNotNull($writer);
        $other->sendFrame(new PeerPingDTO());
        $loop = new EventLoop();
        $seen = null;
        $receiver = array_find($this->network->server('b')->getClients(), fn (PeerLink $link) => $link->getSocket() === $second->dialerEnd());
        self::assertNotNull($receiver);
        $serve = function (string $node, PeerLink $link): void {
            $this->network->within($node, static function () use ($link): void {
                $link->read();
                $link->write();
            });
        };
        try {
            $writer->attachEventLoop($loop, fn () => $serve('a', $writer));
            $other->attachEventLoop($loop, function () use ($other, $sender, &$seen): void {
                $other->write();
                $seen = $sender->session->counters()->resent;
            });
            $loop->tick();
            self::assertGreaterThan(0, $seen);
            self::assertLessThan($frames, $seen, 'The second ready client must run before the whole suffix reaches the writer');
            self::assertTrue($writer->hasPendingWrite());
            self::assertFalse($loop->hasReadyWork(), 'A full pipe waits for native write readiness');
            $this->network->within('c', $this->network->server('c')->onTick(...));
            self::assertSame(PeerPingDTO::MESSAGE_TYPE, ScriptedPeerTransport::frameType(array_slice($otherPipe->deliveredFrames('a'), -1)[0]));
            $receiver->attachEventLoop($loop, fn () => $serve('b', $receiver));
            for ($turn = 0; $loop->hasReadyWork() && $turn < ScriptedPeerNetwork::MAX_ROUNDS; ++$turn) {
                $loop->tick();
            }
            self::assertSame($expected, $this->delivered);
            self::assertSame($sender->session->counters()->sent, $sender->session->counters()->acknowledged);
            self::assertFalse($loop->hasReadyWork());
        } finally {
            $receiver->detachEventLoop();
            $writer->detachEventLoop();
            $other->detachEventLoop();
            $loop->close();
        }
        $this->network->run();
        self::assertNull($sender->session->endReason());
        self::assertFalse($second->isCut());
        self::assertSame($expected, $this->delivered);
        $types = array_map(ScriptedPeerTransport::frameType(...), $second->deliveredFrames('a'));
        self::assertSame('peer_welcome', $types[0]);
        self::assertSame(array_fill(0, $frames, PeerDbSyncDTO::MESSAGE_TYPE), array_slice($types, 1, $frames));
        self::assertContains('peer_source_interest', array_slice($types, 1 + $frames));
        self::assertNotContains('peer_topic_snapshot', $types);
        self::assertSame($sender->session->writtenThrough(), $sender->session->counters()->acknowledged);
    }

    /**
     * A late receipt for frames a replay link has not sent yet moves the start of the next replay; the replaced link
     * writes nothing more, its link-bound data included.
     */
    public function testAReplacementResumesFromALateReceiptAndTheReplacedLinkWritesNothingMore(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        $prefix = $held->session->writtenThrough();
        $portion = $this->sessionFrameBudget();
        $ids = range(1, $portion * 3);
        foreach ($ids as $id) {
            $this->send($this->fact((string)$id));
        }
        for ($part = 0; $part < count($ids) && $held->link()->hasPendingWrite(); ++$part) {
            $held->link()->write();
            $first->acceptorEnd()->read($this->socketBufferLimit());
        }
        $first->cut();
        $this->network->run();
        $pipe = $this->network->link('b', 'a', $this->socketBufferLimit());
        [$writer] = array_values($this->network->server('a')->getClients());
        $held->attachTo($writer, $prefix);
        $rangeEnd = $writer->uploadOutboundPosition();
        $data = new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack(str_repeat('a', 32), 1, 0, RtSyncStreamStatus::Applied));
        $writer->sendFrame($data);
        $dataEnd = $writer->uploadOutboundPosition();
        $writer->write();
        $pipe->dialerEnd()->read($this->socketBufferLimit());
        self::assertFalse($writer->hasRemovedUploadThrough($rangeEnd));
        self::assertFalse($writer->hasRemovedUploadThrough($dataEnd));
        self::assertCount($portion, $pipe->deliveredFrames('a'));

        // The old reader accepted two portions. The replacement has physically sent just one of them.
        $held->session->receive(PeerSessionEnvelope::acknowledgement($prefix + $portion * 2));
        $latest = $this->network->link('b', 'a', $this->socketBufferLimit());
        $successor = array_values($this->network->server('a')->getClients())[1];
        $held->attachTo($successor, $prefix + $portion * 2);
        $writer->markReplaced(close: false);
        self::assertFalse($writer->hasPendingWrite());
        $writer->write();
        self::assertFalse($writer->shouldClose());
        self::assertSame('', $pipe->dialerEnd()->read($this->socketBufferLimit()));
        self::assertSame($successor, $held->link());
        self::assertNull($held->session->endReason());
        $successor->write();
        $latest->dialerEnd()->read($this->socketBufferLimit());
        $expected = [];
        foreach (array_slice($ids, $portion * 2) as $id) {
            $expected[] = PeerSessionWire::line(PeerSessionEnvelope::numbered(
                $prefix + $id, $held->session->receivedThrough(), $this->fact((string)$id)->toJson(),
            ));
        }
        self::assertSame($expected, $latest->deliveredFrames('a'));
        self::assertNotContains($data->toJson(), $latest->deliveredFrames('a'));
    }

    /** Frames both replaced links cut mid-line come again through the replacement, and the waiting turn stays on its queue. */
    public function testBothReplacedLinksAtAGapKeepTheirSessionAndTheWaitingTurnStaysOnItsQueue(): void
    {
        $old = $this->network->link('b', 'a', $this->socketBufferLimit() * 2);
        $this->network->run();
        $seen = [];
        $sink = $this->createStub(DbSyncSink::class);
        $sink->method('applyRemoteDbSync')->willReturnCallback(static function (string $node, string $type, SignalDTO $signal) use (&$seen): void {
            $seen[] = $signal->data->idString;
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerDbSyncSink($sink));
        $a = $this->session('a', 'b');
        $b = $this->session('b', 'a');
        $oldA = $a->link();
        $oldB = $b->link();
        $this->queuePartialPrefix('a', 'b');
        $this->queuePartialPrefix('b', 'a');
        $tail = new PeerClockProbeDTO('old-socket');
        $oldA->sendFrame($tail);
        $oldB->sendFrame($tail);

        $this->network->server('a')->setRtSyncStreamWake(static function (): void {});
        $oldA->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $sent = $a->session->counters()->sent;
        $this->send(new PeerPlacementQueryDTO('after-rt', 0, [$this->fact('after-rt')]));
        self::assertSame($sent, $a->session->counters()->sent, 'The placement turn waits on the session\'s RT stream');
        [$new, $dialer] = $this->replaceWithWelcomeHeld();
        self::assertSame($oldA, $a->link());
        self::assertNotSame($oldB, $b->link());

        $loop = new EventLoop();
        try {
            $oldB->attachEventLoop($loop, $oldB->write(...));
            $loop->tick();
            $loop->tick();
            self::assertTrue($oldB->isReplaced());
            self::assertFalse($oldB->shouldClose(), 'The side that switched first leaves the old link for the dialer to close');
            self::assertFalse($loop->hasReadyWork(), 'The replaced link dropped its staged tail');
        } finally {
            $oldB->detachEventLoop();
            $loop->close();
        }
        $this->readPrefix('a', $oldA);
        self::assertSame([], $seen, 'The rest of the cut line never left the replaced link');
        self::assertSame([], $this->delivered);
        $new->release('b');
        $this->network->within('a', $dialer->read(...));
        self::assertSame($dialer, $a->link());
        $this->network->within('a', fn () => $dialer->rtSyncStream()->pump(new RtWorkBudget()));
        $this->network->run();

        self::assertTrue($old->isCut());
        self::assertFalse($new->isCut());
        self::assertSame(['b-prefix', 'b-missing'], $seen);
        self::assertSame(['a-prefix', 'a-missing', 'after-rt'], $this->delivered);
        $types = array_map(ScriptedPeerTransport::frameType(...), $new->deliveredFrames('a'));
        $part = array_search(PeerRtSyncStreamDTO::MESSAGE_TYPE, $types, true);
        self::assertIsInt($part);
        self::assertSame([PeerRtSyncStreamDTO::MESSAGE_TYPE, PeerDbSyncDTO::MESSAGE_TYPE, PeerPlacementQueryDTO::MESSAGE_TYPE],
            array_slice($types, $part, 3));
        foreach (['a' => 'b', 'b' => 'a'] as $node => $peer) {
            $held = $this->session($node, $peer);
            self::assertSame($node === 'a' ? $a : $b, $held);
            self::assertSame($a->id, $held->id);
            self::assertSame([], $this->network->membership($node)->left);
            self::assertSame($held->session->writtenThrough(), $held->session->counters()->acknowledged);
            self::assertNotContains($tail->toJson(), $old->deliveredFrames($node));
            self::assertNotContains($tail->toJson(), $new->deliveredFrames($node));
            self::assertSame([], $this->dbSyncPositions($old, $node));
            self::assertSame($node === 'a' ? ['a-prefix', 'a-missing', 'after-rt'] : ['b-prefix', 'b-missing'],
                array_column($this->dbSyncPositions($new, $node), 0));
        }
    }

    /** A release the replaced link refuses leaves its grant to that link's close, which is no departure on either side. */
    public function testAReleaseRefusedByTheReplacedLinkSettlesTheGrantOnItsClose(): void
    {
        $old = $this->network->link('b', 'a', $this->socketBufferLimit() * 2);
        $this->network->run();
        $source = new UploadMemoryMaster('b');
        $receiver = new UploadMemoryMaster('a');
        $this->network->server('b')->setUploadMemoryMaster($source);
        $this->network->server('a')->setUploadMemoryMaster($receiver);
        $source->setTestLimit(8);
        $receiver->setTestLimit(8);
        $worker = $this->createStub(WorkerClient::class);
        $worker->method('isRegistered')->willReturn(true);
        $receipts = [];
        $sink = $this->createStub(AgentSignalSink::class);
        $sink->method('deliverSignalToAgent')->willReturnCallback(
            static function (string $type, ?string $index, SignalDTO $signal) use ($receiver, $worker, &$receipts): void {
                $receipts[] = $receiver->assignUploadFrame($signal->data, $worker);
            },
        );
        $this->network->within('a', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $deliver = fn ($delivery, SignalDTO $signal) => $this->network->server('b')->sendSignalToNode('a', 'probe', null, $signal);
        $source->enqueueTest('a', 'probe', null, 3, $deliver);
        $this->network->run();
        $this->network->within('b', $source->afterDispatch(...));
        $this->network->run();
        self::assertCount(1, $receipts);
        self::assertIsString($receipts[0]);
        $source->enqueueTest('a', 'probe', null, 5, $deliver);
        $this->network->run();
        self::assertSame(8, $receiver->inspect()['usedBytes']);
        $granted = PeerDTO::fromWire(array_slice($old->deliveredFrames('a'), -1)[0]);
        self::assertInstanceOf(PeerUploadGrantedDTO::class, $granted);
        self::assertSame(5, $granted->bytes);

        $oldA = $this->session('a', 'b')->link();
        $oldB = $this->session('b', 'a')->link();
        $before = count($old->deliveredFrames('b'));
        $session = $this->session('b', 'a')->session;
        $first = $session->writtenThrough() + 1;
        $ack = $session->receivedThrough();
        $prefix = $this->queuePartialPrefix('b', 'a');
        [$new, $dialer] = $this->replaceWithWelcomeHeld();
        self::assertTrue($oldB->isReplaced());
        self::assertFalse($oldB->hasPendingWrite(), 'The replaced link drops the rest of its cut line');
        $this->readPrefix('a', $oldA);
        self::assertSame([], array_slice($old->deliveredFrames('b'), $before));

        $end = $oldB->uploadOutboundPosition();
        $this->network->within('b', $source->afterDispatch(...));
        $this->network->within('b', $source->afterDispatch(...));
        self::assertSame($end, $oldB->uploadOutboundPosition(), 'The replaced link takes no release');
        self::assertFalse($oldB->hasPendingWrite());
        self::assertSame(8, $receiver->inspect()['usedBytes']);
        self::assertFalse($oldB->shouldClose());

        $new->release('b');
        $this->network->within('a', $dialer->read(...));
        $this->network->run();
        self::assertTrue($old->isCut());
        self::assertSame([], array_slice($old->deliveredFrames('b'), $before));
        self::assertSame([
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first, $ack, $prefix->toJson())),
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first + 1, $ack, $this->fact('b-missing', origin: 'b')->toJson())),
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first + 2, $ack, (new PeerSourceInterestDTO('b', [], [], 0))->toJson())),
            (new PeerSessionAckDTO($ack))->toJson(),
            (new PeerSessionAckDTO($ack + 1))->toJson(),
            (new PeerProtectedModeNodeReportDTO(null, null, null, null, null))->toJson(),
        ], array_slice($new->deliveredFrames('b'), 1));
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame([], $this->network->membership('b')->left);
        $oldA->close();
        $oldB->close();
        $this->network->within('b', $source->afterDispatch(...));
        self::assertSame(0, $source->inspect()['usedBytes']);
        self::assertSame(3, $receiver->inspect()['usedBytes']);
        $receiver->onUploadConsumed($worker, [...$receipts, ...$receipts]);
        self::assertSame(0, $receiver->inspect()['usedBytes']);
    }

    /** @param bool $combined Whether the same database fact and query enter in a single addressed turn */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLargeFactWithAnOrdinaryQueryKeepsItsWriter(bool $combined): void
    {
        $limit = $this->socketBufferLimit();
        $pipe = $this->network->link('a', 'b', $limit);
        $this->network->run();
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $first = $held->session->writtenThrough() + 1;
        $ack = $held->session->receivedThrough();
        $offset = count($pipe->deliveredFrames('a'));
        $fact = $this->fact('large', str_repeat('x', $limit));
        $query = new PeerPlacementQueryDTO('after-fact', 1, $combined ? [$fact] : []);
        if (!$combined) {
            $this->send($fact);
        }
        $this->send($query);
        $this->network->run();
        self::assertSame($writer, $held->link());
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame(['large'], $this->delivered);
        self::assertSame([
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first, $ack, $fact->toJson())),
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first + 1, $ack, $query->toJson())),
        ], array_slice($pipe->deliveredFrames('a'), $offset, 2));
        self::assertSame($first + 1, $held->session->counters()->acknowledged);
    }

    /**
     * @param int $extra Ordinary bytes beyond the inclusive native cap
     * @param bool $mixed Whether an unnumbered ping shares the ordered reservation
     */
    #[TestWith([0, false])]
    #[TestWith([1, false])]
    #[TestWith([0, true])]
    #[TestWith([1, true])]
    public function testOrdinaryNeighborsOfALargeFactRetainTheirCap(int $extra, bool $mixed): void
    {
        $limit = $this->socketBufferLimit();
        $this->network->link('a', 'b', $limit);
        $this->network->run();
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $prefix = [$this->fact('large', str_repeat('x', $limit))];
        $ping = new PeerPingDTO('inside');
        if ($mixed) {
            $prefix[] = $ping;
        }
        $query = new PeerPlacementQueryDTO('mixed', 1, $prefix);
        $ordinary = strlen(PeerSessionWire::line(PeerSessionEnvelope::numbered(
            $held->session->writtenThrough() + 2, $held->session->receivedThrough(), $query->toJson(),
        ))) + 1;
        $this->send($query);
        $empty = new PeerPingDTO('');
        $padding = $limit - $ordinary - strlen($empty->toJson()) - 1 - ($mixed ? strlen($ping->toJson()) + 1 : 0);
        $writer->sendFrame(new PeerPingDTO(str_repeat('p', $padding + $extra)));
        $writer->write();
        self::assertSame($extra > 0, $writer->shouldClose());
    }

    public function testAnOrderedBatchOfOrdinaryFramesStillHitsTheNativeCap(): void
    {
        $limit = $this->socketBufferLimit();
        $pipe = $this->network->link('a', 'b', $limit);
        $this->network->run();
        $writer = $this->session('a', 'b')->link();
        $offset = count($pipe->deliveredFrames('a'));
        $count = $this->sessionFrameBudget() * 2;
        $fact = $this->fact('ordinary', str_repeat('x', intdiv($limit, $count)));
        $this->send(new PeerPlacementQueryDTO('ordinary-query', 1, array_fill(0, $count, $fact)));
        $writer->write();
        self::assertTrue($writer->shouldClose());
        self::assertCount($offset, $pipe->deliveredFrames('a'));
    }

    /** A donor's late receipt frees the session while the replacement still owes every replay byte. */
    public function testMaximumPayloadReplayKeepsItsFifoSpanAcrossPartialWrites(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $sender = $this->session('a', 'b');
        $prefix = $sender->session->writtenThrough();
        $size = PeerSession::RESEND_LIMIT_BYTES;
        $socketLimit = $this->socketBufferLimit();
        $padding = $size - strlen($this->fact('full', '')->toJson());
        $this->send($this->fact('full', str_repeat('x', $padding)));
        $first->cut();
        $this->network->run();

        // Drive the welcome and attach directly to isolate the native FIFO from the server's bootstrap sends.
        $pipe = $this->network->link('b', 'a', $socketLimit + 1);
        [$writer] = array_values($this->network->server('a')->getClients());
        $welcome = new PeerWelcomeDTO(PeerProtocol::VERSION, 'a', 'Node a', NodeRole::Master, [], PeerTestMarkers::onWire(),
            PeerTestStart::SAME, true, session: PeerTestSession::fresh())->toJson();
        $writer->sendEncodedFrame($welcome);
        $sender->attachTo($writer, $prefix);
        $end = $writer->uploadOutboundPosition();
        $sender->session->receive(PeerSessionEnvelope::acknowledgement($prefix + 1));
        self::assertFalse($writer->hasRemovedUploadThrough($end));
        $writer->write();
        self::assertSame($welcome . "\n", $pipe->dialerEnd()->read($socketLimit + 1));
        $template = PeerSessionWire::line(PeerSessionEnvelope::numbered(
            $prefix + 1, $sender->session->receivedThrough(), $this->fact('full', '@')->toJson(),
        ));
        [$head, $tail] = explode('@', $template);
        $remaining = strlen($head) + $padding + strlen($tail) + 1;
        while ($remaining > 0) {
            $writer->write();
            $part = min($remaining, $socketLimit);
            self::assertSame($part, strlen($pipe->dialerEnd()->read($socketLimit + 1)));
            $remaining -= $part;
            self::assertTrue($writer->hasRemovedUploadThrough($end - $remaining));
            self::assertFalse($writer->hasRemovedUploadThrough($end - $remaining + 1));
            self::assertSame($remaining === 0, $writer->hasRemovedUploadThrough($end));
            self::assertSame($remaining > 0, $writer->hasPendingWrite());
        }
        self::assertFalse($writer->shouldClose());
        $lines = $pipe->deliveredFrames('a');
        self::assertCount(2, $lines);
        self::assertSame($welcome, $lines[0]);
        self::assertTrue(str_starts_with($lines[1], $head));
        self::assertSame($padding, strspn($lines[1], 'x', strlen($head)));
        self::assertSame($tail, substr($lines[1], strlen($head) + $padding));

        // Once the replay is gone this same link accepts the ordinary cap exactly, including the delimiter.
        $writer->sendEncodedFrame(str_repeat(' ', $socketLimit - 1));
        $writer->write();
        self::assertFalse($writer->shouldClose());
        self::assertSame($socketLimit, strlen($pipe->dialerEnd()->read($socketLimit + 1)));
        $writer->sendEncodedFrame(str_repeat(' ', $socketLimit));
        $writer->write();
        self::assertTrue($writer->shouldClose());
    }

    /**
     * @param bool $silence Whether the closing writer reached its own silence deadline
     * @param bool $replace Whether the route passes to a successor
     * @param bool $nested Whether the upload interruption itself activates that successor
     */
    #[TestWith([false, false, false])]
    #[TestWith([true, false, false])]
    #[TestWith([false, true, false])]
    #[TestWith([false, true, true])]
    #[TestWith([true, true, true])]
    #[TestWith([true, true, false])]
    public function testUploadCloseFailureStillSettlesTheExactWriter(bool $silence, bool $replace, bool $nested): void
    {
        $first = $this->network->link('b', 'a');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $closing = $held->link();
        $master = new UploadMemoryMaster('local');
        $server->setUploadMemoryMaster($master);
        Closure::bind(function () use ($closing): void {
            $request = new UploadCreditRequestSignalData('browser', 'file', 1);
            $this->demands['browser']['file'] = new UploadMemoryCreditDemand($request);
            $this->remoteUploads['browser']['file'] = new UploadMemoryRemoteUpload($this->pool, $this->peer($closing), 'browser', 'file', 1, true);
        }, $master, UploadMemoryMaster::class)();
        if ($replace && !$nested) {
            $first->hold('a');
            $first->hold('b');
            [$replacement, $dialer] = $this->replaceWithWelcomeHeld();
            $replacement->release('b');
            $this->network->within('a', $dialer->read(...));
            self::assertNotSame($closing, $held->link());
            self::assertTrue($closing->isReplaced());
            self::assertTrue($closing->shouldClose(), 'The dialer of the winner closes the replaced link');
        }
        if ($silence && $nested) {
            $this->send($this->fact('old'));
        }
        if ($silence) {
            Closure::bind(function (): void {
                $this->lastHeardAt -= $this->linkTimeoutSec;
                $this->onTick();
            }, $closing, PeerLink::class)();
        }
        $failure = new PeerTransportException('Upload cancellation refused');
        $router = $this->createStub(SignalRouter::class);
        $router->method('queueSignal')->willReturnCallback(function () use ($nested, $failure): never {
            if ($nested) {
                $this->network->link('a', 'b');
                $this->network->run();
            }
            throw $failure;
        });
        $departure = new PeerTransportException('Departure observer refused');
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('noteNodeUnreachable')->willThrowException($departure);
        $reported = [];
        $reports = $this->createStub(ContainedFailureSink::class);
        $reports->method('reportContainedFailure')->willReturnCallback(static function (ContainedFailure $report) use (&$reported): void {
            $reported[] = $report->failure;
        });
        $server->setContainedFailureSink($reports);
        $ended = $silence && (!$replace || $nested);
        try {
            $this->network->within('a', static function () use ($closing, $router, $sink): void {
                Hilos::$cluster->registerRtSyncSink($sink);
                Hilos::$sr = $router;
                $closing->close();
            });
            self::fail('The close owner must receive the first failure');
        } catch (PeerTransportException $raised) {
            // A writer's silence ends the session, and the node departs, before the link settles its uploads. The
            // departure is the session owner's: its failure is reported, and the close owner receives its own.
            self::assertSame($failure, $raised);
            self::assertSame($ended ? [$departure] : [], $reported);
        } finally {
            $healthy = $this->createStub(RtSyncSink::class);
            $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($healthy));
        }
        $closing->close();
        self::assertSame($ended ? ['b'] : [], $this->network->membership('a')->left);
        self::assertSame($replace, $server->hasActiveLinkToNode('b'));
        self::assertSame($ended ? PeerSessionEndReason::Silence : null, $held->session->endReason());
        if ($ended && $replace) {
            self::assertNull($held->link());
            $successor = $this->session('a', 'b');
            self::assertNotSame($held->id, $successor->id);
            self::assertSame($successor->id, $this->session('b', 'a')->id);
            self::assertSame($successor->link(), $server->uploadLinkToNode('b'));
            $this->send($this->fact('fresh'));
            $this->network->run();
            self::assertSame(['fresh'], $this->delivered);
            return;
        }
        self::assertSame($ended ? null : $held->id, $server->sessionClaimFor('b')?->id);
        if ($replace) {
            self::assertSame($held->link(), $server->uploadLinkToNode('b'));
        } elseif (!$silence) {
            self::assertNull($held->link());
        }
    }

    /**
     * The accepting node switches on the hello and stops reading the old link there, so the receive position its
     * welcome offers is final: a frame written on the old link before the welcome reaches the dialer is not taken
     * from it, and comes once, in order, on the new link.
     */
    public function testAFrameWrittenOnTheOldLinkBeforeTheWelcomeArrivesOnceOnTheNewOne(): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $this->send($this->fact('1'));
        $this->network->run();
        $receiver = $this->session('b', 'a');
        $prefix = $receiver->session->receivedThrough();
        $duplicates = $receiver->session->counters()->duplicatesDropped;

        $second = $this->network->link('a', 'b');
        $second->hold('b');
        $this->network->run();
        self::assertSame($second->acceptorEnd(), $receiver->link()?->getSocket());
        $this->send($this->fact('2'));
        $this->network->run();
        self::assertSame(['1'], $this->delivered);

        $second->release('b');
        $this->network->run();
        $welcome = PeerDTO::fromWire($second->deliveredFrames('b')[0]);
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);
        self::assertSame($receiver->id, $welcome->session->id);
        self::assertSame($prefix, $welcome->session->receivedThrough);
        self::assertSame([['2', $prefix + 1]], $this->dbSyncPositions($second));
        self::assertSame($duplicates, $receiver->session->counters()->duplicatesDropped);
        self::assertSame(['1', '2'], $this->delivered);
    }

    /** @param bool $cleanupFirst Whether the cleanup ticket precedes the returning client's hello */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testResumingAReadyStopIndexSharesTheCleanupPortion(bool $cleanupFirst): void
    {
        $first = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $node = $this->session('a', 'b');
        $session = $node->session;
        $first->hold('b');
        $this->send($this->fact('confirmed', str_repeat('x', intdiv(PeerSession::RESEND_LIMIT_BYTES, PeerCleanup::STEPS_PER_TURN))));
        $this->network->run();
        $last = $session->writtenThrough();
        self::assertSame($last, $this->session('b', 'a')->session->receivedThrough());
        self::assertSame($last - 1, $session->counters()->acknowledged);
        $old = WeakReference::create(new ReflectionProperty($session, 'outstanding')->getValue($session));
        $first->cut();
        $this->network->run();

        $server = $this->network->server('a');
        $cleanup = new ReflectionProperty($server, 'peerCleanup')->getValue($server);
        $expected = [];
        $leader = $this->prepareOfflineStops($node, $cleanup, $old->get()->bytes, $expected);
        $loop = new EventLoop();
        $cleanup->bind($loop);
        try {
            while ($loop->hasReadyWork()) {
                $loop->tick();
            }
            self::assertTrue(new ReflectionProperty($leader, 'rejoinStopOrders')->getValue($leader)['b']->isCurrent());
            new ReflectionProperty($server, 'placement')->setValue($server, $leader);
            $second = $this->network->link('b', 'a', $this->socketBufferLimit());
            $this->network->within('b', $this->network->server('b')->onTick(...));
            self::assertNull($node->link());
            $candidate = array_values($server->getClients())[0];
            $steps = 0;
            $work = static function () use (&$steps): bool {
                return ++$steps < PeerCleanup::STEPS_PER_TURN + 1;
            };
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            if ($cleanupFirst) {
                $server->continuePeerCleanup($work);
            }
            $this->bindPeerClient($loop, 'a', $candidate);
            if (!$cleanupFirst) {
                $server->continuePeerCleanup($work);
            }
            $seen = null;
            $loop->createReadyWork(static function () use (&$seen, &$steps, $old): void {
                $seen = [$steps, $old->get() === null];
            })->markReady();
            $this->network->within('a', $loop->tick(...));
            self::assertSame($candidate, $node->link());
            self::assertSame($last, $session->counters()->acknowledged);
            self::assertNotEmpty($expected);
            self::assertSame($cleanupFirst ? [PeerCleanup::STEPS_PER_TURN, false] : [0, true], $seen);
            for ($i = 0; $i < ScriptedPeerNetwork::MAX_ROUNDS && $cleanup->hasPending(); ++$i) {
                self::assertTrue($loop->hasReadyWork());
                $this->network->within('a', $loop->tick(...));
            }
            self::assertFalse($cleanup->hasPending());
            self::assertSame(PeerCleanup::STEPS_PER_TURN + 1, $steps);
            self::assertNull($old->get());
            $candidate->detachEventLoop();
            $server->detachEventLoop();
            $this->network->run();
            $lines = $second->deliveredFrames('a');
            $start = array_search($expected[0], $lines, true);
            self::assertIsInt($start);
            self::assertSame($expected, array_slice($lines, $start, count($expected)));
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testNestedManualSocketTickSpendsTheRemainderAfterReuse(): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $cleanup = new ReflectionProperty($server, 'peerCleanup')->getValue($server);
        $leaf = PeerPayloadSpan::single('last');
        $old = WeakReference::create($leaf);
        $cleanup->retire($leaf);
        unset($leaf);
        $steps = 0;
        $server->continuePeerCleanup(static function () use (&$steps): bool {
            return ++$steps <= PeerCleanup::STEPS_PER_TURN;
        });
        $sink = $this->createStub(DbSyncSink::class);
        $nestedSteps = null;
        $sink->method('applyRemoteDbSync')->willReturnCallback(static function () use ($server, $cleanup, $old, &$steps, &$nestedSteps): void {
            $cleanup->reuse(4, PeerCleanup::STEPS_PER_TURN);
            self::assertNull($old->get());
            $server->onTick();
            $nestedSteps = $steps;
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerDbSyncSink($sink));
        $this->network->within('b', function (): void {
            $this->network->server('b')->sendToNode('a', $this->fact('nested', origin: 'b'));
            $this->session('b', 'a')->link()->write();
        });
        $this->network->within('a', $server->onTick(...));
        self::assertSame(PeerCleanup::STEPS_PER_TURN - 1, $nestedSteps);
        self::assertSame($nestedSteps, $steps);
        $this->network->within('a', $server->onTick(...));
        self::assertSame(PeerCleanup::STEPS_PER_TURN + 1, $steps);
        self::assertFalse($cleanup->hasPending());
    }

    public function testFullReceiptsReleasePreviousPacketsOnOrdinaryReadyTickets(): void
    {
        $pipe = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $server = $this->network->server('a');
        $node = $this->session('a', 'b');
        $writer = $node->link();
        $cleanup = new ReflectionProperty($server, 'peerCleanup')->getValue($server);
        $debt = new ReflectionProperty($cleanup, 'retiredBytes');
        $outstanding = new ReflectionProperty($node->session, 'outstanding');
        $leaves = [];
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $this->bindPeerClient($loop, 'a', $writer);
            for ($batch = 0; $batch < 5; ++$batch) {
                $last = $node->session->counters()->sent + 2;
                $stop = new PeerStopAgentDTO('reader', (string)$batch, 1, "stop-{$batch}");
                $query = new PeerPlacementQueryDTO("batch-{$batch}", 1, [$stop, new PeerPingDTO('middle')]);
                $this->send($query);
                $block = $outstanding->getValue($node->session);
                self::assertNull($block->left);
                $current = WeakReference::create($block);
                $bytes = $block->bytes;
                unset($block);
                $this->network->within('a', $loop->tick(...));
                $this->network->within('b', $this->network->server('b')->onTick(...));
                $this->network->within('a', $loop->tick(...));
                self::assertSame($last, $node->session->counters()->acknowledged);
                self::assertNull($outstanding->getValue($node->session));
                self::assertSame($bytes, $debt->getValue($cleanup));
                self::assertNotNull($current->get());
                self::assertSame([], array_filter($leaves, static fn (WeakReference $leaf) => $leaf->get() !== null));
                $leaves[] = $current;
            }
            $this->network->within('a', $loop->tick(...));
            self::assertSame(0, $debt->getValue($cleanup));
            self::assertNull($current->get());
            self::assertFalse($cleanup->hasPending());
            self::assertFalse($pipe->isCut());
        } finally {
            $writer->detachEventLoop();
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testFullMixedReceiptsRetireEachNumberedLeafOnce(): void
    {
        $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $server = $this->network->server('a');
        $node = $this->session('a', 'b');
        $cleanup = new ReflectionProperty($server, 'peerCleanup')->getValue($server);
        $cleanup->advance();
        $debt = new ReflectionProperty($cleanup, 'retiredBytes');
        $outstanding = new ReflectionProperty($node->session, 'outstanding');
        $size = intdiv(PeerSession::RESEND_LIMIT_BYTES, PeerCleanup::STEPS_PER_TURN);
        $previous = null;
        for ($batch = 0; $batch < 4; ++$batch) {
            $seq = $node->session->writtenThrough();
            $stop = new PeerStopAgentDTO('reader', (string)$batch, 1, str_repeat('x', $size));
            $query = new PeerPlacementQueryDTO((string)$batch, 1, [$stop, new PeerPingDTO('middle')]);
            $node->link()->sendFrame($query);
            $node->link()->write();
            self::assertSame($seq + 2, $node->session->writtenThrough());
            $leaf = WeakReference::create($outstanding->getValue($node->session));
            $node->session->receive(PeerSessionEnvelope::acknowledgement($seq + 2));
            self::assertSame($seq + 2, $node->session->counters()->acknowledged);
            self::assertSame($leaf->get()->bytes, $debt->getValue($cleanup));
            self::assertNull($previous?->get());
            $previous = $leaf;
        }
    }

    /**
     * A mixed turn both old links still hold when they are replaced comes through the replacement by its numbered
     * frames; its ping belongs to the replaced link and is lost with it.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testMixedTurnHeldByAReplacedLinkComesThroughTheReplacementWithoutItsPing(bool $partial): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $expected = [];
        $pings = [];
        foreach (['a' => 'b', 'b' => 'a'] as $node => $peer) {
            $held = $this->session($node, $peer);
            $seq = $held->session->writtenThrough();
            $ack = $held->session->receivedThrough();
            $stop = new PeerStopAgentDTO('reader', $node, 1, $node);
            $ping = new PeerPingDTO($node);
            $query = new PeerPlacementQueryDTO($node, 1, [$stop, $ping]);
            if ($partial) {
                for ($i = 0; $i < $this->sessionFrameBudget() - 2; ++$i) {
                    $held->link()->sendFrame(new PeerPingDTO('before'));
                }
            }
            $expected[$node] = [
                PeerSessionWire::line(PeerSessionEnvelope::numbered($seq + 1, $ack, $stop->toJson())),
                PeerSessionWire::line(PeerSessionEnvelope::numbered($seq + 2, $ack, $query->toJson())),
            ];
            $pings[$node] = $ping->toJson();
            $held->link()->sendFrame($query);
            self::assertSame($seq + ($partial ? 1 : 2), $held->session->writtenThrough());
        }
        [$replacement, $dialer] = $this->replaceWithWelcomeHeld();
        $replacement->release('b');
        $this->network->within('a', $dialer->read(...));
        $this->network->run();
        foreach ($expected as $node => $lines) {
            $wire = $replacement->deliveredFrames($node);
            $first = array_search($lines[0], $wire, true);
            self::assertIsInt($first);
            self::assertSame($lines, array_slice($wire, $first, count($lines)));
            self::assertNotContains($pings[$node], $replacement->deliveredFrames($node));
            self::assertNotContains($pings[$node], $pipe->deliveredFrames($node));
        }
    }

    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true, true], 'session end encounters an entropy refusal after the writer fails')]
    public function testNestedAttachmentDuringOverflowKeepsBothExistingBindings(bool $retire, bool $throws, bool $endLacksEntropy = false): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $writer = $this->session('a', 'b')->link();
        $other = $this->session('b', 'a');
        $candidate = $other->link();
        $fatal = $endLacksEntropy ? new RandomException('Entropy unavailable at session end') : null;
        $ends = 0;
        $remainder = null;
        $node = new PeerNodeSession($this->network->server('a'), 'b', 'overflow', 'start',
            static function (PeerNodeSession $ended, PeerSessionEndReason $reason, PeerSessionRemainder $left) use (
                &$ends, &$remainder, $fatal,
            ): void {
                ++$ends;
                self::assertSame(PeerSessionEndReason::ResendBufferFull, $reason);
                $remainder = $left;
                if ($fatal !== null) {
                    throw $fatal;
                }
            });
        $node->attachTo($writer, 0);
        $large = str_repeat('x', PeerSession::RESEND_LIMIT_BYTES);
        $batch = PeerPayloadSpan::block([$large, $large, '!'], strlen($large) * 2 + 1);
        $failure = new RuntimeException('writer failed after handoff');
        try {
            $node->session->sendSpan($batch, static function () use ($node, $writer, $candidate, $other, $failure, $retire, $throws): void {
                $node->session->takeNext(1, 0);
                $node->attachTo($candidate, 1);
                self::assertSame($writer, $node->link());
                self::assertSame($candidate, $other->boundLink());
                if ($retire) {
                    $node->retire();
                }
                if ($throws) {
                    throw $failure;
                }
            });
            self::assertFalse($throws);
        } catch (RandomException $raised) {
            self::assertSame($fatal, $raised);
        } catch (RuntimeException $raised) {
            self::assertNull($fatal, 'An ordinary writer failure cannot mask the refusal from the ending session');
            self::assertTrue($throws);
            self::assertSame($failure, $raised);
        }
        self::assertSame(1, $ends);
        $node->session->end(PeerSessionEndReason::PeerEnded);
        self::assertSame(1, $ends);
        self::assertSame([0, 1, 3], [$remainder->acknowledged, $remainder->writtenThrough, $remainder->lastSequence]);
        self::assertSame('!', $remainder->take()[2]->payload);
    }

    #[TestWith(['a', 'b'])]
    #[TestWith(['b', 'a'])]
    public function testFailedResumeTimerLeavesOldWriterAndReader(string $node, string $peer): void
    {
        $first = $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session($node, $peer);
        $old = $held->link();
        $oldReader = $this->session($peer, $node)->link();
        $server = $this->network->server($node);
        $second = $this->network->link('a', 'b');
        [, $dialer] = array_values($this->network->server('a')->getClients());
        [, $acceptor] = array_values($this->network->server('b')->getClients());
        // The candidate activates on its next read: the acceptor reads the hello, the dialer the welcome.
        $dialer->write();
        if ($node === 'a') {
            $this->network->within('b', $acceptor->read(...));
            $acceptor->write();
        }
        $candidate = $node === 'a' ? $dialer : $acceptor;
        $reported = [];
        $sink = $this->createStub(ContainedFailureSink::class);
        $sink->method('reportContainedFailure')->willReturnCallback(static function (ContainedFailure $report) use (&$reported): void {
            $reported[] = $report->failure;
        });
        $server->setContainedFailureSink($sink);
        $loop = new EventLoop();
        try {
            $candidate->attachEventLoop($loop, $candidate->read(...));
            // Only activation uses the ping interval. The candidate's silence deadline remains armable.
            new ReflectionProperty($candidate, 'keepaliveIntervalSec')->setValue($candidate, -INF);
            $this->network->within($node, $server->onTick(...));
            self::assertCount(1, $reported);
            self::assertInstanceOf(EventLoopException::class, $reported[0]);
            self::assertSame('A timer needs a finite deadline and an open handle.', $reported[0]->getMessage());
            self::assertNull($candidate->getSocket());
            self::assertTrue($second->isCut());
            self::assertSame($old, $server->uploadLinkToNode($peer));
            self::assertSame($old, $held->link());
            self::assertFalse($old->isReplaced());
            $seq = $held->session->writtenThrough() + 1;
            $stop = new PeerStopAgentDTO('reader', $node, 1, 'after-resume');
            $this->network->within($node, fn () => $server->sendToNode($peer, $stop));
            $old->write();
            $this->network->within($peer, $oldReader->read(...));
            $wire = PeerSessionWire::line(PeerSessionEnvelope::numbered($seq, $held->session->receivedThrough(), $stop->toJson()));
            self::assertContains($wire, $first->deliveredFrames($node));
        } finally {
            $candidate->detachEventLoop();
            $loop->close();
        }
    }

    public function testPreferredLinkTakesOverTheWriterWithFramesInFlight(): void
    {
        $first = $this->network->link('b', 'a');
        $this->network->run();
        $this->send($this->fact('1'));
        $this->network->run();
        $sender = $this->session('a', 'b');
        $sessionId = $sender->id;
        $donor = $sender->link();
        self::assertSame($first->endFor('a'), $donor->getSocket());
        $prefix = $sender->session->counters()->acknowledged;
        $first->hold('a');
        $this->send($this->fact('2'));
        $this->send($this->fact('3'));
        $this->network->run();
        self::assertSame($prefix + 2, $sender->session->writtenThrough());

        // Hold the old link both ways until the replacement owns the writer.
        $first->hold('b');
        $second = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($second->endFor('a'), $sender->link()?->getSocket());
        self::assertTrue($donor->isReplaced());
        self::assertSame(['1', '2', '3'], $this->delivered, 'The replacement repeats what the old link still held in flight');
        $next = $sender->session->writtenThrough() + 1;
        $frame = $this->fact('from-donor');
        $this->network->within('a', fn () => $donor->sendPackedFrame($frame, $frame->toJson()));
        self::assertSame(['1', '2', '3'], $this->delivered);
        // An unnumbered frame is bound to the connection it was sent on: the replaced one refuses it.
        $probe = new PeerClockProbeDTO('from-donor');
        self::assertSame(PeerSendAdmission::Refused,
            $this->network->within('a', fn () => $donor->sendPackedFrame($probe, $probe->toJson())));
        $first->release('b');
        $this->network->run();
        self::assertTrue($first->isCut());
        self::assertFalse($second->isCut());
        self::assertSame($sessionId, $this->network->server('a')->sessionClaimFor('b')->id);
        self::assertSame($sessionId, $this->network->server('b')->sessionClaimFor('a')->id);
        self::assertSame([['1', $prefix]], $this->dbSyncPositions($first));
        self::assertSame([['2', $prefix + 1], ['3', $prefix + 2], ['from-donor', $next]], $this->dbSyncPositions($second));
        self::assertSame(['1', '2', '3', 'from-donor'], $this->delivered);
        self::assertNotContains($probe->toJson(), $first->deliveredFrames('a'));
        self::assertNotContains($probe->toJson(), $second->deliveredFrames('a'));

        $this->send($this->fact('4'));
        $this->network->run();
        self::assertSame(['1', '2', '3', 'from-donor', '4'], $this->delivered);
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame([], $this->network->membership('b')->left);
    }

    /** @param list<string> $remaining Current socket set at the winning link's handover */
    #[TestWith([[]])]
    #[TestWith([['remaining-tab']])]
    public function testTheWinningLinkRepeatsTheCurrentSocketSetAfterTheHandshake(array $remaining): void
    {
        $sender = $this->network->server('a');
        $receiver = $this->network->server('b');
        $local = new ClusterClientLocation('a');
        $remote = new ClusterClientLocation('b');
        $local->diffLocal(['original-tab']);
        $this->network->within('a', function () use ($sender, $local): void {
            Hilos::$cluster->registerClientConnections($local);
            $sink = $this->createStub(ClientSignalSink::class);
            $sink->method('handOverConnections')->willReturnCallback(
                static fn (string $target) => $sender->sendConnectionsSnapshotToNode($target, $local->announcedLocalKeys()),
            );
            Hilos::$cluster->registerClientSignalSink($sink);
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientConnections($remote));

        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[1]));
        $worker = new WorkerClient($pair[0], $this->createStub(AgentManagerDaemon::class), $this->createStub(WorkerServer::class));
        $confirmations = [];
        $receiver->setConnectionsSnapshotSink(static function (PeerConnectionsSnapshotDTO $snapshot, Closure $guard) use (
            $remote, $worker, &$confirmations,
        ): void {
            self::assertSame($snapshot->acceptKeys, $remote->remoteAcceptKeys());
            $confirmations[] = $snapshot->acceptKeys;
            $message = new DaemonWorkerSignalDTO(
                HilosSignalConstants::INTEGRATIONS_PEER_CONNECTIONS_SNAPSHOT,
                new IntegrationsPeerConnectionsSnapshotSignalData($snapshot->nodeId, $snapshot->acceptKeys, microtime(true)),
            );
            $worker->sendInTurn($message->toJson(), HilosAgentType::HILOS_INDEX, $guard);
        });
        try {
            $first = $this->network->link('b', 'a');
            $this->network->run();
            self::assertSame([['original-tab']], $confirmations);
            self::assertTrue($worker->hasPendingWrite());

            // Hold the original IPC's first byte and what b writes on the old link during the handshake.
            $local->diffLocal($remaining);
            $first->hold('b');
            $second = $this->network->link('a', 'b');
            $this->network->run();
            $first->release('b');
            $this->network->run();
            self::assertTrue($first->isCut());
            self::assertFalse($second->isCut());
            self::assertSame([['original-tab'], $remaining], $confirmations);
            self::assertSame($remaining, $remote->remoteAcceptKeys());

            while ($worker->hasPendingWrite()) {
                $worker->write();
            }
            $wire = socket_read($pair[1], 4096);
            self::assertIsString($wire);
            $lines = explode("\n", trim($wire));
            self::assertCount(1, $lines);
            $message = WorkerDTO::factoryWorkerDTO($lines[0]);
            self::assertInstanceOf(DaemonWorkerSignalDTO::class, $message);
            self::assertInstanceOf(IntegrationsPeerConnectionsSnapshotSignalData::class, $message->data);
            self::assertSame($remaining, $message->data->acceptKeys);
        } finally {
            $worker->close();
            socket_close($pair[1]);
        }
    }

    public function testConnectionListWaitsForPageReleaseThroughRtAndAReceipt(): void
    {
        $this->network->addNode('c');
        $pipe = $this->network->link('a', 'b');
        $this->network->link('a', 'c');
        $this->network->run();
        $local = $this->registerNavigationPath($events);
        $other = new ClusterClientLocation('c');
        $this->network->within('c', static fn () => Hilos::$cluster->registerClientConnections($other));
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $writer = $this->session('a', 'b')->link();
        $stream = $writer->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $pipe->hold('b');

        $this->queueNavigationRelease();
        $this->network->within('a', static function () use ($server, $local): void {
            $server->sendConnectionsSnapshotToNode('b', $local->announcedLocalKeys());
            $server->sendConnectionsSnapshotToNode('c', $local->announcedLocalKeys());
        });
        $this->network->run();
        self::assertSame([], $events);
        self::assertSame(['left-tab', 'other-tab'], $other->remoteAcceptKeys());

        $this->network->within('a', $stream->releaseWaiting(...));
        $this->network->run();
        self::assertSame(['left-tab:1'], $events);
        $pipe->release('b');
        $this->network->run();
        self::assertSame(['left-tab:1', ['left-tab', 'other-tab']], $events);
    }

    public function testNavigationQueuedDuringTheCutReleasesItsActualPeerBeforeDispatch(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $roster = $this->createStub(AgentManagerDaemon::class);
        $roster->method('buildAgentId')->willReturn(HilosAgentType::HILOS_INDEX);
        [$master, $router] = $this->network->within('a', static function () use ($roster): array {
            $master = new class ($roster) extends DaemonManager {
                public function __construct(private readonly AgentManagerDaemon $roster)
                {
                    parent::__construct();
                }

                protected function createSignalRouter(): SignalRouter
                {
                    return new SignalRouter();
                }

                protected function createAgentManagerDaemon(): AgentManagerDaemon
                {
                    return $this->roster;
                }
            };
            return [$master, Hilos::$sr];
        });
        $this->network->registerMaster('a', $master);
        $server = $this->network->server('a');
        $workers = $this->createStub(WorkerServer::class);
        $workers->method('confirmedSignalDestination')->willReturnArgument(0);
        $firstDelivery = $this->createMock(AgentSignalSink::class);
        $firstDelivery->expects(self::once())->method('deliverSignalToAgent');
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($firstDelivery));
        $page = HilosPageConstants::HILOS_INTEGRATIONS;
        $subscribe = new WebSocketPageSubscribeSignalDTO('left-tab', $page, deliveryId: 'left-tab:1');
        $this->network->within('a', static function () use ($master, $router, $server, $workers, $page, $subscribe): void {
            Hilos::$sr = $router;
            $router->subscribeToPage($page, $subscribe);
            $signal = new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE), new SignalName($page), $subscribe,
            );
            $dispatch = new SignalDispatch($signal, static function (): Generator {
                yield;
            });
            $outcome = new ReflectionMethod(DaemonManager::class, 'deliverToAgentDestination')->invoke(
                $master, $dispatch, $workers, $server, new RemoteAgentDestination('b', HilosAgentType::HILOS_INDEX), $signal,
            );
            self::assertSame(AgentDeliveryOutcome::Delivered, $outcome);
        });
        $this->network->run();
        $pipe->cut();
        $this->network->run();

        $this->registerNavigationPath($events);
        $this->network->within('a', static function () use ($router, $page): void {
            Hilos::$sr = $router;
            $router->queueSignal(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName($page), new WebSocketPageSubscribeSignalDTO('left-tab', $page, deliveryId: 'left-tab:2'),
            );
        });
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame(['left-tab:1', ['left-tab', 'other-tab']], $events);
        self::assertSame('left-tab:1', $router->pageSubscription('left-tab')?->socketDeliveryId);
        self::assertTrue($router->hasQueuedSignals());
    }

    /**
     * @param ?DeliveryOutcome $end Whether the session ends before the receipt, and what it knows about the release
     * @param bool $arrived Whether the old peer handled the release before its receipt was lost
     */
    #[TestWith([null, false])]
    #[TestWith([DeliveryOutcome::NotDelivered, false])]
    #[TestWith([DeliveryOutcome::Unknown, false])]
    #[TestWith([DeliveryOutcome::Unknown, true])]
    public function testConnectionListWaitsForTheExactReleaseAcrossResendAndSessionEnd(?DeliveryOutcome $end, bool $arrived): void
    {
        $pipe = $this->network->link('a', 'b', PeerSession::RESEND_LIMIT_BYTES * 2);
        $this->network->run();
        $local = $this->registerNavigationPath($events);
        $server = $this->network->server('a');
        $session = $this->session('a', 'b')->session;
        $seen = [];
        $server->onSessionFrameOutcome(static function ($ended, PeerFrameOutcome $frame) use (&$seen): void {
            if ($frame->frameType === PeerSignalDTO::MESSAGE_TYPE) {
                $seen[] = $frame->outcome;
            }
        });
        $pipe->hold('b');
        if ($end === DeliveryOutcome::Unknown && !$arrived) {
            $pipe->hold('a');
        }
        if ($end !== DeliveryOutcome::Unknown) {
            $size = PeerSession::RESEND_LIMIT_BYTES;
            $this->send($this->fact('window', str_repeat('x', $size - strlen($this->fact('window', '')->toJson()))));
        }
        $position = $session->counters()->sent + 1;
        $this->queueNavigationRelease();
        $this->network->within('a', static fn () => $server->sendConnectionsSnapshotToNode('b', $local->announcedLocalKeys()));
        $this->network->run();
        self::assertSame($arrived ? ['left-tab:1'] : [], $events);
        self::assertSame($end === DeliveryOutcome::Unknown, $session->writtenThrough() >= $position);
        self::assertLessThan($position, $session->counters()->acknowledged);

        if ($end !== null) {
            $this->network->within('a', static fn () => $session->end(PeerSessionEndReason::Silence));
            $this->network->run();
            self::assertSame([$end], $seen);
            $this->network->link('a', 'b');
        } else {
            $pipe->release('b');
        }
        $this->network->run();
        if ($end !== null) {
            self::assertNotSame($session, $this->session('a', 'b')->session);
        }
        self::assertSame(
            [...($arrived ? ['left-tab:1'] : []), 'left-tab:1', ['left-tab', 'other-tab']],
            $events,
        );
    }

    /** @param list<string> $remaining Current set after the departure delta */
    #[TestWith([[]])]
    #[TestWith([['other-tab']])]
    public function testAClosedSocketCanSettleTheDeferredListByItsAbsence(array $remaining): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $local = $this->registerNavigationPath($events);
        $server = $this->network->server('a');
        $pipe->hold('b');
        $this->queueNavigationRelease();
        $this->network->within('a', static fn () => $server->sendConnectionsSnapshotToNode('b', $local->announcedLocalKeys()));
        $this->network->run();
        self::assertSame(['left-tab:1'], $events);

        $changed = $local->diffLocal($remaining);
        $this->network->within('a', static fn () => $server->broadcastConnectionsDelta($changed['opened'], $changed['closed']));
        $this->network->run();
        self::assertSame(['left-tab:1', $remaining], $events);
    }

    /**
     * @param ?list<string|list<string>> $events Agent releases and full lists in their receiving order
     * @return ClusterClientLocation Socket node's full-set source
     */
    private function registerNavigationPath(?array &$events): ClusterClientLocation
    {
        $events = [];
        $sender = $this->network->server('a');
        $local = new ClusterClientLocation('a');
        $local->diffLocal(['left-tab', 'other-tab']);
        $handover = $this->createStub(ClientSignalSink::class);
        $handover->method('handOverConnections')->willReturnCallback(
            static fn (string $nodeId) => $sender->sendConnectionsSnapshotToNode($nodeId, $local->announcedLocalKeys()),
        );
        $this->network->within('a', static function () use ($local, $handover): void {
            Hilos::$cluster->registerClientConnections($local);
            Hilos::$cluster->registerClientSignalSink($handover);
        });
        $releases = $this->createStub(AgentSignalSink::class);
        $releases->method('deliverSignalToAgent')->willReturnCallback(
            static function (string $type, ?string $index, SignalDTO $signal) use (&$events): void {
                self::assertSame(HilosAgentType::HILOS_INDEX, $type);
                self::assertNull($index);
                self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $signal->signalType->getType());
                $events[] = $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID];
            },
        );
        $this->network->within('b', static function () use ($releases): void {
            Hilos::$cluster->registerClientConnections(new ClusterClientLocation('b'));
            Hilos::$cluster->registerAgentSignalSink($releases);
        });
        $this->network->server('b')->setConnectionsSnapshotSink(static function (PeerConnectionsSnapshotDTO $snapshot) use (&$events): void {
            $events[] = $snapshot->acceptKeys;
        });
        return $local;
    }

    private function queueNavigationRelease(): void
    {
        $server = $this->network->server('a');
        $this->network->within('a', static fn () => $server->releasePageBeforeConnectionsSnapshot(
            new RemoteAgentDestination('b', HilosAgentType::HILOS_INDEX),
            new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET),
                new SignalType(SignalTypeConstants::PAGE_UNSUBSCRIBE),
                new SignalName(HilosPageConstants::HILOS_INTEGRATIONS),
                new WebSocketPageUnsubscribeSignalDTO('left-tab'),
                [WebSocketPageSubscribeSignalDTO::DELIVERY_ID => 'left-tab:1'],
            ),
            'left-tab',
            'left-tab:1',
        ));
    }

    public function testWorkingLinkSilenceStartsAFreshSessionWithoutReplayingTheHeldFrame(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $oldId = $this->network->server('a')->sessionClaimFor('b')->id;
        $first->hold('a');
        $this->send($this->fact('before-timeout'));
        $this->network->run();

        $link = array_find(
            $this->network->server('a')->getClients(),
            static fn (PeerLink $link): bool => $link->getSocket() === $first->dialerEnd(),
        );
        self::assertInstanceOf(PeerLink::class, $link);
        $log = tempnam(sys_get_temp_dir(), 'peer-silence');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->network->within('a', Closure::bind(function (): void {
                $this->lastHeardAt -= $this->linkTimeoutSec;
                $this->onTick();
            }, $link, PeerLink::class));
            $this->network->run();
            self::assertTrue($first->isCut());
            self::assertSame(['b'], $this->network->membership('a')->left);

            $second = $this->network->link('a', 'b');
            $this->network->run();
            $welcome = PeerDTO::fromWire($second->deliveredFrames('b')[0]);
            self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);
            self::assertNotSame($oldId, $welcome->session->id);
            self::assertSame(0, $welcome->session->receivedThrough);
            self::assertNotContains(PeerDbSyncDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $second->deliveredFrames('a')));
            $this->send($this->fact('after-timeout'));
            $this->network->run();
            self::assertSame(['after-timeout'], $this->delivered);
            self::assertStringContainsString('Peer session to b ended: silence, 1 frames unacknowledged', (string) file_get_contents($log));
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    public function testRestartedPeerReceivesOnlyFramesFromTheNewSession(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $old = $this->session('a', 'b');
        $first->hold('a');
        $this->send($this->fact('before-restart'));
        $this->network->run();
        self::assertSame($old->session->counters()->acknowledged + 1, $old->session->writtenThrough());
        self::assertSame([], $this->dbSyncPositions($first));
        self::assertSame([], $this->delivered);

        $this->network->restart('b', silently: true);
        $this->registerReceivingSink();
        self::assertFalse($first->isCut());
        self::assertSame($old->id, $this->network->server('a')->sessionClaimFor('b')->id);
        $second = $this->redial('Peer session to b ended: new_start, 1 frames unacknowledged');
        self::assertTrue($first->isCut());
        $fresh = $this->session('a', 'b');
        self::assertNotSame($old->remoteStart, $fresh->remoteStart);
        self::assertNotSame($old->id, $fresh->id);
        self::assertSame($fresh->id, $this->network->server('b')->sessionClaimFor('a')->id);

        $this->send($this->fact('after-restart'));
        $this->network->run();
        self::assertSame(['after-restart'], array_column($this->dbSyncPositions($second), 0));
        self::assertSame(['after-restart'], $this->delivered);
    }

    public function testOneSidedEndClosesTheLinkAndStartsAFreshSessionAtTheSamePeerStart(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $old = $this->session('a', 'b');
        $prefix = $old->session->counters()->acknowledged;
        $first->hold('b');
        $this->send($this->fact('received'));
        $this->network->run();
        $first->hold('a');
        $this->send($this->fact('in-flight'));
        $this->network->run();
        self::assertSame([['received', $prefix + 1]], $this->dbSyncPositions($first));
        self::assertSame(['received'], $this->delivered);
        self::assertSame($prefix, $old->session->counters()->acknowledged);
        self::assertSame($prefix + 2, $old->session->writtenThrough());

        $this->network->within('a', static fn () => $old->session->end(PeerSessionEndReason::Silence));
        $this->network->run();
        self::assertTrue($first->isCut());
        self::assertContains('a closed p1', $this->network->journal());
        self::assertNull($this->network->server('a')->sessionClaimFor('b'));
        self::assertSame($old->id, $this->network->server('b')->sessionClaimFor('a')->id);

        $second = $this->redial('Peer session to a ended: peer_ended');
        $fresh = $this->session('a', 'b');
        self::assertSame($old->remoteStart, $fresh->remoteStart);
        self::assertNotSame($old->id, $fresh->id);
        self::assertSame($fresh->id, $this->network->server('b')->sessionClaimFor('a')->id);
        $this->send($this->fact('after-end'));
        $this->network->run();
        self::assertSame(['after-end'], array_column($this->dbSyncPositions($second), 0));
        self::assertSame(['received', 'after-end'], $this->delivered);
    }

    public function testOnlyGuaranteedControlUsesTheSessionWireAndReplay(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $cursor = $this->network->server('a')->sessionClaimFor('b')->receivedThrough;
        $next = $this->network->server('b')->sessionClaimFor('a')->receivedThrough + 1;
        $offset = count($first->deliveredFrames('a'));
        $fact = $this->fact('wire');
        $probe = new PeerClockProbeDTO('sample');
        $stream = new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack(str_repeat('a', 32), 1, 0, RtSyncStreamStatus::Applied));
        $this->send($fact);
        $this->send($probe);
        $this->send($stream);
        $this->network->run();
        self::assertSame([
            '{"seq":' . $next . ',"ack":' . $cursor . ',' . substr($fact->toJson(), 1),
            $probe->toJson(),
            $stream->toJson(),
        ], array_slice($first->deliveredFrames('a'), $offset));

        $first->hold('a');
        $this->send(new PeerClockProbeDTO('lost'));
        $this->send($this->fact('retained'));
        $this->network->run();
        $first->cut();
        $this->network->run();
        $second = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotContains('p2 a>b peer_clock_probe', $this->network->journal());
        self::assertNotContains($stream->toJson(), $second->deliveredFrames('a'));
        self::assertSame(['wire', 'retained'], $this->delivered);
    }

    /**
     * @param bool $active Whether the reader is bound to its session
     * @param PeerDTO $frame Parsed frame to validate locally
     * @param array<string, int> $positions Session fields present on the frame
     */
    #[DataProvider('invalidSessionForms')]
    public function testInvalidFormIsRefusedBeforeSessionInput(bool $active, PeerDTO $frame, array $positions): void
    {
        $this->network->link('a', 'b');
        if ($active) {
            $this->network->run();
        }
        $link = $this->network->server('a')->getClients()[0];
        $data = $positions + $frame->toArray();
        $line = json_encode($data, JSON_THROW_ON_ERROR);
        $validate = Closure::bind(fn (): ?PeerSessionEnvelope => $this->incomingEnvelope($frame, $data, $line), $link, PeerLink::class);
        $this->expectException(PeerTransportException::class);
        $validate();
    }

    /** @return iterable<string, array{bool, PeerDTO, array<string, int>}> Invalid combinations of delivery, session and wire positions */
    public static function invalidSessionForms(): iterable
    {
        $numbered = [PeerSessionWire::FIELD_SEQUENCE => 1, PeerSessionWire::FIELD_ACKNOWLEDGED => 0];
        $query = new PeerPlacementQueryDTO('query', 1);
        $probe = new PeerClockProbeDTO('sample');
        $receipt = new PeerSessionAckDTO(1);
        yield 'number before activation' => [false, $query, $numbered];
        yield 'receipt before activation' => [false, $receipt, []];
        yield 'missing control positions' => [true, $query, []];
        yield 'receipt with a sequence' => [true, $receipt, [PeerSessionWire::FIELD_SEQUENCE => 1, PeerSessionWire::FIELD_ACKNOWLEDGED => 1]];
        yield 'unguaranteed control with positions' => [true, $probe, $numbered];
        yield 'unaccompanied ack on a probe' => [true, $probe, [PeerSessionWire::FIELD_ACKNOWLEDGED => 1]];
        $stream = new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack(str_repeat('a', 32), 1, 0, RtSyncStreamStatus::Applied));
        yield 'data with positions' => [true, $stream, $numbered];
        $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::DB_SYNC_UPDATED),
            new SignalName(SignalConstants::DB_SYNC_UPDATED), new DbSyncUpdatedSignalData('settings', 'row', []));
        $portion = new PeerSignalDTO('a', 'b', 'reader', null, $signal, new UploadMemoryReservationData('window', 'part', 1));
        yield 'signal on its upload lane with positions' => [true, $portion, $numbered];
    }

    #[TestWith([false, false, false])]
    #[TestWith([true, false, false])]
    #[TestWith([true, true, false])]
    #[TestWith([false, false, true])]
    #[TestWith([false, true, true])]
    #[TestWith([false, false, false, true])]
    #[TestWith([true, false, false, true])]
    public function testFullWaitingWindowReportsAdmissionOfTheMainFrame(bool $signal, bool $defer, bool $mixed, bool $waiter = false): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $session = $this->session('a', 'b')->session;
        $frame = $this->fact('queued');
        $size = PeerSession::RESEND_LIMIT_BYTES;
        $this->send($this->fact('first', str_repeat('x', $size - strlen($this->fact('first', '')->toJson()))));
        $fitting = $mixed ? PeerPayloadSpan::BLOCK_FRAMES + 2 : 0;
        $free = ($fitting + 1) * strlen($frame->toJson());
        $this->send($this->fact('second', str_repeat('y', $size - $free - strlen($this->fact('second', '')->toJson()))));
        $this->send($frame);
        self::assertNull($session->endReason());
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $writer = $this->session('a', 'b')->link();
        $stream = $writer->rtSyncStream();
        $ping = new PeerPingDTO('before-refusal');
        $turn = $waiter ? new PeerAgentRestartDTO('waiting', 'a', 'reader', null, 'b', false) : $frame;
        $payload = $signal && $waiter ? new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::COMMAND_REQUEST),
            new SignalName('waiting'), new CommandRequestDTO('pending', 'waiting'),
        ) : $frame->signal;
        if ($mixed) {
            $prefix = [];
            for ($i = 0; $i <= $fitting; ++$i) {
                $prefix[] = $ping;
                $prefix[] = $frame;
            }
            $prefix[] = new PeerPingDTO('past-refusal');
            $turn = new PeerPlacementQueryDTO('refused', 1, $prefix);
        }
        $last = $session->counters()->sent;
        $end = $writer->uploadOutboundPosition();
        if ($defer) {
            $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        }
        $accepted = $this->network->within('a', static fn () => $signal
            ? $server->sendSignalToNode('b', 'reader', null, $payload)
            : $server->sendToNode('b', $turn));
        self::assertSame($defer || !$mixed, $accepted);
        if ($defer) {
            self::assertNull($session->endReason());
            $stream->releaseWaiting();
        }
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $session->endReason());
        self::assertSame($last + $fitting + 1, $session->counters()->sent);
        if ($mixed) {
            self::assertSame($end + ($fitting + 1) * (strlen($ping->toJson()) + 1), $writer->uploadOutboundPosition());
        }
        $this->network->within('a', $server->stop(...));
    }

    /** @param bool $disconnected Whether admission uses the session held between writers */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAWithdrawnSignalStopsAtSynchronousAdmission(bool $disconnected): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        $server = $this->network->server('a');
        if ($disconnected) {
            $pipe->cut();
            $this->network->run();
            self::assertNull($held->link());
        }

        $received = [];
        $sink = $this->createStub(AgentSignalSink::class);
        $sink->method('deliverSignalToAgent')->willReturnCallback(
            static function (string $agent, ?string $index, SignalDTO $signal) use (&$received): void {
                $received[] = $signal->data->idString;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $maySend = true;
        $current = static function () use (&$maySend): bool {
            return $maySend;
        };
        $sent = $held->session->counters()->sent;
        $admitted = $this->fact('admitted')->signal;
        $withdrawn = $this->fact('withdrawn')->signal;
        $this->network->within('a', static function () use ($server, $admitted, $withdrawn, $current, &$maySend): void {
            self::assertTrue($server->sendSignalToNode('b', 'reader', null, $admitted, mayAdmit: $current));
            $maySend = false;
            self::assertTrue($server->sendSignalToNode('b', 'reader', null, $withdrawn, mayAdmit: $current));
        });
        self::assertSame($sent + 1, $held->session->counters()->sent);
        self::assertSame([], $received);

        if ($disconnected) {
            $this->network->link('a', 'b');
        }
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(['admitted'], $received);
    }

    public function testMixedPlacementTurnReleasedByRtKeepsOneFifoPosition(): void
    {
        $pipe = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $seq = $held->session->writtenThrough();
        $ack = $held->session->receivedThrough();
        $offset = count($pipe->deliveredFrames('a'));
        $this->network->server('a')->setRtSyncStreamWake(static function (): void {});
        $stream = $writer->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $prefix = [];
        $expected = [];
        $portion = $this->sessionFrameBudget();
        for ($i = 0; $i < $portion * 2; ++$i) {
            $prefix[] = $stop = new PeerStopAgentDTO('reader', (string)$i, 1, (string)$i);
            $prefix[] = $ping = new PeerPingDTO((string)$i);
            $expected[] = PeerSessionWire::line(PeerSessionEnvelope::numbered(++$seq, $ack, $stop->toJson()));
            $expected[] = $ping->toJson();
        }
        $query = new PeerPlacementQueryDTO('rejoin', 1, $prefix);
        $expected[] = PeerSessionWire::line(PeerSessionEnvelope::numbered(++$seq, $ack, $query->toJson()));
        $tail = new PeerPingDTO('after-query');
        $expected[] = $tail->toJson();
        $before = $held->session->counters()->sent;
        $loop = new EventLoop();
        $loop->createReadyWork(fn () => $this->send($query))->markReady();
        $packed = false;
        $loop->createReadyWork(static function () use ($stream, $before, $held, &$packed): void {
            $queued = new ReflectionProperty($stream, 'behind')->getValue($stream)->bottom()[1];
            $write = (new ReflectionFunction($queued))->getStaticVariables()['write'];
            $turn = (new ReflectionFunction($write))->getStaticVariables()['turn']->batch;
            self::assertNotNull(new ReflectionProperty($turn->numbered, 'blocks')->getValue($turn->numbered));
            self::assertNull(new ReflectionProperty($turn->numbered, 'root')->getValue($turn->numbered));
            self::assertSame($before, $held->session->counters()->sent);
            $packed = true;
        })->markReady();
        $loop->tick();
        self::assertTrue($packed);
        $this->network->within('a', fn () => $stream->pump(new RtWorkBudget()));
        self::assertSame($seq, $held->session->counters()->sent);
        $writer->sendFrame($tail);
        $segments = Closure::bind(fn (): int => $this->outboundSegments->count(), $writer, PeerLink::class);
        self::assertLessThanOrEqual($portion, $segments(), 'RT release reserves the turn without visiting each alternating run');
        try {
            $writer->attachEventLoop($loop, $writer->write(...));
            $seen = null;
            $neighbor = $loop->createReadyWork(function () use ($held, &$seen): void {
                $seen = $held->session->writtenThrough();
            });
            $neighbor->markReady();
            $loop->tick();
            self::assertNotNull($seen);
            self::assertLessThan($seq, $seen);
            for ($i = 0; $i < $portion && !$writer->hasRemovedUploadThrough($writer->uploadOutboundPosition()); ++$i) {
                $loop->tick();
            }
            self::assertTrue($writer->hasRemovedUploadThrough($writer->uploadOutboundPosition()));
        } finally {
            $writer->detachEventLoop();
            $loop->close();
        }
        $this->network->run();
        $lines = array_slice($pipe->deliveredFrames('a'), $offset);
        self::assertSame(PeerRtSyncStreamDTO::MESSAGE_TYPE, ScriptedPeerTransport::frameType($lines[0]));
        self::assertSame($expected, array_slice($lines, 1, count($expected)));
        self::assertSame($seq, $held->session->counters()->acknowledged);
    }

    /** Placement reserves one turn, and subsequent ordinary frames share the writer's portion with its last Stops. */
    public function testOrderedStopsAndFollowingPingsDrainInBoundedPortions(): void
    {
        $pipe = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $server = $this->network->server('a');
        $session = $this->session('a', 'b');
        $writer = $session->link();
        $first = $session->session->writtenThrough() + 1;
        $offset = count($pipe->deliveredFrames('a'));
        $portion = $this->sessionFrameBudget();
        $authority = new PeerPlacementQueryDTO('authority', 1);
        $prefix = $server->newPlacementPrefix();
        $prefix->append($authority->toJson(), $authority->getType());
        $expected = [$authority->toArray()];
        for ($i = 0; $i < $portion * 2; ++$i) {
            $stop = new PeerStopAgentDTO('reader', (string)$i, 1, (string)$i);
            $prefix->append($stop->toJson(), $stop->getType());
            $expected[] = $stop->toArray();
        }
        $query = new PeerPlacementQueryDTO('rejoin', 1, $prefix);
        self::assertTrue($this->network->within('a', fn () => $server->sendToNode('b', $query)));
        $expected[] = $query->toArray();
        $numbered = count($expected);
        self::assertSame($first + $numbered - 1, $session->session->counters()->sent);
        self::assertSame($first - 1, $session->session->writtenThrough());
        for ($i = 0; $i < $portion * 2; ++$i) {
            $ping = new PeerPingDTO((string)$i);
            $writer->sendFrame($ping);
            $expected[] = $ping->toArray();
        }
        $end = $writer->uploadOutboundPosition();
        $read = 0;
        for ($part = 0; $part < count($expected) && $writer->hasPendingWrite(); ++$part) {
            $writer->write();
            $pipe->acceptorEnd()->read($this->socketBufferLimit());
            $received = count($pipe->deliveredFrames('a')) - $offset;
            self::assertGreaterThan($read, $received);
            self::assertLessThanOrEqual($portion, $received - $read);
            self::assertSame($received === count($expected), $writer->hasRemovedUploadThrough($end));
            $read = $received;
        }
        $lines = array_slice($pipe->deliveredFrames('a'), $offset);
        $positions = array_map(static fn (string $line) => json_decode($line, true), $lines);
        self::assertSame(range($first, $first + $numbered - 1), array_column($positions, 'seq'));
        self::assertSame($expected, array_map(static fn (string $line) => PeerDTO::fromWire($line)->toArray(), $lines));
    }

    /** A send and a write from a cut observer use the outer writer's remaining allowance. */
    public function testNestedSendDuringPhysicalWriteCannotStartAnotherPortion(): void
    {
        $pipe = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $base = $held->session->writtenThrough();
        $portion = $this->sessionFrameBudget();
        $prefix = $this->network->server('a')->newPlacementPrefix();
        for ($i = 0; $i < $portion * 2; ++$i) {
            $prefix->append((new PeerStopAgentDTO('reader', (string)$i, 1, (string)$i))->toJson(), PeerStopAgentDTO::MESSAGE_TYPE);
        }
        $this->send(new PeerPlacementQueryDTO('outer', 1, $prefix));
        $pipe->cutAfter('a', count($pipe->deliveredFrames('a')) + 1);
        $inside = null;
        $pipe->afterCut(function () use ($writer, $held, &$inside): void {
            $writer->sendFrame($this->fact('nested'));
            $writer->write();
            $inside = [$held->session->writtenThrough(), $held->session->counters()->sent];
        });
        $writer->write();
        self::assertSame([$base + $portion, $base + $portion * 2 + 2], $inside);
        self::assertSame($base + $portion, $held->session->writtenThrough());
        self::assertFalse($writer->hasRemovedUploadThrough($writer->uploadOutboundPosition()));
    }

    /** Physical socket retirement progresses after its ready handle is gone and without a redial. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testClosedFifoReleasesItsLastPositionOnServerReadiness(bool $stop): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $writer = $this->session('a', 'b')->link();
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN * 3; ++$i) {
            $writer->sendFrame(new PeerPingDTO((string)$i));
        }
        $end = $writer->uploadOutboundPosition();
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $this->network->within('a', fn () => $server->dropClient($writer));
            self::assertFalse($writer->hasPendingWrite());
            self::assertFalse($writer->hasRemovedUploadThrough($end));
            $this->network->within('a', $loop->tick(...));
            self::assertFalse($writer->hasRemovedUploadThrough($end));
            if ($stop) {
                $this->network->within('a', $server->stop(...));
                self::assertFalse($loop->hasReadyWork());
            } else {
                $this->network->within('a', $loop->tick(...));
                $this->network->within('a', $loop->tick(...));
            }
            self::assertTrue($writer->hasRemovedUploadThrough($end));
            self::assertFalse($server->hasActiveLinkToNode('b'));
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReadyCloseAndPendingTicketSpendOneFifoPortion(bool $native): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $writer = $this->session('a', 'b')->link();
        $ping = new PeerPingDTO('queued');
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN * 2; ++$i) {
            $writer->sendFrame($ping);
            if ($i === PeerCleanup::STEPS_PER_TURN) {
                $afterPortion = $writer->uploadOutboundPosition();
            }
        }
        $end = $writer->uploadOutboundPosition();
        $reentered = 0;
        if (!$native) {
            // The close of the socket enters the tick again while that tick is closing the link.
            $pipe->afterCut(static function () use ($server, &$reentered): void {
                ++$reentered;
                $server->onTick();
            });
        }
        $writer->markShouldClose();
        $loop = new EventLoop();
        try {
            if ($native) {
                $this->network->within('a', fn () => $server->attachEventLoop($loop));
                $writer->attachEventLoop($loop, fn () => $server->dropClient($writer));
            }
            $server->continuePeerCleanup(static fn () => false);
            $seen = false;
            $loop->createReadyWork(static function () use ($writer, $afterPortion, &$seen): void {
                self::assertNull($writer->getSocket());
                self::assertFalse($writer->hasRemovedUploadThrough($afterPortion));
                $seen = true;
            })->markReady();
            if (!$native) {
                $this->network->within('a', $server->onTick(...));
            }
            $this->network->within('a', $loop->tick(...));
            self::assertTrue($seen);
            self::assertSame($native ? 0 : 1, $reentered);
            for ($i = 0; $i < 4 && !$writer->hasRemovedUploadThrough($end); ++$i) {
                $this->network->within('a', $native ? $loop->tick(...) : $server->onTick(...));
            }
            self::assertTrue($writer->hasRemovedUploadThrough($end));
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    /** @param bool $terminal Whether the first failure reaches a stopping master */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCleanupReportsItsFirstFailureWhenTheLastCaptureAlsoThrows(bool $terminal): void
    {
        $server = $this->network->server('a');
        $carrier = new RtSyncCreatedSignalData('orders', 'row', []);
        $first = new RuntimeException('cleanup step failed');
        $second = new RuntimeException('answer refused');
        $releases = 0;
        RtSyncStreamSettle::await($carrier, static function () use (&$releases, $second): void {
            ++$releases;
            throw $second;
        });
        $server->continuePeerCleanup(static function () use ($carrier, $first): bool {
            throw $first;
        });
        unset($carrier);
        $continued = false;
        $server->continuePeerCleanup(static function () use (&$continued): bool {
            $continued = true;
            return false;
        });
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            try {
                $this->network->within('a', $terminal ? $server->stop(...) : $loop->tick(...));
                self::fail('Expected the failed cleanup step');
            } catch (RuntimeException $raised) {
                self::assertSame($first, $raised);
            }
            self::assertSame(1, $releases);
            if (!$terminal) {
                self::assertFalse($continued);
                $loop->tick();
            }
            self::assertTrue($continued);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testOneCleanupTicketOwnsTheSmallSendsAndTheContinuationAfterFailure(): void
    {
        $this->network->addNode('c');
        $this->network->link('a', 'b');
        $this->network->link('a', 'c', $this->socketBufferLimit());
        $this->network->run();
        $server = $this->network->server('a');
        $writer = $this->session('a', 'b');
        $source = $this->session('a', 'c');
        $previous = $source->session->counters()->acknowledged;
        $cleanup = Closure::bind(fn () => $this->peerCleanup, $server, $server::class)();
        $loop = new EventLoop();
        $cleanup->bind($loop);
        $failure = new RuntimeException('first release failed');
        $leaves = [];
        $count = PeerCleanup::STEPS_PER_TURN * 3;
        $seq = $writer->session->counters()->sent;
        $loop->createReadyWork(function () use ($count, $server, $source, $failure, $writer, &$leaves): void {
            $server->continuePeerCleanup(static fn () => throw $failure);
            $prefix = $server->newPlacementPrefix();
            for ($i = 0; $i < $count; ++$i) {
                $stop = new PeerStopAgentDTO('reader', (string)$i, 1, (string)$i);
                $leaf = PeerPayloadSpan::single($stop->toJson());
                $source->session->sendSpan($leaf);
                $source->link()->write();
                $source->session->receive(PeerSessionEnvelope::acknowledgement($source->session->writtenThrough()));
                $leaves[] = WeakReference::create($leaf);
                $prefix->append((string)$i, PeerStopAgentDTO::MESSAGE_TYPE);
                $writer->link()->sendFrame($stop);
            }
        })->markReady();
        $neighbor = false;
        $loop->createReadyWork(static function () use (&$neighbor, &$leaves, $seq, $count, $writer, $source, $previous): void {
            $neighbor = true;
            self::assertSame($previous + $count, $source->session->counters()->acknowledged);
            self::assertSame($seq + $count, $writer->session->counters()->sent);
            self::assertGreaterThanOrEqual($count - PeerCleanup::STEPS_PER_TURN,
                count(array_filter($leaves, static fn ($leaf) => $leaf->get() !== null)));
        })->markReady();
        try {
            $loop->tick();
            self::assertTrue($neighbor);
            try {
                $loop->tick();
                self::fail('expected release failure');
            } catch (RuntimeException $raised) {
                self::assertSame($failure, $raised);
            }
            self::assertTrue($loop->hasReadyWork());
            while ($loop->hasReadyWork()) {
                $loop->tick();
            }
            self::assertFalse($cleanup->hasPending());
            self::assertNull(end($leaves)->get());
        } finally {
            $cleanup->bind(null);
            $loop->close();
        }
    }

    /** @param bool $late Whether this reader outlives its server */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testLastSnapshotReaderSurrendersItsOwnBlocks(bool $late, bool $iterator = false): void
    {
        $server = $this->network->server('a');
        $cleanup = Closure::bind(fn () => $this->peerCleanup, $server, $server::class)();
        $loop = new EventLoop();
        $cleanup->bind($loop);
        $prefix = $server->newPlacementPrefix();
        $leaves = [];
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
            $rows = array_fill(0, PeerPayloadSpan::BLOCK_FRAMES, (string)$i);
            $leaf = PeerPayloadSpan::block($rows, count($rows) * strlen((string)$i));
            $leaves[] = WeakReference::create($leaf);
            $prefix->appendSpan($leaf, true);
        }
        $snapshot = $prefix->span();
        unset($prefix, $leaf);
        try {
            while ($loop->hasReadyWork()) {
                $loop->tick();
            }
            if ($late) {
                $this->network->within('a', $server->stop(...));
            }
            self::assertSame((string)PeerCleanup::STEPS_PER_TURN, $snapshot->payload($snapshot->frames - 1));
            if ($iterator) {
                $snapshot = $snapshot->oversizedFrames(1, $snapshot->frames, 0, 1);
                self::assertSame(1, $snapshot->current());
                while ($loop->hasReadyWork()) {
                    $loop->tick();
                }
            }
            $loop->createReadyWork(static function () use (&$snapshot): void { $snapshot = null; })->markReady();
            $seen = null;
            $loop->createReadyWork(static function () use ($leaves, &$seen): void {
                $seen = count(array_filter($leaves, static fn ($ref) => $ref->get() !== null));
            })->markReady();
            $loop->tick();
            self::assertSame($late ? 0 : count($leaves), $seen);
            while ($loop->hasReadyWork()) {
                $loop->tick();
            }
            self::assertNull(end($leaves)->get());
            self::assertFalse($cleanup->hasPending());
        } finally {
            $cleanup->bind(null);
            $loop->close();
        }
    }

    public function testClonedPackingPrefixAppendsIndependently(): void
    {
        $original = $this->network->server('a')->newPlacementPrefix();
        $original->append('shared', PeerStopAgentDTO::MESSAGE_TYPE);
        $shared = $original->span();
        for ($i = 0; $i < PeerPayloadSpan::BLOCK_FRAMES; ++$i) {
            $original->append('stop', PeerStopAgentDTO::MESSAGE_TYPE);
        }
        $copy = clone $original;
        $copy->append('second', PeerStopAgentDTO::MESSAGE_TYPE);
        $original->append('third', PeerStopAgentDTO::MESSAGE_TYPE);
        foreach ([[$original->span(), 'third'], [$copy->takeSpan(), 'second']] as [$snapshot, $last]) {
            self::assertSame(PeerPayloadSpan::BLOCK_FRAMES + 2, $snapshot->frames);
            self::assertSame(strlen('stop') * PeerPayloadSpan::BLOCK_FRAMES + strlen('shared' . $last), $snapshot->bytes);
            self::assertSame('shared', $snapshot->payload(0));
            for ($i = 1; $i <= PeerPayloadSpan::BLOCK_FRAMES; ++$i) {
                self::assertSame('stop', $snapshot->payload($i));
            }
            self::assertSame($last, $snapshot->payload($i));
        }
        self::assertSame(1, $shared->frames);
        self::assertSame('shared', $shared->payload(0));
    }

    public function testSnapshotClassifiesTheInclusiveWireBoundaryAcrossASequenceDigit(): void
    {
        $prefix = $this->network->server('a')->newPlacementPrefix();
        $payload = (new PeerStopAgentDTO('reader', 'one', 1, 'stop'))->toJson();
        $prefix->append($payload, PeerStopAgentDTO::MESSAGE_TYPE);
        $prefix->append($payload, PeerStopAgentDTO::MESSAGE_TYPE);
        $snapshot = $prefix->takeSpan();
        $cap = PeerSessionWire::spanBytes(9, 9, 0, strlen($payload));
        self::assertSame([1 => strlen($payload)], iterator_to_array($snapshot->oversizedFrames(9, 2, 0, $cap)));
        self::assertSame([], iterator_to_array($snapshot->oversizedFrames(9, 2, 0, $cap + 1)));
    }

    public function testLastThrowingCleanupSurrendersItsSnapshotBeforeTerminalExit(): void
    {
        $server = $this->network->server('a');
        $cleanup = new ReflectionProperty($server, 'peerCleanup')->getValue($server);
        $prefix = $server->newPlacementPrefix();
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
            $rows = array_fill(0, PeerPayloadSpan::BLOCK_FRAMES, (string)$i);
            $leaf = PeerPayloadSpan::block($rows, count($rows) * strlen((string)$i));
            $prefix->appendSpan($leaf, true);
        }
        $last = WeakReference::create($leaf);
        $snapshot = $prefix->takeSpan();
        $failure = new RuntimeException('terminal reader failed');
        $server->continuePeerCleanup(static function () use ($snapshot, $failure): bool {
            self::assertSame((string)PeerCleanup::STEPS_PER_TURN, $snapshot->payload($snapshot->frames - 1));
            throw $failure;
        });
        unset($snapshot, $prefix, $leaf);
        self::assertNotNull($last->get());
        try {
            $server->stop();
            self::fail('Expected the terminal reader failure');
        } catch (RuntimeException $raised) {
            self::assertSame($failure, $raised);
        }
        self::assertFalse($cleanup->hasPending());
        self::assertNull($last->get());
    }

    public function testReaderCanDiscardAFrozenRemainderAfterTerminalFinish(): void
    {
        $server = $this->network->server('a');
        $cleanup = new ReflectionProperty($server, 'peerCleanup')->getValue($server);
        $remainder = null;
        $session = new PeerSession(self::fail(...), static function ($reason, $left) use (&$remainder): void {
            $remainder = $left;
        }, cleanup: $cleanup);
        $prefix = $server->newPlacementPrefix();
        $count = PeerPayloadSpan::BLOCK_FRAMES * (PeerCleanup::STEPS_PER_TURN + 1);
        for ($i = 0; $i < $count; ++$i) {
            $prefix->append((string)$i, PeerStopAgentDTO::MESSAGE_TYPE);
        }
        $prefix->sendTo($session);
        $session->end(PeerSessionEndReason::NewStart);
        $server->stop();
        self::assertCount($count, $remainder);
        self::assertSame('0', $remainder->take(1)[0]->payload);
        $block = WeakReference::create(new ReflectionProperty($remainder, 'span')->getValue($remainder));
        $remainder->discard();
        self::assertNull($block->get());
        self::assertFalse($cleanup->hasPending());
    }

    /**
     * A turn waiting behind an RT write is the session's: a cut leaves it in the queue of the session's
     * stream for the next writer, and only the end of the session surrenders it.
     *
     * @param bool $mixed Whether the waiting RT turn includes an ordinary line
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCutKeepsTheWaitingPeerTurnOnItsSessionAndTheSessionEndSurrendersIt(bool $mixed): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $this->send($this->fact('kept'));
        $window = WeakReference::create(Closure::bind(fn () => $this->outstanding, $held->session, PeerSession::class)());
        $channel = $writer->rtSyncStream();
        $channel->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $prefix = $mixed ? [$this->fact('unsent'), new PeerPingDTO('unsent')] : $server->newPlacementPrefix();
        $this->send(new PeerPlacementQueryDTO('waiting', 1, $prefix));
        $queued = Closure::bind(fn () => $this->behind->bottom()[1], $channel, $channel::class)();
        $write = (new ReflectionFunction($queued))->getStaticVariables()['write'];
        $turn = WeakReference::create((new ReflectionFunction($write))->getStaticVariables()['turn']->batch);
        unset($queued, $write, $prefix);
        $this->network->within('a', fn () => $server->dropClient($writer));
        self::assertSame($held->id, $server->sessionClaimFor('b')->id);
        self::assertNotNull($window->get());
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $this->network->within('a', $loop->tick(...));
            self::assertNotNull($turn->get(), 'The cut leaves the waiting turn to the session\'s next writer');
            self::assertTrue($held->waitsForPlacementTurn());
            self::assertSame($channel, $held->rtSyncStream());
            $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
            self::assertFalse($held->waitsForPlacementTurn());
            self::assertNull($server->sessionClaimFor('b'));
            $this->network->within('a', $loop->tick(...));
            self::assertNull($turn->get(), 'The end of the session surrenders it');
            $this->network->within('a', $server->stop(...));
            self::assertNull($window->get());
            $channel->releaseWaiting();
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testMixedSendFromCloseWaitsForItsNextWriter(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $node = $this->session('a', 'b');
        $link = $node->link();
        $prefix = $server->newPlacementPrefix();
        for ($i = 0; $i <= $this->sessionFrameBudget(); ++$i) {
            $prefix->append($this->fact((string)$i)->toJson(), PeerDbSyncDTO::MESSAGE_TYPE);
        }
        $link->sendFrame(new PeerPlacementQueryDTO('reserved', 1, $prefix));
        $channel = $link->rtSyncStream();
        $channel->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $query = new PeerPlacementQueryDTO('closed', 1, [$this->fact('held'), new PeerPingDTO('closed')]);
        $written = $node->session->writtenThrough();
        $sent = $node->session->counters()->sent;
        self::assertGreaterThan($written + $this->sessionFrameBudget(), $sent);
        $end = $link->uploadOutboundPosition();
        // The socket's close sends the turn while the link is on its way out.
        $pipe->afterCut(static fn () => $link->sendFrame($query));
        $this->network->within('a', fn () => $server->dropClient($link));
        self::assertTrue($pipe->isCut());
        self::assertSame($end, $link->uploadOutboundPosition());
        self::assertTrue($node->waitsForPlacementTurn(), 'The turn waits on the session, behind the RT write');
        self::assertSame($sent, $node->session->counters()->sent);
        self::assertSame($written, $node->session->writtenThrough());

        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($node, $this->session('a', 'b'));
        $this->network->within('a', fn () => $channel->pump(new RtWorkBudget()));
        $this->network->run();
        self::assertFalse($node->waitsForPlacementTurn());
        self::assertSame('held', $this->delivered[array_key_last($this->delivered)], 'Its numbered line reaches the node by the next writer');
    }

    public function testFatalEndedBindingContinuesWithTheNextBindingOnTheSameLoop(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $server = $this->network->server('b');
        $node = $this->session('b', 'a');
        $old = $node->link();
        // The accepting side keeps the replaced link bound until the dialer, still waiting for its ack, closes it.
        $this->replaceWithWelcomeHeld();
        $new = $node->link();
        self::assertNotSame($old, $new);
        self::assertTrue($old->isReplaced());
        $failure = new RandomException('old binding detach failed');
        $attempts = [];
        $detacher = $this->createStub(ClientSocketDetacher::class);
        $detacher->method('detachClientSocket')->willReturnCallback(static function ($link) use ($old, &$attempts, $failure): void {
            $attempts[] = $link;
            if ($link === $old && count($attempts) === 1) {
                throw $failure;
            }
        });
        $server->setClientSocketDetacher($detacher);
        $loop = new EventLoop();
        try {
            $this->network->within('b', fn () => $server->attachEventLoop($loop));
            $node->session->end(PeerSessionEndReason::PeerEnded);
            try {
                $this->network->within('b', $loop->tick(...));
                self::fail('expected the original fatal failure');
            } catch (RandomException $raised) {
                self::assertSame($failure, $raised);
            }
            self::assertNotNull($old->getSocket());
            self::assertNotNull($new->getSocket());
            $this->network->within('b', $loop->tick(...));
            self::assertNull($new->getSocket());
            self::assertSame([$old, $new], $attempts);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testStopFromInsideCleanupFinishesTheExecutingContinuation(): void
    {
        $server = $this->network->server('a');
        $remaining = PeerCleanup::STEPS_PER_TURN * 2;
        $released = false;
        $server->continuePeerCleanup(function () use ($server, &$remaining, &$released): bool {
            if ($remaining === PeerCleanup::STEPS_PER_TURN * 2) {
                $server->stop();
                self::assertTrue($released, 'The nested stop finishes ownership already in the queue');
            }
            return --$remaining > 0;
        });
        $server->continuePeerCleanup(static function () use (&$released): bool {
            $released = true;
            return false;
        });
        $this->network->within('a', $server->onTick(...));
        self::assertSame(0, $remaining);
    }

    public function testAnEncodingFailureConsumesNoSequence(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $offset = count($pipe->deliveredFrames('a'));
        $next = $this->session('a', 'b')->session->writtenThrough() + 1;
        $log = tempnam(sys_get_temp_dir(), 'peer-encode');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $server = $this->network->server('a');
            $broken = $this->fact('broken', INF);
            self::assertFalse($this->network->within('a', fn () => $server->sendToNode('b', $broken)));
            self::assertFalse($this->network->within('a', fn () => $server->sendSignalToNode('b', 'reader', null, $broken->signal)));
            $turn = new PeerPlacementQueryDTO('query', 0, [$this->fact('prefix'), $broken]);
            self::assertFalse($this->network->within('a', fn () => $server->sendToNode('b', $turn)));
            $prefix = $server->newPlacementPrefix();
            $prefix->append($this->fact('packed')->toJson(), PeerDbSyncDTO::MESSAGE_TYPE);
            $query = new PeerPlacementQueryDTO('prepared', 0, $prefix);
            $refused = false;
            $this->session('a', 'b')->link()->sendPackedFrame($query, PeerDTO::JSON_ENCODING_FAILURE, $refused);
            self::assertTrue($refused);
            self::assertStringContainsString('Peer send refused: JSON encoding failed in the peer_db_sync turn', (string) file_get_contents($log));
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
        $this->send($this->fact('next'));
        $this->network->run();
        self::assertCount(1, array_slice($pipe->deliveredFrames('a'), $offset));
        self::assertSame([['next', $next]], $this->dbSyncPositions($pipe));
        self::assertSame(['next'], $this->delivered);
        self::assertTrue($this->network->server('a')->hasActiveLinkToNode('b'));
    }

    /**
     * @param string $node Sender of the oversized fact
     * @param string $peer Receiver of both facts
     * @return PeerDbSyncDTO Partly written frame ahead of the first unhanded position
     */
    private function queuePartialPrefix(string $node, string $peer): PeerDbSyncDTO
    {
        $held = $this->session($node, $peer);
        $writer = $held->link();
        $prefix = $this->fact($node . '-prefix', str_repeat('x', $this->socketBufferLimit()), $node);
        $writer->sendFrame($prefix);
        $writer->sendFrame($this->fact($node . '-missing', origin: $node));
        $writer->write();
        self::assertSame($held->session->writtenThrough() + 1, $held->session->counters()->sent);
        return $prefix;
    }

    /** @return array{ScriptedPeerPipe, PeerLink} Winning connection with its welcome still in flight to the dialer */
    private function replaceWithWelcomeHeld(): array
    {
        $pipe = $this->network->link('a', 'b', self::WINDOW_PART_BYTES);
        [, $dialer] = array_values($this->network->server('a')->getClients());
        [, $acceptor] = array_values($this->network->server('b')->getClients());
        $dialer->write();
        $pipe->hold('b');
        $this->network->within('b', $acceptor->read(...));
        $acceptor->write();
        return [$pipe, $dialer];
    }

    /** Read a whole oversized donor frame, including its final delimiter, without advancing the other writer. */
    private function readPrefix(string $node, PeerLink $reader): void
    {
        for ($part = 0; $part <= intdiv($this->socketBufferLimit(), self::WINDOW_PART_BYTES); ++$part) {
            $this->network->within($node, $reader->read(...));
        }
    }

    /**
     * Accumulate ordinary stop obligations while the host is offline. Observe the placement port at its synchronous return.
     *
     * @param PeerNodeSession $node Session kept for the returning host
     * @param PeerCleanup $cleanup Shared master work owner
     * @param int $bytes Indexed Stop bytes needed to reuse the confirmed leaf
     * @param list<string> $expected Numbered wire lines reserved by the rejoin
     * @return ClusterPlacement Leader holding the pending host obligations
     */
    private function prepareOfflineStops(PeerNodeSession $node, PeerCleanup $cleanup, int $bytes, array &$expected): ClusterPlacement
    {
        $server = $this->network->server('a');
        $orders = [];
        $orderBytes = 0;
        $session = $node->session;
        $mesh = $this->createStub(PlacementMesh::class);
        $mesh->method('onlineNodeIds')->willReturn(['a', 'b']);
        $mesh->method('sendToNode')->willReturnCallback(
            static function (string $peer, PeerDTO $frame) use ($server, $node, $session, &$orders, &$orderBytes, &$expected): bool {
                if ($frame instanceof PeerStopAgentDTO) {
                    $packed = $frame->toJson();
                    $orders[] = $packed;
                    $orderBytes += strlen($packed);
                    // This fixture needs outstanding placement obligations for the indexed rejoin.
                    return false;
                }
                if (!$frame instanceof PeerPlacementQueryDTO) {
                    return $server->sendToNode($peer, $frame);
                }
                $authority = $frame->orderedPrefix->packed()->payload(0);
                self::assertInstanceOf(PeerPlacementQueryDTO::class, PeerDTO::fromWire($authority));
                $payloads = [$authority, ...$orders, $frame->toJson()];
                $seq = $session->counters()->sent;
                $writer = $node->link();
                $position = $writer->uploadOutboundPosition();
                $resend = new ReflectionProperty($session, 'resendBytes');
                $before = $resend->getValue($session);
                $bytes = 0;
                foreach ($payloads as $payload) {
                    $bytes += strlen($payload);
                    $expected[] = PeerSessionWire::line(PeerSessionEnvelope::numbered(++$seq, $session->receivedThrough(), $payload));
                }
                self::assertTrue($server->sendToNode($peer, $frame));
                self::assertSame($seq, $session->counters()->sent);
                self::assertSame($before + $bytes, $resend->getValue($session));
                self::assertSame(0, new ReflectionProperty($session, 'waitingBytes')->getValue($session));
                self::assertSame($position + array_sum(array_map('strlen', $expected)) + count($expected), $writer->uploadOutboundPosition());
                return true;
            },
        );
        $leader = new ClusterPlacement('a', $mesh, $this->createStub(PlacementExecutor::class), peerCleanup: $cleanup);
        $leader->onBecameLeader(1000.0, 1);
        $level = Logger::writeLevel();
        try {
            Logger::setWriteLevel(LogLevel::Error);
            for ($i = 0; $orderBytes < $bytes; ++$i) {
                $leader->stopAgentOnNode('reader', (string)$i, 'b');
            }
        } finally {
            Logger::setWriteLevel($level);
        }
        return $leader;
    }

    /**
     * Register the scripted transport with the master's normal read, tick, write and close guard.
     *
     * @param EventLoop $loop Loop to receive the link's readiness
     * @param string $node Node owning the link
     * @param PeerLink $link Client with a ready scripted socket
     */
    private function bindPeerClient(EventLoop $loop, string $node, PeerLink $link): void
    {
        $daemon = $this->getMockBuilder(DaemonManager::class)->disableOriginalConstructor()
            ->onlyMethods(['createSignalRouter', 'createAgentManagerDaemon'])->getMock();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'registerClientSocket')->invoke($daemon, $this->network->server($node), $link);
    }

    /** @return int Maximum numbered frames prepared per writable portion */
    private function sessionFrameBudget(): int
    {
        return Closure::bind(static fn (): int => PeerLink::SESSION_FRAMES_PER_WRITE, null, PeerLink::class)();
    }

    /** @return int Native FIFO capacity of the peer link used by the scenario */
    private function socketBufferLimit(): int
    {
        return Closure::bind(static fn (): int => PeerLink::MAX_WRITE_BUFFER_BYTES, null, PeerLink::class)();
    }

    /** Install a recording DB sink in b's current process. */
    private function registerReceivingSink(): void
    {
        $sink = $this->createStub(DbSyncSink::class);
        $sink->method('applyRemoteDbSync')->willReturnCallback(function (string $node, string $type, SignalDTO $signal): void {
            $this->delivered[] = $signal->data->idString;
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerDbSyncSink($sink));
    }

    /**
     * @param string $expectedLog Session end the peer must report during the handshake
     * @return ScriptedPeerPipe Replacement connection from a to b
     */
    private function redial(string $expectedLog): ScriptedPeerPipe
    {
        $log = tempnam(sys_get_temp_dir(), 'peer-redial');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $pipe = $this->network->link('a', 'b');
            $this->network->run();
            self::assertStringContainsString($expectedLog, (string) file_get_contents($log));
            return $pipe;
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection carrying the updates
     * @param string $from Node that sent the frames
     * @return list<array{string, int}> Row ids and their session sequences, in wire order
     */
    private function dbSyncPositions(ScriptedPeerPipe $pipe, string $from = 'a'): array
    {
        $positions = [];
        foreach ($pipe->deliveredFrames($from) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerDbSyncDTO) {
                $positions[] = [$frame->signal->data->idString, json_decode($line, true)[PeerSessionWire::FIELD_SEQUENCE]];
            }
        }
        return $positions;
    }

    /** @param PeerDTO $frame Frame to hand to the live route from a to b */
    private function send(PeerDTO $frame): void
    {
        self::assertTrue($this->network->within('a', fn () => $this->network->server('a')->sendToNode('b', $frame)));
    }
}

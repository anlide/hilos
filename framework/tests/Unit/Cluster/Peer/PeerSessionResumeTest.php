<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Core\Router\SignalData;
use Hilos\Cluster\Peer\Session\PeerAfterHoldFrame;
use Hilos\Cluster\Peer\Session\PeerAfterHold;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\ClusterCommandConstants;
use Closure;
use WeakReference;
use RuntimeException;
use ReflectionMethod;
use ReflectionProperty;
use Random\RandomException;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\ClientSocketDetacher;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerClockProbeDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadGrantedDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\PeerWriteLane;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerPayloadBlocks;
use Hilos\Cluster\Peer\Session\PeerPayloadSnapshot;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Session\PeerSessionRemainder;
use Hilos\Cluster\RtSyncSink;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Environment\EnvAccessor;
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
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Observe application delivery independently of the bytes crossing either connection. */
final class PeerSessionResumeTest extends TestCase
{
    use PeerResendWindowScenario;

    private const int REQUEST_NOW_MS = 1_764_600_000_000;

    private ScriptedPeerNetwork $network;
    /** @var list<string> Row ids delivered to the receiving DB sink, in call order */
    private array $delivered = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork(self::WINDOW_PART_BYTES);
        $this->network->addNode('a', requestNowMs: static fn (): int => self::REQUEST_NOW_MS);
        $this->network->addNode('b', requestNowMs: static fn (): int => self::REQUEST_NOW_MS);
        $this->registerReceivingSink();
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testRedialReplaysOnlyTheMissingSuffixBeforeBootstrap(): void
    {
        $this->network->within('a', fn () => PeerSourceInterestFrames::publish($this->network->server('a'), ['orders'], []));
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
        self::assertSame([
            'peer_hello', PeerResumeConfirmDTO::MESSAGE_TYPE, 'peer_db_sync', 'peer_db_sync', 'peer_db_sync', 'peer_protected_mode_node_report',
        ], array_map(ScriptedPeerTransport::frameType(...), array_slice($lines, 0, 6)));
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
        $this->network->within('a', fn () => PeerSourceInterestFrames::publish($this->network->server('a'), ['orders'], []));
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
        self::assertSame($last, $sender->session->counters()->sent);
        self::assertSame($last, $sender->session->writtenThrough());
        self::assertSame($prefix, $sender->session->counters()->acknowledged);
        self::assertSame([], $this->delivered);

        $third = $this->network->link('b', 'a', self::WINDOW_PART_BYTES);
        $this->network->run();
        self::assertSame($sender, $this->session('a', 'b'));
        self::assertFalse($third->isCut());
        self::assertSame($ids, $this->delivered);
        $this->assertWindowAndBootstrap($third, $prefix, count($ids), []);
    }

    public function testDialerWithAFullResendWindowCanAnswerThePeerBootstrap(): void
    {
        $server = $this->network->server('a');
        $sink = $this->createStub(RtSyncSink::class);
        $answers = [];
        $sink->method('answerSourceInterest')->willReturnCallback(
            function (PeerNodeSession $peer, array $added, int $number) use ($server, &$answers): void {
                $server->sendSourceInterestAnswered($peer, $number, []);
                $session = $this->session('a', 'b')->session;
                $answers[] = [$session->counters()->acknowledged, $session->writtenThrough(), $session->counters()->sent];
            },
        );
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $this->network->within('b', fn () => PeerSourceInterestFrames::publish($this->network->server('b'), ['orders'], []));
        $first = $this->network->link('a', 'b', PeerSession::RESEND_LIMIT_BYTES * 2);
        $this->network->run();
        $sender = $this->session('a', 'b');
        $prefix = $sender->session->writtenThrough();
        $ids = $this->cutWithFullResendWindow($first, 'b');
        $answers = [];
        $this->network->within('b', fn () => PeerSourceInterestFrames::publish($this->network->server('b'), ['orders', 'next'], []));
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
        $held = $this->session('a', 'b');
        $sender = $held->session;
        $first = $sender->writtenThrough() + 1;
        $writer = $held->link();
        $pipe->hold('a');
        $expected = [];
        $releaseBytes = $this->socketBufferLimit() * 2;
        for ($remaining = PeerSession::RESEND_LIMIT_BYTES; $remaining > 0; $remaining -= $size) {
            $id = (string)count($expected);
            $expected[] = $id;
            $size = min($id === '0' ? $releaseBytes : self::WINDOW_PART_BYTES, $remaining);
            $padding = $size - strlen($this->packForSession($this->fact($id, ''), $held));
            $this->send($this->fact($id, str_repeat('x', $padding)));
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
            $padding = $size - strlen($this->packForSession($this->fact($id, ''), $held));
            $this->send($this->fact($id, str_repeat('y', $padding)));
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
        $this->network->within('a', fn () => PeerSourceInterestFrames::publish($this->network->server('a'), ['orders'], []));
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
            $padding = $size - strlen($this->packForSession($this->fact((string)$i, ''), $sender));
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
        // The welcome was written before confirmation. The decision and standalone receipt occupy the other slots.
        $firstPortion = $this->sessionFrameBudget() - 2;
        self::assertSame([
            PeerResumeDecisionDTO::MESSAGE_TYPE,
            PeerSessionAckDTO::MESSAGE_TYPE,
            ...array_fill(0, $firstPortion, PeerDbSyncDTO::MESSAGE_TYPE),
            PeerProtectedModeNodeReportDTO::MESSAGE_TYPE,
            ...array_fill(0, $frames - $firstPortion, PeerDbSyncDTO::MESSAGE_TYPE),
        ], array_slice($types, 1, $frames + 3));
        foreach (array_slice($second->deliveredFrames('a'), 4 + $frames) as $wire) {
            $frame = PeerDTO::fromWire($wire);
            if ($frame instanceof PeerTopicChangeDTO) {
                self::assertNotSame(PeerTopicName::SourceInterest, $frame->topic);
            }
        }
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
                $prefix + $id, $held->session->receivedThrough(), $this->packForSession($this->fact((string)$id), $held),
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
        $this->network->within('a', fn () => $this->network->server('a')->request('b',
            new PeerPlaceAgentDTO('reader', '1', new PlacementId('a', 1, 1)), static function (): void {}));
        $this->network->within('a', fn () => $this->network->server('a')->request('b',
            new PeerAgentRestartDTO('after-rt', 'a', 'reader', '1', null, false), static function (): void {}));
        self::assertSame($sent + 2, $a->session->counters()->sent);
        [$new, $dialer, $acceptor] = $this->resumeWithDecisionReady();
        self::assertSame($oldA, $a->link());
        self::assertSame($oldB, $b->link());
        $this->readPrefix('a', $oldA);
        self::assertSame([], $seen, 'Only the prefix of the cut line reached its original reader');
        self::assertSame([], $this->delivered);
        $this->acceptDecisionBeforeOldClose($dialer, $acceptor);
        self::assertSame($dialer, $a->link());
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
        self::assertSame([], $seen, 'The rest of the cut line still waits on the replacement');
        $this->network->run(); // Replay drains before the manual RT pass can take its slot.
        $this->network->within('a', fn () => $dialer->rtSyncStream()->pump(new RtWorkBudget()));
        $this->network->run();

        self::assertTrue($old->isCut());
        self::assertFalse($new->isCut());
        self::assertSame(['b-prefix', 'b-missing'], $seen);
        self::assertSame(['a-prefix', 'a-missing'], $this->delivered);
        $placement = array_values(array_filter(
            array_map(PeerDTO::fromWire(...), $new->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerPlaceAgentDTO || $frame instanceof PeerAgentRestartDTO,
        ));
        self::assertSame(
            [PeerPlaceAgentDTO::class, PeerAgentRestartDTO::class],
            array_map(static fn (PeerDTO $frame): string => $frame::class, $placement),
        );
        foreach (['a' => 'b', 'b' => 'a'] as $node => $peer) {
            $held = $this->session($node, $peer);
            self::assertSame($node === 'a' ? $a : $b, $held);
            self::assertSame($a->id, $held->id);
            self::assertSame([], $this->network->membership($node)->left);
            self::assertSame($held->session->writtenThrough(), $held->session->counters()->acknowledged);
            self::assertNotContains($tail->toJson(), $old->deliveredFrames($node));
            self::assertNotContains($tail->toJson(), $new->deliveredFrames($node));
            self::assertSame([], $this->dbSyncPositions($old, $node));
            self::assertSame($node === 'a' ? ['a-prefix', 'a-missing'] : ['b-prefix', 'b-missing'],
                array_column($this->dbSyncPositions($new, $node), 0));
        }
    }

    /** The source finishes its granted upload and releases its window through the replacement writer. */
    public function testAReleaseAfterReplacementFollowsTheGrantedPortionOnTheNewWriter(): void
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
        $heldB = $this->session('b', 'a');
        $oldB = $heldB->link();
        $before = count($old->deliveredFrames('b'));
        $session = $heldB->session;
        $first = $session->writtenThrough() + 1;
        $ack = $session->receivedThrough();
        $prefix = $this->queuePartialPrefix('b', 'a');
        [$new, $dialer, $acceptor] = $this->resumeWithDecisionReady();
        $this->readPrefix('a', $oldA);
        $this->acceptDecisionBeforeOldClose($dialer, $acceptor);
        self::assertTrue($oldB->isReplaced());
        self::assertFalse($oldB->hasPendingWrite(), 'The replaced link drops the rest of its cut line');
        self::assertSame([], array_slice($old->deliveredFrames('b'), $before));

        $end = $oldB->uploadOutboundPosition();
        $this->network->within('b', $source->afterDispatch(...));
        $this->network->within('b', $source->afterDispatch(...));
        self::assertSame($end, $oldB->uploadOutboundPosition(), 'The replaced link takes no release');
        self::assertFalse($oldB->hasPendingWrite());
        self::assertSame(8, $receiver->inspect()['usedBytes']);
        self::assertFalse($oldB->shouldClose());

        $this->network->run();
        self::assertTrue($old->isCut());
        self::assertSame([], array_slice($old->deliveredFrames('b'), $before));
        $missingPayload = $this->packForSession($this->fact('b-missing', origin: 'b'), $heldB);
        self::assertSame([
            (new PeerSessionAckDTO($ack))->toJson(),
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first, $ack, $this->packForSession($prefix, $heldB))),
            (new PeerProtectedModeNodeReportDTO(null, null, null, null, null))->toJson(),
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first + 1, $ack, $missingPayload)),
        ], array_slice($new->deliveredFrames('b'), 2, 4));
        $uploads = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_slice($new->deliveredFrames('b'), 6));
        self::assertSame(['peer_signal', 'peer_upload_release'], array_column($uploads, 'type'));
        self::assertSame([5, 6], array_column($uploads, 'uploadSeq'));
        self::assertSame([3, 4], array_column($uploads, 'uploadAck'));
        self::assertSame($granted->reservationId, $uploads[0]['uploadReservation']['reservationId']);
        self::assertSame($granted->reservationId, $uploads[1]['reservationId']);
        self::assertSame(0, $uploads[1]['remainingBytes']);
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame([], $this->network->membership('b')->left);
        $oldA->close();
        $oldB->close();
        $this->network->within('b', $source->afterDispatch(...));
        self::assertSame(0, $source->inspect()['usedBytes']);
        self::assertCount(2, $receipts);
        self::assertSame(8, $receiver->inspect()['usedBytes']);
        $receiver->onUploadConsumed($worker, [...$receipts, ...$receipts]);
        self::assertSame(0, $receiver->inspect()['usedBytes']);
    }

    /** @param bool $combined Whether the frames enter as one numbered span */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLargeFactWithAnOrdinaryControlKeepsItsWriter(bool $combined): void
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
        $resync = new PeerTopicResyncDTO(PeerTopicName::PlacementView);
        if ($combined) {
            $this->sendSpan($held, [$fact, $resync]);
        } else {
            $this->send($fact);
            $this->send($resync);
        }
        $this->network->run();
        self::assertSame($writer, $held->link());
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame(['large'], $this->delivered);
        self::assertSame([
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first, $ack, $this->packForSession($fact, $held))),
            PeerSessionWire::line(PeerSessionEnvelope::numbered($first + 1, $ack, $resync->toJson())),
        ], array_slice($pipe->deliveredFrames('a'), $offset, 2));
        self::assertSame($first + 1, $held->session->counters()->acknowledged);
    }

    /**
     * @param int $extra Ordinary bytes beyond the inclusive native cap
     * @param bool $withPing Whether an unnumbered ping also takes space
     */
    #[TestWith([0, false])]
    #[TestWith([1, false])]
    #[TestWith([0, true])]
    #[TestWith([1, true])]
    public function testOrdinaryNeighborsOfALargeFactRetainTheirCap(int $extra, bool $withPing): void
    {
        $limit = $this->socketBufferLimit();
        $this->network->link('a', 'b', $limit);
        $this->network->run();
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $fact = $this->fact('large', str_repeat('x', $limit));
        $resync = new PeerTopicResyncDTO(PeerTopicName::PlacementView);
        $ping = new PeerPingDTO('alongside');
        $ordinary = strlen(PeerSessionWire::line(PeerSessionEnvelope::numbered(
            $held->session->writtenThrough() + 2, $held->session->receivedThrough(), $resync->toJson(),
        ))) + 1;
        $this->sendSpan($held, [$fact, $resync]);
        if ($withPing) {
            $writer->sendFrame($ping);
        }
        $empty = new PeerPingDTO('');
        $padding = $limit - $ordinary - strlen($empty->toJson()) - 1 - ($withPing ? strlen($ping->toJson()) + 1 : 0);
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
        $this->sendSpan($writer->nodeSession(), array_fill(0, $count, $fact));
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
        $padding = $size - strlen($this->packForSession($this->fact('full', ''), $sender));
        $this->send($this->fact('full', str_repeat('x', $padding)));
        $first->cut();
        $this->network->run();

        // Drive the welcome and attach directly to isolate the native FIFO from the server's bootstrap sends.
        $pipe = $this->network->link('b', 'a', $socketLimit + 1);
        [$writer] = array_values($this->network->server('a')->getClients());
        $welcome = new PeerWelcomeDTO(PeerProtocol::VERSION, 'a', 'Node a', NodeRole::Master, [], PeerTestMarkers::onWire(),
            PeerTestStart::SAME, PeerTestLimits::onWire(), true, voting: PeerTestVoting::forRole('a'), session: PeerTestSession::fresh())->toJson();
        $writer->sendEncodedFrame($welcome, PeerWelcomeDTO::delivery()->writeLane());
        $sender->attachTo($writer, $prefix);
        $end = $writer->uploadOutboundPosition();
        $sender->session->receive(PeerSessionEnvelope::acknowledgement($prefix + 1));
        self::assertFalse($writer->hasRemovedUploadThrough($end));
        $writer->write();
        self::assertSame($welcome . "\n", $pipe->dialerEnd()->read($socketLimit + 1));
        $template = PeerSessionWire::line(PeerSessionEnvelope::numbered(
            $prefix + 1, $sender->session->receivedThrough(), $this->packForSession($this->fact('full', '@'), $sender),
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
        $writer->sendEncodedFrame(str_repeat(' ', $socketLimit - 1), PeerWriteLane::Unguaranteed);
        $writer->write();
        self::assertFalse($writer->shouldClose());
        self::assertSame($socketLimit, strlen($pipe->dialerEnd()->read($socketLimit + 1)));
        $writer->sendEncodedFrame(str_repeat(' ', $socketLimit), PeerWriteLane::Unguaranteed);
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
            $first = $this->getUploadInput('browser')->observeOpening('file', true);
            $this->demands['browser']['file'] = new UploadMemoryCreditDemand($request, $first);
            $this->remoteUploads['browser']['file'] = new UploadMemoryRemoteUpload(
                $this->pool, $this->peer($closing->nodeSession()), 'browser', 'file', 1, true,
            );
        }, $master, UploadMemoryMaster::class)();
        if ($replace && (!$nested || !$silence)) {
            $first->hold('a');
            $first->hold('b');
            [, $dialer] = $this->resumeWithDecisionReady();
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
        $router->method('queueGuardedSignal')->willReturnCallback(function () use ($nested, $failure): never {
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
            self::assertSame($ended ? [$departure, $failure] : [], $reported);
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
            self::assertSame($successor->link(), $server->uploadSessionToNode('b')?->writer());
            $this->send($this->fact('fresh'));
            $this->network->run();
            self::assertSame(['fresh'], $this->delivered);
            return;
        }
        self::assertSame($ended ? null : $held->id, $server->sessionClaimFor('b')?->id);
        if ($replace) {
            self::assertSame($held->link(), $server->uploadSessionToNode('b')?->writer());
        } elseif (!$silence) {
            self::assertNull($held->link());
        }
        if (!$ended) {
            $this->network->within('a', static function () use ($held): void {
                Hilos::$sr = new SignalRouter();
                $held->session->end(PeerSessionEndReason::Left);
                $gone = Hilos::$sr->getNextQueuedSignal();
                self::assertSame('file', $gone->data->data->clientUploadId);
                self::assertNull($gone->data->data->phase);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            });
        }
    }

    /** @param bool $silence Whether the writer closes on silence or after an announced leave */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWriterClosePreservesTheSessionEntropyFailure(bool $silence): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $writer = $held->link();
        if ($silence) {
            Closure::bind(function (): void {
                $this->lastHeardAt -= $this->linkTimeoutSec;
                $this->onTick();
            }, $writer, PeerLink::class)();
        } else {
            $held->announcedLeave = true;
        }
        $entropy = new RandomException('Entropy unavailable at departure');
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('noteNodeUnreachable')->willThrowException($entropy);
        try {
            $this->network->within('a', static function () use ($sink, $writer): void {
                Hilos::$cluster->registerRtSyncSink($sink);
                $writer->close();
            });
            self::fail('The closer must receive the session failure');
        } catch (ClusterException $failure) {
            self::assertSame($entropy, $failure->getPrevious());
        }
        self::assertSame($silence ? PeerSessionEndReason::Silence : PeerSessionEndReason::Left, $held->session->endReason());
        self::assertNull($held->link());
        self::assertFalse($this->network->server('a')->hasActiveLinkToNode('b'));
    }

    /** @param string $offerFailure Kind of failure when offering an already numbered position */
    #[TestWith(['ordinary'])]
    #[TestWith(['entropy'])]
    #[TestWith(['wrapped entropy'])]
    public function testNumberedSendPropagatesWriterCloseEntropy(string $offerFailure): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $held->announcedLeave = true;
        $position = $held->session->nextPosition();
        $written = $held->session->writtenThrough();
        $acknowledged = $held->session->counters()->acknowledged;
        $offerEntropy = new RandomException('Entropy unavailable while offering the numbered frame');
        $closeEntropy = new RandomException('Entropy unavailable at departure');
        $failure = match ($offerFailure) {
            'ordinary' => new RuntimeException('Writer could not take the numbered frame'),
            'entropy' => $offerEntropy,
            'wrapped entropy' => new ClusterException('Nested peer close failed', previous: $offerEntropy),
        };
        new ReflectionProperty(PeerSession::class, 'offer')->setValue($held->session, static function () use ($failure): never {
            throw $failure;
        });
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('noteNodeUnreachable')->willThrowException($closeEntropy);
        try {
            $this->network->within('a', function () use ($sink): void {
                Hilos::$cluster->registerRtSyncSink($sink);
                $this->network->server('a')->sendToNode('b', $this->fact('numbered'));
            });
            self::fail('The sender must receive the original entropy failure');
        } catch (RandomException $raised) {
            self::assertSame($offerFailure === 'ordinary' ? $closeEntropy : $offerEntropy, $raised);
        }
        self::assertSame($position + 1, $held->session->nextPosition());
        self::assertSame($written, $held->session->writtenThrough());
        self::assertSame($acknowledged, $held->session->counters()->acknowledged);
        self::assertSame(PeerSessionEndReason::Left, $held->session->endReason());
        self::assertNull($writer->getSocket());
        self::assertNull($held->link());
        self::assertFalse($this->network->server('a')->hasActiveLinkToNode('b'));
    }

    public function testStopPropagatesSilentWriterEntropyAfterClosingRemainingLinks(): void
    {
        $this->network->addNode('c');
        $this->network->link('b', 'a');
        $this->network->link('c', 'a');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $silent = $held->link();
        $remaining = $this->session('a', 'c')->link();
        Closure::bind(function (): void {
            $this->lastHeardAt -= $this->linkTimeoutSec;
            $this->onTick();
        }, $silent, PeerLink::class)();
        $entropy = new RandomException('Entropy unavailable while a silent peer departs');
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('noteNodeUnreachable')->willThrowException($entropy);
        try {
            $this->network->within('a', static function () use ($sink, $server): void {
                Hilos::$cluster->registerRtSyncSink($sink);
                $server->stop();
            });
            self::fail('The server must surface the original entropy failure');
        } catch (RandomException $raised) {
            self::assertSame($entropy, $raised);
        }
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertNull($silent->getSocket());
        self::assertNull($remaining->getSocket());
        self::assertSame([], $server->getClients());
    }

    /** @param bool $entropy Whether the second interruption also fails to obtain entropy */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testRetirementReleasesEveryWindowWhenOneBrowserNotificationFails(bool $entropy): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $master = new UploadMemoryMaster('a');
        $server->setUploadMemoryMaster($master);
        $master->setTestLimit(2);
        Closure::bind(function () use ($held): void {
            foreach (['first', 'second'] as $file) {
                $request = new UploadCreditRequestSignalData('browser', $file, 1);
                $first = $this->getUploadInput('browser')->observeOpening($file, true);
                $this->demands['browser'][$file] = new UploadMemoryCreditDemand($request, $first);
                $remote = new UploadMemoryRemoteUpload($this->pool, $this->peer($held), 'browser', $file, 1, true);
                $this->remoteUploads['browser'][$file] = $remote;
                $remote->reserveNext();
            }
        }, $master, UploadMemoryMaster::class)();
        self::assertSame(2, $master->inspect()['usedBytes']);
        $pending = $held->uploadStream;
        self::assertTrue($pending->retains(2));
        $gone = [];
        $failure = new PeerTransportException('First browser notification failed');
        $fatal = $entropy ? new RandomException('Entropy unavailable') : null;
        $router = $this->createStub(SignalRouter::class);
        $router->method('queueGuardedSignal')->willReturnCallback(static function ($source, $type, $name, $signal) use (
            &$gone, $failure, $fatal,
        ): void {
            $gone[] = [$signal->data->clientUploadId, $signal->data->phase];
            if (count($gone) === 1) {
                throw $failure;
            }
            if ($fatal !== null) {
                throw $fatal;
            }
        });
        try {
            $this->network->within('a', static function () use ($router, $server): void {
                Hilos::$sr = $router;
                $server->stop();
            });
            self::fail('Retirement must surface the notification failure');
        } catch (PeerTransportException | RandomException $raised) {
            self::assertSame($fatal ?? $failure, $raised);
        }
        self::assertSame([['first', null], ['second', null]], $gone);
        self::assertSame(0, $master->inspect()['usedBytes']);
        self::assertFalse($pending->hasWritableFrame());
        self::assertFalse($pending->retains(1));
        self::assertFalse($pending->retains(2));
        self::assertNull($server->uploadSessionToNode('b'));
    }

    /**
     * The old pipe still serves the session before the welcome reaches the dialer. A frame whose receipt
     * stays in flight reaches the application once when replay repeats it after the switch.
     */
    public function testAFrameDeliveredOnTheOldLinkBeforeTheWelcomeIsDeduplicatedOnReplay(): void
    {
        $previous = $this->network->link('a', 'b');
        $this->network->run();
        $this->send($this->fact('1'));
        $this->network->run();
        $receiver = $this->session('b', 'a');
        $prefix = $receiver->session->receivedThrough();
        $duplicates = $receiver->session->counters()->duplicatesDropped;

        $second = $this->network->link('a', 'b');
        $second->hold('b');
        $this->network->run();
        self::assertSame($previous->acceptorEnd(), $receiver->link()?->getSocket());
        $previous->hold('b');
        $this->send($this->fact('2'));
        $this->network->run();
        self::assertSame(['1', '2'], $this->delivered);

        $second->release('b');
        $this->network->run();
        $welcome = PeerDTO::fromWire($second->deliveredFrames('b')[0]);
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);
        self::assertSame($receiver->id, $welcome->session->id);
        self::assertSame($prefix, $welcome->session->receivedThrough);
        self::assertSame([['2', $prefix + 1]], $this->dbSyncPositions($second));
        self::assertSame($duplicates + 1, $receiver->session->counters()->duplicatesDropped);
        self::assertSame(['1', '2'], $this->delivered);
    }

    /** @param bool $cleanupFirst Whether the cleanup ticket precedes the returning client's hello */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testResumingANumberedSuffixSharesTheCleanupPortion(bool $cleanupFirst): void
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
        $frames = [];
        $expected = [];
        $ack = $session->receivedThrough();
        for ($i = 1; $i <= $this->sessionFrameBudget() * 2; ++$i) {
            $frame = $this->fact("retained-{$i}");
            $frames[] = $frame;
            $expected[] = PeerSessionWire::line(PeerSessionEnvelope::numbered($last + $i, $ack, $this->packForSession($frame, $node)));
        }
        $this->sendSpan($node, $frames);
        $loop = new EventLoop();
        $cleanup->bind($loop);
        try {
            while ($loop->hasReadyWork()) {
                $loop->tick();
            }
            $second = $this->network->link('b', 'a', $this->socketBufferLimit());
            $this->network->within('b', $this->network->server('b')->onTick(...));
            self::assertNull($node->link());
            $candidate = array_values($server->getClients())[0];
            $this->network->within('a', $candidate->read(...));
            $this->network->within('a', $candidate->write(...));
            $this->network->within('b', $this->network->server('b')->onTick(...));
            self::assertNull($node->link(), 'The confirmation awaits the client ticket alongside cleanup');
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
            self::assertSame($cleanupFirst ? PeerCleanup::STEPS_PER_TURN : PeerCleanup::STEPS_PER_TURN - 1, $seen[0]);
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
            $received = array_slice($lines, $start);
            self::assertSame($expected, array_values(array_intersect($received, $expected)));
            self::assertContains((new PeerProtectedModeNodeReportDTO(null, null, null, null, null))->toJson(), $lines);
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
                $this->sendSpan($node, [$this->fact("batch-{$batch}"), new PeerTopicResyncDTO(PeerTopicName::HostedAgents)]);
                $writer->sendFrame(new PeerPingDTO('alongside'));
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

    public function testFullReceiptsRetireEachNumberedLeafOnce(): void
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
            $this->sendSpan($node, [$this->fact((string)$batch, str_repeat('x', $size)), new PeerTopicResyncDTO(PeerTopicName::HostedAgents)]);
            $node->link()->sendFrame(new PeerPingDTO('alongside'));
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
     * Numbered frames held by either old writer come through its successor. Pings remain local to the old writer.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testNumberedFramesHeldByAReplacedLinkReplayWithoutItsPing(bool $partial): void
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        $expected = [];
        $pings = [];
        foreach (['a' => 'b', 'b' => 'a'] as $node => $peer) {
            $held = $this->session($node, $peer);
            $seq = $held->session->writtenThrough();
            $ack = $held->session->receivedThrough();
            $fact = $this->fact($node, origin: $node);
            $ping = new PeerPingDTO($node);
            $resync = new PeerTopicResyncDTO(PeerTopicName::HostedAgents);
            if ($partial) {
                for ($i = 0; $i < $this->sessionFrameBudget() - 1; ++$i) {
                    $held->link()->sendFrame(new PeerPingDTO('before'));
                }
            }
            $expected[$node] = [
                PeerSessionWire::line(PeerSessionEnvelope::numbered($seq + 1, $ack, $this->packForSession($fact, $held))),
                PeerSessionWire::line(PeerSessionEnvelope::numbered($seq + 2, $ack, $resync->toJson())),
            ];
            $pings[$node] = $ping->toJson();
            $held->link()->sendFrame($fact);
            $held->link()->sendFrame($resync);
            $held->link()->sendFrame($ping);
            self::assertSame($seq + ($partial ? 1 : 2), $held->session->writtenThrough());
        }
        [$replacement, $dialer, $acceptor] = $this->resumeWithDecisionReady();
        $this->acceptDecisionBeforeOldClose($dialer, $acceptor);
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
        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        $this->network->within('b', $acceptor->write(...));
        $this->network->within('a', $dialer->read(...));
        $this->network->within('a', $dialer->write(...));
        // The acceptor checks its activation timer before issuing the decision, the dialer on taking it.
        if ($node === 'a') {
            $this->network->within('b', $acceptor->read(...));
            $this->network->within('b', $acceptor->write(...));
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
            self::assertSame($old, $server->uploadSessionToNode($peer)?->writer());
            self::assertSame($old, $held->link());
            self::assertFalse($old->isReplaced());
            $seq = $held->session->writtenThrough() + 1;
            $stop = new PeerStopAgentDTO('reader', $node, 1, 'after-resume');
            $this->network->within($node, fn () => $server->request($peer, $stop, static function (): void {}));
            $old->write();
            $this->network->within($peer, $oldReader->read(...));
            $request = new PeerRequestWire(1, self::REQUEST_NOW_MS + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS);
            $payload = '{"after":0,' . substr($request->line($stop), 1);
            $wire = PeerSessionWire::line(PeerSessionEnvelope::numbered($seq, $held->session->receivedThrough(), $payload));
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

    /** @param list<string> $remaining Announced socket set while replacing the writer */
    #[TestWith([[]])]
    #[TestWith([['remaining-tab']])]
    public function testAReplacementDeliversConnectionChangesOnTheResumedSession(array $remaining): void
    {
        $sender = $this->network->server('a');
        $local = new ClusterClientLocation('a');
        $remote = new ClusterClientLocation('b');
        $this->network->within('a', static function () use ($sender, $local): void {
            Hilos::$cluster->registerClientConnections($local);
            $delta = $local->diffLocal(['original-tab']);
            $sender->broadcastConnectionsDelta($delta['opened'], $delta['closed']);
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientConnections($remote));

        $first = $this->network->link('b', 'a');
        $this->network->run();
        $sessionId = $sender->sessionClaimFor('b')->id;
        self::assertSame(['original-tab'], $remote->remoteAcceptKeys());

        $first->hold('b');
        $first->hold('a');
        $this->network->within('a', static function () use ($sender, $local, $remaining): void {
            $delta = $local->diffLocal($remaining);
            $sender->broadcastConnectionsDelta($delta['opened'], $delta['closed']);
        });
        $this->network->run();
        self::assertSame(['original-tab'], $remote->remoteAcceptKeys());

        $second = $this->network->link('a', 'b');
        $this->network->run();
        $first->release('b');
        $this->network->run();
        self::assertTrue($first->isCut());
        self::assertFalse($second->isCut());
        self::assertSame($sessionId, $sender->sessionClaimFor('b')->id);
        self::assertSame($remaining, $remote->remoteAcceptKeys());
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
        $held = $this->session('a', 'b');
        $fact = $this->fact('wire');
        $packedFact = $this->packForSession($fact, $held);
        $probe = new PeerClockProbeDTO('sample');
        $stream = new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack(str_repeat('a', 32), 1, 0, RtSyncStreamStatus::Applied));
        $this->send($fact);
        $this->send($probe);
        $this->send($stream);
        $this->network->run();
        self::assertSame([
            $probe->toJson(),
            '{"seq":' . $next . ',"ack":' . $cursor . ',' . substr($packedFact, 1),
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
        $resync = new PeerTopicResyncDTO(PeerTopicName::HostedAgents);
        $probe = new PeerClockProbeDTO('sample');
        $receipt = new PeerSessionAckDTO(1);
        yield 'number before activation' => [false, $resync, $numbered];
        yield 'receipt before activation' => [false, $receipt, []];
        yield 'missing control positions' => [true, $resync, []];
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


    public function testPlacementAndDependentRestartTakePositionsWithAnOpenRtWrite(): void
    {
        $pipe = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $held = $this->session('a', 'b');
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $stream = $held->writer()->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $offset = count($pipe->deliveredFrames('a'));
        $seq = $held->session->counters()->sent;

        $place = new PeerPlaceAgentDTO('reader', '1', new PlacementId('a', 1, 1));
        $restart = new PeerAgentRestartDTO('after-place', 'a', 'reader', '2', null, false);
        $this->network->within('a', static function () use ($server, $place, $restart): void {
            $server->request('b', $place, static function (): void {});
            $server->request('b', $restart, static function (): void {});
        });
        self::assertSame($seq + 2, $held->session->counters()->sent);
        $held->writer()->sendFrame(new PeerPingDTO('ready'));
        $this->network->run();
        $types = array_map(ScriptedPeerTransport::frameType(...), array_slice($pipe->deliveredFrames('a'), $offset));
        self::assertContains(PeerPingDTO::MESSAGE_TYPE, $types);
        self::assertContains(PeerPlaceAgentDTO::MESSAGE_TYPE, $types);
        self::assertContains(PeerAgentRestartDTO::MESSAGE_TYPE, $types);
        self::assertSame(0, $this->session('b', 'a')->rtSyncStream()->incomingCompletedThrough());

        $this->network->within('a', fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        $positions = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_slice($pipe->deliveredFrames('a'), $offset));
        $numbered = array_filter($positions, static fn (array $line): bool => isset($line[PeerSessionWire::FIELD_SEQUENCE]));
        self::assertSame([$seq + 1, $seq + 2], array_column($numbered, PeerSessionWire::FIELD_SEQUENCE));
        self::assertSame([PeerPlaceAgentDTO::MESSAGE_TYPE, PeerAgentRestartDTO::MESSAGE_TYPE], array_column($numbered, PeerDTO::TYPE));
        self::assertSame($seq + 2, $held->session->counters()->acknowledged);
    }

    /** Numbered order frames and pings share the same bounded writable portion. */
    public function testOrderedStopsAndFollowingPingsDrainInBoundedPortions(): void
    {
        $pipe = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $session = $this->session('a', 'b');
        $writer = $session->link();
        $first = $session->session->writtenThrough() + 1;
        $offset = count($pipe->deliveredFrames('a'));
        $portion = $this->sessionFrameBudget();
        $blocks = new PeerPayloadBlocks();
        $expected = [];
        for ($i = 0; $i < $portion * 2; ++$i) {
            $stop = new PeerStopAgentDTO('reader', (string)$i, 1, (string)$i);
            $wire = new PeerRequestWire($i + 1, self::REQUEST_NOW_MS + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS);
            $blocks->append(PeerSessionWire::packAfter($wire->line($stop), $stop->frameDelivery(), 0), $stop->getType());
            $expected[] = $stop->toArray();
        }
        self::assertSame(PeerSendAdmission::Accepted, $session->session->sendSpan($blocks->freeze()));
        $numbered = count($expected);
        $pings = [];
        self::assertSame($first + $numbered - 1, $session->session->counters()->sent);
        self::assertSame($first - 1, $session->session->writtenThrough());
        for ($i = 0; $i < $portion * 2; ++$i) {
            $ping = new PeerPingDTO((string)$i);
            $writer->sendFrame($ping);
            $pings[] = $ping->toArray();
        }
        $expected = [...$pings, ...$expected];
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

    public function testFullEagerHandoffLeavesTheStandaloneReceiptForTheNextWake(): void
    {
        $pipe = $this->network->link('a', 'b', $this->socketBufferLimit());
        $this->network->run();
        $held = $this->session('a', 'b');
        $writer = $held->writer();
        $portion = $this->sessionFrameBudget();
        $first = $held->session->nextPosition();
        $this->sendSpan($held, array_fill(0, $portion, new PeerTopicResyncDTO(PeerTopicName::PlacementView)));
        self::assertSame($first + $portion - 1, $held->session->writtenThrough());
        $ack = new PeerSessionAckDTO($held->session->receivedThrough());
        $writer->sendFrame($ack);
        $end = $writer->uploadOutboundPosition();
        $offset = count($pipe->deliveredFrames('a'));
        $loop = new EventLoop();
        try {
            $writer->attachEventLoop($loop, $writer->write(...));
            $loop->tick();
            self::assertSame('', $pipe->acceptorEnd()->read($this->socketBufferLimit()));
            self::assertTrue($loop->hasReadyWork());
            $loop->tick();
            $pipe->acceptorEnd()->read($this->socketBufferLimit());
            $lines = array_slice($pipe->deliveredFrames('a'), $offset);
            self::assertCount($portion, $lines);
            self::assertSame($ack->toJson(), $lines[0]);
            self::assertFalse($writer->hasRemovedUploadThrough($end));
            $loop->tick();
            $pipe->acceptorEnd()->read($this->socketBufferLimit());
            $lines = array_slice($pipe->deliveredFrames('a'), $offset + 1);
            $positions = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
            self::assertSame(range($first, $first + $portion - 1), array_column($positions, PeerSessionWire::FIELD_SEQUENCE));
            self::assertTrue($writer->hasRemovedUploadThrough($end));
        } finally {
            $writer->detachEventLoop();
            $loop->close();
        }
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
        $numbered = array_fill(0, $portion * 2 + 1, new PeerTopicResyncDTO(PeerTopicName::PlacementView));
        $this->sendSpan($held, $numbered);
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
            for ($i = 0; $i < $count; ++$i) {
                $stop = new PeerStopAgentDTO('reader', (string)$i, 1, (string)$i);
                $leaf = PeerPayloadSpan::single($stop->toJson());
                $source->session->sendSpan($leaf);
                $source->link()->write();
                $source->session->receive(PeerSessionEnvelope::acknowledgement($source->session->writtenThrough()));
                $leaves[] = WeakReference::create($leaf);
                $server->request('b', $stop, static function (): void {});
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
        $span = null;
        $leaves = [];
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
            $rows = array_fill(0, PeerPayloadSpan::BLOCK_FRAMES, (string)$i);
            $leaf = PeerPayloadSpan::block($rows, count($rows) * strlen((string)$i));
            $leaves[] = WeakReference::create($leaf);
            $span = PeerPayloadSpan::join($span, $leaf);
        }
        $snapshot = new PeerPayloadSnapshot($span, $cleanup);
        unset($span, $leaf);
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

    public function testJoinedPayloadSpansShareTheirPrefixIndependently(): void
    {
        $shared = PeerPayloadSpan::single('shared', PeerDbSyncDTO::MESSAGE_TYPE);
        $block = PeerPayloadSpan::block(array_fill(0, PeerPayloadSpan::BLOCK_FRAMES, 'stop'), strlen('stop') * PeerPayloadSpan::BLOCK_FRAMES);
        $prefix = PeerPayloadSpan::join($shared, $block);
        foreach (['third', 'second'] as $last) {
            $snapshot = PeerPayloadSpan::join($prefix, PeerPayloadSpan::single($last));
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
        $payload = (new PeerTopicResyncDTO(PeerTopicName::HostedAgents))->toJson();
        $span = PeerPayloadSpan::block([$payload, $payload], 2 * strlen($payload));
        $snapshot = new PeerPayloadSnapshot($span, new PeerCleanup());
        $cap = PeerSessionWire::spanBytes(9, 9, 0, strlen($payload));
        self::assertSame([1 => strlen($payload)], iterator_to_array($snapshot->oversizedFrames(9, 2, 0, $cap)));
        self::assertSame([], iterator_to_array($snapshot->oversizedFrames(9, 2, 0, $cap + 1)));
    }

    public function testLastThrowingCleanupSurrendersItsSnapshotBeforeTerminalExit(): void
    {
        $server = $this->network->server('a');
        $cleanup = new ReflectionProperty($server, 'peerCleanup')->getValue($server);
        $span = null;
        for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN; ++$i) {
            $rows = array_fill(0, PeerPayloadSpan::BLOCK_FRAMES, (string)$i);
            $leaf = PeerPayloadSpan::block($rows, count($rows) * strlen((string)$i));
            $span = PeerPayloadSpan::join($span, $leaf);
        }
        $last = WeakReference::create($leaf);
        $snapshot = new PeerPayloadSnapshot($span, $cleanup);
        $failure = new RuntimeException('terminal reader failed');
        $server->continuePeerCleanup(static function () use ($snapshot, $failure): bool {
            self::assertSame((string)PeerCleanup::STEPS_PER_TURN, $snapshot->payload($snapshot->frames - 1));
            throw $failure;
        });
        unset($snapshot, $span, $leaf);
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
        $blocks = new PeerPayloadBlocks();
        $count = PeerPayloadSpan::BLOCK_FRAMES * (PeerCleanup::STEPS_PER_TURN + 1);
        for ($i = 0; $i < $count; ++$i) {
            $blocks->append((string)$i, PeerDbSyncDTO::MESSAGE_TYPE);
        }
        $session->sendSpan($blocks->freeze());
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
     * A marked request and its saved payload belong to the session across its writer cut.
     */
    public function testCutKeepsTheNumberedRequestOnItsSessionAndSessionEndSurrendersIt(): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $this->send($this->fact('kept'));
        $channel = $writer->rtSyncStream();
        $channel->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $this->network->within('a', static fn () =>
            $server->request('b', new PeerPlaceAgentDTO('reader', '1', new PlacementId('a', 1, 1)), static function (): void {}));
        $window = WeakReference::create(new ReflectionProperty(PeerSession::class, 'outstanding')->getValue($held->session));
        $this->network->within('a', fn () => $server->dropClient($writer));
        self::assertSame($held->id, $server->sessionClaimFor('b')->id);
        self::assertNotNull($window->get());
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $this->network->within('a', $loop->tick(...));
            self::assertSame($channel, $held->rtSyncStream());
            $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
            self::assertNull($server->sessionClaimFor('b'));
            $this->network->within('a', $loop->tick(...));
            $this->network->within('a', $server->stop(...));
            self::assertNull($window->get());
            $channel->releaseWaiting();
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }


    public function testFatalEndedBindingContinuesWithTheNextBindingOnTheSameLoop(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $server = $this->network->server('b');
        $node = $this->session('b', 'a');
        $old = $node->link();
        // The accepting side has seen the dialer take the decision, but the retired pipe has not closed yet.
        [, $dialer, $acceptor] = $this->resumeWithDecisionReady();
        $this->acceptDecisionBeforeOldClose($dialer, $acceptor);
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
            $refused = false;
            $this->session('a', 'b')->link()->sendPackedFrame($this->fact('prepared'), PeerDTO::JSON_ENCODING_FAILURE, $refused);
            self::assertTrue($refused);
            self::assertStringContainsString('Peer send refused: JSON encoding failed for peer_db_sync', (string) file_get_contents($log));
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

    /** @return array{ScriptedPeerPipe, PeerLink, PeerLink} Resume whose decision is readable at the dialer */
    private function resumeWithDecisionReady(): array
    {
        $pipe = $this->network->link('a', 'b', self::WINDOW_PART_BYTES);
        [, $dialer] = array_values($this->network->server('a')->getClients());
        [, $acceptor] = array_values($this->network->server('b')->getClients());
        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        $this->network->within('b', $acceptor->write(...));
        $this->network->within('a', $dialer->read(...));
        $this->network->within('a', $dialer->write(...));
        $this->network->within('b', $acceptor->read(...));
        $this->network->within('b', $acceptor->write(...));
        return [$pipe, $dialer, $acceptor];
    }

    /**
     * @param PeerLink $dialer Resume requester with an unread positive decision
     * @param PeerLink $acceptor Peer that waits for the dialer to switch
     */
    private function acceptDecisionBeforeOldClose(PeerLink $dialer, PeerLink $acceptor): void
    {
        $this->network->within('a', $dialer->read(...));
        $this->network->within('a', fn () => $dialer->sendFrame(new PeerSessionAckDTO($dialer->nodeSession()->session->receivedThrough())));
        for ($turn = 0; $turn < ScriptedPeerNetwork::MAX_ROUNDS && $acceptor->remoteIdentity() === null; ++$turn) {
            $this->network->within('a', $dialer->write(...));
            $this->network->within('b', $acceptor->read(...));
        }
        self::assertNotNull($acceptor->remoteIdentity());
    }

    /** Read a whole oversized donor frame, including its final delimiter, without advancing the other writer. */
    private function readPrefix(string $node, PeerLink $reader): void
    {
        for ($part = 0; $part <= intdiv($this->socketBufferLimit(), self::WINDOW_PART_BYTES); ++$part) {
            $this->network->within($node, $reader->read(...));
        }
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

    /** @param list<PeerDTO> $frames Numbered control payloads in the order they enter the session */
    private function sendSpan(PeerNodeSession $held, array $frames): void
    {
        $blocks = new PeerPayloadBlocks();
        foreach ($frames as $frame) {
            $blocks->append(PeerSessionWire::packAfter($frame->toJson(), $frame->frameDelivery(), $held->outgoingRtRevision()), $frame->getType());
        }
        self::assertSame(PeerSendAdmission::Accepted, $held->session->sendSpan($blocks->freeze()));
    }

    /** @return int Maximum numbered frames prepared per writable portion */
    private function sessionFrameBudget(): int
    {
        return Closure::bind(static fn (): int => PeerLink::SESSION_FRAMES_PER_WRITE, null, PeerLink::class)();
    }

    /** @return int Native FIFO capacity of the peer link used by the scenario */
    private function socketBufferLimit(): int
    {
        return Hilos::$env[EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES]->int();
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
    public function testIncomingAfterHoldRetainsItsReplyThroughAWriterCut(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('b', 'a');
        $server = $this->network->server('b');
        $wire = new PeerRequestWire(17, self::REQUEST_NOW_MS + PeerFrameDelivery::DEFAULT_REQUEST_DEADLINE_MS);
        $reply = $server->newRequestReply($held, $wire);
        $calls = 0;
        $held->acceptIncoming(new PeerAfterHoldFrame(1, 1, ['agent:reader' => true, 'placement:a' => true],
            static function (?PeerRequestReply $original) use ($server, $reply, &$calls): void {
                self::assertSame($reply, $original);
                $server->handleRequest($original, static function () use (&$calls): void {
                    ++$calls;
                });
            }, $reply));

        $pipe->cut();
        $this->network->run();
        self::assertNull($held->writer());
        self::assertSame($held->id, $server->sessionClaimFor('a')->id);
        $stream = $held->rtSyncStream();
        $skip = RtSyncStreamFrame::skip(bin2hex(str_repeat('a', RtSyncStreamFrame::STREAM_ID_BYTES)), 1);
        $this->network->within('b', fn () => $stream->receive($skip));
        self::assertSame(1, $stream->incomingCompletedThrough());
        self::assertSame(0, $calls);
        $this->network->run();
        self::assertSame(1, $calls);

        $replacement = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('b', 'a'));
        $outcomes = array_filter($replacement->deliveredFrames('b'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerRequestOutcomeDTO::MESSAGE_TYPE);
        self::assertCount(1, $outcomes);
        self::assertEquals(new PeerRequestOutcomeDTO($wire->requestId, DeliveryOutcome::Done), PeerDTO::fromWire(reset($outcomes)));
        self::assertSame(1, $calls);
    }

    public function testIncomingAfterHoldOverflowEndsItsExactGeneration(): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('b', 'a');
        $server = $this->network->server('b');
        $dispatch = static fn () => self::fail('Neither held frame can dispatch without RT progress');
        $held->acceptIncoming(new PeerAfterHoldFrame(PeerAfterHold::LIMIT_BYTES, 1, ['agent:reader' => true], $dispatch));
        self::assertNull($held->session->endReason());
        $received = $held->session->receivedThrough();
        $status = PeerAgentStatusDTO::started('reader', null, 1);
        $outcome = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $status);
        self::assertTrue($this->network->within('a', fn () => $this->network->server('a')->sendToNode('b', $outcome)));
        $this->network->run();
        self::assertSame(PeerSessionEndReason::AfterHoldFull, $held->session->endReason());
        self::assertSame($received, $held->session->receivedThrough(), 'An unadmitted frame earns no receipt');
        self::assertNull($server->sessionClaimFor('a'));
        $ended = $server->inspectPeerSessions()[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS];
        self::assertSame('after_hold_full', $ended[0][ClusterCommandConstants::FIELD_SESSION_END_REASON]);
    }

    public function testNumberedSendFromCloseTakesItsPositionForTheNextWriter(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $node = $this->session('a', 'b');
        $link = $node->link();
        $frames = [];
        for ($i = 0; $i <= $this->sessionFrameBudget(); ++$i) {
            $frames[] = $this->fact((string)$i);
        }
        $frames[] = new PeerTopicResyncDTO(PeerTopicName::PlacementView);
        $this->sendSpan($node, $frames);
        $channel = $link->rtSyncStream();
        $channel->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $this->network->within('a', fn () => $server->request('b',
            new PeerPlaceAgentDTO('reader', '1', new PlacementId('a', 1, 1)), static function (): void {}));
        $fact = $this->fact('held');
        $written = $node->session->writtenThrough();
        $sent = $node->session->counters()->sent;
        self::assertGreaterThan($written + $this->sessionFrameBudget(), $sent);
        $end = $link->uploadOutboundPosition();
        // The socket's close sends the frame while the link is on its way out.
        $pipe->afterCut(static fn () => $server->sendToNode('b', $fact));
        $this->network->within('a', fn () => $server->dropClient($link));
        self::assertTrue($pipe->isCut());
        self::assertSame($end, $link->uploadOutboundPosition());
        self::assertSame($sent + 1, $node->session->counters()->sent);
        self::assertSame($written, $node->session->writtenThrough());

        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($node, $this->session('a', 'b'));
        $this->network->within('a', fn () => $channel->pump(new RtWorkBudget()));
        $this->network->run();
        self::assertSame('held', $this->delivered[array_key_last($this->delivered)], 'Its numbered line reaches the node by the next writer');
    }

    /** @param bool $signal Whether the payload is a confirmed signal */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testFullWaitingWindowReportsAnUnwrittenRequest(bool $signal): void
    {
        $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        $size = PeerSession::RESEND_LIMIT_BYTES;
        foreach (['first', 'second'] as $name) {
            $padding = $size - strlen($this->packForSession($this->fact($name, ''), $held));
            $this->send($this->fact($name, str_repeat('x', $padding)));
        }
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $held->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $before = $held->session->counters()->sent;
        $outcomes = [];
        $outcome = static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome->outcome;
        };
        $this->network->within('a', static function () use ($server, $signal, $outcome): void {
            if ($signal) {
                $payload = new SignalDTO(new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                    new SignalName('waiting'), new SignalData());
                $server->sendSignalToNode('b', 'reader', null, $payload, onOutcome: $outcome);
            } else {
                $server->request('b', new PeerAgentRestartDTO('waiting', 'a', 'reader', null, 'b', false), $outcome);
            }
        });
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $held->session->endReason());
        self::assertSame($before + 1, $held->session->counters()->sent);
        $this->network->within('a', $server->onTick(...));
        self::assertSame([DeliveryOutcome::NotDelivered], $outcomes);
    }

    public function testWriteBufferCeilingFromEnvPacesOversizedNumberedFrames(): void
    {
        $limit = 32768;
        $previousEnv = Hilos::$env;
        try {
            putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=' . $limit);
            Hilos::$env = new EnvAccessor();
            $pipe = $this->network->link('a', 'b', $limit * 4);
            $this->network->run();
            $held = $this->session('a', 'b');
            $writer = $held->link();

            // Single numbered payload larger than the env cap (and far below the 8 MiB default) writes in env-sized portions.
            $first = $held->session->writtenThrough() + 1;
            $ack = $held->session->receivedThrough();
            $offset = count($pipe->deliveredFrames('a'));
            $oversized = $this->fact('env-oversized', str_repeat('x', $limit * 2 + 1024));
            $expectedLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($first, $ack, $this->packForSession($oversized, $held)));
            $this->send($oversized);

            $remaining = strlen($expectedLine) + 1;
            $parts = 0;
            while ($writer->hasPendingWrite()) {
                $beforeMoved = $pipe->acceptorEnd()->movedBytes;
                $this->network->within('a', $writer->write(...));
                $written = $pipe->acceptorEnd()->movedBytes - $beforeMoved;
                self::assertSame(min($remaining, $limit), $written);
                self::assertFalse($writer->shouldClose());
                $remaining -= $written;
                ++$parts;
            }
            self::assertSame(0, $remaining);
            self::assertSame(3, $parts);

            $this->network->run();
            self::assertFalse($writer->shouldClose());
            self::assertSame($writer, $held->link());
            self::assertSame(['env-oversized'], $this->delivered);
            self::assertSame([$expectedLine], array_slice($pipe->deliveredFrames('a'), $offset, 1));
            self::assertSame($first, $held->session->counters()->acknowledged);

            // A combined span containing a frame over the env cap splits it out and keeps the link open.
            $spanFirst = $held->session->writtenThrough() + 1;
            $spanAck = $held->session->receivedThrough();
            $spanOffset = count($pipe->deliveredFrames('a'));
            $small = $this->fact('env-span-small', 'ok');
            $spanLarge = $this->fact('env-span-large', str_repeat('y', $limit + 1024));
            $resync = new PeerTopicResyncDTO(PeerTopicName::PlacementView);
            $smallLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($spanFirst, $spanAck, $this->packForSession($small, $held)));
            $spanLargeLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($spanFirst + 1, $spanAck, $this->packForSession($spanLarge, $held)));
            $resyncLine = PeerSessionWire::line(PeerSessionEnvelope::numbered($spanFirst + 2, $spanAck, $resync->toJson()));
            $this->sendSpan($held, [$small, $spanLarge, $resync]);

            $beforeFirst = $pipe->acceptorEnd()->movedBytes;
            $this->network->within('a', $writer->write(...));
            self::assertSame(strlen($smallLine) + 1, $pipe->acceptorEnd()->movedBytes - $beforeFirst);
            self::assertFalse($writer->shouldClose());

            $beforeSecond = $pipe->acceptorEnd()->movedBytes;
            $this->network->within('a', $writer->write(...));
            self::assertSame($limit, $pipe->acceptorEnd()->movedBytes - $beforeSecond);
            self::assertFalse($writer->shouldClose());

            $this->network->run();
            self::assertFalse($writer->shouldClose());
            self::assertSame($writer, $held->link());
            self::assertSame(['env-oversized', 'env-span-small', 'env-span-large'], $this->delivered);
            self::assertSame([$smallLine, $spanLargeLine, $resyncLine], array_slice($pipe->deliveredFrames('a'), $spanOffset, 3));
            self::assertSame($spanFirst + 2, $held->session->counters()->acknowledged);
        } finally {
            Hilos::$env = $previousEnv;
        }
    }

    public function testWriteBufferCeilingFromEnvCapsOrdinaryFrames(): void
    {
        $limit = 32768;
        $previousEnv = Hilos::$env;
        try {
            putenv(EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES->name . '=' . $limit);
            Hilos::$env = new EnvAccessor();
            $this->network->link('a', 'b', $limit * 4);
            $this->network->run();
            $writer = $this->session('a', 'b')->link();

            $empty = new PeerPingDTO('');
            $exactPadding = $limit - strlen($empty->toJson()) - 1;
            $exact = new PeerPingDTO(str_repeat('p', $exactPadding));
            self::assertSame($limit, strlen($exact->toJson()) + 1);

            self::assertTrue($writer->hasPlacementTopicWriteSpace());
            $this->network->within('a', static fn () => $writer->sendFrame($exact));
            self::assertFalse($writer->hasPlacementTopicWriteSpace());
            $this->network->within('a', $writer->write(...));
            self::assertFalse($writer->shouldClose());
            self::assertTrue($writer->hasPlacementTopicWriteSpace());
            $this->network->run();

            $over = new PeerPingDTO(str_repeat('p', $exactPadding + 1));
            self::assertSame($limit + 1, strlen($over->toJson()) + 1);
            $this->network->within('a', static fn () => $writer->sendFrame($over));
            $this->network->within('a', $writer->write(...));
            self::assertTrue($writer->shouldClose());
        } finally {
            Hilos::$env = $previousEnv;
        }
    }

    public function testNewPeerConnectionAndSessionKeepTheStartupCeilingsAfterReload(): void
    {
        $previousEnv = Hilos::$env;
        $envFile = tempnam(sys_get_temp_dir(), 'hilos-peer-ceilings-');
        self::assertIsString($envFile);
        $enabled = EnvConstants::CLUSTER_ENABLED;
        $writeBuffer = EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES;
        $resendWindow = EnvConstants::CLUSTER_SESSION_RESEND_WINDOW_BYTES;
        $afterHold = EnvConstants::CLUSTER_SESSION_AFTER_HOLD_MAX_BYTES;
        $network = new ScriptedPeerNetwork(self::WINDOW_PART_BYTES);

        try {
            file_put_contents($envFile, "{$enabled->name}=true\n{$writeBuffer->name}=4194304\n"
                . "{$resendWindow->name}=67108864\n{$afterHold->name}=75497472\n");
            Hilos::$env = new EnvAccessor();
            Hilos::$env->load($envFile);
            Hilos::$env->prepareNodeMemoryCeilings();

            file_put_contents($envFile, "{$enabled->name}=true\n{$writeBuffer->name}=8388608\n"
                . "{$resendWindow->name}=134217728\n{$afterHold->name}=150994944\n");
            Hilos::$env->reload();
            self::assertSame(8388608, Hilos::$env[$writeBuffer]->int());
            self::assertSame(134217728, Hilos::$env[$resendWindow]->int());
            self::assertSame(150994944, Hilos::$env[$afterHold]->int());

            $network->addNode('a');
            $network->addNode('b');
            $network->link('a', 'b');
            $network->run();
            $server = $network->server('a');
            $held = $server->workingFreezeSession('b');
            self::assertNotNull($held);

            self::assertSame(4194304, new ReflectionProperty(AbstractClient::class, 'maxWriteBufferBytes')->getValue($held->link()));
            self::assertSame(67108864, $held->session->resendWindowBytes());
            self::assertSame(75497472, new ReflectionProperty(PeerServer::class, 'sessionAfterHoldLimitBytes')->getValue($server));
        } finally {
            $network->close();
            Hilos::$env = $previousEnv;
            unlink($envFile);
        }
    }
}

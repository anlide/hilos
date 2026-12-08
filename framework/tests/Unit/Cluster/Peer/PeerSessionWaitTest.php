<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Session\PeerFrameOutcome;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Placement\PlacementStopIndex;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Session\PeerSessionEnd;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Delivery observations outlive their link and keep the original generation during a redial. */
final class PeerSessionWaitTest extends TestCase
{
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testDisconnectedSessionExpiresWithoutRedialAndReportsItsOwnSuffix(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $pipe->hold('a');
        self::assertTrue($this->network->within('a', fn () => $server->sendToNode('b', $this->fact('written'))));
        $this->network->run();
        $deadline = $held->link()->lastHeardAt() + Hilos::$env[EnvConstants::CLUSTER_LINK_TIMEOUT_MS]->int() / TimeConstants::MS_PER_SECOND;
        $pipe->cut();
        $this->network->run();
        self::assertSame($deadline, $held->disconnectDeadline);
        self::assertNull($held->link());
        self::assertTrue($server->sendToNode('b', $this->fact('waiting')));

        $outcomes = [];
        $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use (&$outcomes, $held): void {
            self::assertSame($held->id, $end->sessionId);
            self::assertSame(PeerSessionEndReason::Silence, $end->reason);
            $outcomes[] = $frame->outcome;
        });
        $check = $this->disconnectCheck($held);
        $check($deadline - 0.001);
        self::assertSame($held->id, $server->sessionClaimFor('b')->id);
        $check($deadline);
        self::assertNull($server->sessionClaimFor('b'));
        self::assertSame([], $outcomes);
        $this->network->run();
        self::assertSame([DeliveryOutcome::Unknown, DeliveryOutcome::NotDelivered], $outcomes);

        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($held->id, $server->sessionClaimFor('b')->id);
        self::assertNotContains(PeerDbSyncDTO::MESSAGE_TYPE, array_map(ScriptedPeerTransport::frameType(...), $fresh->deliveredFrames('a')));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAdmissionObservesTheDisconnectDeadlineBeforeTheTimerRuns(bool $resume): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        $server = $this->network->server('a');
        Closure::bind(function (): void {
            $this->lastHeardAt -= $this->linkTimeoutSec;
        }, $held->link(), PeerLink::class)();
        $pipe->cut();
        $this->network->run();
        self::assertNotNull($held->disconnectDeadline);
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $timer = $held->disconnectTimer;
            self::assertSame($held->disconnectDeadline, $timer->getDeadline());
            self::assertNull($held->session->endReason());
            $before = $held->session->counters()->sent;
            if ($resume) {
                $this->network->link('b', 'a');
                $this->network->run();
            } else {
                self::assertFalse($server->sendToNode('b', $this->fact('too-late')));
            }
            self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
            self::assertSame($before, $held->session->counters()->sent);
            self::assertNull($timer->getDeadline());
            self::assertNull($server->sessionClaimFor('b'));
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testOnlyTheCurrentCutAndLoopBindingCanExpireAResumedGeneration(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $original = new EventLoop();
        $replacement = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($original));
            Closure::bind(function (): void {
                $this->lastHeardAt -= 1.0;
            }, $held->link(), PeerLink::class)();
            $first->cut();
            $this->network->run();
            $firstTimer = $held->disconnectTimer;
            $firstCheck = $this->disconnectCheck($held);
            $firstDeadline = $firstTimer->getDeadline();
            $second = $this->network->link('a', 'b');
            $this->network->run();
            self::assertSame($held, $this->session('a', 'b'));
            self::assertNull($firstTimer->getDeadline());
            self::assertNull($held->disconnectDeadline);
            $firstCheck($firstDeadline);
            self::assertNull($held->session->endReason());

            $second->cut();
            $this->network->run();
            $deadline = $held->disconnectTimer->getDeadline();
            self::assertGreaterThan($firstDeadline, $deadline);
            $firstCheck($firstDeadline);
            $firstCheck($deadline);
            self::assertNull($held->session->endReason());
            $formerTimer = $held->disconnectTimer;
            $formerCheck = $this->disconnectCheck($held);
            $server->detachEventLoop();
            self::assertNull($formerTimer->getDeadline());
            self::assertSame($deadline, $held->disconnectDeadline);
            $this->network->within('a', fn () => $server->attachEventLoop($replacement));
            self::assertSame($deadline, $held->disconnectTimer->getDeadline());
            $formerCheck($deadline);
            self::assertNull($held->session->endReason());
            $current = $this->disconnectCheck($held);
            $current($deadline - 0.001);
            self::assertNull($held->session->endReason());
            $current($deadline);
            self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
            self::assertNull($held->disconnectTimer);
        } finally {
            $server->detachEventLoop();
            $replacement->close();
            $original->close();
        }
    }

    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    public function testReboundDeadlineIsCheckedByTheTimerOrGracefulLeave(bool $shuttingDown, bool $due): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $original = new EventLoop();
        $replacement = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($original));
            if ($due) {
                Closure::bind(function (): void {
                    $this->lastHeardAt -= $this->linkTimeoutSec;
                }, $held->link(), PeerLink::class)();
            }
            $pipe->cut();
            $this->network->run();
            $timer = $held->disconnectTimer;
            $callback = Closure::bind(static fn (EventLoopTimer $timer): Closure => $timer->callback, null, EventLoopTimer::class);
            $escaped = $callback($timer);
            $this->network->within('a', fn () => $server->attachEventLoop($replacement));
            $this->network->within('a', $escaped);
            $this->network->within('a', $original->tick(...));
            self::assertNull($held->session->endReason());
            if ($shuttingDown) {
                $current = $callback($held->disconnectTimer);
                $deadline = $held->disconnectDeadline;
                $check = $this->disconnectCheck($held);
                $this->network->within('a', $server->prepareShutdown(...));
                self::assertNull($held->disconnectTimer);
                self::assertNull($held->disconnectDeadline);
                $this->network->within('a', $current);
                $check($deadline);
            }
            $this->network->within('a', $replacement->tick(...));
            self::assertSame($due ? PeerSessionEndReason::Silence : null, $held->session->endReason());
        } finally {
            $server->detachEventLoop();
            $replacement->close();
            $original->close();
        }
    }

    /**
     * @param PeerNodeSession $held Session whose current cut and binding to capture
     * @return Closure(float): void Same deadline check used by the native timer, at the supplied monotonic instant
     */
    private function disconnectCheck(PeerNodeSession $held): Closure
    {
        $generation = $held->disconnectGeneration;
        $check = Closure::bind(fn (float $now) => $this->expireSession($held, $generation, $now), $this->network->server('a'), PeerServer::class);
        return fn (float $now) => $this->network->within('a', fn () => $check($now));
    }

    public function testNumberedSendsDuringACutArriveOnceAfterTheOutstandingSuffix(): void
    {
        $delivered = [];
        $sink = $this->createStub(DbSyncSink::class);
        $sink->method('applyRemoteDbSync')->willReturnCallback(
            static function (string $node, string $type, SignalDTO $signal) use (&$delivered): void {
                $delivered[] = $signal->data->idString;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerDbSyncSink($sink));
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $pipe->hold('a');
        self::assertTrue($this->network->within('a', fn () => $server->sendToNode('b', $this->fact('before-cut'))));
        $this->network->run();
        $pipe->cut();
        $this->network->run();
        self::assertNull($held->link());
        $written = $held->session->writtenThrough();
        self::assertTrue($this->network->within('a', fn () => $server->sendToNode('b', $this->fact('during-cut'))));
        $this->network->within('a', fn () => $server->sendToMaster('b', $this->fact('to-master')));
        self::assertSame($written + 2, $held->session->counters()->sent);
        self::assertSame($written, $held->session->writtenThrough());
        self::assertSame([], $delivered);
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(['before-cut', 'during-cut', 'to-master'], $delivered);
        self::assertSame($held->session->counters()->sent, $held->session->counters()->acknowledged);
    }

    /**
     * Placement frames sent while the writer is closing and an RT write is still unsent wait on the
     * session behind that write, as they would on a working link: numbered at once they would be
     * replayed to the redial ahead of the write they are read behind.
     */
    public function testClosingWriterLeavesAddressedAndBroadcastTurnsForRedial(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $writer = $held->link();
        $server->setRtSyncStreamWake(static function (): void {});
        $stream = $writer->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $before = $held->session->counters()->sent;
        $writer->markShouldClose();
        $addressed = new PeerPlaceAgentDTO('addressed', null, new PlacementId('a', 1, 1));
        $broadcast = new PeerPlaceAgentDTO('broadcast', null, new PlacementId('a', 1, 2));
        self::assertTrue($server->sendToNode('b', $addressed));
        $server->broadcastToNodes($broadcast);
        self::assertTrue($held->waitsForPlacementTurn(), 'Both wait behind the RT write the closing writer never carried');
        self::assertSame($before, $held->session->counters()->sent);
        $pipe->cut();
        $this->network->run();
        $redial = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame($stream, $held->rtSyncStream());
        $this->network->within('a', fn () => $stream->pump(new RtWorkBudget()));
        $this->network->run();
        self::assertFalse($held->waitsForPlacementTurn());
        $order = [];
        $positions = [];
        foreach ($redial->deliveredFrames('a') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerRtSyncStreamDTO) {
                $order[] = PeerRtSyncStreamDTO::MESSAGE_TYPE;
            } elseif ($frame instanceof PeerPlaceAgentDTO && in_array($frame->toJson(), [$addressed->toJson(), $broadcast->toJson()], true)) {
                $order[] = $frame->toJson();
                $positions[] = json_decode($line, true)[PeerSessionWire::FIELD_SEQUENCE];
            }
        }
        self::assertSame([PeerRtSyncStreamDTO::MESSAGE_TYPE, $addressed->toJson(), $broadcast->toJson()], $order,
            'The redial carries the write, then the frames that waited behind it, in the order they were sent');
        self::assertSame($positions[0] + 1, $positions[1]);
    }

    public function testMissingSessionAndLinkLocalFramesRefuseImmediately(): void
    {
        $server = $this->network->server('a');
        self::assertFalse($server->sendToNode('b', $this->fact('no-session')));
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();
        $before = $held->session->counters()->sent;
        $upload = new PeerSignalDTO('a', 'b', 'reader', null, $this->fact('chunk')->signal, new UploadMemoryReservationData('window', 'chunk', 1));
        self::assertFalse($server->sendToNode('b', new PeerPingDTO('requires-link')));
        self::assertTrue($server->sendToNode('b', $upload));
        self::assertSame($before, $held->session->counters()->sent);
        $outcomes = [];
        $server->request('b', new PeerAgentRestartDTO('pending', 'a', 'reader', null, 'b', false),
            static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
        self::assertSame($before + 1, $held->session->counters()->sent);
        $this->network->within('a', fn () => $held->session->end(PeerSessionEndReason::Silence));
        self::assertFalse($server->sendToNode('b', $this->fact('ended')));
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $outcomes);
        self::assertFalse($server->sendToNode('b', $upload));
    }

    /** @param bool $prepared Whether the placement owner indexed the Stops before the cut */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOnlyTheValidatedNumberedPlacementTurnSurvivesACut(bool $prepared): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();
        $before = $held->session->counters()->sent;
        $broken = $this->fact('unencodable', INF);
        self::assertFalse($server->sendToNode('b', $broken));
        $badPrefix = $server->newPlacementPrefix();
        $badPrefix->append($broken->toJson(), $broken->getType());
        foreach ([[$this->fact('valid'), $broken], $badPrefix] as $prefix) {
            self::assertFalse($server->sendToNode('b', new PeerPlacementQueryDTO('bad-prefix', 1, $prefix)));
        }
        self::assertSame($before, $held->session->counters()->sent);
        $stops = [new PeerStopAgentDTO('reader', 'one', 1, 'one'), new PeerStopAgentDTO('reader', 'two', 1, 'two')];
        $ping = new PeerPingDTO('link-local');
        if ($prepared) {
            $prefix = $server->newPlacementPrefix();
            foreach ($stops as $stop) {
                $prefix->append($stop->toJson(), $stop->getType());
            }
        } else {
            $prefix = [$stops[0], $ping, $stops[1]];
        }
        $query = new PeerPlacementQueryDTO('after-stops', 1, $prefix);
        self::assertTrue($server->sendToNode('b', $query));
        self::assertSame($before + 3, $held->session->counters()->sent);
        $redial = $this->network->link('a', 'b');
        $this->network->run();
        $replay = [];
        foreach ($redial->deliveredFrames('a') as $line) {
            self::assertNotSame($ping->toJson(), $line);
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerStopAgentDTO || $frame instanceof PeerPlacementQueryDTO) {
                $replay[] = [json_decode($line, true)[PeerSessionWire::FIELD_SEQUENCE], $frame->toJson()];
            }
        }
        self::assertSame([[$before + 1, $stops[0]->toJson()], [$before + 2, $stops[1]->toJson()], [$before + 3, $query->toJson()]], $replay);
    }

    /**
     * @param bool $pastBoundary Whether a Stop overflows before the main query gets a position
     * @param bool $pageOutcome Whether the boundary position is an addressed browser completion
     */
    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([false, true])]
    public function testDisconnectedOverflowReportsTheLastHeldPositionOnce(bool $pastBoundary, bool $pageOutcome = false): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();
        $before = $held->session->counters()->sent;
        $full = $this->fact('full', str_repeat('x', PeerSession::RESEND_LIMIT_BYTES - strlen($this->fact('full', '')->toJson())));
        self::assertTrue($server->sendToNode('b', $full));
        self::assertTrue($server->sendToNode('b', $full));
        unset($full);
        $outcomes = [];
        $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use ($held, &$outcomes): void {
            self::assertSame($held->id, $end->sessionId);
            self::assertSame(PeerSessionEndReason::ResendBufferFull, $end->reason);
            self::assertSame(DeliveryOutcome::NotDelivered, $frame->outcome);
            $outcomes[] = [$frame->sequence, $frame->frameType];
        });
        $prefix = $server->newPlacementPrefix();
        if ($pastBoundary) {
            $stop = new PeerStopAgentDTO('reader', null, 1, 'final');
            $prefix->append($stop->toJson(), $stop->getType());
        }
        $unwritten = [];
        if ($pageOutcome) {
            $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(SignalConstants::DELIVERY_COMPLETE),
                new WebSocketSignalData(new DeliveryCompleteSignalData('room', 'tab:1'), targetAcceptKey: 'tab'));
            $reply = new PeerFrameReply(PeerClientSignalDTO::MESSAGE_TYPE, static function (string $nodeId) use (&$unwritten): void {
                $unwritten[] = $nodeId;
            });
            self::assertSame(PeerSendAdmission::RetainedOnOverflow,
                $server->sendPageOutcomeToClientNode('b', 'tab', $signal, null, $reply, static fn (): bool => true));
            self::assertSame([], $unwritten);
        } else {
            self::assertSame(!$pastBoundary, $server->sendToNode('b', new PeerPlacementQueryDTO('main', 1, $prefix)));
        }
        self::assertSame($before + 3, $held->session->counters()->sent);
        self::assertFalse($server->sendToNode('b', $this->fact('after-end')));
        $this->network->run();
        $boundaryType = $pageOutcome ? PeerClientSignalDTO::MESSAGE_TYPE
            : ($pastBoundary ? PeerStopAgentDTO::MESSAGE_TYPE : PeerPlacementQueryDTO::MESSAGE_TYPE);
        self::assertSame([
            [$before + 1, PeerDbSyncDTO::MESSAGE_TYPE], [$before + 2, PeerDbSyncDTO::MESSAGE_TYPE],
            [$before + 3, $boundaryType],
        ], $outcomes);
        self::assertSame($pageOutcome ? ['b'] : [], $unwritten);
    }

    /** @param bool $restart Whether the new writer belongs to a fresh generation */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testCapturedRouteUsesOnlyTheOriginalSessionsWriterAndRtOrder(bool $restart): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $old = $this->session('a', 'b');
        $guard = $server->nodeRouteGuard('b');
        $place = new PeerPlaceAgentDTO('captured', null, new PlacementId('a', 1, 1));
        $walk = $server->addressedDelivery('b', function () use ($server, $place, $restart): void {
            self::assertSame(!$restart, $server->sendToNode('b', $place));
            self::assertFalse($server->sendToNode('b', new PeerPingDTO('old-slot')));
        });
        $walk->rewind();
        $pipe->cut();
        $this->network->run();
        if ($restart) {
            $this->network->restart('b');
        }
        $this->network->link('a', 'b');
        $this->network->run();
        $current = $this->session('a', 'b');
        self::assertSame(!$restart, $old === $current);
        self::assertFalse($guard());
        $server->setRtSyncStreamWake(static function (): void {});
        $stream = $current->link()->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $before = $current->session->counters()->sent;
        $this->network->within('a', static fn () => iterator_to_array($walk));
        self::assertSame($before, $current->session->counters()->sent);
        $this->network->within('a', $stream->releaseWaiting(...));
        self::assertSame($before + ($restart ? 0 : 1), $current->session->counters()->sent);
    }

    /** @param bool $prepared Whether placement prepared the prefix before the query was sent */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testFreshWriterRunsBetweenPortionsOfTheOldSuffix(bool $prepared): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $old = $this->session('a', 'b');
        $this->network->within('a', fn () => $server->sendToNode('b', $this->fact('confirmed')));
        $this->network->run();
        $ack = $old->session->counters()->acknowledged;
        self::assertSame($old->session->counters()->sent, $ack);
        $pipe->hold('a');

        $types = [];
        $prefix = $prepared ? $server->newPlacementPrefix() : [new PeerPingDTO('unnumbered')];
        for ($i = 0; $i < PeerPayloadSpan::BLOCK_FRAMES * 2 + 1; ++$i) {
            $frame = $i % 2 === 0 ? new PeerStopAgentDTO('reader', (string)$i, 1, (string)$i) : $this->fact((string)$i);
            $types[] = $frame->getType();
            if ($prepared) {
                $prefix->append($frame->toJson(), $frame->getType());
            } else {
                $prefix[] = $frame;
            }
        }
        if ($prepared) {
            $stops = new PlacementStopIndex(new PeerCleanup());
            $stop = new PeerStopAgentDTO('reader', 'indexed', 1, 'last-stop');
            $stops->update(1, $stop->toJson());
            $stops->advance();
            $stops->appendTo($prefix);
            $types[] = $stop->getType();
        }
        $query = new PeerPlacementQueryDTO('suffix', 1, $prefix);
        $types[] = $query->getType();
        self::assertTrue($this->network->within('a', fn () => $server->sendToNode('b', $query)));
        $old->link()->write();
        $written = $old->session->writtenThrough();
        self::assertGreaterThan($ack, $written);
        self::assertLessThan($ack + count($types), $written);

        $ends = [];
        $frames = [];
        $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use (&$ends, &$frames): void {
            $ends[] = $end;
            $frames[] = $frame;
        });
        $loop = new EventLoop();
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($loop));
            $this->network->within('a', static fn () => $old->session->end(PeerSessionEndReason::Silence));
            self::assertSame([], $frames);
            $this->network->within('a', $loop->tick(...));
            self::assertCount(PeerPayloadSpan::BLOCK_FRAMES, $frames);
            $this->network->link('a', 'b');
            $this->network->run();
            $fresh = $this->session('a', 'b');
            self::assertNotSame($old->id, $fresh->id);
            self::assertTrue($this->network->within('a', fn () => $server->sendToNode('b', $this->fact('fresh'))));
            $this->network->run();
            self::assertSame($fresh->session->counters()->sent, $fresh->session->counters()->acknowledged);
            self::assertCount(PeerPayloadSpan::BLOCK_FRAMES, $frames);

            $this->network->within('a', $server->prepareShutdown(...));
            $this->network->run();
            self::assertFalse($server->isReadyToShutdown());
            $this->network->within('a', $loop->tick(...));
            self::assertCount(PeerPayloadSpan::BLOCK_FRAMES * 2, $frames);
            $this->network->within('a', $loop->tick(...));
            self::assertTrue($server->isReadyToShutdown());
            self::assertCount(count($types), $frames);
            self::assertEquals(new PeerSessionEnd('b', $old->id, PeerSessionEndReason::Silence), $ends[0]);
            foreach ($frames as $index => $frame) {
                $sequence = $ack + $index + 1;
                self::assertSame($ends[0], $ends[$index]);
                self::assertSame($types[$index], $frame->frameType);
                self::assertSame($sequence, $frame->sequence);
                self::assertSame($sequence <= $written ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered, $frame->outcome);
            }
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testTwoEndedPeersShareTheManualTurnBudget(): void
    {
        $this->network->addNode('c');
        $toB = $this->network->link('a', 'b');
        $toC = $this->network->link('a', 'c');
        $this->network->run();
        $toB->hold('a');
        $toC->hold('a');
        $server = $this->network->server('a');
        $nodes = [];
        $server->onSessionFrameOutcome(static function (PeerSessionEnd $end) use (&$nodes): void {
            $nodes[] = $end->nodeId;
        });
        foreach (['b' => 1, 'c' => PeerPayloadSpan::BLOCK_FRAMES * 3] as $node => $count) {
            for ($i = 0; $i < $count; ++$i) {
                self::assertTrue($this->network->within('a', fn () => $server->sendToNode($node, $this->fact((string)$i))));
            }
            $session = $this->session('a', $node)->session;
            $this->network->within('a', static fn () => $session->end(PeerSessionEndReason::Silence));
        }
        self::assertSame([], $nodes);
        $this->network->within('a', $server->onTick(...));
        self::assertSame(['b', ...array_fill(0, PeerPayloadSpan::BLOCK_FRAMES - 1, 'c')], $nodes);
        $this->network->run();
        self::assertSame(['b', ...array_fill(0, PeerPayloadSpan::BLOCK_FRAMES * 3, 'c')], $nodes);
    }

    public function testListenerFailureAndLoopReplacementKeepTheCursorUntilTerminalRetirement(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->addNode('c');
        $this->network->link('a', 'c');
        $this->network->run();
        $server = $this->network->server('a');
        $old = $this->session('a', 'b');
        $empty = $this->session('a', 'c');
        $pipe->hold('a');
        $count = PeerPayloadSpan::BLOCK_FRAMES * 3;
        for ($i = 0; $i < $count; ++$i) {
            $this->network->within('a', fn () => $server->sendToNode('b', $this->fact((string)$i)));
        }
        $ack = $old->session->counters()->acknowledged;
        $first = $ack + 1;
        $calls = [];
        $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use (&$calls, $first): void {
            $calls[] = 'first ' . $frame->sequence;
            if ($frame->sequence === $first) {
                throw new RuntimeException('observer interrupted');
            }
        });
        $server->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use (&$calls): void {
            $calls[] = 'second ' . $frame->sequence;
        });
        $original = new EventLoop();
        $replacement = new EventLoop();
        $log = tempnam(sys_get_temp_dir(), 'peer-outcome');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $this->network->within('a', fn () => $server->attachEventLoop($original));
            $this->network->within('a', static fn () => $empty->session->end(PeerSessionEndReason::PeerEnded));
            $this->network->within('a', static fn () => $old->session->end(PeerSessionEndReason::Silence));
            self::assertSame([], $calls);
            $this->network->within('a', $original->tick(...));
            self::assertCount(PeerPayloadSpan::BLOCK_FRAMES * 2, $calls);
            $server->detachEventLoop();
            $this->network->within('a', $original->tick(...));
            self::assertCount(PeerPayloadSpan::BLOCK_FRAMES * 2, $calls);
            $this->network->within('a', fn () => $server->attachEventLoop($replacement));
            $this->network->within('a', $replacement->tick(...));
            $this->network->within('a', $original->tick(...));
            $expected = [];
            for ($sequence = $first; $sequence < $first + PeerPayloadSpan::BLOCK_FRAMES * 2; ++$sequence) {
                $expected[] = 'first ' . $sequence;
                $expected[] = 'second ' . $sequence;
            }
            self::assertSame($expected, $calls);
            self::assertStringNotContainsString('Peer session to b ended:', (string)file_get_contents($log));
            $this->network->within('a', $server->stop(...));
            $this->network->within('a', $replacement->tick(...));
            self::assertSame($expected, $calls);
            $text = (string)file_get_contents($log);
            self::assertSame(1, substr_count($text, 'Peer session frame outcome listener failed for b: observer interrupted'));
            self::assertSame(1, substr_count($text, 'Peer session to c ended: peer_ended, 0 frames unacknowledged'));
            $unknown = $old->session->writtenThrough() - $ack;
            $summary = "Peer session to b ended: silence, {$count} frames unacknowledged";
            $type = PeerDbSyncDTO::MESSAGE_TYPE;
            if ($unknown < $count) {
                $summary .= "; not_delivered: {$type}×" . ($count - $unknown);
            }
            if ($unknown > 0) {
                $summary .= "; unknown: {$type}×{$unknown}";
            }
            self::assertSame(1, substr_count($text, $summary));
        } finally {
            $server->detachEventLoop();
            $replacement->close();
            $original->close();
            Logger::resetLogFile();
            unlink($log);
        }
    }
}

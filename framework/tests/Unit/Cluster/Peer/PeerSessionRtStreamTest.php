<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRtReplicaOfferDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\RtSyncSink;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\State\Item\HilosSessionRotation;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Socket\DeliveryOutcome;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\TruthSource\RtReplicaOriginMap;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplQueue;

/**
 * The RT stream of a node session through a change of connection, on real peer servers over scripted
 * pipes. A write goes on where it stood - on the connection that replaced a duplicate one, and on the
 * one dialed after a cut: the copy on the other node is the write as it was taken, applied once, with
 * no refusal, no gap, no held row and no snapshot asked for. What was on its way when the connection
 * went arrives in the order the old connection carried it: the writes ahead of the numbered frame sent
 * behind them, and a frame that waited behind a write still behind it.
 *
 * The session retains interest and pending work while a cut leaves it without a writer.
 */
final class PeerSessionRtStreamTest extends TestCase
{
    use PeerResendWindowScenario;

    private const string COLLECTION = 'orders';

    /** @var int Number of b's announcement of what it reads */
    private const int ANNOUNCEMENT = 2;

    private const string AGENT_TYPE = 'reader';

    private const string AGENT_INDEX = '1';

    private ScriptedPeerNetwork $network;

    /** @var list<string> What b's sinks were handed, in order: an RT write as `rt <row>`, a DB fact as `db <row>` */
    private array $applied = [];

    /** @var array<string, array<string, mixed>> Row of each RT write b's sink was handed, by state id */
    private array $rows = [];

    /** @var list<array{string, string, list<string>, int}> Announcements of what a node reads a's RT sink was asked to answer */
    private array $interestsAnswered = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->network->within('a', function (): void {
            $sink = $this->createStub(RtSyncSink::class);
            $sink->method('answerSourceInterest')->willReturnCallback(function (PeerNodeSession $session, array $added, int $announcement): void {
                $this->interestsAnswered[] = ['answerSourceInterest', $session->nodeId, $added, $announcement];
            });
            Hilos::$cluster->registerRtSyncSink($sink);
        });
        $this->network->within('b', function (): void {
            $rt = $this->createStub(RtSyncSink::class);
            $rt->method('applyRemoteRtSync')->willReturnCallback(function (string $nodeId, string $type, SignalDTO $signal): void {
                $write = $signal->data;
                self::assertInstanceOf(RtSyncCreatedSignalData::class, $write);
                $this->applied[] = 'rt ' . $write->stateId;
                $this->rows[$write->stateId] = $write->row;
                // The daemon's dispatch settles a write once it applied it; without that the stream answers it refused.
                RtSyncStreamSettle::settle($write, true);
            });
            $rt->method('captureRtSyncReceipt')->willReturnCallback(
                static fn (string $nodeId): RtReplicaConfirmation => new RtReplicaOriginMap()->captureConfirmation($nodeId, new RtNodeSourceMap()),
            );
            Hilos::$cluster->registerRtSyncSink($rt);
            $db = $this->createStub(DbSyncSink::class);
            $db->method('applyRemoteDbSync')->willReturnCallback(function (string $nodeId, string $type, SignalDTO $signal): void {
                $this->applied[] = 'db ' . $signal->data->idString;
            });
            Hilos::$cluster->registerDbSyncSink($db);
            PeerSourceInterestFrames::publish($this->network->server('b'), [self::COLLECTION], []);
        });
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testAWriteGoesOnOnTheConnectionThatReplacedItsOwnInItsMiddle(): void
    {
        $first = $this->network->link('b', 'a');
        $this->network->run();
        $sender = $this->session('a', 'b');
        $stream = $sender->rtSyncStream();
        self::assertSame([['answerSourceInterest', 'b', [self::COLLECTION], self::ANNOUNCEMENT]], $this->interestsAnswered);
        $this->interestsAnswered = [];

        // The credit for the second part stays on its way: the write stands in its middle.
        $first->hold('b');
        $row = $this->largeRow();
        $this->write($stream, self::COLLECTION, 'large', $row);
        $this->network->run();
        self::assertSame([[1, 0, false]], $this->parts($first));
        self::assertTrue($stream->isWriting());

        $second = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($second->endFor('a'), $sender->link()?->getSocket(), 'The connection a dialed is the writer now');
        $first->release('b');
        $this->network->run();
        self::assertTrue($first->isCut());
        self::assertFalse($second->isCut());

        self::assertSame($sender, $this->session('a', 'b'));
        self::assertSame($stream, $sender->rtSyncStream(), 'The stream is the session\'s: the replacement opened no other');
        self::assertSame(['rt large'], $this->applied, 'The write is applied once');
        self::assertSame($row, $this->rows['large'], 'The copy on the other node is the write as it was taken');
        self::assertSame([[1, 0, false], [1, 1, false], [1, 2, false], [1, 3, true]], $this->parts($second),
            'The part not answered is written again as it was cut, and the write goes on behind it: it did not begin again');
        self::assertSame([$stream->streamId], $this->streamIds($first, $second), 'One stream carried the write over both connections');
        $this->assertAnsweredWithoutLoss([$first, $second], 1);
        self::assertSame([], $this->session('b', 'a')->rtSyncStream()->heldRows(self::COLLECTION));
        $this->assertNoSnapshotTraffic([$first, $second]);
        self::assertSame([], $this->interestsAnswered, 'The same session keeps its accepted interest across a replacement');
        self::assertTrue($stream->isIdle());
        self::assertSame([], $this->network->membership('a')->left);
        self::assertSame([], $this->network->membership('b')->left);
    }

    /** @param string $lost Node whose bytes on their way are lost with the connection: the part of a, or b's credit for it */
    #[TestWith(['a'])]
    #[TestWith(['b'])]
    public function testAWriteCutInItsMiddleGoesOnOnTheNextConnectionAndIsAppliedOnce(string $lost): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $sender = $this->session('a', 'b');
        $stream = $sender->rtSyncStream();

        $first->hold($lost);
        $row = $this->largeRow();
        $this->write($stream, self::COLLECTION, 'large', $row);
        $this->network->run();
        $first->cut();
        $this->network->run();
        self::assertNull($sender->link());
        self::assertSame($lost === 'a' ? [] : [[1, 0, false]], $this->parts($first));
        self::assertTrue($stream->isWriting(), 'The write waits where it stood');
        self::assertSame([], $this->applied);

        $second = $this->network->link('a', 'b');
        $this->network->run();

        self::assertSame($sender, $this->session('a', 'b'), 'The session went on past the cut');
        self::assertSame($stream, $sender->rtSyncStream());
        self::assertSame(['rt large'], $this->applied, 'The write is applied once');
        self::assertSame($row, $this->rows['large'], 'The copy on the other node is the write as it was taken');
        self::assertSame([[1, 0, false], [1, 1, false], [1, 2, false], [1, 3, true]], $this->parts($second),
            'The part that may not have arrived is written again as it was cut, and the write goes on behind it');
        self::assertSame([$stream->streamId], $this->streamIds($first, $second));
        $this->assertAnsweredWithoutLoss([$first, $second], 1);
        self::assertSame([], $this->session('b', 'a')->rtSyncStream()->heldRows(self::COLLECTION));
        $this->assertNoSnapshotRequest();
        self::assertTrue($stream->isIdle());
    }

    /**
     * Two writes of a collection no snapshot hands over, then a numbered frame, and the connection is
     * cut with all three on their way: the session replays the numbered frame, and the writes it was
     * sent behind arrive ahead of it. Lost with their connection, they would never reach the node - no
     * later snapshot brings such a collection - while the frame sent after them would (HIL-2359).
     *
     * @param string $lost Node whose bytes on their way are lost with the connection: the frames of a, or b's answers to them
     */
    #[TestWith(['a'])]
    #[TestWith(['b'])]
    public function testWritesNoSnapshotBringsBackArriveAheadOfTheFrameSentBehindThemAcrossACut(string $lost): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $stream = $this->session('a', 'b')->rtSyncStream();

        $first->hold($lost);
        $this->write($stream, HilosSessionRotation::RT_COLLECTION, 'r1', ['step' => 1]);
        $this->write($stream, HilosSessionRotation::RT_COLLECTION, 'r2', ['step' => 2]);
        $this->send($this->fact('independent'));
        $this->send(new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started(self::AGENT_TYPE, self::AGENT_INDEX, 3)));
        $this->network->run();
        $first->cut();
        $this->network->run();
        self::assertSame($lost === 'a' ? [] : ['rt r1', 'db independent', 'rt r2'], $this->applied);

        $second = $this->network->link('a', 'b');
        $this->network->run();

        self::assertSame(['rt r1', 'db independent', 'rt r2'], $this->applied);
        $ordered = [
            PeerRtSyncStreamDTO::MESSAGE_TYPE, PeerDbSyncDTO::MESSAGE_TYPE, PeerRtSyncStreamDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE,
        ];
        $control = static fn (PeerDTO $frame): bool => $frame instanceof PeerDbSyncDTO || $frame instanceof PeerRequestOutcomeDTO;
        self::assertSame($lost === 'a' ? [] : $ordered, $this->order($first, $control));
        self::assertSame(
            $lost === 'a' ? $ordered : [PeerRtSyncStreamDTO::MESSAGE_TYPE, PeerRtSyncStreamDTO::MESSAGE_TYPE],
            $this->order($second, $control),
        );
        $this->assertAnsweredWithoutLoss([$first, $second], 2);
        self::assertSame([], $this->session('b', 'a')->rtSyncStream()->heldRows(HilosSessionRotation::RT_COLLECTION));
        $this->assertNoSnapshotRequest();
        self::assertTrue($stream->isIdle());
    }

    public function testAnAgentStatusWaitingBehindAWriteOutlivesTheCutAndFollowsTheWrite(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $sender = $this->session('a', 'b');
        $stream = $sender->rtSyncStream();
        $agentId = self::AGENT_TYPE . AgentConstants::ID_SEPARATOR . self::AGENT_INDEX;

        // The credit for the second part stays on its way, so the write is not out whole when the status is sent.
        $first->hold('b');
        $this->write($stream, self::COLLECTION, 'large', $this->largeRow());
        $numbered = $sender->session->counters()->sent;
        $this->send(new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started(self::AGENT_TYPE, self::AGENT_INDEX, 3)));
        self::assertTrue($sender->waitsInTurn($agentId), 'The status waits for its turn behind the write');
        self::assertSame($numbered, $sender->session->counters()->sent, 'A frame waiting for its turn has no session position yet');
        $this->network->run();
        $first->cut();
        $this->network->run();
        self::assertTrue($sender->waitsInTurn($agentId), 'The cut neither drops the status nor sends it ahead of the write');

        $second = $this->network->link('a', 'b');
        $this->network->run();

        self::assertFalse($sender->waitsInTurn($agentId));
        $isStatus = static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO;
        self::assertSame([PeerRtSyncStreamDTO::MESSAGE_TYPE], $this->order($first, $isStatus), 'Only the first part went on the first connection');
        self::assertSame(
            [...array_fill(0, 4, PeerRtSyncStreamDTO::MESSAGE_TYPE), PeerRequestOutcomeDTO::MESSAGE_TYPE],
            $this->order($second, $isStatus),
            'The status goes once, right behind the final part of the write it was sent behind',
        );
        self::assertSame(['rt large'], $this->applied);
        self::assertTrue($stream->isIdle());
    }

    /** @param bool $cut Whether the session resumes on a second physical connection */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testMixedAgentSignalsWaitingBehindRtFollowTheirOriginalConnection(bool $cut): void
    {
        $received = [];
        $outcomes = [];
        $sink = $this->createStub(AgentSignalSink::class);
        $sink->method('deliverSignalToAgent')->willReturnCallback(static function (
            string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, ?PeerRequestReply $reply,
        ) use (&$received): void {
            $received[] = $signal->signalName->getName();
            $reply?->done();
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $session = $this->session('a', 'b');
        $first->hold('b');
        $this->write($session->rtSyncStream(), self::COLLECTION, 'large', $this->largeRow());
        foreach (['C1', 'U2', 'C3'] as $name) {
            $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName($name), new SignalData(), $name === 'U2' ? [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value] : []);
            $answer = static function (PeerRequestOutcome $outcome) use (&$outcomes, $name): void {
                $outcomes[$name][] = $outcome->outcome;
            };
            self::assertTrue($this->network->within('a', fn () => $this->network->server('a')->sendSignalToNode(
                'b', self::AGENT_TYPE, self::AGENT_INDEX, $signal, onOutcome: $answer,
            )));
        }
        $this->network->run();
        self::assertSame([], $received);
        $writer = $first;
        if ($cut) {
            $first->cut();
            $this->network->run();
            $writer = $this->network->link('a', 'b');
        } else {
            $first->release('b');
        }
        $this->network->run();

        $names = [];
        foreach ($writer->deliveredFrames('a') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerSignalDTO) {
                $names[] = $frame->signal->signalName->getName();
            }
        }
        $expected = $cut ? ['C1', 'C3'] : ['C1', 'U2', 'C3'];
        self::assertSame($session, $this->session('a', 'b'));
        self::assertSame($expected, $names);
        self::assertSame($expected, $received);
        self::assertSame(['C1' => [DeliveryOutcome::Done], 'C3' => [DeliveryOutcome::Done]], $outcomes);
    }

    /**
     * A numbered frame sent ahead of a write and one sent behind it keep both places when the session
     * replays them: the write is not numbered by the session, and goes back between them by the mark
     * it was written under.
     */
    public function testAWriteKeepsItsPlaceBetweenTheNumberedFramesReplayedAroundIt(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $sender = $this->session('a', 'b');
        $stream = $sender->rtSyncStream();

        // Everything a writes stays on its way and is lost with the connection.
        $first->hold('a');
        $numbered = $sender->session->counters()->sent;
        $this->send($this->fact('ahead'));
        $this->write($stream, self::COLLECTION, 'between', ['step' => 1]);
        $behind = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started(self::AGENT_TYPE, self::AGENT_INDEX, 3));
        $this->send($behind);
        $this->network->run();
        self::assertSame($numbered + 2, $sender->session->counters()->sent,
            'Once the final part has a physical slot the status takes its numbered position');
        $first->cut();
        $this->network->run();
        self::assertSame([], $this->applied);

        $second = $this->network->link('a', 'b');
        $this->network->run();

        self::assertSame(
            [PeerDbSyncDTO::MESSAGE_TYPE, PeerRtSyncStreamDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE],
            $this->order($second, static fn (PeerDTO $frame): bool => $frame instanceof PeerDbSyncDTO
                || ($frame instanceof PeerRequestOutcomeDTO && $frame->toJson() === $behind->toJson())),
            'The write goes back behind the frame numbered before it and ahead of the one numbered after it',
        );
        self::assertSame(['db ahead', 'rt between'], $this->applied);
        $this->assertAnsweredWithoutLoss([$first, $second], 1);
        self::assertTrue($stream->isIdle());
    }

    /**
     * A session whose disconnect window ran out is ended by whoever asks for it first - here a sender, ahead of
     * the window's timer. The sender did not end it by intent: the waits for the answers of its stream are told
     * on the master's next pass, not in the middle of that send, and what one of them raises is reported as a
     * contained failure of the connection instead of leaving through the send.
     */
    public function testASessionASenderFoundExpiredTellsItsWaitsOnTheNextPassAndReportsWhatOneRaises(): void
    {
        $reports = [];
        $server = $this->network->server('a');
        $this->network->within('a', function () use ($server, &$reports): void {
            $sink = $this->createStub(ContainedFailureSink::class);
            $sink->method('reportContainedFailure')->willReturnCallback(static function (ContainedFailure $report) use (&$reports): void {
                $reports[] = $report;
            });
            $server->setContainedFailureSink($sink);
        });
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        // The answer to the write stays on its way, so the waits asked behind it hold.
        $pipe->hold('b');
        $this->write($held->rtSyncStream(), self::COLLECTION, 'unanswered', ['total' => 1]);
        $this->network->run();
        $failure = new RuntimeException('The fact behind the wait failed');
        $told = [];
        $this->network->within('a', static function () use ($held, $failure, &$told): void {
            $held->afterRtWritesAnswered(static function () use ($failure, &$told): void {
                $told[] = 'raises';
                throw $failure;
            });
            $held->afterRtWritesAnswered(static function () use (&$told): void {
                $told[] = 'behind it';
            });
        });
        Closure::bind(function (): void {
            $this->lastHeardAt -= $this->linkTimeoutSec;
        }, $held->link(), PeerLink::class)();
        $pipe->cut();
        $this->network->run();
        self::assertNotNull($held->disconnectDeadline, 'The window of the cut session ran out, and its timer has not run');
        self::assertSame([], $told, 'A cut ends no wait');

        self::assertFalse(
            $this->network->within('a', fn () => $server->sendToNode('b', $this->fact('too-late'))),
            'The send finds the session over and is refused; nothing a wait raises leaves through it',
        );
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertSame([], $told, 'No wait is told in the middle of the send that found the end out');
        self::assertSame([], $reports);

        $this->network->run();
        self::assertSame(['raises', 'behind it'], $told, 'The waits end on the next pass, in the order asked, past the one that raised');
        self::assertCount(1, $reports);
        self::assertSame($failure, $reports[0]->failure);
        self::assertSame(MasterFailureUnit::CONNECTION, $reports[0]->unit);
        $this->network->run();
        self::assertCount(2, $told, 'A wait ended is never told again');
    }

    /**
     * A send that overflows the resend buffer ends the session inside that send. The sender did not end it by
     * intent either, it only filled the buffer: the frame keeps the disposition the overflow gives it, the waits
     * for the answers of the session's stream are told on the master's next pass, not in the middle of that send,
     * and what one of them raises is reported as a contained failure of the connection instead of leaving
     * through the send.
     */
    public function testASendThatOverflowsTheResendBufferTellsTheWaitsOnTheNextPassAndReportsWhatOneRaises(): void
    {
        $reports = [];
        $server = $this->network->server('a');
        $this->network->within('a', function () use ($server, &$reports): void {
            $sink = $this->createStub(ContainedFailureSink::class);
            $sink->method('reportContainedFailure')->willReturnCallback(static function (ContainedFailure $report) use (&$reports): void {
                $reports[] = $report;
            });
            $server->setContainedFailureSink($sink);
        });
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        // The answer to the write stays on its way, so the waits asked behind it hold.
        $pipe->hold('b');
        $this->write($held->rtSyncStream(), self::COLLECTION, 'unanswered', ['total' => 1]);
        $this->network->run();
        $failure = new RuntimeException('The fact behind the wait failed');
        $told = [];
        $this->network->within('a', static function () use ($held, $failure, &$told): void {
            $held->afterRtWritesAnswered(static function () use ($failure, &$told): void {
                $told[] = 'raises';
                throw $failure;
            });
            $held->afterRtWritesAnswered(static function () use (&$told): void {
                $told[] = 'behind it';
            });
        });
        $pipe->cut();
        $this->network->run();
        // One frame fills the resend window and one more the room for frames waiting behind it.
        $full = $this->fact('full', str_repeat('x', PeerSession::RESEND_LIMIT_BYTES - strlen($this->fact('full', '')->toJson())));
        $this->send($full);
        $this->send($full);
        unset($full);
        self::assertNull($held->session->endReason(), 'The buffer is full, and the session goes on');
        self::assertSame([], $told, 'A cut ends no wait');

        self::assertTrue(
            $this->network->within('a', fn () => $server->sendToNode('b', $this->fact('one-too-many'))),
            'The frame that overflowed is retained for its outcome; nothing a wait raises leaves through its send',
        );
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $held->session->endReason());
        self::assertSame([], $told, 'No wait is told in the middle of the send that overflowed the buffer');
        self::assertSame([], $reports);

        $this->network->run();
        self::assertSame(['raises', 'behind it'], $told, 'The waits end on the next pass, in the order asked, past the one that raised');
        self::assertCount(1, $reports);
        self::assertSame($failure, $reports[0]->failure);
        self::assertSame(MasterFailureUnit::CONNECTION, $reports[0]->unit);
        $this->network->run();
        self::assertCount(2, $told, 'A wait ended is never told again');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheQueryWaitsForInterestAndKeepsItsOriginalSession(bool $restart): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $original = $this->session('a', 'b');
        $server = $this->network->server('a');
        $queue = new SplQueue();
        $server->setSourceInterestDelivery(static function (Closure $work) use ($queue): void {
            $queue->enqueue($work(new SignalDispatch(null, static function (): Generator {
                yield from [];
            })));
        });
        $seen = [];
        $this->network->within('a', function () use (&$seen): void {
            $sink = $this->createStub(RtSyncSink::class);
            $sink->method('answerSourceInterest')->willReturnCallback(static function () use (&$seen): void {
                $seen[] = 'interest';
            });
            $sink->method('answerRtSnapshotQuery')->willReturnCallback(static function (PeerNodeSession $session) use (&$seen): Generator {
                $seen[] = $session;
                yield;
            });
            Hilos::$cluster->registerRtSyncSink($sink);
        });
        $this->network->within('b', function (): void {
            $server = $this->network->server('b');
            PeerSourceInterestFrames::publish($server, [self::COLLECTION, 'new-collection'], []);
            self::assertTrue($server->sendToNode('a', new PeerRtSnapshotQueryDTO('b', ['new-collection'])));
        });
        $this->network->run();
        self::assertSame([], $seen, 'The topic change is still waiting in the receive FIFO');

        if ($restart) {
            $this->network->restart('b');
        }
        $this->network->link('a', 'b');
        $this->network->run();
        $current = $this->session('a', 'b');
        $this->network->within('a', static function () use ($queue): void {
            while (!$queue->isEmpty()) {
                foreach ($queue->dequeue() as $_) {
                }
            }
        });

        if ($restart) {
            self::assertNotSame($original, $current);
            self::assertNotContains($original, $seen);
            self::assertNotContains($current, $seen);
        } else {
            self::assertSame($original, $current);
            self::assertSame(['interest', $original], $seen);
        }
    }

    public function testAnOfferWaitsForTheStreamAcrossACut(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $this->network->within('b', function (): void {
            Hilos::$cluster->rtSyncSink()->method('applyRemoteRtReplicaOffer')->willReturnCallback(function (): void {
                $this->applied[] = 'offer';
            });
        });
        $first->hold('b');
        $this->write($this->session('a', 'b')->rtSyncStream(), self::COLLECTION, 'large', $this->largeRow());
        $this->send(new PeerRtReplicaOfferDTO('a', self::COLLECTION, ['offered' => ['id' => 'offered']]));
        $this->network->run();
        $first->cut();
        $this->network->run();
        self::assertSame([], $this->applied, 'The first link carried only the opening part');
        $this->network->link('a', 'b');
        $this->network->run();

        self::assertSame(['rt large', 'offer'], $this->applied);
    }

    /**
     * Ownership work can still queue snapshots while the session waits for a new writer.
     */
    public function testAnOwnershipRecipientSurvivesWriterLossUntilItsSessionEnds(): void
    {
        $first = $this->network->link('b', 'a');
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $guard = $this->network->within('a', static fn () => $server->sourceInterestSessionGuard($held));
        self::assertTrue($guard());

        $second = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertTrue($guard(), 'A replacement of the link leaves the session its writer: the hand-over goes on');

        $first->cut();
        $second->cut();
        $this->network->run();
        self::assertNull($held->link());
        self::assertTrue($guard());
        self::assertSame([$held], $server->rtSnapshotSessions());
        self::assertSame(PeerSendAdmission::Accepted, $this->network->within('a', static fn () =>
            $server->streamRtSnapshotToSession($held, self::COLLECTION, RtSnapshotScope::whole(), false)));
        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'), 'The same session resumed on another link');
        self::assertNotNull($held->writer());
        self::assertTrue($guard());
        self::assertCount(1, $this->streamFrames($resumed, 'a'), 'The snapshot queued between writers is sent once');

        $this->network->restart('b');
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($held, $this->session('a', 'b'));
        self::assertFalse($guard());
    }

    /** @return array<string, mixed> Row whose write takes four parts */
    private function largeRow(): array
    {
        return ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES * 3), 'tail' => 'end'];
    }

    /**
     * Hands a's end of the stream one write, as a's own.
     *
     * @param RtSyncStreamChannel $stream Stream of a's session to b
     * @param string $collectionKey Collection the write names
     * @param string $stateId Row the write creates
     * @param array<string, mixed> $row Its fields
     */
    private function write(RtSyncStreamChannel $stream, string $collectionKey, string $stateId, array $row): void
    {
        $this->network->within('a', static fn () => $stream->send(new RtSyncCreatedSignalData($collectionKey, $stateId, $row), 'a'));
    }

    /** @param PeerDTO $frame Frame a sends to b by the node's route */
    private function send(PeerDTO $frame): void
    {
        self::assertTrue($this->network->within('a', fn () => $this->network->server('a')->sendToNode('b', $frame)));
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to read
     * @param string $from Node that wrote the frames
     * @return list<RtSyncStreamFrame> Frames of the RT stream the other end read from it, in order
     */
    private function streamFrames(ScriptedPeerPipe $pipe, string $from): array
    {
        $frames = [];
        foreach ($pipe->deliveredFrames($from) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerRtSyncStreamDTO) {
                $frames[] = $frame->frame;
            }
        }

        return $frames;
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to read
     * @return list<array{int, int, bool}> Parts b read from a on it, in order: sequence, part, whether final
     */
    private function parts(ScriptedPeerPipe $pipe): array
    {
        return array_map(
            static fn (RtSyncStreamFrame $frame) => [$frame->sequence, $frame->part, $frame->final],
            array_values(array_filter($this->streamFrames($pipe, 'a'), static fn (RtSyncStreamFrame $frame) => $frame->isPart())),
        );
    }

    /**
     * @param ScriptedPeerPipe ...$pipes Connections to read
     * @return list<string> Stream ids of the parts b read from a on them, each once
     */
    private function streamIds(ScriptedPeerPipe ...$pipes): array
    {
        $ids = [];
        foreach ($pipes as $pipe) {
            foreach ($this->streamFrames($pipe, 'a') as $frame) {
                $ids[$frame->streamId] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection to read
     * @param callable(PeerDTO): bool $also Frames to name beside the stream's
     * @return list<string> Wire types of the stream's frames and of those frames, as b read them from a
     */
    private function order(ScriptedPeerPipe $pipe, callable $also): array
    {
        $types = [];
        foreach ($pipe->deliveredFrames('a') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerRtSyncStreamDTO || $also($frame)) {
                $types[] = $frame->getType();
            }
        }

        return $types;
    }

    /**
     * Every answer b gave a's parts is a credit or `applied`: none refuses a part, and none names a gap.
     *
     * @param list<ScriptedPeerPipe> $pipes Connections the write went over
     * @param int $writes Writes b was to apply
     */
    private function assertAnsweredWithoutLoss(array $pipes, int $writes): void
    {
        $closed = [];
        foreach ($pipes as $pipe) {
            foreach ($this->streamFrames($pipe, 'b') as $answer) {
                self::assertContains($answer->status, [RtSyncStreamStatus::Next, RtSyncStreamStatus::Applied]);
                if ($answer->status === RtSyncStreamStatus::Applied) {
                    $closed[$answer->sequence] = true;
                }
            }
        }
        self::assertSame(range(1, $writes), array_keys($closed), 'Every write is answered applied, in the position it was taken under');
    }

    /**
     * No snapshot crossed the connections in either direction, and none was asked for.
     *
     * @param list<ScriptedPeerPipe> $pipes Connections of the scenario
     */
    private function assertNoSnapshotTraffic(array $pipes): void
    {
        foreach ($pipes as $pipe) {
            foreach (['a', 'b'] as $from) {
                foreach ($this->streamFrames($pipe, $from) as $frame) {
                    // A snapshot is an operation of the stream: its first part names the snapshot signal type.
                    self::assertFalse($frame->isPart() && $frame->part === 0
                        && str_contains($frame->data, '"' . RtSyncStreamSnapshot::SIGNAL_TYPE . '"'), "A snapshot went out from {$from}");
                }
            }
        }
        $this->assertNoSnapshotRequest();
    }

    /** Neither node asked the other for a snapshot of a collection. */
    private function assertNoSnapshotRequest(): void
    {
        foreach ($this->network->journal() as $event) {
            self::assertStringNotContainsString(PeerRtSnapshotRequestDTO::MESSAGE_TYPE, $event);
        }
    }
}

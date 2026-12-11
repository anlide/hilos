<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Closure;
use Generator;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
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
use Hilos\Constants\EnvConstants;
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
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWork;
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
use ReflectionProperty;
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

    /** @var list<string> What b's sinks were handed, in order: RT writes, DB facts, unmarked HTTP replies */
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
            $client = $this->createStub(ClientSignalSink::class);
            $client->method('deliverHttpReply')->willReturnCallback(function (SignalDTO $signal): void {
                $this->applied[] = 'http ' . $signal->signalName->getName();
            });
            Hilos::$cluster->registerClientSignalSink($client);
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
        $this->send($this->independentControl('independent'));
        $this->send(new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started(self::AGENT_TYPE, self::AGENT_INDEX, 3)));
        $this->network->run();
        $first->cut();
        $this->network->run();
        self::assertSame($lost === 'a' ? [] : ['rt r1', 'http independent', 'rt r2'], $this->applied);

        $second = $this->network->link('a', 'b');
        $this->network->run();

        self::assertSame(['rt r1', 'http independent', 'rt r2'], $this->applied);
        $ordered = [
            PeerRtSyncStreamDTO::MESSAGE_TYPE, PeerHttpReplyDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE, PeerRtSyncStreamDTO::MESSAGE_TYPE,
        ];
        $control = static fn (PeerDTO $frame): bool => $frame instanceof PeerHttpReplyDTO || $frame instanceof PeerRequestOutcomeDTO;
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

        // The credit for the second part stays on its way, so the write is not out whole when the status is sent.
        $first->hold('b');
        $this->write($stream, self::COLLECTION, 'large', $this->largeRow());
        $numbered = $sender->session->counters()->sent;
        $this->send(new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started(self::AGENT_TYPE, self::AGENT_INDEX, 3)));
        self::assertSame($numbered + 1, $sender->session->counters()->sent);
        $this->network->run();
        $first->cut();
        $this->network->run();

        $second = $this->network->link('a', 'b');
        $this->network->run();

        $status = json_decode($this->frameLine($first, PeerRequestOutcomeDTO::MESSAGE_TYPE), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $status[PeerSessionWire::FIELD_AFTER]);
        self::assertSame($numbered + 1, $status[PeerSessionWire::FIELD_SEQUENCE]);
        self::assertTrue($sender->session->hasReceipt($status[PeerSessionWire::FIELD_SEQUENCE]));
        self::assertSame(['rt large'], $this->applied);
        self::assertTrue($stream->isIdle());
    }


    /**
     * A part that already took a physical slot keeps its original place among the numbered replay.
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
        $this->network->run();
        $this->write($stream, self::COLLECTION, 'between', ['step' => 1]);
        $this->network->run();
        $behind = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started(self::AGENT_TYPE, self::AGENT_INDEX, 3));
        $this->send($behind);
        $this->network->run();
        self::assertSame($numbered + 2, $sender->session->counters()->sent);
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

    /** A missing part is visible between the answer's read and the next cleanup pass on the scripted peer pair. */
    public function testAGapEndsTheSessionAndTheFreshHandshakeHandsOverItsCurrentRows(): void
    {
        $this->network->link('b', 'a');
        $this->network->run();
        $server = $this->network->server('a');
        $old = $this->session('a', 'b');
        $reader = $this->session('b', 'a');
        $stream = $old->rtSyncStream();
        $this->write($stream, self::COLLECTION, 'removed', ['total' => 1]);
        $this->network->run();
        self::assertSame(['rt removed'], $this->applied);

        $replacement = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($old, $this->session('a', 'b'));
        self::assertSame($stream, $old->rtSyncStream());
        self::assertSame($replacement->endFor('a'), $old->link()?->getSocket());

        $replacement->hold('a');
        $this->network->within('a', static fn () => $stream->send(new RtSyncDeletedSignalData(self::COLLECTION, 'removed'), 'a'));
        $this->network->run();
        $replacement->receiverFor('a')->discardHeld();
        $replacement->hold('b');
        $this->network->within('a', static fn () => $stream->send(new RtSyncDeletedSignalData(self::COLLECTION, 'also-removed'), 'a'));
        $told = [];
        $this->network->within('a', function () use ($server, &$told): void {
            $server->afterRtWritesAnswered(function () use (&$told): void {
                $told[] = $this->network->membership('a')->left;
            });
        });
        $this->network->run();
        self::assertSame([[3, 0, true]], $this->parts($replacement));
        self::assertSame(1, $reader->rtSyncStream()->incomingCompletedThrough());
        self::assertSame([], $told);

        $replacement->release('b');
        $this->network->within('a', $old->link()->read(...));
        $answer = $this->streamFrames($replacement, 'b')[0];
        self::assertSame(
            [$stream->streamId, 3, 0, RtSyncStreamStatus::Gap],
            [$answer->streamId, $answer->sequence, $answer->part, $answer->status],
        );
        self::assertSame(PeerSessionEndReason::RtStreamGap, $old->session->endReason());
        self::assertNull($server->sessionClaimFor('b'));
        self::assertSame([], $server->linkedNodeIds());
        self::assertSame([], $told, 'The read ends the session and leaves the Stop barrier to cleanup');
        $ended = $server->inspectPeerSessions()[ClusterCommandConstants::FIELD_ENDED_PEER_SESSIONS];
        self::assertSame($old->id, $ended[0][ClusterCommandConstants::FIELD_SESSION_ID]);
        self::assertSame('rt_stream_gap', $ended[0][ClusterCommandConstants::FIELD_SESSION_END_REASON]);

        $this->network->run();
        self::assertTrue($replacement->isCut());
        self::assertSame([['b']], $told, 'Cleanup releases the wait after the departure');
        self::assertSame(['rt removed'], $this->applied);

        $owner = $this->createStub(RtSyncSink::class);
        $owner->method('answerSourceInterest')->willReturnCallback(static function (PeerNodeSession $session, array $added) use ($server): void {
            self::assertSame([self::COLLECTION], $added);
            self::assertSame(PeerSendAdmission::Accepted, $server->streamRtSnapshotToSession(
                $session, self::COLLECTION, RtSnapshotScope::whole(), false,
            ));
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($owner));
        $this->network->within('b', function (): void {
            Hilos::$cluster->rtSyncSink()->method('stageRemoteRtSnapshot')->willReturnCallback(function (
                string $nodeId, RtSyncStreamSnapshot $snapshot, Closure $settled, Closure $recover,
            ): Generator {
                self::assertSame('a', $nodeId);
                self::assertSame(self::COLLECTION, $snapshot->collectionKey);
                do {
                    self::assertNull($snapshot->takeRows());
                    yield new RtWork();
                } while (!$snapshot->isWhole());
                $this->rows = [];
                $this->applied[] = 'snapshot';
                $recover();
                $settled(true);
            });
        });

        $freshPipe = $this->network->link('a', 'b');
        $this->network->run();
        $fresh = $this->session('a', 'b');
        self::assertSame($old->remoteStart, $fresh->remoteStart);
        self::assertNotSame($old->id, $fresh->id);
        self::assertNotSame($stream->streamId, $fresh->rtSyncStream()->streamId);
        self::assertSame($fresh->id, $this->session('b', 'a')->id);
        self::assertSame(PeerSessionEndReason::PeerEnded, $reader->session->endReason());
        self::assertSame([], $this->rows, 'The full snapshot removes the row whose deletion was missed');

        $this->write($fresh->rtSyncStream(), self::COLLECTION, 'fresh', ['total' => 2]);
        $this->network->run();
        self::assertSame(['rt removed', 'snapshot', 'rt fresh'], $this->applied);
        self::assertSame(['fresh' => ['total' => 2]], $this->rows);
        $this->assertAnsweredWithoutLoss([$freshPipe], 2);
        self::assertSame([['b']], $told, 'The fresh stream never releases the old wait a second time');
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
        $padding = PeerSession::RESEND_LIMIT_BYTES - strlen($this->packForSession($this->fact('full', ''), $held));
        $full = $this->fact('full', str_repeat('x', $padding));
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
    /**
     * @param bool $cut Whether writing resumes on a new socket
     * @param bool $accepted Whether the accepting session took the frames before the cut
     */
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testOrderedSignalsKeepTheirTapeOrderAndRtMarkAcrossAWriterCut(bool $cut, bool $accepted): void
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
        $this->network->run();
        if (!$accepted) {
            $first->hold('a');
        }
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
        $pulse = new PeerPingDTO('independent');
        $this->send($pulse);
        $this->network->run();
        self::assertSame([], $received);
        if ($accepted) {
            $lines = $first->deliveredFrames('a');
            $pulseIndex = array_search($pulse->toJson(), $lines, true);
            self::assertIsInt($pulseIndex);
            $firstSignal = array_find_key($lines, static fn (string $line): bool => PeerDTO::fromWire($line) instanceof PeerSignalDTO);
            self::assertIsInt($firstSignal);
            self::assertLessThan($firstSignal, $pulseIndex);
        }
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
        $lines = $cut ? [...$first->deliveredFrames('a'), ...$writer->deliveredFrames('a')] : $writer->deliveredFrames('a');
        foreach ($lines as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerSignalDTO) {
                $name = $frame->signal->signalName->getName();
                $names[] = $name;
                $fields = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(1, $fields[PeerSessionWire::FIELD_AFTER]);
                if ($name === 'U2') {
                    self::assertArrayNotHasKey(PeerSessionWire::FIELD_SEQUENCE, $fields);
                    self::assertArrayNotHasKey(PeerSessionWire::FIELD_ACKNOWLEDGED, $fields);
                }
            }
        }
        $expected = $accepted ? ['C1', 'U2', 'C3'] : ['C1', 'C3'];
        self::assertSame($session, $this->session('a', 'b'));
        self::assertSame($expected, $names);
        self::assertSame($expected, $received);
        self::assertSame(['C1' => [DeliveryOutcome::Done], 'C3' => [DeliveryOutcome::Done]], $outcomes);
    }

    public function testAnUnconfirmedSignalPassesAnUnrelatedFrameWaitingForCredit(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $held = $this->session('a', 'b');
        $session = $held->session;
        $pipe->hold('b');
        $server = $this->network->server('a');
        $send = function (string $name, bool $confirmed) use ($server): void {
            $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName($name), new SignalData(), $confirmed ? [] : [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value]);
            self::assertTrue($this->network->within('a', fn () => $server->sendSignalToNode(
                'b', self::AGENT_TYPE, self::AGENT_INDEX, $signal, onOutcome: static function (): void {},
            )));
        };
        $this->send($this->fact('preceding', str_repeat('x', 4096)));
        $send('C1', true);
        $this->network->run();
        $first = $session->writtenThrough();
        self::assertFalse($session->hasReceipt($first));
        $size = PeerSession::RESEND_LIMIT_BYTES - strlen($this->packForSession($this->fact('unrelated', ''), $held)) - 2048;
        $this->send($this->fact('unrelated', str_repeat('x', $size)));
        $send('U2', false);
        $send('C3', true);
        $this->network->run();

        self::assertNull($session->endReason());
        self::assertSame($first, $session->writtenThrough());
        $names = [];
        foreach ($pipe->deliveredFrames('a') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerSignalDTO) {
                $names[] = $frame->signal->signalName->getName();
            }
        }
        self::assertSame(['C1', 'U2'], $names);
    }

    public function testAnUnconfirmedSignalFollowsItsOwnNumberedStop(): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('a');
        $offset = count($pipe->deliveredFrames('a'));
        $writer = $this->session('a', 'b')->writer();
        new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($writer, 0);
        $this->network->within('a', static function () use ($server): void {
            foreach ([self::AGENT_INDEX, 'other'] as $index) {
                $server->request('b', new PeerStopAgentDTO(self::AGENT_TYPE, $index, 1, $index), static function (): void {});
            }
            foreach (['other' => 'after-other', self::AGENT_INDEX => 'U2'] as $index => $name) {
                $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                    new SignalName($name), new SignalData(), [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value]);
                self::assertTrue($server->sendSignalToNode('b', self::AGENT_TYPE, (string)$index, $signal));
            }
        });
        $this->network->within('a', $writer->write(...));
        $this->network->run();

        $order = [];
        foreach (array_slice($pipe->deliveredFrames('a'), $offset) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerStopAgentDTO) {
                $order[] = $frame->agentIndex;
            } elseif ($frame instanceof PeerSignalDTO) {
                $order[] = $frame->signal->signalName->getName();
            }
        }
        self::assertSame([self::AGENT_INDEX, 'U2', 'other', 'after-other'], $order);
    }

    /** @param string $finish How the writer handles the empty queue below the smaller boundary */
    #[TestWith(['drain'])]
    #[TestWith(['reuse'])]
    #[TestWith(['close'])]
    public function testAnEarlierBoundaryCanArriveDuringAnotherGroupsLine(string $finish): void
    {
        $limit = Hilos::$env[EnvConstants::CLUSTER_LINK_WRITE_BUFFER_MAX_BYTES]->int();
        $pipe = $this->network->link('a', 'b', $limit * 3);
        $this->network->run();
        $server = $this->network->server('a');
        $held = $this->session('a', 'b');
        $writer = $held->writer();
        $send = function (string $index, string $name, bool $confirmed = false, int $bytes = 0) use ($server): void {
            $signal = new SignalDTO(
                new SignalSource(SignalSource::AGENT, 'sender'),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName($name),
                new SignalData(['message' => str_repeat('x', $bytes)]),
                $confirmed ? [] : [SignalDelivery::META_KEY => SignalDelivery::Unconfirmed->value],
            );
            self::assertTrue($this->network->within('a', fn () => $server->sendSignalToNode('b', self::AGENT_TYPE, $index, $signal)));
        };
        $pipe->hold('b');
        $send('a', 'confirmed-a', true);
        $send('b', 'confirmed-b', true);
        $this->network->run();
        self::assertFalse($held->session->hasReceipt($held->session->writtenThrough()));
        $offset = count($pipe->deliveredFrames('a'));

        // The paced fact leaves only part of B's line room in its last native buffer.
        $this->send($this->fact('large', str_repeat('x', $limit * 2 - 1024)));
        $this->network->within('a', $writer->write(...));
        $send('b', 'unconfirmed-b', bytes: 2048);
        $endB = $writer->uploadOutboundPosition();
        $this->network->within('a', $writer->write(...));
        self::assertFalse($writer->hasRemovedUploadThrough($endB));
        $send('a', 'unconfirmed-a');
        new ReflectionProperty(PeerLink::class, 'writeSteps')->setValue($writer, 1);
        $this->network->within('a', $writer->write(...));
        self::assertTrue($writer->hasRemovedUploadThrough($endB));

        if ($finish === 'close') {
            $pipe->cut();
            $this->network->within('a', $writer->close(...));
            $this->network->run();
            self::assertTrue($writer->hasRemovedUploadThrough($writer->uploadOutboundPosition()));
            self::assertFalse($writer->hasPendingWrite());
            return;
        }
        if ($finish === 'reuse') {
            $send('b', 'another-b');
        }
        $this->send($this->fact('ordinary'));
        $this->network->run();
        $seen = [];
        foreach (array_slice($pipe->deliveredFrames('a'), $offset) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerSignalDTO) {
                $seen[] = $frame->signal->signalName->getName();
            } elseif ($frame instanceof PeerDbSyncDTO) {
                $seen[] = $frame->signal->data->idString;
            }
        }
        $expected = $finish === 'reuse' ? ['large', 'unconfirmed-b', 'unconfirmed-a', 'another-b', 'ordinary']
            : ['large', 'unconfirmed-b', 'unconfirmed-a', 'ordinary'];
        self::assertSame($expected, $seen);
        self::assertTrue($writer->hasRemovedUploadThrough($writer->uploadOutboundPosition()));
    }

    public function testFanoutStampsEachRecipientsOwnOutgoingPosition(): void
    {
        $this->network->addNode('c');
        $toB = $this->network->link('a', 'b');
        $toC = $this->network->link('a', 'c');
        $this->network->run();

        $this->write($this->session('a', 'b')->rtSyncStream(), self::COLLECTION, 'one', ['step' => 1]);
        $status = PeerAgentStatusDTO::started(self::AGENT_TYPE, self::AGENT_INDEX, 1);
        $frame = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $status);
        $this->network->within('a', fn () => $this->network->server('a')->broadcastToMasters($frame));
        $this->network->run();

        $atB = json_decode($this->frameLine($toB, PeerRequestOutcomeDTO::MESSAGE_TYPE), true, flags: JSON_THROW_ON_ERROR);
        $atC = json_decode($this->frameLine($toC, PeerRequestOutcomeDTO::MESSAGE_TYPE), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $atB[PeerSessionWire::FIELD_AFTER]);
        self::assertSame(0, $atC[PeerSessionWire::FIELD_AFTER]);
    }

    /** @param bool $restart Whether the sender comes back with a new generation before RT settles */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testWireOfferIsReceiptedWhileHeldAndOnlyItsGenerationCanReleaseIt(bool $restart): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $reader = $this->session('b', 'a');
        $sender = $this->session('a', 'b');
        $this->network->server('b')->setRtSyncStreamWake(static function (): void {});
        $this->network->within('b', function (): void {
            Hilos::$cluster->rtSyncSink()->method('applyRemoteRtReplicaOffer')->willReturnCallback(function (): void {
                $this->applied[] = 'offer';
            });
        });

        $this->write($sender->rtSyncStream(), self::COLLECTION, 'preceding', ['step' => 1]);
        $this->send(new PeerRtReplicaOfferDTO('a', self::COLLECTION, ['offered' => ['id' => 'offered']]));
        $this->send($this->independentControl('independent'));
        $this->network->run();

        $offerLine = $this->frameLine($pipe, PeerRtReplicaOfferDTO::MESSAGE_TYPE);
        $offer = json_decode($offerLine, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $offer[PeerSessionWire::FIELD_AFTER]);
        self::assertSame(0, $reader->rtSyncStream()->incomingCompletedThrough());
        self::assertTrue($sender->session->hasReceipt($offer[PeerSessionWire::FIELD_SEQUENCE]));
        self::assertSame(['http independent'], $this->applied);

        $pipe->cut();
        $this->network->run();
        if ($restart) {
            $this->network->restart('a');
        }
        $replacement = $this->network->link('a', 'b');
        $this->network->run();
        if ($restart) {
            self::assertNotSame($reader, $this->session('b', 'a'));
            self::assertSame(PeerSessionEndReason::NewStart, $reader->session->endReason());
        } else {
            self::assertSame($reader, $this->session('b', 'a'));
            // Replaying the same numbered line models a writer that had yet to see its receipt.
            $replacement->dialerEnd()->write($offerLine . "\n");
            $this->network->run();
            self::assertSame(['http independent'], $this->applied);
        }
        $this->network->within('b', static function () use ($reader): void {
            while ($reader->rtSyncStream()->pump(new RtWorkBudget())) {
            }
        });
        $this->network->run();
        self::assertSame(1, $reader->rtSyncStream()->incomingCompletedThrough());
        self::assertSame($restart ? ['http independent', 'rt preceding'] : ['http independent', 'rt preceding', 'offer'], $this->applied);
    }

    /**
     * @param string $id Correlation name identifying the unmarked control delivery
     * @return PeerHttpReplyDTO Reliable control frame that carries no after-write mark
     */
    private function independentControl(string $id): PeerHttpReplyDTO
    {
        return new PeerHttpReplyDTO('a', 'b', new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::HTTP_REPLY),
            new SignalName($id),
            new SignalData(),
        ));
    }

    /**
     * @param ScriptedPeerPipe $pipe Leg of a send by a
     * @param string $type Expected frame type
     * @return string Original wire line with transport coordinates
     */
    private function frameLine(ScriptedPeerPipe $pipe, string $type): string
    {
        $lines = array_values(array_filter($pipe->deliveredFrames('a'), static fn (string $line): bool =>
            ScriptedPeerTransport::frameType($line) === $type));
        self::assertCount(1, $lines);
        return $lines[0];
    }

}

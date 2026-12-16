<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReleaseDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Socket\DeliveryOutcome;
use PHPUnit\Framework\TestCase;

/** Drive real peer writer portions separately from the receiver's reads and acknowledgements. */
final class PeerLinkLaneTest extends TestCase
{
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private PeerNodeSession $sender;
    private PeerLink $writer;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
        $this->sender = $this->session('a', 'b');
        $this->writer = $this->sender->writer();
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testUnguaranteedFramesPrecedeNumberedControlAndUpload(): void
    {
        $first = $this->fact('first');
        $second = $this->fact('second');
        $ping = new PeerPingDTO('pulse');
        $upload = new PeerUploadReleaseDTO('completed', 0);
        $seq = $this->sender->session->nextPosition();
        $this->writer->sendFrame($first);
        $this->writer->sendFrame($upload);
        $this->writer->sendFrame($second);
        $this->writer->sendFrame($ping);

        $ordinary = $this->writePortion();
        self::assertSame([$ping->toJson(), $first->toJson(), $second->toJson()], array_map(
            static fn (string $line): string => PeerDTO::fromWire($line)->toJson(), $ordinary,
        ));
        self::assertSame([$seq, $seq + 1], array_column(array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $ordinary,
        ), PeerSessionWire::FIELD_SEQUENCE));
        $before = $this->writer->uploadOutboundPosition();
        self::assertSame(['{"uploadSeq":1,"uploadAck":0,' . substr($upload->toJson(), 1)], $this->writePortion());
        $end = $this->writer->uploadOutboundPosition();
        self::assertGreaterThan($before, $end);
        self::assertTrue($this->writer->hasRemovedUploadThrough($end));
    }

    public function testBusyWriterParksAnAnswerAndAlternatesOneDataFrameAtATime(): void
    {
        $scheduled = false;
        $this->network->server('a')->setRtSyncStreamWake(static function () use (&$scheduled): void {
            $scheduled = true;
        });
        $stream = $this->sender->rtSyncStream();
        $pass = static function () use ($stream, &$scheduled): void {
            self::assertTrue($scheduled);
            $scheduled = false;
            while ($stream->pump(new RtWorkBudget())) {
            }
        };
        $stream->send(new RtSyncCreatedSignalData('orders', 'large', ['body' => str_repeat('r', RtSyncStreamFrame::MAX_PART_BYTES)]), 'a');
        $pass();
        $first = new PeerUploadReleaseDTO('first', 0);
        $second = new PeerUploadReleaseDTO('second', 0);
        $third = new PeerUploadReleaseDTO('third', 0);
        foreach ([$first, $second, $third] as $upload) {
            $this->writer->sendFrame($upload);
        }
        $incoming = RtSyncStreamFrame::skip(str_repeat('b', 2 * RtSyncStreamFrame::STREAM_ID_BYTES), 1);
        $stream->receive($incoming);
        $pass();
        $lines = $this->writePortion();
        self::assertCount(1, $lines);
        $part = PeerDTO::fromWire($lines[0]);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $part);
        self::assertTrue($part->frame->isPart());
        self::assertFalse($part->frame->final);
        self::assertSame(['{"uploadSeq":1,"uploadAck":0,' . substr($first->toJson(), 1)], $this->writePortion());

        // An urgent send arrives while uploads are queued and RT has the next data slot.
        $loop = new EventLoop();
        try {
            $this->writer->attachEventLoop($loop, $this->writer->write(...));
            $loop->tick();
            self::assertFalse($loop->hasReadyWork());
            $ping = new PeerPingDTO('while RT is scheduled');
            $this->writer->sendFrame($ping);
            $pass();
            self::assertTrue($loop->hasReadyWork());
            $loop->tick();
            self::assertSame($ping->toJson() . "\n", $this->pipe->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES));
        } finally {
            $this->writer->detachEventLoop();
            $loop->close();
        }
        $pass();
        $answer = RtSyncStreamFrame::ack($incoming->streamId, 1, 0, RtSyncStreamStatus::Skipped);
        self::assertSame([(new PeerRtSyncStreamDTO($answer))->toJson()], $this->writePortion());
        self::assertSame(['{"uploadSeq":2,"uploadAck":0,' . substr($second->toJson(), 1)], $this->writePortion());
        self::assertSame(['{"uploadSeq":3,"uploadAck":0,' . substr($third->toJson(), 1)], $this->writePortion());
        self::assertFalse($this->writer->hasPendingWrite());
        self::assertFalse($stream->hasWritableFrame());
        self::assertFalse($scheduled, 'An encoder waiting for credit schedules no empty passes');
        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        $pass();
        $lines = $this->writePortion();
        self::assertCount(1, $lines);
        self::assertTrue(PeerDTO::fromWire($lines[0])->frame->final);
    }

    public function testControlCanTakeAPositionWhileItsRtPrefixWaitsForCredit(): void
    {
        $stream = $this->sender->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'large', ['body' => str_repeat('r', RtSyncStreamFrame::MAX_PART_BYTES)]), 'a');
        $seq = $this->sender->session->nextPosition();
        $status = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started('reader', '1', 1));
        $this->writer->sendFrame($status);
        $stream->send(new RtSyncCreatedSignalData('orders', 'next', []), 'a');
        self::assertSame($seq + 1, $this->sender->session->nextPosition());
        $opening = $this->writePortion();
        self::assertCount(1, $opening);
        self::assertFalse(PeerDTO::fromWire($opening[0])->frame->final);
        $control = $this->writePortion();
        self::assertCount(1, $control);
        $fields = json_decode($control[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($seq, $fields[PeerSessionWire::FIELD_SEQUENCE]);
        self::assertSame(1, $fields[PeerSessionWire::FIELD_AFTER], 'The second RT operation was taken after control entered transport');
        self::assertSame($status->toJson(), PeerDTO::fromWire($control[0])->toJson());
        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
        $final = $this->writePortion();
        self::assertCount(1, $final);
        self::assertTrue(PeerDTO::fromWire($final[0])->frame->final);
        $next = $this->writePortion();
        self::assertCount(1, $next);
        self::assertSame(2, PeerDTO::fromWire($next[0])->frame->sequence);
    }

    public function testReconnectReplaysTheOriginalInterleavingBeforeLiveTraffic(): void
    {
        $first = $this->fact('before');
        $this->writer->sendFrame($first);
        $before = $this->writePortion();
        $this->sender->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'between', []), 'a');
        $last = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started('reader', '1', 1));
        $this->writer->sendFrame($last);
        $old = [...$before, ...$this->writePortion(), ...$this->writePortion()];
        self::assertSame(1, json_decode($old[2], true, flags: JSON_THROW_ON_ERROR)[PeerSessionWire::FIELD_AFTER]);
        self::assertSame([$first->getType(), PeerRtSyncStreamDTO::MESSAGE_TYPE, $last->getType()],
            array_map(ScriptedPeerTransport::frameType(...), $old));
        $this->writer->sendFrame(new PeerPingDTO('old link'));
        $incoming = RtSyncStreamFrame::skip($this->session('b', 'a')->rtSyncStream()->streamId, 1);
        $this->sender->rtSyncStream()->receive($incoming);
        $this->pipe->cut();
        $this->network->within('a', $this->writer->read(...));
        $this->network->run();
        $replacement = $this->network->link('b', 'a');
        [$dialer] = array_values($this->network->server('b')->getClients());
        [$acceptor] = array_values($this->network->server('a')->getClients());
        $dialer->write();
        $this->network->within('a', $acceptor->read(...));
        $acceptor->write();
        $this->network->within('b', $dialer->read(...));
        $this->network->within('b', $dialer->write(...));
        $this->network->within('a', $acceptor->read(...));
        $this->network->within('a', $acceptor->write(...));
        $pulse = new PeerPingDTO('during replay');
        $acceptor->sendFrame($pulse);
        $replacement->hold('b');
        $this->network->run();
        $replacement->release('b');
        $this->network->run();
        $replay = $replacement->deliveredFrames('a');
        self::assertSame(PeerWelcomeDTO::MESSAGE_TYPE, ScriptedPeerTransport::frameType($replay[0]));
        self::assertSame(PeerResumeDecisionDTO::MESSAGE_TYPE, ScriptedPeerTransport::frameType($replay[1]));
        $report = (new PeerProtectedModeNodeReportDTO(null, null, null, null, null))->toJson();
        self::assertSame([$old[0], $pulse->toJson(), $report, $old[1], $old[2]], array_slice($replay, 2, count($old) + 2));
        $answer = RtSyncStreamFrame::ack($incoming->streamId, 1, 0, RtSyncStreamStatus::Skipped);
        self::assertContains((new PeerRtSyncStreamDTO($answer))->toJson(), array_slice($replay, 4 + count($old)));
    }

    public function testOrdinaryControlBacklogStillClosesTheWriterAtItsByteLimit(): void
    {
        $fact = $this->fact('update', str_repeat('x', 1024 * 1024));
        for ($i = 0; $i < 8; ++$i) {
            $this->writer->sendFrame($fact);
        }
        self::assertSame([], $this->writePortion());
        self::assertTrue($this->writer->shouldClose());
        self::assertFalse($this->writer->hasPendingWrite());
    }

    /** @return list<string> Complete lines the peer read from a single physical write */
    private function writePortion(): array
    {
        $offset = count($this->pipe->deliveredFrames('a'));
        $this->network->within('a', $this->writer->write(...));
        $this->pipe->acceptorEnd()->read(ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES);
        return array_slice($this->pipe->deliveredFrames('a'), $offset);
    }
}

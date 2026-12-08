<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use PHPUnit\Framework\TestCase;

/** A departing master holds its peer links until queued frames are written (HIL-1207). */
final class PeerServerShutdownReadinessTest extends TestCase
{
    public function testPeerServerWaitsForQueuedOutputOnItsLinks(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a');
            $network->addNode('b');
            $network->link('a', 'b');
            $network->run();
            $server = $network->server('a');
            $link = $server->uploadSessionToNode('b')?->writer();
            self::assertTrue($server->isReadyToShutdown());
            $link->sendFrame(new PeerPingDTO('closing'));
            self::assertFalse($server->isReadyToShutdown());
            $network->run();
            self::assertTrue($server->isReadyToShutdown());
            $server->removeClient($link);
            self::assertTrue($server->isReadyToShutdown());
        } finally {
            $network->close();
        }
    }

    public function testDrainingTheLastControlStillOwesTheScheduledRtAnswer(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a');
            $network->addNode('b');
            $server = $network->server('b');
            $scheduled = null;
            $server->setRtSyncStreamWake(static function (RtSyncStreamChannel $stream) use (&$scheduled): void {
                $scheduled = $stream;
            });
            $pipe = $network->link('a', 'b', 128);
            $network->run();
            $sender = $network->server('a')->uploadSessionToNode('b')->rtSyncStream();
            $network->within('a', static fn () => $sender->send(new RtSyncCreatedSignalData('orders', 'last', []), 'a'));
            $network->run();
            self::assertNotNull($scheduled);
            self::assertTrue($scheduled->isReading());
            $writer = $server->uploadSessionToNode('a')->writer();
            $writer->sendFrame(new PeerPingDTO(str_repeat('p', 256)));
            // No local RT reader accepts this write. Its final refusal waits behind the ping.
            $network->within('b', static function () use ($scheduled): void {
                while ($scheduled->pump(new RtWorkBudget())) {
                }
            });
            self::assertTrue($scheduled->hasWritableFrame());
            $scheduled = null;
            $network->within('b', $writer->write(...));
            self::assertFalse($server->isReadyToShutdown());
            $network->run();
            self::assertSame($writer->rtSyncStream(), $scheduled, 'Draining the last portion cues the next RT pass');
            self::assertFalse($server->isReadyToShutdown(), 'The current writer still owes the final answer');
            $network->within('b', static fn () => $scheduled->pump(new RtWorkBudget()));
            self::assertFalse($server->isReadyToShutdown());
            $network->run();
            $answers = [];
            foreach ($pipe->deliveredFrames('b') as $line) {
                $frame = PeerDTO::fromWire($line);
                if ($frame instanceof PeerRtSyncStreamDTO) {
                    $answers[] = $frame->frame;
                }
            }
            self::assertEquals([RtSyncStreamFrame::ack($sender->streamId, 1, 0, RtSyncStreamStatus::Refused)], $answers);
            self::assertTrue($sender->isIdle());
            self::assertTrue($server->isReadyToShutdown());
        } finally {
            $network->close();
        }
    }
}

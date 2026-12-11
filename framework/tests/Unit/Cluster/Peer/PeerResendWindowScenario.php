<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;

/** Fill the working session while each individual write fits the socket, then lose the bytes before delivery. */
trait PeerResendWindowScenario
{
    private const int WINDOW_PART_BYTES = ScriptedPeerPipe::DEFAULT_CAPACITY_BYTES * 8;

    /**
     * @param ScriptedPeerPipe $pipe Live connection from a with room to hold the whole numbered window
     * @param string $peer Receiver that loses those bytes on the cut
     * @return list<string> Row ids in their original send order
     */
    private function cutWithFullResendWindow(ScriptedPeerPipe $pipe, string $peer): array
    {
        $ids = $this->fillResendWindow($pipe, $peer);
        $pipe->cut();
        $this->network->run();
        return $ids;
    }

    /**
     * @param ScriptedPeerPipe $pipe Working connection to fill
     * @param string $peer Receiving node
     * @param bool $holdReceipts Let the receiver read each row while its cumulative acknowledgements stay in flight
     * @return list<string> Unacknowledged row ids after the sending socket drained its full window
     */
    private function fillResendWindow(ScriptedPeerPipe $pipe, string $peer, bool $holdReceipts = false): array
    {
        $source = $pipe->endFor($peer)->verifiedPeerName();
        $pipe->hold($holdReceipts ? $peer : $source);
        $server = $this->network->server($source);
        $held = $this->session($source, $peer);
        $writer = $held->link();
        $ids = [];
        $remaining = PeerSession::RESEND_LIMIT_BYTES;
        while ($remaining > 0) {
            $id = (string)count($ids);
            $size = min($remaining, self::WINDOW_PART_BYTES);
            $padding = $size - strlen($this->packForSession($this->fact($id, '', $source), $held));
            $frame = $this->fact($id, str_repeat('x', $padding), $source);
            self::assertTrue($this->network->within($source, static fn () => $server->sendToNode($peer, $frame)));
            if ($holdReceipts) {
                $this->network->run();
            } else {
                $this->network->within($source, $writer->write(...));
            }
            self::assertFalse($writer->shouldClose());
            self::assertFalse($writer->hasPendingWrite());
            $ids[] = $id;
            $remaining -= $size;
        }
        return $ids;
    }

    /**
     * @param string $node Node whose session to inspect
     * @param string $peer Remote node of the session
     * @return PeerNodeSession Session held by the server
     */
    private function session(string $node, string $peer): PeerNodeSession
    {
        return Closure::bind(fn (): PeerNodeSession => $this->sessions[$peer], $this->network->server($node), PeerServer::class)();
    }

    /**
     * @param ScriptedPeerPipe $pipe Replacement connection carrying the complete window
     * @param int $prefix Last position acknowledged before the cut
     * @param int $frames Number of full-window facts
     * @param list<string> $bootstrap Expected numbered frames behind the replay
     */
    private function assertWindowAndBootstrap(ScriptedPeerPipe $pipe, int $prefix, int $frames, array $bootstrap): void
    {
        $types = [];
        $positions = [];
        foreach ($pipe->deliveredFrames('a') as $line) {
            $frame = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (isset($frame[PeerSessionWire::FIELD_SEQUENCE])) {
                $positions[] = $frame[PeerSessionWire::FIELD_SEQUENCE];
                $types[] = $frame[PeerDTO::TYPE];
            }
        }
        $last = $prefix + $frames + count($bootstrap);
        self::assertSame([...array_fill(0, $frames, PeerDbSyncDTO::MESSAGE_TYPE), ...$bootstrap], $types);
        self::assertSame(range($prefix + 1, $last), $positions);
        $peer = $pipe->endFor('a')->verifiedPeerName();
        self::assertSame($last, $this->session('a', $peer)->session->counters()->acknowledged);
    }

    /**
     * @param PeerDTO $frame Frame whose wire payload enters the session
     * @param PeerNodeSession $held Session supplying the outgoing RT mark
     * @return string Payload packed with its after-write mark when declared
     */
    private function packForSession(PeerDTO $frame, PeerNodeSession $held): string
    {
        return PeerSessionWire::packAfter($frame->toJson(), $frame->frameDelivery(), $held->outgoingRtRevision());
    }

    /**
     * @param string $id Row id identifying a sink invocation
     * @param float|string $value Row value to encode
     * @param string $origin Node that wrote the row
     * @return PeerDbSyncDTO Independent update from that node
     */
    private function fact(string $id, float|string $value = 1.0, string $origin = 'a'): PeerDbSyncDTO
    {
        return new PeerDbSyncDTO($origin, SignalTypeConstants::DB_SYNC_UPDATED, new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::DB_SYNC_UPDATED),
            new SignalName(SignalConstants::DB_SYNC_UPDATED),
            new DbSyncUpdatedSignalData('settings', $id, ['value' => $value]),
        ));
    }
}

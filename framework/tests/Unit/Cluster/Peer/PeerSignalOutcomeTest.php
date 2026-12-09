<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeerSignalOutcomeTest extends TestCase
{
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private int $receiverMs = 100_000;
    /** @var list<PeerRequestOutcome> Outcomes observed by the sender */
    private array $outcomes = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a', requestNowMs: static fn (): int => 100_000);
        $this->network->addNode('b', requestNowMs: fn (): int => $this->receiverMs);
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    /**
     * @param ?Closure(): bool $mayAdmit Permission at admission to the exact session
     * @param SignalDelivery $delivery Delivery declared on the signal
     */
    private function send(?Closure $mayAdmit = null, SignalDelivery $delivery = SignalDelivery::Confirmed): void
    {
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'sender'), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('note'), new SignalData(),
            $delivery === SignalDelivery::Unconfirmed ? [SignalDelivery::META_KEY => $delivery->value] : []);
        self::assertTrue($this->network->within('a', fn () => $this->network->server('a')->sendSignalToNode(
            'b', 'reader', '5', $signal, mayAdmit: $mayAdmit,
            onOutcome: function (PeerRequestOutcome $outcome): void {
                $this->outcomes[] = $outcome;
            },
        )));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheOriginReceivesTheRemoteHandlerOutcome(bool $busy): void
    {
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            static function (string $agent, ?string $index, SignalDTO $signal, bool $relay, bool $upload, PeerRequestReply $reply) use ($busy): void {
                if ($busy) {
                    $reply->refuse(DeliveryRefusalReason::Busy, 140_000);
                } else {
                    $reply->done();
                }
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $this->send();
        self::assertSame([], $this->outcomes);
        $this->network->run();
        self::assertEquals([$busy ? new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::Busy, until: 140_000)
            : new PeerRequestOutcome(DeliveryOutcome::Done)], $this->outcomes);

        $wire = $this->signalWire();
        self::assertIsInt($wire[PeerSessionWire::FIELD_SEQUENCE]);
        self::assertIsInt($wire[PeerSessionWire::FIELD_ACKNOWLEDGED]);
        self::assertIsInt($wire[PeerRequestWire::FIELD_REQUEST_ID]);
        self::assertIsInt($wire[PeerRequestWire::FIELD_DEADLINE_AT_MS]);
    }

    /** A link-local signal owes no wire response or callback, including when its receiver has no sink. */
    #[TestWith([true], 'delivered to the receiver')]
    #[TestWith([false], 'receiver has no sink')]
    public function testUnconfirmedSignalHasNoPositionsOrOutcome(bool $hasSink): void
    {
        if ($hasSink) {
            $sink = $this->createMock(AgentSignalSink::class);
            $sink->expects(self::once())->method('deliverSignalToAgent')
                ->with('reader', '5', self::isInstanceOf(SignalDTO::class), false, false, null);
            $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        }

        $fromReceiver = $this->pipe->deliveredFrames('b');
        $this->send(delivery: SignalDelivery::Unconfirmed);
        $this->network->run();

        $wire = $this->signalWire();
        self::assertArrayNotHasKey(PeerSessionWire::FIELD_SEQUENCE, $wire);
        self::assertArrayNotHasKey(PeerSessionWire::FIELD_ACKNOWLEDGED, $wire);
        self::assertArrayNotHasKey(PeerRequestWire::FIELD_REQUEST_ID, $wire);
        self::assertArrayNotHasKey(PeerRequestWire::FIELD_DEADLINE_AT_MS, $wire);
        self::assertSame($fromReceiver, $this->pipe->deliveredFrames('b'));
        self::assertSame([], $this->outcomes);
    }

    public function testReceiverWithoutASinkRefusesAndExpiresTheNextSignalAtItsDeadline(): void
    {
        $this->send();
        $this->network->run();
        $this->pipe->hold('a');
        $this->send();
        $this->network->run();
        $this->receiverMs = 130_000;
        $this->pipe->release('a');
        $this->network->run();
        self::assertEquals([
            new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent),
            new PeerRequestOutcome(DeliveryOutcome::Expired),
        ], $this->outcomes);
    }

    public function testTerminalRetirementReleasesDirectMasterCallbacks(): void
    {
        $this->pipe->hold('a');
        $this->send();
        $this->network->run();
        $server = $this->network->server('a');
        $this->network->within('a', $server->finishPeerCleanup(...));
        self::assertSame([], $this->outcomes);
    }

    public function testSessionEndDistinguishesTheWrittenSignalFromTheUnwrittenOne(): void
    {
        $this->pipe->hold('a');
        $this->send();
        $this->network->run();
        $this->pipe->cut();
        $this->network->run();
        $this->send();
        self::assertSame([], $this->outcomes);
        $this->network->outlast('a', 'b');
        $this->network->run();
        self::assertEquals([
            new PeerRequestOutcome(DeliveryOutcome::Unknown),
            new PeerRequestOutcome(DeliveryOutcome::NotDelivered),
        ], $this->outcomes);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAddressedPageOutcomeIsSettledAtTheFirstWriterOrReportedUnwritten(bool $written): void
    {
        $held = $this->session('a', 'b');
        $this->pipe->hold('a');
        if (!$written) {
            $this->pipe->cut();
            $this->network->run();
        }
        $reply = new PeerFrameReply(
            PeerClientSignalDTO::MESSAGE_TYPE,
            fn () => $this->outcomes[] = new PeerRequestOutcome(DeliveryOutcome::NotDelivered),
            fn () => $this->outcomes[] = new PeerRequestOutcome(DeliveryOutcome::Unknown),
        );
        $signal = new SignalDTO(new SignalSource(SignalSource::AGENT, 'reader'), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName(SignalConstants::DELIVERY_COMPLETE), new WebSocketSignalData(new DeliveryCompleteSignalData('room', 'tab:1'),
                targetAcceptKey: 'tab'));
        $server = $this->network->server('a');
        self::assertSame(PeerSendAdmission::Accepted, $this->network->within('a', fn () =>
            $server->sendPageOutcomeToClientNode('b', 'tab', $signal, null, $reply, static fn (): bool => true)));
        $position = $held->session->counters()->sent;
        $this->network->run();
        self::assertSame($written, $held->session->writtenThrough() === $position);
        if ($written) {
            $this->pipe->cut();
            $this->network->run();
        } else {
            self::assertSame([], $this->outcomes);
        }
        $this->network->outlast('a', 'b');
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome($written ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered)], $this->outcomes);
    }

    /** @param bool $offered Whether the writer takes the relay position before the session ends */
    #[TestWith([false], 'ends before the first offer')]
    #[TestWith([true], 'offered while the receiving RT prefix is open')]
    public function testNumberedPageHandoffRelayOwnsItsOutcomeWhileRtIsOpen(bool $offered): void
    {
        $held = $this->session('a', 'b');
        $reader = $this->session('b', 'a');
        $server = $this->network->server('a');
        $server->setRtSyncStreamWake(static function (): void {});
        $stream = $held->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        if (!$offered) {
            $this->pipe->cut();
            $this->network->run();
        }
        self::assertSame($offered, $held->writer() !== null);
        $sink = $this->createMock(AgentSignalSink::class);
        $sink->expects(self::never())->method('deliverSignalToAgent');
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));
        $refusedOn = [];
        $reply = new PeerFrameReply(
            PeerSignalDTO::MESSAGE_TYPE,
            function (string $nodeId) use (&$refusedOn): void {
                $refusedOn[] = $nodeId;
                $this->outcomes[] = new PeerRequestOutcome(DeliveryOutcome::NotDelivered);
            },
            fn () => $this->outcomes[] = new PeerRequestOutcome(DeliveryOutcome::Unknown),
        );
        $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName('room'), new WebSocketPageSubscribeSignalDTO('tab', 'room', deliveryId: 'tab:1'));
        $position = $held->session->nextPosition();
        self::assertSame(PeerSendAdmission::Accepted, $this->network->within('a', fn () =>
            $server->sendPageRelayToNode('b', 'reader', '5', $signal, $reply, static fn (): bool => true)));
        self::assertSame($position, $held->session->counters()->sent);
        if ($offered) {
            $stream->send(new RtSyncCreatedSignalData('orders', 'later', []), 'a');
            self::assertSame(2, $stream->outgoingRevision());
            $this->network->run();
            $wire = $this->signalWire();
            self::assertSame($position, $wire[PeerSessionWire::FIELD_SEQUENCE]);
            self::assertSame(1, $wire[PeerSessionWire::FIELD_AFTER]);
            self::assertEquals(
                new PeerSignalDTO('a', 'b', 'reader', '5', $signal, placementRecoveryRelay: true),
                PeerSignalDTO::fromArray($wire),
            );
            self::assertSame(0, $reader->rtSyncStream()->incomingCompletedThrough());
            self::assertTrue($held->session->hasReceipt($position));
            self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Unknown)], $this->outcomes);
            $this->pipe->cut();
            $this->network->run();
        } else {
            self::assertLessThan($position, $held->session->writtenThrough());
            self::assertSame([], $this->outcomes);
        }
        $this->network->outlast('a', 'b');
        $this->network->run();
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertSame($offered ? [] : ['b'], $refusedOn);
        self::assertEquals([new PeerRequestOutcome($offered ? DeliveryOutcome::Unknown : DeliveryOutcome::NotDelivered)], $this->outcomes);
    }

    public function testSessionRefusesAPermittedTurnWhenItsReconnectWindowHasElapsed(): void
    {
        $held = $this->session('a', 'b');
        $this->network->server('a')->setRtSyncStreamWake(static function (): void {});
        $held->rtSyncStream()->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        $this->pipe->cut();
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->writer());
        self::assertNull($held->session->endReason());
        $held->disconnectDeadline = 0.0;
        $sent = $held->session->counters()->sent;
        $checks = 0;
        $this->send(static function () use (&$checks): bool {
            ++$checks;
            return true;
        });
        self::assertSame(0, $checks);
        self::assertSame($sent, $held->session->counters()->sent);
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes);
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testPermissionIsCheckedOnceAtAdmissionWithOrWithoutAWriter(bool $openWrite, bool $disconnected): void
    {
        $held = $this->session('a', 'b');
        $this->network->server('a')->setRtSyncStreamWake(static function (): void {});
        $stream = $held->rtSyncStream();
        if ($openWrite) {
            $stream->send(new RtSyncCreatedSignalData('orders', 'row', []), 'a');
        }
        if ($disconnected) {
            $this->pipe->cut();
            $this->network->run();
        }
        self::assertSame($disconnected, $held->writer() === null);
        self::assertNull($held->session->endReason());
        self::assertSame($openWrite, !$stream->isIdle());
        $checks = 0;
        $sent = $held->session->counters()->sent;
        $this->send(static function () use (&$checks): bool {
            ++$checks;
            return false;
        });
        self::assertSame(1, $checks);
        self::assertSame($sent, $held->session->counters()->sent);
        self::assertSame([], $this->outcomes);
        $this->network->run();
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes);
        if ($disconnected) {
            $this->network->link('a', 'b');
        }
        $this->network->run();
        $this->send();
        $this->network->run();
        if ($openWrite) {
            $this->network->within('a', static fn () => $stream->pump(new RtWorkBudget()));
            $this->network->run();
            $reader = $this->session('b', 'a')->rtSyncStream();
            self::assertSame(1, $reader->incomingCompletedThrough());
        }
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(1, $checks);
        self::assertEquals([
            new PeerRequestOutcome(DeliveryOutcome::NotDelivered),
            new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::NoAgent),
        ], $this->outcomes);
    }

    /** @return array<string, mixed> The single agent signal in the scripted connection's wire */
    private function signalWire(): array
    {
        $lines = array_values(array_filter(
            $this->pipe->deliveredFrames('a'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerSignalDTO::MESSAGE_TYPE,
        ));
        self::assertCount(1, $lines);
        return json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
    }
}

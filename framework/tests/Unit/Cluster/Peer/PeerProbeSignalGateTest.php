<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequests;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Cluster\Probe\ProbeSignalGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalAgentSignalSend;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

/** A probe hold is local until the same attempt enters the ordinary peer request path. */
final class PeerProbeSignalGateTest extends TestCase
{
    private const string TOKEN = 'island-ping';
    private const int SEND_ID = 73;

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private EventLoop $loop;
    private ProbeSignalGate $gate;
    private WorkerClient $origin;
    private float $now;

    /** @var list<PeerRequestOutcome> Terminal callbacks in sender order */
    private array $outcomes = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
        $this->now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->loop = new EventLoop();
        $this->gate = new ProbeSignalGate(fn (): float => $this->now);
        $this->gate->bind($this->loop);
        $this->origin = $this->createStub(WorkerClient::class);
        $this->origin->method('isDeparting')->willReturn(false);
    }

    protected function tearDown(): void
    {
        try {
            $this->network->close();
        } finally {
            $this->gate->bind(null);
            $this->loop->close();
        }
    }

    public function testAnUnrelatedPingPassesWhileTheSlotStaysArmed(): void
    {
        $this->arm();
        $this->sendPing('another-ping');
        $this->network->run();

        self::assertSame(['phase' => 'armed', 'token' => self::TOKEN], $this->gateCommand('status')->payload);
        self::assertSame(1, $this->requestCount());
        self::assertCount(1, $this->signalFrames());
        self::assertCount(1, $this->outcomes);
    }

    public function testAMatchingPingWaitsWithoutOpeningAPeerRequest(): void
    {
        $this->arm();
        $this->sendPing();
        $this->network->run();

        self::assertSame(
            ['phase' => 'held', 'token' => self::TOKEN, 'nodeId' => 'b', 'sendId' => self::SEND_ID],
            $this->gateCommand('status')->payload,
        );
        self::assertFalse($this->gateCommand('arm', 'another-ping')->isOk());
        self::assertFalse($this->gateCommand('release', 'another-ping')->isOk());
        self::assertFalse($this->gateCommand('cancel', 'another-ping')->isOk());
        self::assertSame('held', $this->gateCommand('status')->payload['phase']);
        self::assertSame(0, $this->requestCount());
        self::assertSame([], $this->signalFrames());
        self::assertSame([], $this->outcomes);
    }

    public function testReleaseUsesTheOriginalSendAndTheSessionAvailableAtRelease(): void
    {
        $this->arm();
        $oldSession = $this->network->server('a')->sessionClaimFor('b')->id;
        $send = $this->sendPing();
        $this->endSession();
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
        $currentSession = $this->network->server('a')->sessionClaimFor('b')->id;
        self::assertNotSame($oldSession, $currentSession);

        $released = [
            'phase' => 'released', 'token' => self::TOKEN, 'nodeId' => 'b', 'sendId' => self::SEND_ID, 'sessionId' => $currentSession,
        ];
        self::assertSame($released, $this->gateCommand('release')->payload);
        self::assertSame($released + ['requestId' => 1], $this->gateCommand('status')->payload);
        self::assertFalse($this->gateCommand('release')->isOk());
        self::assertSame(1, $this->requestCount());
        $open = new ReflectionProperty(PeerRequests::class, 'open')->getValue($this->requests());
        self::assertSame($send, reset($open)[1]->workerSend);
        $this->network->run();
        self::assertCount(1, $this->signalFrames());
        self::assertCount(1, $this->outcomes);
        self::assertTrue($send->finished);
        self::assertSame([
            ...$released, 'phase' => 'settled', 'requestId' => 1,
            'accepted' => true, 'outcome' => 'refused', 'reason' => 'no_agent',
        ], $this->gateCommand('status')->payload);

        $this->arm();
        $send = $this->sendPing();
        $this->endSession();
        $released = [
            'phase' => 'released', 'token' => self::TOKEN, 'nodeId' => 'b', 'sendId' => self::SEND_ID, 'sessionId' => null,
        ];
        self::assertSame($released, $this->gateCommand('release')->payload);
        self::assertSame($released + ['requestId' => 2], $this->gateCommand('status')->payload);
        self::assertSame(2, $this->requestCount());
        self::assertCount(1, $this->outcomes);
        $this->network->run();
        self::assertCount(2, $this->outcomes);
        self::assertSame(DeliveryOutcome::NotDelivered, $this->outcomes[1]->outcome);
        self::assertCount(1, $this->signalFrames());
        self::assertTrue($send->finished);
        self::assertSame([
            ...$released, 'phase' => 'settled', 'requestId' => 2,
            'accepted' => true, 'outcome' => 'not_delivered', 'reason' => null,
        ], $this->gateCommand('status')->payload);
    }

    public function testThePeerOutcomeIsSuppressedWhenTheOriginalSendAlreadyFinished(): void
    {
        $this->arm();
        $send = $this->sendPing();
        $this->finishSend($send, new PeerRequestOutcome(DeliveryOutcome::NotDelivered));
        self::assertTrue($send->finished);
        $this->endSession();
        self::assertTrue($this->gateCommand('release')->isOk());
        $this->network->run();

        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes);
        self::assertSame([
            'phase' => 'settled', 'token' => self::TOKEN, 'nodeId' => 'b', 'sendId' => self::SEND_ID, 'sessionId' => null,
            'requestId' => 1, 'accepted' => false, 'outcome' => 'not_delivered', 'reason' => null,
        ], $this->gateCommand('status')->payload);
    }

    public function testAFailedOutcomeCallbackDoesNotPublishSettlement(): void
    {
        $this->origin->method('sendInTurn')->willThrowException(new RuntimeException('worker write failed'));
        $this->arm();
        $send = $this->sendPing();
        self::assertTrue($this->gateCommand('release')->isOk());
        $released = $this->gateCommand('status')->payload;
        $this->network->run();

        self::assertCount(1, $this->outcomes);
        self::assertTrue($send->finished);
        self::assertSame($released, $this->gateCommand('status')->payload);
    }

    public function testAReleasedSlotSurvivesItsDeadlineAndFailedArmUntilItsOwnCancel(): void
    {
        $this->arm();
        $send = $this->sendPing();
        $this->endSession();
        self::assertTrue($this->gateCommand('release')->isOk());
        $released = $this->gateCommand('status')->payload;

        $this->now = INF;
        self::assertFalse($this->gateCommand('arm', 'another-ping')->isOk());
        self::assertFalse($this->gateCommand('cancel', 'another-ping')->isOk());
        self::assertSame($released, $this->gateCommand('status')->payload);
        self::assertTrue($this->gateCommand('cancel')->isOk());
        self::assertFalse($this->gateCommand('status')->isOk());
        self::assertFalse($send->finished);
        self::assertSame([], $this->outcomes);

        $this->network->run();
        self::assertTrue($send->finished);
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes);
        self::assertFalse($this->gateCommand('status')->isOk());
    }

    public function testAnOldCallbackCannotSettleASecondReleaseWithTheSameToken(): void
    {
        $this->arm();
        $first = $this->sendPing();
        self::assertTrue($this->gateCommand('release')->isOk());
        $oldRequestId = $this->gateCommand('status')->payload['requestId'];
        $this->arm();
        $second = $this->sendPing();
        self::assertTrue($this->gateCommand('release')->isOk());
        $released = $this->gateCommand('status')->payload;
        self::assertSame(2, $released['requestId']);

        $server = $this->network->server('a');
        $session = $server->activeLinkSnapshot()['b']->nodeSession();
        $outcome = new PeerRequestOutcome(DeliveryOutcome::Unknown);
        $this->network->within('a', function () use ($session, $oldRequestId, $outcome): void {
            $this->requests()->settle($session, $oldRequestId, $outcome);
            $this->requests()->advance();
        });
        self::assertTrue($first->finished);
        self::assertFalse($second->finished);
        self::assertEquals([$outcome], $this->outcomes);
        self::assertSame($released, $this->gateCommand('status')->payload);

        $this->network->run();
        self::assertTrue($second->finished);
        self::assertCount(2, $this->outcomes);
        self::assertSame([
            ...$released, 'phase' => 'settled', 'accepted' => true, 'outcome' => 'refused', 'reason' => 'no_agent',
        ], $this->gateCommand('status')->payload);
        $this->gate->bind(null);
        self::assertFalse($this->gateCommand('status')->isOk());
    }

    public function testReleaseRefusesAndFinishesTheSendWhenSessionPreparationFails(): void
    {
        $this->arm();
        $this->sendPing();
        $server = $this->network->server('a');
        $session = $server->activeLinkSnapshot()['b']->nodeSession();
        $this->pipe->cut();
        $this->network->run();
        $session->disconnectDeadline = 0.0;

        // Release finds the overdue session before its timer and closes an unfinished RT snapshot.
        $server->setRtSyncStreamWake(static function (): never {
            throw new RuntimeException('RT snapshot cleanup failed');
        });
        new ReflectionProperty(PeerNodeSession::class, 'rtSyncStream')->setValue($session, null);
        $stream = $session->rtSyncStream();
        $snapshot = new ReflectionClass(RtSyncStreamSnapshot::class)->newInstanceWithoutConstructor();
        new ReflectionMethod($snapshot, '__construct')->invoke(
            $snapshot, 1, 'rows', 1, RtSnapshotScope::whole(), 'b', false, null, [], null, null,
        );
        new ReflectionProperty(RtSyncStreamChannel::class, 'receiving')->setValue($stream, $snapshot);

        $reply = $this->gateCommand('release');
        self::assertFalse($reply->isOk());
        self::assertSame('gate-command', $reply->correlationId);
        self::assertStringContainsString('RT snapshot cleanup failed', $reply->payload[CommandConstants::FIELD_MESSAGE]);
        self::assertSame(PeerSessionEndReason::Silence, $session->session->endReason());
        self::assertFalse($this->gateCommand('status')->isOk());
        self::assertFalse($this->gateCommand('release')->isOk());
        self::assertTrue($this->gateCommand('cancel')->isOk());
        $this->arm();
        $this->network->run();

        self::assertSame(0, $this->requestCount());
        self::assertSame([], $this->signalFrames());
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes);
    }

    public function testCancellationAndExpirySettleWithoutOpeningAPeerRequest(): void
    {
        $this->arm();
        $this->sendPing();
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(['phase' => 'canceled', 'token' => self::TOKEN], $this->gateCommand('cancel')->payload);
        }
        self::assertCount(1, $this->outcomes);

        $this->arm();
        $this->now += 119.0;
        $this->sendPing();
        self::assertSame('held', $this->gateCommand('status')->payload['phase']);
        $this->now += 1.0;
        self::assertFalse($this->gateCommand('release')->isOk());
        self::assertFalse($this->gateCommand('status')->isOk());

        // Make the native timer ready immediately while the gate's test clock still allows a hold.
        $this->now -= 241.0;
        $this->arm();
        $this->sendPing();
        self::assertSame('held', $this->gateCommand('status')->payload['phase']);
        $this->loop->tick();
        self::assertFalse($this->gateCommand('status')->isOk());
        $this->network->run();

        self::assertSame(0, $this->requestCount());
        self::assertSame([], $this->signalFrames());
        self::assertEquals(array_fill(0, 3, new PeerRequestOutcome(DeliveryOutcome::NotDelivered)), $this->outcomes);
    }

    public function testAServerWithoutTheGateSendsThePingNormally(): void
    {
        $this->sendPing();
        $this->network->run();

        self::assertSame(1, $this->requestCount());
        self::assertCount(1, $this->signalFrames());
        self::assertCount(1, $this->outcomes);
    }

    private function arm(): void
    {
        new ReflectionProperty(PeerServer::class, 'probeSignalGate')->setValue($this->network->server('a'), $this->gate);
        self::assertSame(['phase' => 'armed', 'token' => self::TOKEN], $this->gateCommand('arm')->payload);
    }

    private function gateCommand(string $operation, string $token = self::TOKEN): CommandReplyDTO
    {
        return $this->network->within('a', fn (): CommandReplyDTO => $this->gate->answer(new CommandRequestDTO(
            'gate-command', CliCommands::CLUSTER_TEST_SIGNAL_GATE, [
                ProbeSignalGate::FIELD_OPERATION => $operation,
                ProbePingSignalData::token => $token,
            ],
        )));
    }

    private function sendPing(string $token = self::TOKEN): LocalAgentSignalSend
    {
        $workerSignal = new SignalDTO(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_PROBE_SENDER),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_PROBE_PING),
            new AgentSignalData(new ProbePingSignalData('1', $token, 0)),
        );
        $message = new WorkerAgentMessageDTO(HilosAgentType::HILOS_PROBE_SENDER, $workerSignal, self::SEND_ID, reportDone: true);
        $ingress = WorkerAgentMessageDTO::fromArray($message->toArray());
        $send = new LocalAgentSignalSend($ingress->sendId, $ingress->reportDone, $this->origin)
            ->offer(HilosAgentType::HILOS_PROBE_ADDRESSEE . ':1');
        self::assertTrue($this->network->within('a', fn (): bool => $this->network->server('a')->sendSignalToNode(
            'b', HilosAgentType::HILOS_PROBE_ADDRESSEE, '1', $ingress->signal->withLocalSend($send),
            onOutcome: function (PeerRequestOutcome $outcome) use ($send): void {
                $this->outcomes[] = $outcome;
                $this->finishSend($send, $outcome);
            },
        )));
        $send->admit();

        return $send;
    }

    private function finishSend(LocalAgentSignalSend $send, PeerRequestOutcome $outcome): void
    {
        $send->finish(
            HilosAgentType::HILOS_PROBE_SENDER,
            HilosSignalConstants::HILOS_PROBE_PING,
            null,
            $outcome->outcome,
            $outcome->reason === null ? null : new DeliveryRefusal($outcome->reason, $outcome->until),
        );
    }

    private function requests(): PeerRequests
    {
        return new ReflectionProperty(PeerServer::class, 'requests')->getValue($this->network->server('a'));
    }

    private function requestCount(): int
    {
        return new ReflectionProperty(PeerRequests::class, 'lastId')->getValue($this->requests());
    }

    /** @return list<string> Peer signals read by the addressee from the current pipe */
    private function signalFrames(): array
    {
        return array_values(array_filter(
            $this->pipe->deliveredFrames('a'),
            static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerSignalDTO::MESSAGE_TYPE,
        ));
    }

    private function endSession(): void
    {
        $this->pipe->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $this->network->run();
    }
}

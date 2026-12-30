<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Probe\ProbeMcpGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\McpServiceOperations;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureNoteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureQuoteAgent;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/** The probe holds one original reply on its sending node until peer admission can proceed. */
final class PeerProbeMcpGateTest extends TestCase
{
    private const string TOKEN = 'quote-probe';
    private const string CALL_ID = 'quote-call';

    /** @var class-string<Hilos> */
    private string $previousApp;
    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $pipe;
    private EventLoop $loop;
    private ProbeMcpGate $gate;
    private float $now;

    /** @var array<string, list<PeerRequestOutcome>> Outcomes by original call id */
    private array $outcomes = [];

    protected function setUp(): void
    {
        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, McpDeliveryFixtureHilos::class);
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
        $this->now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->loop = new EventLoop();
        $this->gate = new ProbeMcpGate(fn (): float => $this->now);
        $this->gate->bind($this->loop);
        new ReflectionProperty(PeerServer::class, 'probeMcpGate')->setValue($this->network->server('a'), $this->gate);
    }

    protected function tearDown(): void
    {
        try {
            $this->network->close();
        } finally {
            $this->gate->bind(null);
            $this->loop->close();
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        }
    }

    public function testTheGateHoldsOnlyTheFirstSuccessfulReplyFromTheDeclaredReadExecutor(): void
    {
        self::assertFalse($this->command('arm', 'bad token')->isOk());
        self::assertFalse($this->command('arm', target: 'missing-operation')->isOk());
        self::assertFalse($this->command('arm', target: McpDeliveryFixtureHilos::NOTE_CHANGE)->isOk());
        self::assertFalse($this->command('arm', target: McpServiceOperations::RUN_READ)->isOk());
        self::assertFalse($this->command('arm', target: McpServiceOperations::FIND_OPERATION)->isOk());

        $this->sendReply($this->quote('unarmed'));
        $this->arm();
        $this->sendReply($this->quote('different-sender'), sender: McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $this->sendReply($this->quote('different-recipient'), recipient: McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $this->sendReply($this->quote('relay'), relay: true);
        $this->sendReply(McpOperationReplySignalData::ok('different-operation', McpDeliveryFixtureHilos::NOTE_CHANGE, 'null'));
        $this->sendReply(McpOperationReplySignalData::unknown('unsuccessful', McpDeliveryFixtureHilos::QUOTE));
        $this->network->run();
        self::assertSame(['phase' => 'armed', 'token' => self::TOKEN], $this->command('status')->payload);
        self::assertSame(['unarmed', 'different-sender', 'different-recipient', 'relay', 'different-operation', 'unsuccessful'], $this->sentCalls());

        $this->sendReply($this->quote(self::CALL_ID));
        $this->sendReply($this->quote('second-match'));
        $this->network->run();
        self::assertSame('second-match', array_last($this->sentCalls()));
        self::assertCount(7, $this->sentCalls());
        self::assertArrayNotHasKey(self::CALL_ID, $this->outcomes);
        self::assertSame([
            'phase' => 'held', 'token' => self::TOKEN, 'nodeId' => 'b', 'callId' => self::CALL_ID,
        ], $this->command('status')->payload);
    }

    public function testReleaseUsesTheOriginalCorrelationAndAdmissionOnce(): void
    {
        $admissions = 0;
        $allow = true;
        $mayAdmit = static function () use (&$admissions, &$allow): bool {
            ++$admissions;
            return $allow;
        };
        $this->arm();
        self::assertFalse($this->command('release')->isOk());
        $this->sendReply($this->quote(self::CALL_ID), mayAdmit: $mayAdmit);
        $this->network->run();
        self::assertSame([], $this->sentCalls());
        self::assertSame([], $this->outcomes);
        self::assertSame(0, $admissions);
        self::assertFalse($this->command('arm', 'another-token')->isOk());
        self::assertFalse($this->command('release', 'another-token')->isOk());
        self::assertFalse($this->command('cancel', 'another-token')->isOk());
        self::assertFalse($this->command('status', 'another-token')->isOk());

        $released = ['phase' => 'released', 'token' => self::TOKEN, 'nodeId' => 'b', 'callId' => self::CALL_ID];
        self::assertSame($released, $this->command('release')->payload);
        self::assertSame($released, $this->command('status')->payload);
        self::assertFalse($this->command('release')->isOk());
        $this->network->run();
        self::assertGreaterThan(0, $admissions);
        self::assertSame([self::CALL_ID], $this->sentCalls());
        self::assertCount(1, $this->outcomes[self::CALL_ID]);

        $this->arm('closed-admission');
        $this->sendReply($this->quote('closed-call'), mayAdmit: $mayAdmit);
        $allow = false;
        self::assertTrue($this->command('release', 'closed-admission')->isOk());
        $this->network->run();
        self::assertSame([self::CALL_ID], $this->sentCalls());
        self::assertSame(DeliveryOutcome::NotDelivered, $this->outcomes['closed-call'][0]->outcome);
        self::assertCount(1, $this->outcomes['closed-call']);
    }

    public function testCancelAndExpiryPassTheReplyAndDetachFinishesAnUnsentReply(): void
    {
        $present = $this->now;
        // Arm a native timer already due for dispatch while the gate's clock still permits capture.
        $this->now -= 30.0;
        $this->arm();
        $this->sendReply($this->quote('canceled-call'));
        $canceled = ['phase' => 'canceled', 'token' => self::TOKEN];
        self::assertSame($canceled, $this->command('cancel')->payload);
        self::assertSame($canceled, $this->command('cancel')->payload);

        $this->now = $present;
        $this->arm('next-slot');
        $this->sendReply($this->quote('next-call'));
        $this->network->within('a', $this->loop->tick(...));
        self::assertSame('held', $this->command('status', 'next-slot')->payload['phase']);
        $this->now += 20.0;
        self::assertFalse($this->command('release', 'next-slot')->isOk());
        self::assertSame('canceled', $this->command('status', 'next-slot')->payload['phase']);

        $this->now = $present - 30.0;
        $this->arm('native-expiry');
        $this->sendReply($this->quote('timer-call'));
        $this->network->within('a', $this->loop->tick(...));
        self::assertSame('canceled', $this->command('status', 'native-expiry')->payload['phase']);
        $this->network->run();
        self::assertSame(['canceled-call', 'next-call', 'timer-call'], $this->sentCalls());

        $this->now = $present;
        $this->arm('detach');
        $this->sendReply($this->quote('detached-call'));
        $this->network->within('a', $this->network->server('a')->detachEventLoop(...));
        $this->network->within('a', $this->network->server('a')->detachEventLoop(...));
        self::assertFalse($this->command('status', 'detach')->isOk());
        self::assertFalse($this->command('arm', 'after-detach')->isOk());
        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::NotDelivered)], $this->outcomes['detached-call']);
        self::assertSame(['canceled-call', 'next-call', 'timer-call'], $this->sentCalls());
        foreach (['canceled-call', 'next-call', 'timer-call'] as $callId) {
            self::assertCount(1, $this->outcomes[$callId]);
        }
    }

    private function arm(string $token = self::TOKEN): void
    {
        self::assertSame(['phase' => 'armed', 'token' => $token], $this->command('arm', $token)->payload);
    }

    private function command(string $operation, string $token = self::TOKEN, string $target = McpDeliveryFixtureHilos::QUOTE): CommandReplyDTO
    {
        $payload = ['operation' => $operation, 'token' => $token];
        if ($operation === 'arm') {
            $payload['target'] = $target;
        }
        return $this->network->within('a', fn (): CommandReplyDTO => $this->gate->answer(new CommandRequestDTO(
            'gate-command', CliCommands::CLUSTER_TEST_MCP_GATE, $payload,
        )));
    }

    private function quote(string $callId): McpOperationReplySignalData
    {
        return McpOperationReplySignalData::ok($callId, McpDeliveryFixtureHilos::QUOTE, '{"price":42}');
    }

    /** @param ?Closure(): bool $mayAdmit Permission to submit the reply at admission */
    private function sendReply(
        McpOperationReplySignalData $reply,
        string $sender = McpDeliveryFixtureQuoteAgent::AGENT_TYPE,
        string $recipient = HilosAgentType::HILOS_SITE_MCP,
        bool $relay = false,
        ?Closure $mayAdmit = null,
    ): void {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT, $sender),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_SITE_MCP_REPLY),
            new AgentSignalData($reply),
        );
        self::assertTrue($this->network->within('a', fn (): bool => $this->network->server('a')->sendSignalToNode(
            'b', $recipient, null, $signal, placementRecoveryRelay: $relay,
            onOutcome: function (PeerRequestOutcome $outcome) use ($reply): void {
                $this->outcomes[$reply->correlationId][] = $outcome;
            },
            mayAdmit: $mayAdmit,
        )));
    }

    /** @return list<string> Application correlations that actually crossed the peer link */
    private function sentCalls(): array
    {
        $calls = [];
        foreach ($this->pipe->deliveredFrames('a') as $line) {
            if (ScriptedPeerTransport::frameType($line) !== PeerSignalDTO::MESSAGE_TYPE) {
                continue;
            }
            $frame = PeerSignalDTO::fromArray(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            $calls[] = $frame->signal->data->data->correlationId;
        }
        return $calls;
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Probe;

use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Cluster\Probe\SenderProbeAgent;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;

final class SenderProbeAgentTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private SignalRouter $router;
    private SenderProbeAgent $agent;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        $this->router = new SignalRouter();
        Hilos::$sr = $this->router;
        $this->agent = new SenderProbeAgent();
        $this->agent->resetSentSignals(1);
    }

    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousRouter;
    }

    public function testCommandQueuesThePingAndRepliesBeforeDelivery(): void
    {
        $signal = $this->queuePing();

        self::assertSame(HilosSignalConstants::HILOS_PROBE_PING, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        self::assertEquals(new ProbePingSignalData(index: '1', token: 's1-cut', holdMs: 125), $signal->data->data);
        self::assertTrue($signal->localSend?->reportDone);

        $reply = $this->router->getNextQueuedSignal()?->data;
        self::assertInstanceOf(CommandReplyDTO::class, $reply);
        self::assertTrue($reply->isOk());
        self::assertSame('probe-command', $reply->correlationId);
        self::assertSame([CommandConstants::FIELD_MESSAGE => 'sent s1-cut'], $reply->payload);
        self::assertNull($this->router->getNextQueuedSignal());
    }

    public function testLogsTheTokenWhenDeliveryCompletes(): void
    {
        $this->expectOutcomeLog('Probe ping s1-cut ended: done');

        $this->deliverOutcome(DeliveryOutcome::Done);
    }

    public function testLogsTheTokenAndReasonWhenDeliveryIsRefused(): void
    {
        $this->expectOutcomeLog('Probe ping s1-cut ended: refused no_agent');

        $this->deliverOutcome(DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::NoAgent));
    }

    /** @return SignalDTO Queued agent signal before the command reply */
    private function queuePing(): SignalDTO
    {
        $request = new CommandRequestDTO('probe-command', CliCommands::CLUSTER_TEST_SIGNAL_SEND, [
            ProbePingSignalData::index => '1',
            ProbePingSignalData::token => 's1-cut',
            ProbePingSignalData::holdMs => 125,
        ]);
        $this->agent->onSignalCommand($request, '', '');
        $signal = $this->router->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $signal);

        return $signal;
    }

    /**
     * @param DeliveryOutcome $outcome Terminal outcome of the queued ping
     * @param ?DeliveryRefusal $refusal Reason when the ping was refused
     */
    private function deliverOutcome(DeliveryOutcome $outcome, ?DeliveryRefusal $refusal = null): void
    {
        $signal = $this->queuePing();
        $sendId = $signal->localSend?->sendId;
        self::assertNotNull($sendId);
        self::assertTrue($this->agent->handleSentSignalOutcome(
            new SentSignalOutcome($sendId, HilosSignalConstants::HILOS_PROBE_PING, null, $outcome, $refusal),
        ));
    }

    /** @param string $message Expected final line in the sender log */
    private function expectOutcomeLog(string $message): void
    {
        $prefix = Logger::AGENT_LOG_MARKER . $this->agent->getId() . Logger::AGENT_LOG_FIELD_SEPARATOR
            . Logger::LEVEL_INFO . Logger::AGENT_LOG_FIELD_SEPARATOR;
        $this->expectOutputRegex('/^' . preg_quote($prefix, '/') . '\[[^\r\n]+\] ' . preg_quote($message, '/')
            . ' \[epochUs=[0-9]+\]\n\z/m');
    }
}

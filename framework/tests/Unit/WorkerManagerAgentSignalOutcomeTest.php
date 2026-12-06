<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class WorkerManagerAgentSignalOutcomeTest extends TestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function testFailuresGoToTheOriginalAgentLogEvenAfterRemoval(bool $senderPresent): void
    {
        $roster = $this->createStub(AgentManager::class);
        $roster->method('getAgent')->willReturn($senderPresent ? $this->createStub(AgentInterface::class) : null);
        $worker = $this->getMockBuilder(WorkerManager::class)->disableOriginalConstructor()
            ->onlyMethods(['createAgentManager', 'createSignalRouter'])->getMock();
        new ReflectionProperty(WorkerManager::class, 'agentManager')->setValue($worker, $roster);

        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousLevel = Logger::writeLevel();
        Logger::resetLogFile();
        Logger::setWriteLevel(LogLevel::Warning);
        ob_start();
        try {
            $worker->handleDaemonMessage(new DaemonAgentSignalOutcomeDTO(
                'sender:5', 'without-route', null, 1, DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::NoAgent),
            ));
            $worker->handleDaemonMessage(new DaemonAgentSignalOutcomeDTO(
                'sender:5', 'refresh', 'receiver:9', 2, DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::Busy, 1700000000123),
            ));
            $worker->handleDaemonMessage(new DaemonAgentSignalOutcomeDTO('sender:5', 'save', 'receiver:9', 3, DeliveryOutcome::Expired));
            $worker->handleDaemonMessage(new DaemonAgentSignalOutcomeDTO('sender:5', 'save', 'receiver:9', 4, DeliveryOutcome::Unknown));
            $worker->handleDaemonMessage(new DaemonAgentSignalOutcomeDTO('sender:5', 'save', 'receiver:9', 5, DeliveryOutcome::NotDelivered));
            $worker->handleDaemonMessage(new DaemonAgentSignalOutcomeDTO('sender:5', 'save', 'receiver:9', 6, DeliveryOutcome::Done));
            $log = (string)ob_get_contents();
        } finally {
            ob_end_clean();
            if ($previousLogFile !== null) {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setWriteLevel($previousLevel);
        }

        $lines = explode("\n", rtrim($log, "\n"));
        self::assertCount(5, $lines);
        self::assertStringEndsWith('Signal without-route refused: no_agent', $lines[0]);
        self::assertStringEndsWith('Signal refresh to receiver:9 refused: busy until 2023-11-14T22:13:20.123Z', $lines[1]);
        self::assertStringEndsWith('Signal save to receiver:9: expired', $lines[2]);
        self::assertStringEndsWith('Signal save to receiver:9: unknown', $lines[3]);
        self::assertStringEndsWith('Signal save to receiver:9: not_delivered', $lines[4]);
        foreach ($lines as $line) {
            self::assertStringStartsWith(Logger::AGENT_LOG_MARKER . 'sender:5|WARNING|', $line);
        }
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\WorkerManager;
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
    public function testTheRefusalGoesToTheAgentLogOrTheWorkerLog(bool $senderPresent): void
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
                'sender:5', 'without-route', null, new DeliveryRefusal(DeliveryRefusalReason::NoAgent),
            ));
            $worker->handleDaemonMessage(new DaemonAgentSignalOutcomeDTO(
                'sender:5', 'refresh', 'receiver:9', new DeliveryRefusal(DeliveryRefusalReason::Busy, 1700000000123),
            ));
            $log = (string)ob_get_contents();
        } finally {
            ob_end_clean();
            if ($previousLogFile !== null) {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setWriteLevel($previousLevel);
        }

        $lines = explode("\n", rtrim($log, "\n"));
        self::assertCount(2, $lines);
        self::assertStringEndsWith('Signal without-route refused: no_agent', $lines[0]);
        self::assertStringEndsWith('Signal refresh to receiver:9 refused: busy until 2023-11-14T22:13:20.123Z', $lines[1]);
        foreach ($lines as $line) {
            self::assertSame($senderPresent, str_starts_with($line, Logger::AGENT_LOG_MARKER . 'sender:5|WARNING|'));
        }
    }
}

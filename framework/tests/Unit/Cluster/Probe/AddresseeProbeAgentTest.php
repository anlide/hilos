<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Probe;

use Hilos\Cluster\Probe\AddresseeProbeAgent;
use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;

final class AddresseeProbeAgentTest extends TestCase
{
    public function testPingReceiptIsWrittenToTheAddresseeLogWithoutAHold(): void
    {
        $agent = new AddresseeProbeAgent('1');
        $agent->bindLongOperation(static function (): void {
            self::fail('A ping without a hold must take the short path');
        });
        $signal = new AgentSignalData(new ProbePingSignalData(index: '1', token: 's1-cut', holdMs: 0));
        $prefix = Logger::AGENT_LOG_MARKER . $agent->getId() . Logger::AGENT_LOG_FIELD_SEPARATOR
            . Logger::LEVEL_INFO . Logger::AGENT_LOG_FIELD_SEPARATOR;
        $this->expectOutputRegex('/\A' . preg_quote($prefix, '/') . '\[[^\r\n]+\] Probe ping s1-cut taken\n\z/');

        $agent->onSignalAgent($signal, 'test-sender', HilosSignalConstants::HILOS_PROBE_PING);
    }

    public function testPingWithAHoldDeclaresTheOperationBeforeLoggingReceipt(): void
    {
        $agent = new AddresseeProbeAgent('1');
        $agent->bindLongOperation(static function (string $what, float $seconds): void {
            self::assertSame('Cluster probe ping hold', $what);
            self::assertGreaterThan(3.0, $seconds);
            throw new AgentException('Worker declaration unavailable');
        });
        $signal = new AgentSignalData(new ProbePingSignalData(index: '1', token: 's1-cut', holdMs: 3000));
        $this->expectExceptionMessage('Worker declaration unavailable');
        $this->expectOutputString('');

        $agent->onSignalAgent($signal, 'test-sender', HilosSignalConstants::HILOS_PROBE_PING);
    }
}

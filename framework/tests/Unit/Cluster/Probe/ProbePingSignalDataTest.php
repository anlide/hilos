<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Probe;

use Hilos\Cluster\Probe\DTO\ProbePingSignalData;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use PHPUnit\Framework\TestCase;

final class ProbePingSignalDataTest extends TestCase
{
    public function testPingRoundTripsThroughTheAgentSignalEnvelope(): void
    {
        $ping = new ProbePingSignalData(index: '1', token: 's1-cut', holdMs: 3000);
        $this->assertSame(['index' => '1', 'token' => 's1-cut', 'holdMs' => 3000], $ping->toArray());

        $signal = new AgentSignalData($ping);
        $this->assertEquals($ping, AgentSignalData::fromJson($signal->toJson())->data);
    }

    public function testAnEmptyTokenIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        new ProbePingSignalData(index: '1', token: '', holdMs: 0);
    }

    public function testANegativeHoldIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        new ProbePingSignalData(index: '1', token: 's1-cut', holdMs: -1);
    }

    public function testAHoldOverThirtySecondsIsRefused(): void
    {
        $this->expectException(InvalidFormatException::class);

        new ProbePingSignalData(index: '1', token: 's1-cut', holdMs: 30_001);
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\Worker;

use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DTO\ProtectedModeRequestOutcomeDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProtectedModeReadyFrameTest extends TestCase
{
    #[DataProvider('outcomes')]
    public function testOutcomeRoundTripsThroughWorkerFactory(ProtectedModeRequestOutcome $result, array $fields): void
    {
        $frame = new ProtectedModeRequestOutcomeDTO('backup:0', 2, $result);
        $wire = [
            'type' => 'protected_mode_request_outcome',
            'agentId' => 'backup:0',
            'requestId' => 2,
            'outcome' => $result->outcome->value,
        ] + $fields;

        self::assertSame($wire, $frame->toArray());
        self::assertEquals($frame, WorkerDTO::factoryWorkerDTO(json_encode($wire, JSON_THROW_ON_ERROR)));
    }

    public static function outcomes(): iterable
    {
        yield 'clustered enable' => [new ProtectedModeRequestOutcome(DeliveryOutcome::Done, freezeId: 'freeze-1'), ['freezeId' => 'freeze-1']];
        yield 'standalone enable or release' => [new ProtectedModeRequestOutcome(DeliveryOutcome::Done), []];
        yield 'changed freeze' => [
            new ProtectedModeRequestOutcome(DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::FreezeMismatch)),
            ['reason' => 'freeze_mismatch'],
        ];
        yield 'busy' => [
            new ProtectedModeRequestOutcome(DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::Busy, 1800000000000)),
            ['reason' => 'busy', 'until' => 1800000000000],
        ];
        yield 'expired at recipient' => [new ProtectedModeRequestOutcome(DeliveryOutcome::Expired), []];
        yield 'unwritten' => [new ProtectedModeRequestOutcome(DeliveryOutcome::NotDelivered), []];
        yield 'connection lost after write' => [new ProtectedModeRequestOutcome(DeliveryOutcome::Unknown), []];
    }
}

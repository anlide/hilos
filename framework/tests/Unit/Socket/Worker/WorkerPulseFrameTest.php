<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket\Worker;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerPingDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkerPulseFrameTest extends TestCase
{
    public function testPulseFramesRoundTripThroughTheChannelFactory(): void
    {
        foreach ([new WorkerPingDTO(), new WorkerPongDTO()] as $frame) {
            self::assertSame(DeliveryClass::Unguaranteed, $frame::delivery());
            self::assertSame(['type' => $frame->getType()], $frame->toArray());
            self::assertEquals($frame, WorkerDTO::factoryWorkerDTO($frame->toJson()));
        }
        foreach ([3600, 0.125, 1e308] as $duration) {
            $wire = ['type' => 'worker_long_operation', 'agentId' => 'backup', 'what' => str_repeat('日', 120), 'seconds' => $duration];
            $frame = WorkerDTO::factoryWorkerDTO(json_encode($wire, JSON_THROW_ON_ERROR));
            self::assertInstanceOf(WorkerLongOperationDTO::class, $frame);
            self::assertSame(DeliveryClass::Reliable, $frame::delivery());
            $wire['seconds'] = (float)$duration;
            self::assertSame($wire, $frame->toArray());
            self::assertEquals($frame, WorkerDTO::factoryWorkerDTO($frame->toJson()));
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidFields(): iterable
    {
        foreach (['agentId' => ['', null, 2], 'what' => ['', null, [], str_repeat('日', 121)],
            'seconds' => [null, 0, -1, '3600', NAN, INF, -INF, true]] as $key => $values) {
            foreach ($values as $index => $invalid) {
                yield "$key $index" => [$key, $invalid];
            }
        }
    }

    #[DataProvider('invalidFields')]
    public function testInvalidAndMissingFieldsAreRefused(string $field, mixed $value): void
    {
        $wire = ['agentId' => 'backup', 'what' => 'save', 'seconds' => 1];
        if ($value === null) {
            unset($wire[$field]);
        } else {
            $wire[$field] = $value;
        }
        $this->expectException(InvalidFormatException::class);
        WorkerLongOperationDTO::fromArray($wire);
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DeliveryRefusalTest extends TestCase
{
    public function testBusyRefusalKeepsItsEndMoment(): void
    {
        $refusal = new DeliveryRefusal(DeliveryRefusalReason::Busy, 1_800_000_000_123);

        self::assertSame(DeliveryRefusalReason::Busy, $refusal->reason);
        self::assertSame(1_800_000_000_123, $refusal->until);
    }

    public function testOrdinaryRefusalNeedsOnlyItsReason(): void
    {
        $refusal = new DeliveryRefusal(DeliveryRefusalReason::NoAgent);

        self::assertSame(DeliveryRefusalReason::NoAgent, $refusal->reason);
        self::assertNull($refusal->until);
    }

    /**
     * @param DeliveryRefusalReason $reason Reason chosen by the producer
     * @param ?int $until End moment passed by the producer
     */
    #[TestWith([DeliveryRefusalReason::Busy, null])]
    #[TestWith([DeliveryRefusalReason::NoAgent, 1_800_000_000_123])]
    public function testInconsistentRefusalsAreRejected(DeliveryRefusalReason $reason, ?int $until): void
    {
        $this->expectException(InvalidFormatException::class);
        new DeliveryRefusal($reason, $until);
    }
}

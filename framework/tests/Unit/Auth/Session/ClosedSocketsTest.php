<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Auth\Session;

use Hilos\Auth\Session\ClosedSockets;
use PHPUnit\Framework\TestCase;

final class ClosedSocketsTest extends TestCase
{
    private const float CLOSED_AT = 100.0;
    private const float DEADLINE = 220.0;

    public function testAClosedSocketIsKnownUntilItsDeadlineAndNoOtherSocketIs(): void
    {
        $sockets = new ClosedSockets();
        $sockets->remember('socket-a', self::CLOSED_AT);

        self::assertTrue($sockets->has('socket-a', self::CLOSED_AT));
        self::assertFalse($sockets->has('socket-b', self::CLOSED_AT));
        self::assertTrue($sockets->has('socket-a', self::DEADLINE - 0.001));
        self::assertFalse($sockets->has('socket-a', self::DEADLINE));
    }

    public function testExpiredClosesLeaveAndLaterOnesStay(): void
    {
        $sockets = new ClosedSockets();
        $sockets->remember('socket-a', self::CLOSED_AT);
        $sockets->remember('socket-b', self::CLOSED_AT);
        $sockets->remember('socket-c', self::CLOSED_AT + 1.0);
        // The repeated close starts the time of its socket again and moves it behind the others.
        $sockets->remember('socket-a', self::CLOSED_AT + 2.0);

        self::assertFalse($sockets->has('socket-b', self::DEADLINE));
        self::assertTrue($sockets->has('socket-c', self::DEADLINE));
        self::assertTrue($sockets->has('socket-a', self::DEADLINE));

        $sockets->remember('socket-d', self::DEADLINE + 1.0);
        self::assertFalse($sockets->has('socket-c', self::DEADLINE + 1.0));
        self::assertTrue($sockets->has('socket-a', self::DEADLINE + 1.0));
        self::assertFalse($sockets->has('socket-a', self::DEADLINE + 2.0));
        self::assertTrue($sockets->has('socket-d', self::DEADLINE + 2.0));
    }
}
